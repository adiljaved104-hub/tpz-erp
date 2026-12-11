"""Negative release-policy checks run against throwaway Git repositories only."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('release_policy', ROOT / 'scripts/ci/validate_release.py')
policy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(policy)
MIGRATION = 'database/migrations/2026_12_10_120000_existing.php'
NEW = 'database/migrations/2026_12_11_120000_add_nullable_column.php'


class ReleaseValidationTest(unittest.TestCase):
    def setUp(self):
        self.original = Path.cwd()
        self.tmp = tempfile.TemporaryDirectory()
        os.chdir(self.tmp.name)
        self.git('init', '-q')
        self.git('config', 'user.name', 'CI fixture')
        self.git('config', 'user.email', 'ci@example.invalid')
        self.git('config', 'core.hooksPath', '/dev/null')
        self.write(MIGRATION, '<?php // applied migration\n')
        self.write('app/Services/Invoices/TaxInvoiceService.php', '<?php // accepted writer\n')
        self.write('README.md', 'baseline\n')
        self.base = self.commit()

    def tearDown(self):
        os.chdir(self.original)
        self.tmp.cleanup()

    def git(self, *args):
        return subprocess.check_output(['git', *args], stderr=subprocess.DEVNULL).decode().strip()

    def write(self, path, text):
        Path(path).parent.mkdir(parents=True, exist_ok=True)
        Path(path).write_text(text)

    def commit(self):
        self.git('add', '-A')
        self.git('commit', '-qm', 'fixture', '--allow-empty')
        return self.git('rev-parse', 'HEAD')

    def declaration(self, paths):
        records = {}
        for path in paths:
            records[path] = {'kind': 'migration' if path.startswith('database/migrations/') else 'protected',
                             'status': 'M' if self.git('ls-tree', self.base, '--', path) else 'A',
                             'sha256': hashlib.sha256(Path(path).read_bytes()).hexdigest()}
        data = {'version': 1, 'reason': 'Current release with explicit reviewed paths.',
                'validation': 'Run disposable upgrade and relevant regression suites.',
                'recovery': 'Forward code recovery preserving all current data.', 'files': records,
                'migrations': {p: {'upgrade': 'Disposable upgrade test evidence for this migration.',
                                   'compatibility': 'Old application and historical records remain valid.',
                                   'recovery': 'Forward code recovery retains additive schema.'}
                               for p in paths if p.startswith('database/migrations/')}}
        self.write(policy.MANIFEST, json.dumps(data))

    def validate(self):
        policy.validate(self.base, self.commit())

    def test_unrelated_read_change_does_not_reject_accepted_writer_or_migration(self):
        self.write('app/Services/Dashboard/ReadService.php', '<?php // read change\n')
        self.validate()

    def test_applied_migration_edit_delete_rename_rejected_even_if_declared(self):
        self.write(MIGRATION, '<?php // tampered\n')
        self.declaration([MIGRATION])
        with self.assertRaisesRegex(ValueError, 'immutable'):
            self.validate()
        self.git('reset', '--hard', self.base)
        Path(MIGRATION).unlink()
        with self.assertRaisesRegex(ValueError, 'immutable'):
            self.validate()
        self.git('reset', '--hard', self.base)
        Path(MIGRATION).rename(NEW)
        with self.assertRaisesRegex(ValueError, 'immutable'):
            self.validate()

    def test_new_migration_needs_exact_declaration_and_rehearsal_plan(self):
        self.write(NEW, '<?php // new nullable column\n')
        with self.assertRaisesRegex(ValueError, 'changed'):
            self.validate()
        self.declaration([NEW])
        self.validate()
        data = json.loads(Path(policy.MANIFEST).read_text())
        data.pop('migrations')
        self.write(policy.MANIFEST, json.dumps(data))
        with self.assertRaisesRegex(ValueError, 'upgrade/compatibility/recovery'):
            self.validate()

    def test_backdated_migration_rejected(self):
        path = NEW.replace('2026_12_11', '2026_12_09')
        self.write(path, '<?php // backdated\n')
        self.declaration([path])
        with self.assertRaisesRegex(ValueError, 'follow the target'):
            self.validate()

    def test_protected_writer_requires_exact_current_hash(self):
        path = 'app/Services/Invoices/TaxInvoiceService.php'
        self.write(path, '<?php // changed writer\n')
        with self.assertRaisesRegex(ValueError, 'changed'):
            self.validate()
        self.declaration([path])
        self.validate()
        self.write(path, '<?php // changed after declaration\n')
        with self.assertRaisesRegex(ValueError, 'mismatched'):
            self.validate()

    def test_unrelated_release_cannot_reuse_stale_declaration(self):
        path = 'scripts/deployment/release.sh'
        self.write(path, '# harmless fixture\n')
        self.declaration([path])
        self.base = self.commit()
        self.write(path, '# changed deployment\n')
        with self.assertRaisesRegex(ValueError, 'changed'):
            self.validate()

    def test_environment_files_and_symlinks_rejected(self):
        self.write('.env', 'DO_NOT_RELEASE=fixture\n')
        with self.assertRaisesRegex(ValueError, 'Environment'):
            self.validate()
        self.git('reset', '--hard', self.base)
        Path('scripts').mkdir()
        Path('scripts/ci').mkdir()
        Path('scripts/ci/validator').symlink_to('../../README.md')
        with self.assertRaisesRegex(ValueError, 'regular files'):
            self.validate()

    def test_unrelated_or_abbreviated_base_rejected(self):
        with self.assertRaisesRegex(ValueError, 'full commit'):
            policy.validate(self.base[:8], self.base)
        self.write('README.md', 'candidate\n')
        head = self.commit()
        self.git('checkout', '--detach', self.base)
        self.write('README.md', 'target advanced\n')
        target = self.commit()
        with self.assertRaises(subprocess.CalledProcessError):
            policy.validate(target, head)


if __name__ == '__main__':
    unittest.main()
