import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import { execFileSync, spawnSync } from "node:child_process";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const workflow = fs.readFileSync(path.join(root, ".github/workflows/phpreleaser.yml"), "utf8");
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
  const validateJob = workflow.slice(workflow.indexOf("  validate:"), workflow.indexOf("  publish:"));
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
  assert.match(workflow, /publish:\s*\n[\s\S]*?needs: validate[\s\S]*?permissions:\s*\n\s+contents: write/);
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


test("shared publisher is checked out at one immutable public revision in every executing job", () => {
  for (const job of [
    workflow.slice(workflow.indexOf("  validate:"), workflow.indexOf("  publish:")),
    workflow.slice(workflow.indexOf("  publish:")),
    prWorkflow,
  ]) {
    const checkout = job.match(/- name: Checkout pinned public publisher\n([\s\S]*?)(?=\n\s+- name:)/);
    assert.ok(checkout, "every executing job must fetch the shared public source");
    assert.match(checkout[0], /repository: Root-Sector-Ltd-and-Co-KG\/payment-gateway-plugin-woocommerce/);
    assert.match(checkout[0], /ref: e19da7c7086df7edf538f0a9dc0225de5e0cf8c9/);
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
