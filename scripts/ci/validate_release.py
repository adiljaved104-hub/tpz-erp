#!/usr/bin/env python3
"""Validate the current target-to-candidate release; never authorize deployment.

Only stdlib and git are used. Release declarations are review material, not an
approval token. Existing migrations cannot be edited, removed, renamed or chmoded.
"""
import argparse
import hashlib
import json
import re
import subprocess
import sys
from datetime import datetime

MANIFEST = '.github/release-validation.json'
PROTECTED = (
    '.github/', 'scripts/ci/', 'scripts/deployment/', 'scripts/quality/',
    '.githooks/', 'app/Services/Accounting/', 'app/Services/Responsibilities/',
    'app/Services/Authorization/', 'app/Services/Inventory/',
    'app/Services/Orders/', 'app/Services/Invoices/', 'app/Services/Purchases/',
    'app/Services/StockTransfers/', 'app/Services/Returns/', 'app/Services/Backup/',
    'app/Policies/',
    'app/Http/Middleware/', 'app/Http/Controllers/', 'app/Providers/', 'config/', 'routes/',
    'tests/', 'resources/views/invoices/',
)
PROTECTED_FILES = {'AGENTS.md', 'composer.json', 'composer.lock', 'package.json',
                   'package-lock.json', 'phpunit.xml', '.env.example', '.env.production.example'}


def git(*args):
    return subprocess.check_output(['git', *args])


def validate(base, head):
    for ref in (base, head):
        if not re.fullmatch(r'[0-9a-f]{40}', ref):
            raise ValueError('Both refs must be full commit SHAs')
        git('cat-file', '-e', ref + '^{commit}')
    # A merged PR test ref includes the exact target. Do not silently substitute
    # an old merge-base and thereby miss target migration changes.
    git('merge-base', '--is-ancestor', base, head)
    git('diff', '--check', base, head)
    fields = git('diff', '--no-renames', '--name-status', '-z', base, head).decode().split('\0')
    changes = dict(zip(fields[1::2], fields[0::2]))
    tree = {}
    for entry in git('ls-tree', '-r', '-z', head).split(b'\0'):
        if entry:
            meta, path = entry.split(b'\t', 1)
            tree[path.decode()] = meta.decode().split()[0]
    required = {}
    for path, status in changes.items():
        if path.startswith('.env') and path not in ('.env.example', '.env.production.example'):
            raise ValueError('Environment/credential files cannot be released: ' + path)
        if path.startswith('database/migrations/'):
            if status != 'A' or tree.get(path) != '100644':
                raise ValueError('Existing migrations are immutable; additions must be regular PHP files: ' + path)
            if not re.fullmatch(r'database/migrations/\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php', path):
                raise ValueError('Invalid migration filename: ' + path)
            datetime.strptime(path.split('/')[-1][:17], '%Y_%m_%d_%H%M%S')
            existing = git('ls-tree', '-r', '--name-only', base, '--', 'database/migrations').decode().splitlines()
            if existing and path <= max(existing):
                raise ValueError('New migration must follow the target migration history: ' + path)
            kind = 'migration'
        elif path != MANIFEST and (path.startswith(PROTECTED) or path in PROTECTED_FILES):
            kind = 'protected'
        else:
            continue
        if status != 'D' and tree.get(path) not in ('100644', '100755'):
            raise ValueError('Protected paths must be regular files: ' + path)
        digest = None if status == 'D' else hashlib.sha256(git('show', head + ':' + path)).hexdigest()
        required[path] = {'kind': kind, 'status': status, 'sha256': digest}
    # A stale declaration from an already merged release is harmless. A current
    # declaration must describe exactly this delta, never a broad path allowlist.
    manifest_changed = MANIFEST in changes
    if required or manifest_changed:
        if not manifest_changed or changes.get(MANIFEST) == 'D':
            raise ValueError('Current release needs a changed ' + MANIFEST)
        manifest = json.loads(git('show', head + ':' + MANIFEST))
        if manifest.get('version') != 1:
            raise ValueError('Unsupported release declaration version')
        for key in ('reason', 'validation', 'recovery'):
            if not isinstance(manifest.get(key), str) or len(manifest[key].strip()) < 20:
                raise ValueError('Provide a concrete release ' + key)
        declared = manifest.get('files')
        if not isinstance(declared, dict) or declared != required:
            missing = sorted(set(required) - set(declared or {}))
            extra = sorted(set(declared or {}) - set(required))
            mismatched = sorted(p for p in required if p in (declared or {}) and required[p] != declared[p])
            raise ValueError(f'Release declaration differs: missing={missing}, extra={extra}, mismatched={mismatched}')
        for path, record in required.items():
            if record['kind'] == 'migration':
                evidence = manifest.get('migrations', {}).get(path, {})
                for key in ('upgrade', 'compatibility', 'recovery'):
                    if not isinstance(evidence.get(key), str) or len(evidence[key].strip()) < 20:
                        raise ValueError('Migration requires upgrade/compatibility/recovery review: ' + path)
    print(json.dumps({'base': base, 'candidate': head, 'changed_paths': len(changes),
                      'reviewed_paths': required}, indent=2))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base', required=True)
    parser.add_argument('--head', required=True)
    args = parser.parse_args()
    try:
        validate(args.base, args.head)
    except (ValueError, subprocess.CalledProcessError, json.JSONDecodeError) as exc:
        print('Release validation failed: ' + str(exc), file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
