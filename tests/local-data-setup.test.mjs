import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, readFileSync, writeFileSync, symlinkSync, statSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const script = fileURLToPath(new URL('../bin/setup-local-data.sh', import.meta.url));
function temporary(t) {
  const dir = mkdtempSync(join(tmpdir(), 'homeadmin24-local-test-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  return dir;
}
function setup(path) {
  return spawnSync('bash', [script], { env: { ...process.env, HOMEADMIN24_LOCAL_DIR: path }, encoding: 'utf8' });
}

test('creates layout with restrictive permissions; rerun preserves private contents', t => {
  const path = join(temporary(t), 'private');
  assert.equal(setup(path).status, 0);
  for (const relative of ['backups/homeadmin24', 'documents/accounting', 'documents/governance',
    'documents/imported-statements', 'evaluation/cases', 'evaluation/regression',
    'generated/statements', 'generated/audit-reports']) {
    assert.ok(statSync(join(path, relative)).isDirectory());
    assert.equal(statSync(join(path, relative)).mode & 0o777, 0o700);
  }
  assert.equal(statSync(join(path, 'README.md')).mode & 0o777, 0o600);
  assert.ok(readFileSync(join(path, '.gitignore'), 'utf8').split('\n').includes('*'));
  writeFileSync(join(path, 'README.md'), 'User-owned notes\n');
  writeFileSync(join(path, 'documents/accounting/synthetic.txt'), 'Synthetic private test\n');
  assert.equal(setup(path).status, 0);
  assert.equal(readFileSync(join(path, 'README.md'), 'utf8'), 'User-owned notes\n');
  assert.equal(readFileSync(join(path, 'documents/accounting/synthetic.txt'), 'utf8'), 'Synthetic private test\n');
});
test('rejects relative, root, home and unrelated existing directories', t => {
  for (const path of ['relative-path', '/', process.env.HOME, temporary(t)]) assert.notEqual(setup(path).status, 0);
});
test('rejects private storage within Git repositories', t => {
  const repo = temporary(t);
  assert.equal(spawnSync('git', ['init', repo], { encoding: 'utf8' }).status, 0);
  assert.notEqual(setup(join(repo, 'private')).status, 0);
});
test('rejects symlink root and symlink subdirectories without touching targets', t => {
  const dir = temporary(t);
  const target = join(dir, 'target'); mkdirSync(target);
  const linked = join(dir, 'linked'); symlinkSync(target, linked);
  assert.notEqual(setup(linked).status, 0);
  const path = join(dir, 'private'); assert.equal(setup(path).status, 0);
  symlinkSync(target, join(path, 'documents/accounting/linked'));
  // Only the defined layout paths are checked; arbitrary documents are not traversed.
  const blocked = join(dir, 'blocked'); mkdirSync(blocked);
  writeFileSync(join(blocked, '.homeadmin24-local'), 'homeadmin24-local-layout-v1\n');
  symlinkSync(target, join(blocked, 'documents'));
  assert.notEqual(setup(blocked).status, 0);
});
test('rejects an unknown layout marker', t => {
  const path = temporary(t);
  writeFileSync(join(path, '.homeadmin24-local'), 'different-layout\n');
  assert.notEqual(setup(path).status, 0);
});
