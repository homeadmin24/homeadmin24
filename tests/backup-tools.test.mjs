import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, copyFileSync, chmodSync, writeFileSync, readFileSync,
  existsSync, readdirSync, statSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const app = fileURLToPath(new URL('../', import.meta.url)).replace(/\/$/, '');
function sandbox(t) {
  const dir = mkdtempSync(join(tmpdir(), 'homeadmin24-backup-test-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const mock = join(dir, 'tools'); mkdirSync(mock);
  for (const name of ['docker', 'date']) {
    const path = join(mock, name);
    copyFileSync(join(app, 'tests/fixtures/backup-tools', name), path); chmodSync(path, 0o700);
  }
  const env = { ...process.env, PATH: `${mock}:${process.env.PATH}`, HOMEADMIN24_LOCAL_DIR: join(dir, 'private'),
    MOCK_DOCKER_LOG: join(dir, 'docker.log'), MOCK_DOCKER_MODE: 'dump' };
  delete env.HOMEADMIN24_BACKUP_DIR;
  const run = (script, args = [], mode = 'dump', stdin = '') => spawnSync('bash', [join(app, 'bin', script), ...args], {
    cwd: dir, env: { ...env, MOCK_DOCKER_MODE: mode }, input: stdin, encoding: 'utf8'
  });
  return { dir, env, run, storage: join(dir, 'private/backups/homeadmin24') };
}
test('backup uses private override, app Compose project and private permissions', t => {
  const s = sandbox(t);
  const result = s.run('backup_db.sh', ['before migration']);
  assert.equal(result.status, 0, result.stderr);
  const file = join(s.storage, 'backup_20990101_120000_before migration.sql');
  assert.equal(readFileSync(file, 'utf8'), '-- synthetic test dump, no customer data\n');
  assert.equal(statSync(file).mode & 0o777, 0o600);
  assert.match(readFileSync(s.env.MOCK_DOCKER_LOG, 'utf8'), /compose --project-directory .* exec -T mysql mysqldump/);
  assert.doesNotMatch(readFileSync(s.env.MOCK_DOCKER_LOG, 'utf8'), /ignore-table=homeadmin24.doctrine_migration_versions/);
  assert.deepEqual(readdirSync(s.storage), ['backup_20990101_120000_before migration.sql']);
});
test('collision never overwrites existing backup', t => {
  const s = sandbox(t);
  assert.equal(s.run('backup_db.sh').status, 0);
  const file = join(s.storage, 'backup_20990101_120000_manual.sql');
  writeFileSync(file, 'preserve original\n');
  assert.notEqual(s.run('backup_db.sh').status, 0);
  assert.equal(readFileSync(file, 'utf8'), 'preserve original\n');
  assert.equal(readFileSync(s.env.MOCK_DOCKER_LOG, 'utf8').trim().split('\n').length, 1);
});
for (const mode of ['empty', 'failure']) test(`backup ${mode} leaves no completed or pending dump`, t => {
  const s = sandbox(t);
  assert.notEqual(s.run('backup_db.sh', [], mode).status, 0);
  assert.deepEqual(readdirSync(s.storage), []);
});
test('reject unsafe labels before invoking Docker', t => {
  const s = sandbox(t);
  for (const label of ['../escape', '/absolute', 'a/b', 'a\nb', '$(command)', '']) {
    assert.notEqual(s.run('backup_db.sh', [label]).status, 0);
  }
  assert.equal(existsSync(s.env.MOCK_DOCKER_LOG), false);
});
test('explicit production-compatible backup-directory override', t => {
  const s = sandbox(t);
  s.env.HOMEADMIN24_BACKUP_DIR = join(s.dir, 'legacy-backup');
  assert.equal(s.run('backup_db.sh').status, 0);
  assert.ok(existsSync(join(s.dir, 'legacy-backup/backup_20990101_120000_manual.sql')));
  assert.equal(existsSync(s.env.HOMEADMIN24_LOCAL_DIR), false);
});
test('restore cancellation and bad inputs never invoke Docker', t => {
  const s = sandbox(t), file = join(s.dir, 'synthetic.sql');
  writeFileSync(file, '-- synthetic\n');
  assert.equal(s.run('restore_db.sh', [file], 'restore', 'no\n').status, 0);
  assert.equal(s.run('restore_db.sh', [file], 'restore', '').status, 0);
  assert.notEqual(s.run('restore_db.sh').status, 0);
  assert.notEqual(s.run('restore_db.sh', ['missing.sql']).status, 0);
  writeFileSync(join(s.dir, 'empty.sql'), '');
  assert.notEqual(s.run('restore_db.sh', ['empty.sql']).status, 0);
  symlinkSync(file, join(s.dir, 'linked.sql'));
  assert.notEqual(s.run('restore_db.sh', ['linked.sql']).status, 0);
  assert.equal(existsSync(s.env.MOCK_DOCKER_LOG), false);
});
test('restore accepts legacy relative path and catches mysql failure', t => {
  const s = sandbox(t);
  mkdirSync(join(s.dir, 'backup'));
  writeFileSync(join(s.dir, 'backup/synthetic.sql'), '-- synthetic\n');
  const success = s.run('restore_db.sh', ['backup/synthetic.sql'], 'restore', 'yes\n');
  assert.equal(success.status, 0, success.stderr);
  assert.match(success.stdout, /Database restored/);
  const failure = s.run('restore_db.sh', ['backup/synthetic.sql'], 'restore-failure', 'yes\n');
  assert.notEqual(failure.status, 0);
  assert.doesNotMatch(failure.stdout, /Database restored/);
  assert.match(failure.stderr, /partially restored/);
});
