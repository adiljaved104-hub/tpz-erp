#!/usr/bin/env python3
"""Read-only GitHub metadata. No logs, bodies, secrets, branch writes or VPS calls."""
import argparse
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import tempfile
from urllib.error import HTTPError, URLError
from urllib.request import HTTPRedirectHandler, Request, build_opener

REPOSITORY = 'adiljaved104-hub/tpz-erp'
SHA = re.compile(r'^[a-f0-9]{40}$')


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise HTTPError(req.full_url, code, 'redirect refused', headers, fp)


def commit(value):
    return value if isinstance(value, str) and SHA.fullmatch(value) else None


def label(value):
    if not isinstance(value, str) or len(value) > 160:
        return None
    # Names are identifiers, never free-form PR bodies, commit messages or URLs.
    if re.search(r'(?i)(gh[pousr]_[a-z0-9]{16,}|github_pat_|-----BEGIN|[?&](token|key)=)', value):
        return '[redacted]'
    return ''.join(c for c in value if c.isprintable())


def pr_record(pr):
    merged = bool(pr.get('merged_at'))
    return {'number': pr['number'], 'state': pr.get('state'), 'draft': bool(pr.get('draft')),
            'base': label(pr.get('base', {}).get('ref')), 'branch': label(pr.get('head', {}).get('ref')),
            'head_sha': commit(pr.get('head', {}).get('sha')),
            'merge_sha': commit(pr.get('merge_commit_sha')) if merged else None,
            'merged_at': pr.get('merged_at'), 'merged': merged,
            'url': f'https://github.com/{REPOSITORY}/pull/{int(pr["number"])}'}


def run_record(run):
    return {'id': run['id'], 'workflow': label(run.get('name')), 'head_sha': commit(run.get('head_sha')),
            'event': label(run.get('event')), 'status': run.get('status'), 'conclusion': run.get('conclusion'),
            'url': f'https://github.com/{REPOSITORY}/actions/runs/{int(run["id"])}'}


def collect(get, now=None, max_pages=3):
    errors = []

    def read(path, empty):
        try:
            return get(path)
        except (HTTPError, URLError, TimeoutError, OSError, ValueError, json.JSONDecodeError) as exc:
            errors.append({'endpoint': path.split('?')[0], 'status': getattr(exc, 'code', None),
                           'reason': 'metadata_unavailable'})
            return empty

    repo = read('', {})
    branches = {}
    for branch in ('main', 'staging'):
        raw = read('branches/' + branch, {})
        head = commit(raw.get('commit', {}).get('sha'))
        checks = read('commits/' + head + '/check-runs?per_page=100', {}) if head else {}
        branches[branch] = {'head_sha': head, 'protected': raw.get('protected'),
                            'checks': [{'name': label(c.get('name')), 'status': c.get('status'),
                                        'conclusion': c.get('conclusion'), 'head_sha': commit(c.get('head_sha'))}
                                       for c in checks.get('check_runs', [])]}
    prs = []
    truncated = False
    for page in range(1, max_pages + 1):
        batch = read(f'pulls?state=all&sort=updated&direction=desc&per_page=100&page={page}', [])
        prs.extend(pr_record(p) for p in batch)
        if len(batch) < 100:
            break
        truncated = page == max_pages
    runs = read('actions/runs?per_page=12', {})
    deployments = []
    for deployment in read('deployments?per_page=10', []):
        identifier = int(deployment['id'])
        statuses = read(f'deployments/{identifier}/statuses?per_page=1', [])
        deployments.append({'id': identifier, 'sha': commit(deployment.get('sha')),
                            'environment': label(deployment.get('environment')),
                            'created_at': deployment.get('created_at'),
                            'github_status': statuses[0].get('state') if statuses else None,
                            'evidence_kind': 'github_deployment_record'})
    return {'schema_version': 1, 'observed_at': now or datetime.now(timezone.utc).isoformat(timespec='seconds'),
            'repository': {'name': REPOSITORY, 'private': repo.get('private'),
                           'default_branch': label(repo.get('default_branch'))},
            'branches': branches, 'pull_requests': prs, 'pull_requests_truncated': truncated,
            'workflow_runs': [run_record(r) for r in runs.get('workflow_runs', [])],
            'deployments': deployments, 'collection_errors': errors,
            'interpretation': {'branch_heads_are_live_commits': False, 'ci_pass_is_deployment': False,
                               'merged_pr_is_owner_acceptance': False,
                               'live_runtime_evidence': 'See curated status/release records and sanitized operator receipts.'}}


def github_get(path):
    url = 'https://api.github.com/repos/' + REPOSITORY + ('/' + path if path else '')
    headers = {'Accept': 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28',
               'User-Agent': 'tpz-project-continuity'}
    token = os.environ.get('GITHUB_TOKEN')
    if token:
        headers['Authorization'] = 'Bearer ' + token
    with build_opener(NoRedirect()).open(Request(url, headers=headers), timeout=15) as response:
        # A metadata response must be bounded; never download log/archive bodies.
        raw = response.read(4 * 1024 * 1024 + 1)
        if len(raw) > 4 * 1024 * 1024:
            raise ValueError('metadata response too large')
        return json.loads(raw)


def write_snapshot(path, snapshot):
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    descriptor, temporary = tempfile.mkstemp(prefix='.github-status-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            json.dump(snapshot, stream, indent=2)
            stream.write('\n')
        os.replace(temporary, path)
    finally:
        Path(temporary).unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', default='docs/project/data/github-status.json')
    args = parser.parse_args()
    snapshot = collect(github_get)
    write_snapshot(args.output, snapshot)
    print(json.dumps({'snapshot': str(args.output), 'metadata_errors': len(snapshot['collection_errors']),
                      'application_changes': False, 'deployment_performed': False}))
    # Partial snapshots are useful, but must not silently pass as complete.
    return 2 if snapshot['collection_errors'] else 0


if __name__ == '__main__':
    raise SystemExit(main())
