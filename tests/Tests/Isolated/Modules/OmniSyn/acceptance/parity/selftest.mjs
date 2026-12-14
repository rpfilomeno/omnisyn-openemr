#!/usr/bin/env node
/**
 * Self-test of parity-runner.mjs against a local stub server and a dummy key. Needs no network and no real key.
 *
 * Checks: exit 0 when the stub answers like the fixture; exit 1 (naming the scenario) when it deviates; exit 2 and no
 * request at all when a variable is missing; the auth contract (HS256 signature, claims, headers, Idempotency-Key);
 * default runs send no degraded scenario; --include-degraded does; and no byte of the dummy key or of any minted
 * token appears in stdout, stderr or the report file.
 *
 * The --via-module mode is covered with a fake emitter (a node script that prints the bodies the module should build, in
 * place of the PHP container) and a stub API that answers by the body it receives: exit 0 when every module-built body equals the
 * fixture payload and the answers match; exit 1 naming the scenario when a body differs, a key is missing, the emitter fails
 * (and then no request at all is sent), or a live divergence is not recorded; exit 0 again once it is recorded. The emitter is
 * started without the integration key.
 *
 * Usage: node selftest.mjs        (exit 0 when every check passes)
 */
import { createHmac } from 'node:crypto';
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const RUNNER = join(HERE, 'parity-runner.mjs');
const reference = JSON.parse(readFileSync(join(HERE, 'reference.json'), 'utf8'));
const DUMMY_KEY = 'selftest-dummy-key-0123456789-not-a-secret';
const DUMMY_ID = 'selftest-integration';
const entries = [...reference.scenarios, ...reference.presets];

let failed = 0;
const check = (name, ok, detail = '') => {
  process.stdout.write(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok || detail === '' ? '' : ` :: ${detail}`}\n`);
  if (!ok) {
    failed += 1;
  }
};

const b64urlToBuffer = (s) => Buffer.from(s.replace(/-/gu, '+').replace(/_/gu, '/'), 'base64');

/** Object keys sorted recursively, list order kept. */
function canonical(value) {
  const sorted = (item) => {
    if (Array.isArray(item)) {
      return item.map(sorted);
    }
    if (item !== null && typeof item === 'object') {
      return Object.fromEntries(Object.keys(item).sort().map((k) => [k, sorted(item[k])]));
    }
    return item;
  };
  return JSON.stringify(sorted(value));
}

const stripEnvelope = (body) => {
  const copy = { ...body };
  delete copy.service_date;
  delete copy.facility_id;
  delete copy.encounter_ref;
  return copy;
};

/** The plan's criterion 2 rule, written independently of the runner: the fixture payload without service_date, S31 without line free text, S33 and S35 with the diagnosis code only. */
function expectedBody(entry) {
  const body = JSON.parse(JSON.stringify(entry.payload));
  delete body.service_date;
  if (entry.id === 'S31') {
    body.line_items = body.line_items.map((i) => Object.fromEntries(Object.entries(i).filter(([k]) => !['drug_name', 'cancer_type', 'indication'].includes(k))));
  }
  if (entry.id === 'S33' || entry.id === 'S35') {
    body.primary_diagnosis = body.primary_diagnosis.split(' ')[0];
  }
  return body;
}

function startStub(mode) {
  const state = { requests: [], tokens: [], seenKeys: new Map(), authProblems: [], consumed: new Map(), unmatched: [] };
  const server = createServer((req, res) => {
    let raw = '';
    req.on('data', (chunk) => { raw += chunk; });
    req.on('end', () => {
      const bearer = String(req.headers.authorization ?? '').replace(/^Bearer /u, '');
      state.tokens.push(bearer);
      const [h, p, s] = bearer.split('.');
      const good = createHmac('sha256', DUMMY_KEY).update(`${h}.${p}`).digest();
      let claims = {};
      try {
        claims = JSON.parse(b64urlToBuffer(p).toString('utf8'));
      } catch {
        claims = {};
      }
      if (!good.equals(b64urlToBuffer(s ?? ''))) {
        state.authProblems.push('bad signature');
      }
      if (b64urlToBuffer(h).toString('utf8') !== '{"alg":"HS256","typ":"JWT"}') {
        state.authProblems.push('bad header');
      }
      if (JSON.stringify(Object.keys(claims)) !== JSON.stringify(['iss', 'sub', 'role', 'facility', 'jti', 'iat', 'exp'])) {
        state.authProblems.push(`claim keys ${Object.keys(claims).join(',')}`);
      }
      if (claims.iss !== DUMMY_ID || claims.role !== 'CLINIC_CLERK' || claims.exp - claims.iat !== 60 || !/^FAC-[0-9a-f]{24}$/u.test(String(claims.facility))) {
        state.authProblems.push('bad claim values');
      }
      if (req.headers['x-omnisyn-integration'] !== DUMMY_ID) {
        state.authProblems.push('bad integration header');
      }
      const body = raw === '' ? null : JSON.parse(raw);
      const path = String(req.url);
      state.requests.push({ method: req.method, path, body, idem: req.headers['idempotency-key'] ?? null });
      const send = (status, json, headers = {}) => {
        res.writeHead(status, { 'content-type': 'application/json', ...headers });
        res.end(JSON.stringify(json));
      };
      if (req.method === 'PUT' && path.startsWith('/integration/v1/patients/')) {
        send(200, { patient_token: path.split('/').pop(), created: false });
        return;
      }
      if (req.method === 'POST' && path === '/integration/v1/claims/validate') {
        const key = String(req.headers['idempotency-key'] ?? '');
        if (key === '') {
          send(422, { error: 'missing key', code: 'VALIDATION' });
          return;
        }
        if (body.patient_name !== undefined || body.nric !== undefined) {
          send(422, { error: 'identity refused', code: 'PHI_REFUSED', err_codes: ['ERR-28'] });
          return;
        }
        if (state.seenKeys.has(key)) {
          send(200, state.seenKeys.get(key), { 'idempotent-replayed': 'true' });
          return;
        }
        if (body.claim_type === 'SOC') {
          send(422, { error: 'claim_type invalid enum value', code: 'VALIDATION' });
          return;
        }
        let entry;
        if (mode.startsWith('module')) {
          // Answer by the whole body: the n-th entry whose expected module body equals it (identical payloads answer in fixture order, cyclically).
          const sent = canonical(stripEnvelope(body));
          const candidates = entries.filter((e) => e.expect?.s !== undefined && canonical(expectedBody(e)) === sent);
          const seen = state.consumed.get(sent) ?? 0;
          state.consumed.set(sent, seen + 1);
          entry = candidates[seen % Math.max(candidates.length, 1)];
          if (entry === undefined) {
            state.unmatched.push(sent.slice(0, 80));
          }
        } else {
          entry = entries.find((e) => e.expect?.s !== undefined
            && e.payload.patient_token === body.patient_token
            && JSON.stringify(e.payload.tosp_codes ?? null) === JSON.stringify(body.tosp_codes ?? null)
            && e.payload.gross_sgd === body.gross_sgd
            && (e.payload.care_setting ?? null) === (body.care_setting ?? null)
            && (e.payload.claim_type ?? null) === (body.claim_type ?? null));
        }
        const e = entry?.expect ?? { s: 'CLEARED' };
        const settlement = { total: e.total ?? 0, corp: e.corp ?? 0, ip: e.ip ?? 0, medisave: e.msv ?? 0, subsidy: e.subsidy ?? 0, cash: e.cash ?? 0 };
        let status = e.s;
        if (mode === 'deviate' && entry?.id === 'S04') {
          settlement.corp = 4999;
        }
        if (mode === 'module-deviate' && entry?.id === 'S09') {
          status = e.s === 'BLOCKED' ? 'CLEARED' : 'BLOCKED';
        }
        if (mode === 'deviate' && entry?.id === 'S07') {
          status = 'CLEARED';
        }
        const result = { status, err_codes: e.err ?? [], settlement, claim_ref: `CLM-${state.requests.length}` };
        state.seenKeys.set(key, result);
        send(200, result);
        return;
      }
      send(404, { error: 'not found', code: 'NOT_FOUND' });
    });
  });
  return new Promise((resolveStart) => {
    server.listen(0, '127.0.0.1', () => resolveStart({ server, state, url: `http://127.0.0.1:${server.address().port}` }));
  });
}

function runRunner(env, args) {
  return new Promise((resolveRun) => {
    const child = spawn(process.execPath, [RUNNER, ...args], { env: { PATH: process.env.PATH, ...env }, stdio: ['ignore', 'pipe', 'pipe'] });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', (c) => { stdout += c; });
    child.stderr.on('data', (c) => { stderr += c; });
    child.on('close', (code) => resolveRun({ code, stdout, stderr }));
  });
}

const scratch = mkdtempSync(join(tmpdir(), 'omnisyn-parity-selftest-'));
try {
  const legacy = new Set(['patient_token', 'tosp_codes', 'service_date', 'primary_diagnosis', 'claim_type', 'care_setting', 'gross_sgd']);
  const isLegacyR = (e) => (e.class === 'R' || (e.partialStep !== undefined && e.partialStep !== null)) && Object.keys(e.payload).every((k) => legacy.has(k));
  const rIds = entries.filter(isLegacyR).map((e) => e.id);

  // Good run
  {
    const { server, state, url } = await startStub('good');
    const report = join(scratch, 'good.json');
    const env = { OMNISYN_BASE_URL: url, OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY };
    const r = await runRunner(env, ['--report', report]);
    server.close();
    const reportText = readFileSync(report, 'utf8');
    const parsed = JSON.parse(reportText);
    check('good stub: exit 0', r.code === 0, `exit ${r.code}\n${r.stdout}${r.stderr}`);
    check('good stub: 16 patient PUTs', state.requests.filter((q) => q.method === 'PUT').length === 16);
    check('good stub: every R scenario matched', parsed.summary.r_match === rIds.length && parsed.summary.r_total === rIds.length, JSON.stringify(parsed.summary));
    check('good stub: no degraded scenario sent by default', parsed.scenarios.every((s) => s.is_r === true) && parsed.summary.degraded_run === 0);
    check('good stub: auth contract held on every call', state.authProblems.length === 0, state.authProblems.join('; '));
    const validates = state.requests.filter((q) => q.path.endsWith('claims/validate'));
    check('good stub: every validate carried an Idempotency-Key', validates.every((q) => typeof q.idem === "string" && (q.idem.startsWith("oe:ENC-") || q.idem.startsWith("oe:s41:"))));
    const sentKeys = new Set(validates.flatMap((q) => Object.keys(q.body ?? {})));
    const allowed = new Set(['patient_token', 'tosp_codes', 'service_date', 'primary_diagnosis', 'claim_type', 'care_setting', 'gross_sgd', 'facility_id', 'encounter_ref', 'patient_name', 'nric']);
    check('good stub: only module-sendable keys (plus the S41 control) were sent', [...sentKeys].every((k) => allowed.has(k)), [...sentKeys].join(','));
    check('good stub: replay returned the first response', parsed.scenarios.find((s) => s.id === 'REPLAY')?.replay?.replayed_header === true);
    const soc = parsed.claim_type_probes.find((p) => p.claim_type === 'SOC');
    check('good stub: SOC reported as refused with a finding', soc?.accepted === false && parsed.findings.some((f) => f.includes('SOC')));
    check('good stub: S41 control refused with ERR-28', parsed.guardrail.refused_with_err_28 === true);
    const everything = `${r.stdout}\n${r.stderr}\n${reportText}`;
    check('good stub: the dummy key is nowhere in stdout, stderr or the report', !everything.includes(DUMMY_KEY));
    const leaked = state.tokens.filter((t) => t !== '' && everything.includes(t));
    check('good stub: no minted token is in stdout, stderr or the report', leaked.length === 0 && state.tokens.length >= 30, `${state.tokens.length} tokens, ${leaked.length} leaked`);
    check('good stub: no token fragment (signature or payload part) is printed', state.tokens.every((t) => t.split('.').slice(1).every((part) => !everything.includes(part))));
  }

  // Deviating run
  {
    const { server, url } = await startStub('deviate');
    const env = { OMNISYN_BASE_URL: url, OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY };
    const r = await runRunner(env, ['--report', join(scratch, 'bad.json')]);
    server.close();
    check('deviating stub: exit 1', r.code === 1, `exit ${r.code}`);
    check('deviating stub: names the scenarios, expected and actual', /FAIL: S04: corp expected 5000 got 4999/u.test(r.stdout) && /FAIL: S07: status expected ADVISORY got CLEARED/u.test(r.stdout), r.stdout);
    check('deviating stub: key not printed', !(r.stdout + r.stderr).includes(DUMMY_KEY));
  }

  // Degraded opt-in
  {
    const { server, url } = await startStub('good');
    const env = { OMNISYN_BASE_URL: url, OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY };
    const report = join(scratch, 'degraded.json');
    const r = await runRunner(env, ['--include-degraded', '--probe-all-claim-types', '--report', report]);
    server.close();
    const parsed = JSON.parse(readFileSync(report, 'utf8'));
    check('include-degraded: exit 0 (degraded rows never fail the run)', r.code === 0, `exit ${r.code}\n${r.stdout}`);
    check('include-degraded: every non-R scenario ran and reports diverges_from_fixture', parsed.scenarios.length === entries.length && parsed.scenarios.every((s) => typeof s.diverges_from_fixture === 'boolean'));
    check('probe-all: nine contract types plus SOC probed', parsed.claim_type_probes.length === 10);
    check('degraded run: dummy key absent', !(r.stdout + r.stderr + JSON.stringify(parsed)).includes(DUMMY_KEY));
  }

  // Full payload
  {
    const { server, state, url } = await startStub('good');
    const env = { OMNISYN_BASE_URL: url, OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY };
    const report = join(scratch, 'full.json');
    const r = await runRunner(env, ['--include-degraded', '--full-payload', '--report', report]);
    server.close();
    const parsed = JSON.parse(readFileSync(report, 'utf8'));
    const full = parsed.full_payload;
    const pg = entries.filter((e) => !isLegacyR(e));
    check('full-payload: exit 0', r.code === 0, `exit ${r.code}\n${r.stdout}`);
    check('full-payload: every row is labelled FULL-MATCH or FULL-DIVERGES (or skipped)', full.length === pg.length && full.every((f) => f.skipped !== undefined || f.label === 'FULL-MATCH' || f.label === 'FULL-DIVERGES'));
    check('full-payload: S41 and ERR-28 are skipped, not sent as full payload', ['S41', 'ERR-28'].every((id) => full.find((f) => f.id === id)?.skipped === 'identity control'));
    const sent = full.find((f) => f.id === 'S12');
    check('full-payload: unfiltered keys (referral, service) were sent', sent?.sent_body_keys.includes('referral') && sent.sent_body_keys.includes('service'));
    const s29 = state.requests.find((q) => q.body?.screening === true && q.body?.service_date === '2026-11-27');
    check('full-payload: fixture service_date kept, encounter_ref and facility_id added', s29 !== undefined && /^ENC-/u.test(s29.body.encounter_ref) && /^FAC-/u.test(s29.body.facility_id));
    check('full-payload: no identity key sent in a full row', full.filter((f) => f.skipped === undefined).every((f) => !f.sent_body_keys.includes('nric') && !f.sent_body_keys.includes('patient_name')));
    check('full-payload: default degraded rows unchanged', parsed.scenarios.length === entries.length && parsed.scenarios.every((s) => s.keys_not_sent !== undefined));
    check('full-payload: dummy key absent', !(r.stdout + r.stderr + JSON.stringify(parsed)).includes(DUMMY_KEY));
    const alone = await runRunner(env, ['--full-payload', '--report', join(scratch, 'x.json')]);
    check('full-payload without include-degraded is refused (nonzero, no request)', alone.code !== 0 && alone.code !== 2 && alone.stderr.includes('--full-payload is valid only together with --include-degraded'), `exit ${alone.code}`);
  }

  // Module-built bodies (--via-module) with a fake emitter in place of the PHP container
  {
    const pg = entries.filter((e) => !isLegacyR(e));
    const identity = (e) => e.id === 'S41' || e.id === 'ERR-28' || e.payload.patient_name !== undefined || e.payload.nric !== undefined;
    const emitterFile = (variant) => {
      const file = join(scratch, `emitter-${variant}.mjs`);
      writeFileSync(file, `import { readFileSync } from 'node:fs';
if (process.env.OMNISYN_INTEGRATION_KEY !== undefined || process.env.OMNISYN_INTEGRATION_ID !== undefined || process.env.OMNISYN_BASE_URL !== undefined) { process.exit(9); }
const variant = ${JSON.stringify(variant)};
if (variant === 'fail') { process.exit(3); }
${expectedBody.toString()}
const reference = JSON.parse(readFileSync(${JSON.stringify(join(HERE, 'reference.json'))}, 'utf8'));
const out = {};
for (const entry of [...reference.scenarios, ...reference.presets]) {
  if (((entry.class === 'R' || (entry.partialStep !== undefined && entry.partialStep !== null)) && Object.keys(entry.payload).every((k) => ['patient_token','tosp_codes','service_date','primary_diagnosis','claim_type','care_setting','gross_sgd'].includes(k))) || entry.id === 'S41' || entry.id === 'ERR-28') { continue; }
  if (variant === 'missing' && entry.id === 'S09') { continue; }
  const body = { ...expectedBody(entry), encounter_ref: 'ENC-emitted', facility_id: 'FAC-emitted', service_date: '2000-01-01' };
  if (variant === 'dropkey' && entry.id === 'S02') { delete body.screening; }
  if (variant === 'wrongvalue' && entry.id === 'S45') { body.days_since_accident = 2; }
  out[entry.id] = { body, notes: [] };
}
process.stdout.write(JSON.stringify(out));
`);
      return file;
    };
    const moduleRun = async (mode, variant, extraArgs = []) => {
      const { server, state, url } = await startStub(mode);
      const env = { OMNISYN_BASE_URL: url, OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY };
      const report = join(scratch, `module-${mode}-${variant}.json`);
      const r = await runRunner(env, ['--include-degraded', '--via-module', '--emitter', emitterFile(variant), '--report', report, ...extraArgs]);
      server.close();
      let parsed = null;
      try {
        parsed = JSON.parse(readFileSync(report, 'utf8'));
      } catch {
        parsed = null;
      }
      return { r, state, parsed };
    };

    const good = await moduleRun('module', 'good');
    const rows = good.parsed?.module_built ?? [];
    const sentRows = rows.filter((x) => x.skipped === undefined);
    check('via-module good: exit 0', good.r.code === 0, `exit ${good.r.code}\n${good.r.stdout}`);
    check('via-module good: one row per scenario that needs pass-through keys, identity controls skipped', rows.length === pg.length && rows.filter((x) => x.skipped === 'identity control').map((x) => x.id).sort().join() === 'ERR-28,S41', `${rows.length} rows`);
    check('via-module good: every sent body equals the fixture payload under the plan rules', sentRows.length === pg.filter((e) => !identity(e)).length && sentRows.every((x) => x.equals_fixture === true && x.body_differences.length === 0));
    check('via-module good: every live answer matches the recorded expectation', sentRows.every((x) => x.matches_expectation === true && x.label === 'MODULE-MATCH'), JSON.stringify(sentRows.filter((x) => x.label !== 'MODULE-MATCH').map((x) => [x.id, x.mismatches])));
    const goodValidates = good.state.requests.filter((q) => q.path.endsWith('claims/validate') && !String(q.idem).startsWith('oe:s41:'));
    check('via-module good: the module body (not the fixture) was sent, with the runner envelope', goodValidates.length >= sentRows.length + 17 && goodValidates.every((q) => q.body.encounter_ref !== 'ENC-emitted' && /^ENC-/u.test(q.body.encounter_ref) && /^FAC-/u.test(q.body.facility_id) && q.body.service_date !== '2000-01-01'));
    const sentTo = (id) => good.state.requests.find((q) => q.body?.service_date === (entries.find((e) => e.id === id).payload.service_date ?? q.body?.service_date) && canonical(stripEnvelope(q.body)) === canonical(expectedBody(entries.find((e) => e.id === id))));
    check('via-module good: S02 carried screening true', sentTo('S02')?.body.screening === true);
    check('via-module good: S31 sent line items without drug_name or cancer_type', sentTo('S31')?.body.line_items?.every((i) => i.drug_name === undefined && i.cancer_type === undefined) === true);
    check('via-module good: S33 sent the diagnosis code only and the fixture service date', sentTo('S33')?.body.primary_diagnosis === 'K80.2' && sentTo('S33')?.body.service_date === '2026-11-22');
    check('via-module good: identity payloads were never sent (S41 appears only as the guardrail control)', good.state.requests.filter((q) => q.body?.patient_name !== undefined || q.body?.nric !== undefined).length === 1);
    check('via-module good: the dummy key is nowhere in stdout, stderr or the report', !(good.r.stdout + good.r.stderr + JSON.stringify(good.parsed)).includes(DUMMY_KEY));
    check('via-module good: the emitter was started without the integration key (it exits 9 otherwise)', good.r.code === 0);

    const dropkey = await moduleRun('module', 'dropkey');
    check('via-module a key the module fails to build: exit 1 naming the scenario and the key', dropkey.r.code === 1 && /FAIL: S02: module-built body differs from the fixture payload on \[screening\]/u.test(dropkey.r.stdout), `exit ${dropkey.r.code}\n${dropkey.r.stdout}`);
    check('via-module a differing body is labelled in the report', dropkey.parsed?.module_built.find((x) => x.id === 'S02')?.label === 'MODULE-BODY-DIFFERS' && dropkey.parsed.summary.module_body_differs.join() === 'S02');

    const wrongvalue = await moduleRun('module', 'wrongvalue');
    check('via-module a wrong value is a difference too', wrongvalue.r.code === 1 && /FAIL: S45: .*\[days_since_accident\]/u.test(wrongvalue.r.stdout), wrongvalue.r.stdout);

    const missingBody = await moduleRun('module', 'missing');
    check('via-module a scenario with no emitted body: exit 1 naming it', missingBody.r.code === 1 && /FAIL: S09: the module emitter produced no body/u.test(missingBody.r.stdout), missingBody.r.stdout);

    const failing = await moduleRun('module', 'fail');
    check('via-module a failing emitter: exit 1 and not a single request sent', failing.r.code === 1 && failing.state.requests.length === 0 && /emitter failed/u.test(failing.r.stdout), `exit ${failing.r.code}, ${failing.state.requests.length} requests`);

    const deviate = await moduleRun('module-deviate', 'good');
    check('via-module an unrecorded live divergence: exit 1 naming the scenario', deviate.r.code === 1 && /FAIL: S09: live answer diverges and no liveDivergence is recorded: status expected/u.test(deviate.r.stdout), deviate.r.stdout);
    check('via-module the divergence is listed in the summary', deviate.parsed?.summary.module_diverge_unrecorded.join() === 'S09' && deviate.parsed.summary.module_body_differs.length === 0);

    const recordedRef = JSON.parse(readFileSync(join(HERE, 'reference.json'), 'utf8'));
    recordedRef.scenarios.find((e) => e.id === 'S09').liveDivergence = { expected: 'recorded in the test', observed: 'a different status' };
    const recordedPath = join(scratch, 'reference-recorded.json');
    writeFileSync(recordedPath, JSON.stringify(recordedRef));
    const recorded = await moduleRun('module-deviate', 'good', ['--reference', recordedPath]);
    check('via-module a recorded divergence does not fail the run', recorded.r.code === 0 && recorded.parsed?.summary.module_diverge_recorded.join() === 'S09' && recorded.parsed.summary.module_diverge_unrecorded.length === 0, `exit ${recorded.r.code}\n${recorded.r.stdout}`);

    const needsDegraded = await runRunner({ OMNISYN_BASE_URL: 'http://127.0.0.1:1', OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY }, ['--via-module', '--report', join(scratch, 'y.json')]);
    check('via-module without include-degraded is refused (nonzero, not exit 2)', needsDegraded.code !== 0 && needsDegraded.code !== 2 && needsDegraded.stderr.includes('--via-module is valid only together with --include-degraded'), `exit ${needsDegraded.code}`);
  }

  // Missing variables: exit 2 and no request
  for (const missing of ['OMNISYN_BASE_URL', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_INTEGRATION_KEY']) {
    const { server, state, url } = await startStub('good');
    const env = { OMNISYN_BASE_URL: url, OMNISYN_INTEGRATION_ID: DUMMY_ID, OMNISYN_INTEGRATION_KEY: DUMMY_KEY };
    delete env[missing];
    const r = await runRunner(env, ['--report', join(scratch, 'missing.json')]);
    server.close();
    check(`missing ${missing}: exit 2 and no network call`, r.code === 2 && state.requests.length === 0 && r.stdout.includes(missing), `exit ${r.code}, ${state.requests.length} requests`);
  }
} finally {
  rmSync(scratch, { recursive: true, force: true });
}

process.stdout.write(failed === 0 ? 'self-test passed\n' : `self-test FAILED: ${failed} check(s)\n`);
process.exit(failed === 0 ? 0 : 1);
