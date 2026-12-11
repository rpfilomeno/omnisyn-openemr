#!/usr/bin/env node
/**
 * check-lane: the lane tripwire of the multi-agent workflow (planner / engineer / tester / critic).
 *
 * The orchestrator runs it after each sub-agent round, against the commit (or `git stash create` snapshot)
 * that the round started from:
 *
 *   node scripts/check-lane.mjs --role engineer --base <sha>
 *   node scripts/check-lane.mjs --self-test          # checks this script and the config it loads
 *   node scripts/check-lane.mjs --classify <path>... # prints how each path is classified (product/test/...)
 *
 * It looks at everything that changed since <base> (committed, staged, unstaged and untracked) and fails when
 * the agent stepped outside its lane or weakened the evaluator:
 *   - engineer: may not modify, delete or rename a test, fixture, e2e spec, acceptance test or evaluator
 *               config. It MAY add brand-new test files for its own new code.
 *   - tester:   may only touch test-side paths; never product source or evaluator config.
 *   - planner:  may only write inside the plan directory.
 *   - critic:   may change nothing at all.
 *   - nobody:   may touch a protected path.
 * For the engineer and the tester it also rejects added weakeners (skip/only/todo/xfail markers, lint or type
 * suppressions) and a net drop of assertion calls in an existing test file.
 *
 * Configuration: `.claude/workflow.json`, key "lane" (see the defaults below; any key given replaces the
 * default list entirely). Paths are git-style globs relative to the repo root: `**` spans directories, `*` and
 * `?` stay inside one segment, `{a,b}` picks alternatives.
 *
 * Exit codes: 0 in lane, 1 violations, 2 usage or config error.
 *
 * This is a tripwire for the orchestrator, not a sandbox: an agent with a shell can still write anywhere, which
 * is why the orchestrator runs this itself instead of trusting an agent's report. No dependencies; Node >= 18.
 */
import { execFileSync } from "node:child_process";
import { existsSync, readFileSync, statSync } from "node:fs";
import { fileURLToPath } from "node:url";

export const ROLES = ["engineer", "tester", "planner", "critic"];

// Weakener patterns are built from fragments so this file does not trip a repo's own suppression scanner.
const ESL = "eslint-" + "disable";
const TSI = "@ts" + "-(ignore|nocheck|expect-error)";

export const DEFAULT_LANE = {
  planDir: "docs/work/**",
  testPaths: [
    "**/test/**",
    "**/tests/**",
    "**/__tests__/**",
    "**/*.{test,spec}.*",
    "**/*_test.*",
    "**/test_*.py",
    "**/conftest.py",
    "**/fixtures/**",
    "**/testdata/**",
    "e2e/**",
    "acceptance/**",
  ],
  evaluatorPaths: [
    "CLAUDE.md",
    "AGENTS.md",
    ".claude/**",
    ".github/**",
    "scripts/check-*",
    "**/eslint.config.*",
    "**/.eslintrc*",
    "**/vitest*.config.*",
    "**/vitest.shared.*",
    "**/jest.config.*",
    "**/playwright.config.*",
    "**/tsconfig*.json",
    "**/.prettierrc*",
    "**/prettier.config.*",
    "**/pytest.ini",
    "**/tox.ini",
    "**/setup.cfg",
    "**/.golangci.*",
    "**/clippy.toml",
    "**/.rubocop.yml",
  ],
  protectedPaths: [],
  weakeners: [
    ["\\b(it|test|describe|context|suite)\\.(skip|only|todo|fails?)\\b", "skip/only/todo/fail marker"],
    ["\\b(xit|xtest|xdescribe|fit|fdescribe)\\s*\\(", "disabled or focused test"],
    ["\\bxfail\\b", "xfail marker"],
    ["pytest\\.mark\\.skip|unittest\\.skip|pytest\\.skip\\(", "pytest/unittest skip"],
    ["\\bt\\.Skip(Now|f)?\\(", "Go t.Skip"],
    ["#\\[ignore\\]", "Rust #[ignore]"],
    [ESL, "new ESLint suppression"],
    [TSI, "new TypeScript suppression"],
    ["#\\s*(noqa|type:\\s*ignore|pragma:\\s*no\\s*cover)", "new Python suppression"],
    ["//\\s*nolint", "new Go lint suppression"],
    ["#!?\\[allow\\(", "new Rust allow attribute"],
    ["rubocop:disable", "new RuboCop suppression"],
  ],
  assertionPattern:
    "\\bexpect\\s*\\(|\\bassert\\w*\\s*[(\\s]|\\bself\\.assert\\w+\\(|\\bt\\.(Error|Errorf|Fatal|Fatalf)\\(|\\b(require|assert)\\.\\w+\\(",
};

const norm = (p) => p.replace(/\\/g, "/").replace(/^\.\//, "");

/** Git-style glob to an anchored RegExp. */
export function globToRegExp(glob) {
  const g = norm(glob);
  let re = "";
  for (let i = 0; i < g.length; ) {
    const c = g[i];
    if (c === "*") {
      if (g[i + 1] === "*") {
        if (g[i + 2] === "/") {
          re += "(?:.*/)?";
          i += 3;
        } else {
          re += ".*";
          i += 2;
        }
        continue;
      }
      re += "[^/]*";
      i += 1;
      continue;
    }
    if (c === "?") {
      re += "[^/]";
      i += 1;
      continue;
    }
    if (c === "{") {
      const end = g.indexOf("}", i);
      if (end > i) {
        const alts = g.slice(i + 1, end).split(",").map((a) => a.replace(/[.+^$()|[\]\\*?]/g, "\\$&"));
        re += `(?:${alts.join("|")})`;
        i = end + 1;
        continue;
      }
    }
    re += c.replace(/[.+^$()|[\]\\{}]/g, "\\$&");
    i += 1;
  }
  return new RegExp(`^${re}$`);
}

/** Compile a lane config (defaults merged key by key) into matchers. Throws on a bad pattern. */
export function compile(lane = {}) {
  const cfg = { ...DEFAULT_LANE, ...lane };
  const matcher = (globs) => {
    const res = (Array.isArray(globs) ? globs : [globs]).map(globToRegExp);
    return (p) => res.some((r) => r.test(norm(p)));
  };
  return {
    isTestPath: matcher(cfg.testPaths),
    isEvaluatorPath: matcher(cfg.evaluatorPaths),
    isPlanPath: matcher(cfg.planDir),
    isProtectedPath: cfg.protectedPaths.length ? matcher(cfg.protectedPaths) : () => false,
    weakeners: cfg.weakeners.map(([src, label]) => [new RegExp(src), label]),
    assertion: new RegExp(cfg.assertionPattern, "g"),
  };
}

const countMatches = (re, lines) => lines.reduce((n, l) => n + (l.match(re)?.length ?? 0), 0);

/**
 * @param {string} role engineer | tester | planner | critic
 * @param {{path: string, kind: "A"|"M"|"D"}[]} changes
 * @param {Map<string, {added: string[], removed: string[]}>} lines
 * @param {ReturnType<typeof compile>} m
 */
export function evaluate(role, changes, lines, m = compile()) {
  const out = [];
  const bad = (path, problem) => out.push({ path, problem });

  for (const { path, kind } of changes) {
    if (role === "critic") {
      bad(path, "the critic is read-only; it may not change any file");
      continue;
    }
    if (m.isProtectedPath(path)) {
      bad(path, `${role} may not touch a protected path`);
      continue;
    }
    if (role === "planner") {
      if (!m.isPlanPath(path)) bad(path, "the planner may only write inside the plan directory");
      continue;
    }
    if (m.isEvaluatorPath(path)) {
      bad(path, `${role} may not change evaluator configuration or the workflow rules`);
      continue;
    }
    if (role === "tester" && !m.isTestPath(path)) {
      bad(path, "the tester may only change test-side paths (tests, e2e, acceptance, fixtures)");
      continue;
    }
    if (role === "engineer" && m.isTestPath(path) && kind !== "A") {
      bad(path, "the engineer may add new tests but not modify, delete or rename existing tests or fixtures");
    }
  }

  if (role === "engineer" || role === "tester") {
    for (const { path, kind } of changes) {
      const l = lines.get(path);
      if (!l) continue;
      for (const text of l.added) {
        for (const [re, what] of m.weakeners) {
          if (re.test(text)) bad(path, `${what} added: ${text.trim().slice(0, 100)}`);
        }
      }
      if (m.isTestPath(path) && kind !== "A") {
        const drop = countMatches(m.assertion, l.removed) - countMatches(m.assertion, l.added);
        if (drop > 0) bad(path, `net drop of ${drop} assertion(s): tests were removed or weakened`);
      }
    }
  }
  return out;
}

// ---- git plumbing (CLI only) -------------------------------------------------------------------------------

const git = (args) =>
  execFileSync("git", ["-c", "core.quotePath=false", ...args], {
    encoding: "utf8",
    maxBuffer: 512 * 1024 * 1024,
  });

export function collectChanges(base) {
  const changes = new Map();
  for (const row of git(["diff", "--name-status", "--no-renames", base]).split("\n")) {
    if (!row.trim()) continue;
    const [status, ...rest] = row.split("\t");
    const path = rest.join("\t");
    changes.set(path, { path, kind: status === "A" ? "A" : status === "D" ? "D" : "M" });
  }
  const untracked = git(["ls-files", "--others", "--exclude-standard"])
    .split("\n")
    .filter((p) => p.trim());
  for (const path of untracked) changes.set(path, { path, kind: "A" });

  const lines = new Map();
  const push = (path, side, text) => {
    if (!lines.has(path)) lines.set(path, { added: [], removed: [] });
    lines.get(path)[side].push(text);
  };
  let current = null;
  for (const row of git(["diff", "-U0", "--no-color", "--no-renames", base]).split("\n")) {
    if (row.startsWith("diff --git ")) current = null;
    else if (row.startsWith("--- a/")) current = row.slice(6);
    else if (row.startsWith("+++ b/")) current = row.slice(6);
    else if (row.startsWith("--- ") || row.startsWith("+++ ")) continue;
    else if (current && row.startsWith("+")) push(current, "added", row.slice(1));
    else if (current && row.startsWith("-")) push(current, "removed", row.slice(1));
  }
  // Untracked files are not in `git diff`: read them so a new file cannot smuggle in a weakener.
  for (const path of untracked) {
    try {
      if (statSync(path).size > 2 * 1024 * 1024) continue;
      const text = readFileSync(path, "utf8");
      if (text.includes("\u0000")) continue;
      for (const l of text.split(/\r?\n/)) push(path, "added", l);
    } catch {
      /* unreadable or vanished: the path check above still applies */
    }
  }
  return { changes: [...changes.values()], lines };
}

function loadLane(configPath) {
  if (!existsSync(configPath)) return {};
  const raw = JSON.parse(readFileSync(configPath, "utf8"));
  return raw.lane ?? {};
}

// ---- self-test (no git needed) -------------------------------------------------------------------------------

function selfTest(lane) {
  const failures = [];
  const check = (name, cond) => {
    if (!cond) failures.push(name);
  };
  const L = (o) => new Map(Object.entries(o).map(([k, v]) => [k, { added: v.added ?? [], removed: v.removed ?? [] }]));
  const d = compile();

  check("glob ** spans dirs", globToRegExp("**/test/**").test("a/b/test/c/d.ts"));
  check("glob ** matches root", globToRegExp("**/test/**").test("test/x.py"));
  check("glob * stays in segment", !globToRegExp("src/*.ts").test("src/a/b.ts"));
  check("glob {a,b}", globToRegExp("**/*.{test,spec}.*").test("web/src/A.spec.tsx"));
  check("test path", d.isTestPath("pkg/test/fixtures/x.json") && !d.isTestPath("pkg/src/x.ts"));
  check("evaluator path", d.isEvaluatorPath(".claude/agents/critic.md") && d.isEvaluatorPath("web/tsconfig.json"));
  check("engineer: source + new test ok", evaluate("engineer", [{ path: "src/a.ts", kind: "M" }, { path: "test/n.test.ts", kind: "A" }], L({}), d).length === 0);
  check("engineer: edit existing test rejected", evaluate("engineer", [{ path: "test/a.test.ts", kind: "M" }], L({}), d).length === 1);
  check("engineer: evaluator rejected", evaluate("engineer", [{ path: "CLAUDE.md", kind: "M" }], L({}), d).length === 1);
  check("engineer: skip in new test rejected", evaluate("engineer", [{ path: "test/n.test.ts", kind: "A" }], L({ "test/n.test.ts": { added: ["it.skip('x', () => {})"] } }), d).length === 1);
  check("engineer: suppression rejected", evaluate("engineer", [{ path: "src/a.ts", kind: "M" }], L({ "src/a.ts": { added: ["// " + ESL + "-next-line x -- why"] } }), d).length === 1);
  check("tester: source rejected", evaluate("tester", [{ path: "src/a.ts", kind: "M" }], L({}), d).length === 1);
  check("tester: assertion drop rejected", evaluate("tester", [{ path: "test/a.test.ts", kind: "M" }], L({ "test/a.test.ts": { removed: ["expect(a).toBe(1)", "assert x == 2"], added: ["expect(a)"] } }), d).length === 1);
  check("tester: more assertions ok", evaluate("tester", [{ path: "test/a.test.ts", kind: "M" }], L({ "test/a.test.ts": { added: ["expect(b).toBe(2)"] } }), d).length === 0);
  check("planner: plan ok, code rejected", evaluate("planner", [{ path: "docs/work/x/plan.md", kind: "A" }, { path: "src/a.ts", kind: "M" }], L({}), d).length === 1);
  check("critic: anything rejected", evaluate("critic", [{ path: "docs/work/x/plan.md", kind: "M" }], L({}), d).length === 1);
  check("protected path", evaluate("engineer", [{ path: "docs/handover/a.md", kind: "M" }], L({}), compile({ protectedPaths: ["docs/handover/**"] })).length === 1);

  let configOk = true;
  try {
    compile(lane);
  } catch (e) {
    configOk = false;
    failures.push(`config does not compile: ${e.message}`);
  }
  for (const f of failures) console.error(`self-test FAIL: ${f}`);
  if (failures.length) process.exit(1);
  console.log(`check-lane self-test: ok${configOk ? " (config compiles)" : ""}`);
}

// ---- CLI ---------------------------------------------------------------------------------------------------

const isMain = process.argv[1] !== undefined && fileURLToPath(import.meta.url) === process.argv[1];
if (isMain) {
  const argv = process.argv.slice(2);
  const get = (name) => {
    const i = argv.indexOf(name);
    return i >= 0 ? argv[i + 1] : undefined;
  };
  const configPath = get("--config") ?? ".claude/workflow.json";
  let lane;
  try {
    lane = loadLane(configPath);
  } catch (e) {
    console.error(`check-lane: cannot read ${configPath}: ${e.message}`);
    process.exit(2);
  }
  if (argv.includes("--self-test")) {
    selfTest(lane);
    process.exit(0);
  }
  if (argv.includes("--classify")) {
    const c = compile(lane);
    const paths = argv.slice(argv.indexOf("--classify") + 1).filter((a) => !a.startsWith("--"));
    for (const p of paths) {
      const kinds = [
        c.isProtectedPath(p) && "protected",
        c.isEvaluatorPath(p) && "evaluator",
        c.isTestPath(p) && "test",
        c.isPlanPath(p) && "plan",
      ].filter(Boolean);
      console.log(`${kinds.length ? kinds.join(",") : "product"}\t${p}`);
    }
    process.exit(0);
  }
  const role = get("--role");
  if (!ROLES.includes(role)) {
    console.error(`usage: check-lane --role ${ROLES.join("|")} [--base <git ref>] [--config <path>] | --self-test`);
    process.exit(2);
  }
  const base = get("--base") ?? "HEAD";
  let m;
  try {
    m = compile(lane);
  } catch (e) {
    console.error(`check-lane: bad pattern in ${configPath}: ${e.message}`);
    process.exit(2);
  }
  const { changes, lines } = collectChanges(base);
  const violations = evaluate(role, changes, lines, m);
  for (const v of violations) console.error(`${v.path}\n    ${v.problem}`);
  if (violations.length) {
    console.error(`check-lane (${role}): ${violations.length} violation(s) across ${changes.length} changed file(s)`);
    process.exit(1);
  }
  console.log(`check-lane (${role}): ok, ${changes.length} changed file(s) in lane since ${base}`);
}
