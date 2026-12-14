#!/usr/bin/env node
/**
 * Self-test of parity-runner.mjs against a local stub server and a dummy key. Needs no network and no real key.
 *
 * Checks: exit 0 when the stub answers like the fixture; exit 1 (naming the scenario) when it deviates; exit 2 and no
 * request at all when a variable is missing; the auth contract (HS256 signature, claims, headers, Idempotency-Key);
 * default runs send no degraded scenario; --include-degraded does; and no byte of the dummy key or of any minted
 * token appears in stdout, stderr or the report file.
 *
 * Usage: node selftest.mjs        (exit 0 when every check passes)
 */
import { createHmac } from 'node:crypto';
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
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

function startStub(mode) {
  const state = { requests: [], tokens: [], seenKeys: new Map(), authProblems: [] };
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
        const entry = entries.find((e) => e.expect?.s !== undefined
          && e.payload.patient_token === body.patient_token
          && JSON.stringify(e.payload.tosp_codes ?? null) === JSON.stringify(body.tosp_codes ?? null)
          && e.payload.gross_sgd === body.gross_sgd
          && (e.payload.care_setting ?? null) === (body.care_setting ?? null)
          && (e.payload.claim_type ?? null) === (body.claim_type ?? null));
        const e = entry?.expect ?? { s: 'CLEARED' };
        const settlement = { total: e.total ?? 0, corp: e.corp ?? 0, ip: e.ip ?? 0, medisave: e.msv ?? 0, subsidy: e.subsidy ?? 0, cash: e.cash ?? 0 };
        let status = e.s;
        if (mode === 'deviate' && entry?.id === 'S04') {
          settlement.corp = 4999;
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
  const rIds = entries.filter((e) => e.class === 'R').map((e) => e.id);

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
    check('good stub: no degraded scenario sent by default', parsed.scenarios.every((s) => s.class === 'R') && parsed.summary.degraded_run === 0);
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
    const pg = entries.filter((e) => e.class === 'P' || e.class === 'G');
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
