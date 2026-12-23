import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const workflow = readFileSync(new URL('../.github/workflows/validate-release-controls.yml', import.meta.url), 'utf8');

test('all supported aMember PHP versions use the reviewed shared suite', () => {
  assert.match(workflow, /php: \['8\.2', '8\.3', '8\.4', '8\.5', '8\.6'\]/);
  assert.match(workflow, /needs: php/);
  assert.match(workflow, /needs: php\n    if: \$\{\{ always\(\) \}\}/);
  assert.match(workflow, /PHP_RESULT: \$\{\{ needs\.php\.result \}\}/);
  assert.match(workflow, /run: test "\$PHP_RESULT" = success/);
  const runtime = workflow.slice(workflow.indexOf('  php:'));
  assert.match(runtime, /timeout-minutes: 10/);
  assert.match(runtime, /fail-fast: false/);
  assert.match(runtime, /dev\/php\/Dockerfile\.\$\{\{ matrix\.php \}\}/);
  assert.match(runtime, /--network none --read-only/);
  assert.match(runtime, /--tmpfs \/tmp:rw,noexec,nosuid/);
  assert.match(runtime, /--volume "\$PWD\/shared-php:\/tools:ro"/);
  assert.match(runtime, /--volume "\$PWD:\/plugin:ro"/);
  assert.match(runtime, /sh \/tools\/scripts\/check-php\.sh \/plugin amember/);
  assert.doesNotMatch(runtime, /continue-on-error|secrets\.|contents: write/);
});

test('shared implementation and tooling use one immutable source, separately from publication', () => {
  const checkouts = [...workflow.matchAll(/- name: Checkout pinned shared PHP\n([\s\S]*?)(?=\n      - name:)/g)];
  assert.equal(checkouts.length, 2);
  const references = checkouts.map((match) => {
    assert.match(match[1], /repository: Root-Sector-Ltd-and-Co-KG\/payment-gateway-plugin-woocommerce/);
    assert.match(match[1], /path: shared-php/);
    assert.match(match[1], /persist-credentials: false/);
    assert.doesNotMatch(match[1], /token:|ssh-key:/);
    return match[1].match(/ref: ([0-9a-f]{40})\n/)?.[1];
  });
  assert.ok(references.every((ref) => ref && ref === references[0]));
  assert.match(workflow, /node shared-php\/scripts\/shared-php\.mjs check payment-gateway-app\.php/);
  assert.match(workflow, /node-version: 26\.15\.1/);
  assert.match(workflow, /dev\/composer\/Dockerfile/);
  assert.match(workflow, /install --no-interaction --no-progress --prefer-dist --no-plugins --no-scripts/);
  const dependabot = readFileSync(new URL('../.github/dependabot.yml', import.meta.url), 'utf8');
  assert.match(dependabot, /package-ecosystem: github-actions/);
});
