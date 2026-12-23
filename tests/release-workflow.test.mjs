import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import { execFileSync, spawnSync } from "node:child_process";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const workflow = fs.readFileSync(path.join(root, ".github/workflows/phpreleaser.yml"), "utf8");
const validateJob = workflow.slice(workflow.indexOf("  validate:"), workflow.indexOf("  package:"));
const packageJob = workflow.slice(workflow.indexOf("  package:"), workflow.indexOf("  publish:"));
const publishJob = workflow.slice(workflow.indexOf("  publish:"));
const prWorkflowPath = path.join(root, ".github/workflows/validate-release-controls.yml");
const prWorkflow = fs.existsSync(prWorkflowPath) ? fs.readFileSync(prWorkflowPath, "utf8") : "";

test("aMember publication is only repository-dispatched from default-branch controls", () => {
  assert.match(workflow, /repository_dispatch:\s*\n\s+types:\s*\[plugin-release-approved\]/);
  assert.match(workflow, /github\.event\.client_payload\.source_sha/);
  assert.match(workflow, /github\.event\.client_payload\.version/);
  assert.match(workflow, /keys \| sort == \[\"source_sha\", \"version\"\]/);
  assert.doesNotMatch(workflow, /workflow_dispatch:|pull_request:/);
  assert.doesNotMatch(workflow, /push:\s*\n\s*tags:/);
  assert.match(workflow, /^permissions:\s*\n\s+contents: read$/m);
  assert.doesNotMatch(workflow, /issues: write|pull-requests: write|packages: write/);
  assert.doesNotMatch(workflow, /payment-gateway-release-orchestrator|workflow_call/);
  assert.match(workflow, /refs\/heads\/main/);
  assert.match(workflow, /github\.event\.repository\.default_branch/);
  assert.match(workflow, /github\.ref_protected/);
  assert.match(workflow, /WORKFLOW_REF_PROTECTED" != "true"/);
  assert.match(workflow, /\.github\/release-policy\.json/);
});

test("aMember PR validation is separate and cannot publish", () => {
  assert.ok(prWorkflow, "read-only PR validation workflow must exist");
  assert.match(prWorkflow, /pull_request:/);
  assert.match(prWorkflow, /^permissions:\s*\n\s+contents: read$/m);
  assert.doesNotMatch(prWorkflow, /contents: write|repository_dispatch:|workflow_dispatch:|GH_TOKEN:/);
  assert.match(prWorkflow, /node --test tests\/release-policy\.test\.mjs tests\/release-workflow\.test\.mjs tests\/publish-release\.test\.mjs/);
});

test("aMember PR validation fetches the pinned parent source", () => {
  assert.match(prWorkflow, /ref: \$\{\{ github\.event\.pull_request\.head\.sha \}\}/);
  assert.match(prWorkflow, /fetch-depth: 0/);
});

test("release validation fetches full protected-control history for approved package identity", () => {
  const checkout = validateJob.match(
    /- name: Checkout release controls\n([\s\S]*?)(?=\n\s+- name:)/,
  );
  assert.ok(checkout, "validate job must checkout protected release controls");
  assert.match(checkout[0], /ref: \$\{\{ github\.sha \}\}/);
  assert.match(checkout[0], /fetch-depth: 0/);
  assert.match(checkout[0], /path: release-control/);
  assert.match(checkout[0], /persist-credentials: false/);
});

test("every action in aMember release-control workflows is pinned to a reviewed commit", () => {
  const actionLines = `${workflow}\n${prWorkflow}`.split("\n").filter((line) => /\buses:/.test(line));
  assert.ok(actionLines.length > 0);
  for (const line of actionLines) {
    assert.match(line, /uses:\s+[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+@[0-9a-f]{40}\s+#\s+v\S+\s*$/);
  }
});

test("exact-source validation succeeds before write-scoped publication", () => {
  assert.match(workflow, /validate:\s*\n[\s\S]*?permissions:\s*\n\s+contents: read/);
  assert.match(workflow, /php tests\/ipn-v2\.test\.php/);
  assert.match(workflow, /publish:\s*\n[\s\S]*?needs: \[validate, package\][\s\S]*?permissions:\s*\n\s+contents: write/);
  assert.match(workflow, /needs\.validate\.result/);
  assert.match(workflow, /actions\/upload-artifact@[0-9a-f]{40}/);
  assert.match(workflow, /actions\/download-artifact@[0-9a-f]{40}/);
  assert.match(workflow, /php "\$GITHUB_WORKSPACE\/release-control\/\$PREPARE_SCRIPT" "\$PLUGIN_RELEASE_VERSION"/);
  assert.doesNotMatch(workflow, /\(cd "\$PACKAGE_DIR" && php "\$PREPARE_SCRIPT"/);

  const publish = workflow.slice(workflow.indexOf("  publish:"));
  assert.doesNotMatch(publish, /payment-gateway-plugin-amember|prepare-release\.php|git archive/);
  for (const checkout of workflow.matchAll(/uses: actions\/checkout@[\s\S]*?(?=\n\s*- name:|\n\s*$)/g)) {
    assert.match(checkout[0], /persist-credentials: false/);
  }
  const tokenLines = workflow.split("\n").filter((line) => /GH_TOKEN:/.test(line));
  assert.ok(tokenLines.length > 0);
  assert.ok(tokenLines.every((line) => /^ {10}GH_TOKEN:/.test(line)), "GH_TOKEN must be scoped to an exact step");
});

test("publication resumes a verified draft and publishes only after exact asset readback", () => {
  const policy = workflow.indexOf("Validate trusted release manifest, policy, and source");
  const bundle = workflow.indexOf("Transfer validated release bundle");
  const publish = workflow.indexOf("  publish:");
  assert.ok(policy >= 0 && bundle > policy && publish > bundle);
  assert.match(workflow, /scripts\/validate-release-policy\.mjs/);
  assert.match(workflow, /sha256sum/);
  assert.match(workflow, /artifactSha256/);
  assert.match(workflow, /checksumAssetName/);
  assert.match(workflow, /validationJobResult/);
  assert.match(workflow, /publish-release\.mjs/);
  assert.match(workflow, /draft/i);
  assert.match(workflow, /release-bundle/);
  assert.doesNotMatch(workflow, /allowUpdates|--clobber|release-action|zip-release/);
});


test("jobs invoking the shared publisher use one immutable public revision", () => {
  for (const job of [
    validateJob,
    workflow.slice(workflow.indexOf("  publish:")),
    prWorkflow,
  ]) {
    const checkout = job.match(/- name: Checkout pinned public publisher\n([\s\S]*?)(?=\n\s+- name:)/);
    assert.ok(checkout, "every executing job must fetch the shared public source");
    assert.match(checkout[0], /repository: Root-Sector-Ltd-and-Co-KG\/payment-gateway-plugin-woocommerce/);
    assert.match(checkout[0], /ref: d8d14661c729e7452030650af6b4a0cc7a014919/);
    assert.match(checkout[0], /path: shared-plugin-publisher/);
    assert.match(checkout[0], /persist-credentials: false/);
    assert.doesNotMatch(checkout[0], /token:|ssh-key:/);
    assert.ok(job.indexOf(checkout[0]) < job.indexOf("node "));
  }
  for (const source of [workflow, prWorkflow]) {
    assert.match(source, /SHARED_PUBLISHER_ROOT: \$\{\{ github\.workspace \}\}\/shared-plugin-publisher/);
  }
});

test("publisher wrapper refuses missing or modified shared files before invoking their code", (t) => {
  const temporary = fs.mkdtempSync(path.join(os.tmpdir(), "publisher-boundary-"));
  t.after(() => fs.rmSync(temporary, { recursive: true, force: true }));
  const marker = path.join(temporary, "executed");
  const env = { ...process.env };
  delete env.SHARED_PUBLISHER_ROOT;
  const run = () => spawnSync(process.execPath, [path.join(root, "scripts/publish-release.mjs")], { env, encoding: "utf8" });
  let result = run();
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /SHARED_PUBLISHER_ROOT is required/);
  env.SHARED_PUBLISHER_ROOT = temporary;
  result = run();
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /Missing shared publisher file/);
  fs.mkdirSync(path.join(temporary, "scripts"));
  fs.mkdirSync(path.join(temporary, "tests"));
  fs.writeFileSync(path.join(temporary, "scripts/publish-release.mjs"),
    `import fs from "node:fs"; fs.writeFileSync(${JSON.stringify(marker)}, "invoked");`);
  result = run();
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /Shared publisher digest mismatch: scripts\/publish-release\.mjs/);
  assert.equal(fs.existsSync(marker), false);
});

test("release archive selects only production files from the exact source", () => {
  const command = workflow.match(/^ +git -C payment-gateway-plugin-amember archive "\$SOURCE_SHA" -- (.+) \| tar -x -C "\$PACKAGE_DIR"$/m);
  assert.ok(command, "packaging must select explicit paths from the exact source");
  const paths = command[1].trim().split(/\s+/);
  const archive = execFileSync("git", ["-C", root, "archive", "HEAD", "--", ...paths]);
  const entries = execFileSync("tar", ["-tf", "-"], { input: archive, encoding: "utf8" })
    .trim().split(/\r?\n/).filter((entry) => !entry.endsWith("/"));
  assert.deepEqual(entries.sort(), ["payment-gateway-app.php", "README.md", "SECURITY.md"].sort(),
    "archive must contain exactly the production files, with no development or unrelated files");
  const prepare = workflow.indexOf('(cd "$PACKAGE_DIR" && php');
  assert.ok(prepare > command.index, "select production files before preparing release versions");
});

test("generated release notes leave the plugin package before archiving", () => {
  const prepare = workflow.indexOf('(cd "$PACKAGE_DIR" && php');
  const notes = workflow.indexOf('mv "$PACKAGE_DIR/$RELEASE_NOTES_FILE" release-bundle/release-notes.md');
  const zip = workflow.indexOf('zip -qr');
  assert.ok(prepare >= 0 && notes > prepare && zip > notes,
    "retain generated notes for publication without shipping them inside the ZIP");
});

test("trusted source admission precedes selected-source and control regressions", () => {
  const identity = validateJob.indexOf("Verify selected source identity");
  const policy = validateJob.indexOf("node release-control/scripts/validate-release-policy.mjs");
  const selectedTests = validateJob.indexOf("Validate selected plugin PHP regressions");
  const controlTests = validateJob.indexOf("Validate release-control regressions");
  assert.ok(identity >= 0 && policy > identity && selectedTests > policy && controlTests > policy);
  const npm = validateJob.indexOf("npm ci");
  assert.ok(npm === -1 || npm > policy, "source tooling must run only after admission");
  assert.doesNotMatch(validateJob, /zip -qr|sha256sum|actions\/upload-artifact|outputs:/,
    "the runner executing source tests must not produce the release bundle or job outputs");
});

test("a fresh read-only package job independently admits source and builds without running it", () => {
  assert.ok(workflow.includes("\n  package:\n"), "packaging requires a separate job");
  assert.match(packageJob, /needs: validate\n/);
  assert.match(packageJob, /runs-on: ubicloud-standard-2-ubuntu-2604\n/);
  assert.match(packageJob, /timeout-minutes: 15\n/);
  assert.match(packageJob, /permissions:\n      contents: read\n/);
  for (const [name, ref] of [
    ["Checkout release controls", "${{ github.sha }}"],
    ["Checkout selected plugin source", "${{ env.SOURCE_SHA }}"],
  ]) {
    const checkout = packageJob.match(new RegExp(`- name: ${name}\\n([\\s\\S]*?)(?=\\n      - name:)`));
    assert.ok(checkout, `${name} must use a fresh checkout`);
    assert.ok(checkout[1].includes(`ref: ${ref}\n`));
    assert.match(checkout[1], /fetch-depth: 0\n/);
    assert.match(checkout[1], /persist-credentials: false\n/);
  }
  assert.match(packageJob, /CHECKED_OUT_SHA="\$\(git rev-parse HEAD\)"/);
  assert.match(packageJob, /"\$CHECKED_OUT_SHA" != "\$SOURCE_SHA"/);
  const identity = packageJob.indexOf("Verify selected source identity");
  const policy = packageJob.indexOf("node release-control/scripts/validate-release-policy.mjs");
  const build = packageJob.indexOf("Build exact versioned archive, checksum, and validation evidence");
  const upload = packageJob.indexOf("Transfer validated release bundle");
  assert.ok(identity >= 0 && policy > identity && build > policy && upload > build);
  assert.match(packageJob, /--output plugin-release-validation\.json/);
  assert.match(packageJob, /php "\$GITHUB_WORKSPACE\/release-control\/\$PREPARE_SCRIPT"/);
  assert.doesNotMatch(packageJob, /npm|node --test|php (?:tests|release-control\/tests)\/|actions\/(?:cache|download-artifact)|needs\.validate\.outputs|contents: write/,
    "packaging must not execute source tooling or consume outputs from the test runner");
});

test("publication requires both jobs and the exact immutable package artifact", () => {
  assert.match(packageJob, /outputs:\n      artifact_id: \$\{\{ steps\.release_bundle\.outputs\.artifact-id \}\}/);
  assert.match(packageJob, /- name: Transfer validated release bundle\n        id: release_bundle\n        uses: actions\/upload-artifact@/);
  assert.equal((workflow.match(/uses: actions\/upload-artifact@/g) ?? []).length, 1);
  assert.match(publishJob, /needs: \[validate, package\]\n/);
  assert.match(publishJob, /if: \$\{\{ needs\.validate\.result == 'success' && needs\.package\.result == 'success' \}\}/);
  const download = publishJob.match(/- name: Download validated release bundle\n([\s\S]*?)(?=\n      - name:)/);
  assert.ok(download);
  assert.match(download[1], /artifact-ids: \$\{\{ needs\.package\.outputs\.artifact_id \|\| 'missing' \}\}/);
  assert.match(download[1], /merge-multiple: true\n/);
  assert.match(download[1], /path: release-bundle/);
  assert.doesNotMatch(download[1], /^\s+(?:name|pattern|run-id):/m,
    "a missing output must not fall back to downloading artifacts by name or all artifacts");
  assert.match(publishJob, /VALIDATION_JOB_RESULT: \$\{\{ needs\.validate\.result \}\}/);
  assert.doesNotMatch(validateJob + packageJob, /contents: write|GH_TOKEN:/);
});

test("regression guard: the validation workflow routes fork pull requests to the GitHub-hosted runner", () => {
  const validation = fs.readFileSync(path.join(root, ".github/workflows/validate-release-controls.yml"), "utf8");
  assert.match(validation, /^  pull_request:/m);
  assert.doesNotMatch(validation, /pull_request_target/);
  const runners = [...validation.matchAll(/^\s+runs-on: (.+)$/gm)].map((match) => match[1]);
  assert.deepEqual(runners, [
    "${{ github.event.pull_request.head.repo.full_name == github.repository && 'ubicloud-standard-2-ubuntu-2604' || 'ubuntu-24.04' }}",
    "${{ github.event.pull_request.head.repo.full_name == github.repository && 'ubicloud-standard-2-ubuntu-2604' || 'ubuntu-24.04' }}",
  ], "fork pull requests must fall back to the GitHub-hosted runner");
  assert.match(validation, /permissions:\n\s+contents: read\n/);
});

// PG-764: runner images ship their own Node. CVE-2026-143945 is fixed in 26.15.1,
// so every job that runs Node sets up exactly that release first.
const PINNED_NODE = "26.15.1";

function unpinnedNodeJobs(source) {
  const jobs = source.slice(source.search(/^jobs:$/m)).split(/^(?=  [\w-]+:$)/m).slice(1);
  return jobs
    .filter((job) => {
      const firstNode = job.search(/^\s+(?:- )?(?:run: )?(?:node|npm|npx|pnpm) /m);
      const setup = job.search(/uses: actions\/setup-node@[0-9a-f]{40}/);
      const versions = [...job.matchAll(/node-version(?:-file)?: *(\S+)/g)].map((match) => match[1]);
      const pinned = setup !== -1 && versions.length > 0 && versions.every((version) => version === PINNED_NODE);
      return (firstNode !== -1 && (!pinned || setup > firstNode)) || (setup !== -1 && !pinned);
    })
    .map((job) => job.match(/^  ([\w-]+):/)[1]);
}

test("PG-764: every job that runs Node sets up the pinned release first", () => {
  // Both workflows are bound into the release-control digest.
  assert.deepEqual(unpinnedNodeJobs(workflow), []);
  assert.deepEqual(unpinnedNodeJobs(prWorkflow), []);
});

test("PG-764: the Node guard rejects missing, late and floating versions", () => {
  const setup = (version) =>
    `      - uses: actions/setup-node@${"a".repeat(40)}\n        with:\n          node-version: ${version}\n`;
  const run = "      - run: |\n          node --test\n";
  const source =
    `jobs:\n  missing:\n    steps:\n${run}  late:\n    steps:\n${run}${setup(PINNED_NODE)}` +
    `  floating:\n    steps:\n${setup("26")}${run}  pinned:\n    steps:\n${setup(PINNED_NODE)}${run}` +
    "  none:\n    steps:\n      - run: echo ok\n";
  assert.deepEqual(unpinnedNodeJobs(source), ["missing", "late", "floating"]);
});
