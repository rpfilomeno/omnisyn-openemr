#!/usr/bin/env node
/**
 * Live parity runner for the OmniSyn module: sends the request the module's fee-sheet mapper would build for each
 * reference scenario to the real OmniSyn integration API and compares the answer with the reference fixture.
 *
 * Plain ESM, no dependencies. Reads OMNISYN_BASE_URL, OMNISYN_INTEGRATION_ID and OMNISYN_INTEGRATION_KEY from the
 * environment. It never prints, logs or writes the key or a minted token.
 *
 * Usage: node parity-runner.mjs [--include-degraded [--full-payload]] [--probe-all-claim-types] [--report <file>]
 *
 * Exit codes: 0 every class R scenario matched; 1 an R mismatch, a refused patient PUT or a failed guardrail check;
 * 2 a required environment variable is missing (no network call is made).
 *
 * The auth contract is copied from interface/modules/custom_modules/oe-module-omnisyn/src/Auth/TokenMinter.php and
 * src/Client/OmniSynClient.php: HS256 JWT with claims iss, sub, role, facility, jti, iat (now - 5), exp (iat + 60), headers
 * x-omnisyn-integration, Authorization Bearer, Accept, Content-Type, and Idempotency-Key on the validate call.
 */
import { createHash, createHmac, randomBytes, randomUUID } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = resolve(HERE, '../../../../../../..');
export const REFERENCE_PATH = join(HERE, 'reference.json');
const PREFIX = '/integration/v1/';
const TOKEN_LIFETIME_SECONDS = 60;
const TOKEN_BACKDATE_SECONDS = 5;
const REQUEST_TIMEOUT_MS = 20000;
const REQUIRED_ENV = ['OMNISYN_BASE_URL', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_INTEGRATION_KEY'];
const SENDABLE = ['patient_token', 'tosp_codes', 'service_date', 'primary_diagnosis', 'claim_type', 'care_setting', 'gross_sgd'];
const FIGURES = [['total', 'total'], ['corp', 'corp'], ['ip', 'ip'], ['msv', 'medisave'], ['subsidy', 'subsidy'], ['cash', 'cash']];

const b64url = (input) => Buffer.from(input).toString('base64').replace(/=+$/u, '').replace(/\+/gu, '-').replace(/\//gu, '_');

/** One short-lived acting-user token, minted exactly as TokenMinter does. Never stored or printed by this file. */
export function mintToken({ integrationId, key, userId, role, facility, nowSeconds }) {
  const issuedAt = nowSeconds - TOKEN_BACKDATE_SECONDS;
  const claims = {
    iss: integrationId,
    sub: userId,
    role,
    facility,
    jti: randomUUID(),
    iat: issuedAt,
    exp: issuedAt + TOKEN_LIFETIME_SECONDS,
  };
  const input = `${b64url('{"alg":"HS256","typ":"JWT"}')}.${b64url(JSON.stringify(claims))}`;
  const signature = createHmac('sha256', key).update(input).digest();
  return `${input}.${b64url(signature)}`;
}

/** Object keys sorted recursively, list order kept: the module's IdempotencyKeyFactory::canonicalJson. */
function canonicalJson(value) {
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

export function idempotencyKey(encounterRef, body) {
  return `oe:${encounterRef.replace(/[^A-Za-z0-9._-]/gu, '').slice(0, 64)}:${createHash('sha256').update(canonicalJson(body)).digest('hex').slice(0, 40)}`;
}

const today = () => new Date().toISOString().slice(0, 10);
const hex = (n) => randomBytes(n).toString('hex').slice(0, 24);

/** The body the module's FeeSheetMapper builds for this fixture payload: sendable keys only, plus the three it always adds. */
export function moduleBody(payload, { facilityId, encounterRef, serviceDate }) {
  const body = { patient_token: payload.patient_token, encounter_ref: encounterRef, facility_id: facilityId };
  body.service_date = typeof payload.service_date === 'string' ? payload.service_date : serviceDate;
  for (const key of SENDABLE) {
    if (key !== 'patient_token' && key !== 'service_date' && payload[key] !== undefined) {
      body[key] = payload[key];
    }
  }
  return body;
}

const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;

/** Reads the error code(s) of a refusal or a result: err_codes entries and the machine code. */
function codesOf(json) {
  const codes = [];
  if (json && Array.isArray(json.err_codes)) {
    codes.push(...json.err_codes.filter((c) => typeof c === 'string'));
  }
  if (json && typeof json.code === 'string') {
    codes.push(json.code);
  }
  return codes;
}

export function compare(expect, status, json) {
  const problems = [];
  if (expect.http !== undefined && status !== expect.http) {
    problems.push(`http expected ${expect.http} got ${status}`);
  }
  if (expect.http === undefined && status !== 200) {
    problems.push(`http expected 200 got ${status}`);
  }
  if (expect.s !== undefined && json?.status !== expect.s) {
    problems.push(`status expected ${expect.s} got ${json?.status ?? 'none'}`);
  }
  const codes = codesOf(json);
  for (const want of expect.err ?? []) {
    if (!codes.includes(want)) {
      problems.push(`err_codes expected to contain ${want} got [${codes.join(',')}]`);
    }
  }
  const settlement = json?.settlement ?? null;
  for (const [ek, sk] of FIGURES) {
    if (expect[ek] === undefined) {
      continue;
    }
    const actual = settlement?.[sk];
    if (actual === null || actual === undefined || round2(actual) !== round2(expect[ek])) {
      problems.push(`${sk} expected ${expect[ek]} got ${actual ?? 'none'}`);
    }
  }
  return problems;
}

function parseArgs(argv) {
  const opts = { includeDegraded: false, fullPayload: false, probeAll: false, report: join(REPO_ROOT, 'tmp', 'omnisyn-parity-report.json') };
  for (let i = 0; i < argv.length; i += 1) {
    if (argv[i] === '--include-degraded') {
      opts.includeDegraded = true;
    } else if (argv[i] === '--full-payload') {
      opts.fullPayload = true;
    } else if (argv[i] === '--probe-all-claim-types') {
      opts.probeAll = true;
    } else if (argv[i] === '--report' && argv[i + 1] !== undefined) {
      opts.report = resolve(argv[i + 1]);
      i += 1;
    } else {
      throw new Error(`unknown argument ${argv[i]}`);
    }
  }
  if (opts.fullPayload && !opts.includeDegraded) {
    throw new Error('--full-payload is valid only together with --include-degraded');
  }
  return opts;
}

/** The unfiltered body: every key the fixture carries, plus the three the module always adds when the fixture lacks them. */
export function fullBody(payload, { facilityId, encounterRef, serviceDate }) {
  return { service_date: serviceDate, ...payload, encounter_ref: encounterRef, facility_id: facilityId };
}

/** Identity-in-body scenarios are controls, never full payloads. */
export const isIdentityControl = (entry) => entry.id === 'S41' || entry.id === 'ERR-28'
  || entry.payload.patient_name !== undefined || entry.payload.nric !== undefined;

/**
 * Runs the whole check. `env` and `out` are injected so the self-test can drive it; the CLI passes process.env.
 * Returns { exitCode, report }. No network call is made when a variable is missing.
 */
export async function run({ env, argv, out }) {
  const opts = parseArgs(argv);
  const missing = REQUIRED_ENV.filter((name) => (env[name] ?? '') === '');
  if (missing.length > 0) {
    out(`missing environment variable(s): ${missing.join(', ')}`);
    return { exitCode: 2, report: null };
  }
  const base = env.OMNISYN_BASE_URL.replace(/\/+$/u, '');
  const integrationId = env.OMNISYN_INTEGRATION_ID;
  const key = env.OMNISYN_INTEGRATION_KEY;
  const reference = JSON.parse(readFileSync(REFERENCE_PATH, 'utf8'));
  const entries = [...reference.scenarios, ...reference.presets];
  const facility = `FAC-${createHash('sha256').update('omnisyn-parity-runner-facility').digest('hex').slice(0, 24)}`;
  const serviceDate = today();
  const findings = [];
  const failures = [];

  const call = async (method, path, body, idem) => {
    const token = mintToken({ integrationId, key, userId: '1', role: 'CLINIC_CLERK', facility, nowSeconds: Math.floor(Date.now() / 1000) });
    const headers = {
      'x-omnisyn-integration': integrationId,
      Authorization: `Bearer ${token}`,
      Accept: 'application/json',
    };
    if (idem !== undefined) {
      headers['Idempotency-Key'] = idem;
    }
    let payload;
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }
    try {
      const response = await fetch(`${base}${PREFIX}${path}`, { method, headers, body: payload, signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS) });
      const text = await response.text();
      let json = null;
      try {
        json = JSON.parse(text);
      } catch {
        json = null;
      }
      return { status: response.status, json, replayed: response.headers.get('idempotent-replayed') === 'true' };
    } catch (error) {
      // Only the error class and cause code are kept: the message of a network error can carry the request URL.
      const cause = error?.cause?.code ?? error?.name ?? 'Error';
      return { status: 0, json: null, replayed: false, networkError: String(cause) };
    }
  };

  const report = { generated_at: new Date().toISOString(), service_date: serviceDate, include_degraded: opts.includeDegraded, patients: [], scenarios: [], claim_type_probes: [], guardrail: null, findings, failures };

  // 1. Patient PUTs: the body the module's PatientAttributeMapper builds (age and residency only).
  for (const [token, attrs] of Object.entries(reference.patients)) {
    const res = await call('PUT', `patients/${token}`, { age: attrs.age, residency: attrs.residency });
    report.patients.push({ patient_token: token, status: res.status, created: res.json?.created ?? null, network_error: res.networkError ?? null });
    if (res.status === 201) {
      findings.push(`PUT ${token} answered 201: the token was absent in OmniSyn and has just been created`);
    } else if (res.status !== 200) {
      failures.push(`PUT ${token} answered ${res.status === 0 ? `network error ${res.networkError}` : res.status}`);
    }
    out(`PUT   ${token} age=${attrs.age} residency=${attrs.residency} -> ${res.status === 0 ? res.networkError : res.status}`);
  }

  // 2. Scenarios, in fixture order (state such as caps and ledgers carries between them).
  for (const entry of entries) {
    const isR = entry.class === 'R';
    if (!isR && !opts.includeDegraded) {
      continue;
    }
    const encounterRef = `ENC-${hex(12)}`;
    const body = moduleBody(entry.payload, { facilityId: facility, encounterRef, serviceDate });
    const expect = entry.expect ?? {};
    const idem = idempotencyKey(encounterRef, body);
    const res = await call('POST', 'claims/validate', body, idem);
    const mismatches = res.status === 0 ? [`network error ${res.networkError}`] : compare(expect, res.status, res.json);
    const row = {
      id: entry.id,
      class: entry.class,
      patient_token: entry.patient,
      sent_body_keys: Object.keys(body).sort(),
      keys_not_sent: Object.keys(entry.payload).filter((k) => !(k in body)).sort(),
      status: res.status,
      claim_status: res.json?.status ?? null,
      err_codes: codesOf(res.json),
      settlement: res.json?.settlement ?? null,
      expected: expect,
      live_divergence: entry.liveDivergence ?? null,
      diverges_from_fixture: mismatches.length > 0,
      mismatches,
    };
    if (entry.pre) {
      row.note = 'the fixture runs an e-LOG request and decision first; this runner has no such call, so the pre step is not done';
    }
    if (entry.id === 'REPLAY') {
      const again = await call('POST', 'claims/validate', body, idem);
      row.replay = { status: again.status, replayed_header: again.replayed, same_claim_ref: again.json?.claim_ref === res.json?.claim_ref };
      if (again.status !== 200 || !again.replayed || !row.replay.same_claim_ref) {
        mismatches.push('replay with the same Idempotency-Key did not return the first response');
        row.diverges_from_fixture = true;
      }
    }
    if (!isR && !row.diverges_from_fixture) {
      row.upgrade_candidate = true;
    }
    report.scenarios.push(row);
    if (isR && row.diverges_from_fixture) {
      failures.push(`${entry.id}: ${mismatches.join('; ')}`);
    }
    const verdict = row.diverges_from_fixture ? 'DIVERGES' : (isR ? 'MATCH' : 'UPGRADE-CANDIDATE');
    out(`${isR ? 'R' : entry.class}  ${entry.id.padEnd(9)} ${verdict.padEnd(9)} http=${res.status} status=${row.claim_status} err=[${row.err_codes.join(',')}]${mismatches.length > 0 ? ` :: ${mismatches.join('; ')}` : ''}`);
  }

  // 2b. Opt-in: class P and G scenarios with the fixture payload unfiltered, compared with the same expectations as R rows.
  report.full_payload = [];
  if (opts.fullPayload) {
    for (const entry of entries) {
      if (entry.class !== 'P' && entry.class !== 'G') {
        continue;
      }
      if (isIdentityControl(entry)) {
        out(`FULL  ${entry.id.padEnd(9)} SKIPPED  identity payload stays a control, never sent as a full payload`);
        report.full_payload.push({ id: entry.id, class: entry.class, skipped: 'identity control' });
        continue;
      }
      const encounterRef = `ENC-${hex(12)}`;
      const body = fullBody(entry.payload, { facilityId: facility, encounterRef, serviceDate });
      const expect = entry.expect ?? {};
      let preNote = null;
      if (entry.pre) {
        // The reference carries the e-LOG request and decision but the module and the integration contract used here
        // define no e-LOG call, so the step cannot be executed; it is stated rather than guessed.
        preNote = 'pre step (e-LOG request and decision) not executed: no e-LOG endpoint is defined for this runner';
      }
      const res = await call('POST', 'claims/validate', body, idempotencyKey(encounterRef, body));
      const mismatches = res.status === 0 ? [`network error ${res.networkError}`] : compare(expect, res.status, res.json);
      const row = {
        id: entry.id,
        class: entry.class,
        patient_token: entry.patient,
        sent_body_keys: Object.keys(body).sort(),
        status: res.status,
        claim_status: res.json?.status ?? null,
        err_codes: codesOf(res.json),
        settlement: res.json?.settlement ?? null,
        expected: expect,
        label: mismatches.length > 0 ? 'FULL-DIVERGES' : 'FULL-MATCH',
        mismatches,
        note: preNote,
      };
      report.full_payload.push(row);
      out(`FULL  ${entry.id.padEnd(9)} ${row.label.padEnd(13)} http=${res.status} status=${row.claim_status} err=[${row.err_codes.join(',')}]${mismatches.length > 0 ? ` :: ${mismatches.join('; ')}` : ''}${preNote ? ` (${preNote})` : ''}`);
    }
  }

  // 3. Claim types: the contract values the module can send, and SOC, which the module also offers.
  const probeTypes = opts.probeAll ? [...reference.contract_claim_types, 'SOC'] : ['DAY_SURGERY', 'SOC'];
  for (const claimType of probeTypes) {
    const encounterRef = `ENC-${hex(12)}`;
    const probe = claimType === 'DAY_SURGERY'
      ? { patient_token: 'SYN-P01', claim_type: claimType, care_setting: 'DAY_SURGERY', tosp_codes: ['1B'], gross_sgd: 2200 }
      : { patient_token: 'SYN-P01', claim_type: claimType, gross_sgd: 240 };
    const body = { ...probe, service_date: serviceDate, facility_id: facility, encounter_ref: encounterRef };
    const res = await call('POST', 'claims/validate', body, idempotencyKey(encounterRef, body));
    const accepted = res.status === 200;
    const row = {
      claim_type: claimType,
      offered_by_module: claimType === 'SOC' || reference.contract_claim_types.includes(claimType),
      in_contract: reference.contract_claim_types.includes(claimType),
      status: res.status,
      accepted,
      code: typeof res.json?.code === 'string' ? res.json.code : null,
      reason: accepted ? null : String(res.json?.error ?? res.networkError ?? '').slice(0, 200),
    };
    report.claim_type_probes.push(row);
    out(`CLAIM_TYPE ${claimType.padEnd(18)} ${accepted ? 'accepted' : 'refused '} http=${res.status}${row.code ? ` code=${row.code}` : ''}${accepted ? '' : ` reason=${row.reason}`}`);
    if (claimType === 'SOC' && accepted === false) {
      findings.push(`claim_type SOC is offered by the module but the API refused it (HTTP ${res.status}${row.code ? ` ${row.code}` : ''})`);
    }
    if (claimType === 'SOC' && accepted) {
      findings.push('claim_type SOC is accepted by the API although it is not in the reference contract enum');
    }
  }

  // 4. Guardrail control: the raw S41 payload (an identity in the body) must be refused with ERR-28.
  const s41 = reference.scenarios.find((s) => s.id === 'S41');
  const s41Body = { ...s41.payload, encounter_ref: `ENC-${hex(12)}` };
  const s41Res = await call('POST', 'claims/validate', s41Body, `oe:s41:${hex(12)}`);
  const s41Codes = codesOf(s41Res.json);
  const s41Ok = s41Res.status === 422 && s41Codes.includes('ERR-28');
  report.guardrail = { id: 'S41', status: s41Res.status, err_codes: s41Codes, refused_with_err_28: s41Ok };
  out(`S41   identity payload -> http=${s41Res.status} err=[${s41Codes.join(',')}] ${s41Ok ? 'REFUSED as expected' : 'NOT REFUSED AS EXPECTED'}`);
  if (!s41Ok) {
    failures.push(`S41 expected HTTP 422 with ERR-28, got ${s41Res.status} [${s41Codes.join(',')}]`);
  }

  const rRows = report.scenarios.filter((r) => r.class === 'R');
  report.summary = {
    r_total: rRows.length,
    r_match: rRows.filter((r) => !r.diverges_from_fixture).length,
    r_diverge: rRows.filter((r) => r.diverges_from_fixture).map((r) => r.id),
    degraded_run: report.scenarios.length - rRows.length,
    full_match: report.full_payload.filter((r) => r.label === 'FULL-MATCH').map((r) => r.id),
    full_diverge: report.full_payload.filter((r) => r.label === 'FULL-DIVERGES').map((r) => r.id),
    upgrade_candidates: report.scenarios.filter((r) => r.upgrade_candidate).map((r) => r.id),
  };
  mkdirSync(dirname(opts.report), { recursive: true });
  writeFileSync(opts.report, `${JSON.stringify(report, null, 2)}\n`);
  out(`summary: R ${report.summary.r_match}/${report.summary.r_total} match; findings ${findings.length}; failures ${failures.length}`);
  for (const finding of findings) {
    out(`finding: ${finding}`);
  }
  for (const failure of failures) {
    out(`FAIL: ${failure}`);
  }
  return { exitCode: failures.length === 0 ? 0 : 1, report };
}

if (process.argv[1] !== undefined && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const { exitCode } = await run({ env: process.env, argv: process.argv.slice(2), out: (line) => process.stdout.write(`${line}\n`) });
  process.exit(exitCode);
}
