#!/usr/bin/env node

import { spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { pathToFileURL } from "node:url";

// Public source: Root-Sector-Ltd-and-Co-KG/payment-gateway-plugin-woocommerce
// Revision: d8d14661c729e7452030650af6b4a0cc7a014919. Changes require review
// of both hashes and the pinned checkouts; this wrapper is release-digest bound.
const files = Object.freeze({
  "scripts/publish-release.mjs": "1dc7f0330efb80e3713b5adbeef221dbca951f849430dca0ecd0ce288b98ca57",
  "tests/publish-release.test.mjs": "24a754403b6b34eb2afc8ad066a32786e690a2120d9c300d2239ec8cf9bb9ece",
});

export function withVerifiedPublisher(sourceRoot, execute) {
  if (!sourceRoot) throw new Error("SHARED_PUBLISHER_ROOT is required");
  const verified = Object.entries(files).map(([relative, expected]) => {
    let body;
    try {
      body = fs.readFileSync(path.join(sourceRoot, relative));
    } catch (error) {
      if (error.code === "ENOENT") throw new Error(`Missing shared publisher file: ${relative}`);
      throw error;
    }
    if (createHash("sha256").update(body).digest("hex") !== expected) {
      throw new Error(`Shared publisher digest mismatch: ${relative}`);
    }
    return [relative, body];
  });
  // Execute only this private snapshot: no unverified checkout files, package
  // configuration, or later checkout modifications can enter module resolution.
  // Canonicalize macOS temporary-directory symlinks for the shared CLI entry guard.
  const snapshot = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), "verified-plugin-publisher-")));
  try {
    for (const [relative, body] of verified) {
      const target = path.join(snapshot, relative);
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, body, { mode: 0o600 });
    }
    return execute(snapshot);
  } finally {
    fs.rmSync(snapshot, { recursive: true, force: true });
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    process.exitCode = withVerifiedPublisher(process.env.SHARED_PUBLISHER_ROOT, (snapshot) => {
      const result = spawnSync(process.execPath, [path.join(snapshot, "scripts/publish-release.mjs"), ...process.argv.slice(2)], {
        stdio: "inherit",
      });
      if (result.error) throw result.error;
      if (result.status === null) throw new Error("Shared publisher terminated without an exit status");
      return result.status;
    });
  } catch (error) {
    console.error(`ERROR: ${error.message}`);
    process.exitCode = 1;
  }
}
