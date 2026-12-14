import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from urllib.error import HTTPError

spec = importlib.util.spec_from_file_location('collector', Path(__file__).parents[1] / 'collect_github_status.py')
c = importlib.util.module_from_spec(spec)
spec.loader.exec_module(c)


class KnowledgeCollector(unittest.TestCase):
    def get(self, path):
        if path == '':
            return {'private': False, 'default_branch': 'main', 'description': 'DO_NOT_COPY'}
        if path.startswith('branches/'):
            return {'protected': True, 'commit': {'sha': 'a' * 40}}
        if path.startswith('commits/'):
            return {'check_runs': [{'name': 'Regression gate', 'status': 'completed', 'conclusion': 'success',
                                    'head_sha': 'a' * 40, 'output': {'text': 'DO_NOT_COPY'}}]}
        if path.startswith('pulls?'):
            return [{'number': 1, 'state': 'closed', 'merged_at': '2026-12-14T00:00:00Z',
                     'merge_commit_sha': 'a' * 40, 'body': 'DO_NOT_COPY', 'title': 'DO_NOT_COPY',
                     'user': {'email': 'DO_NOT_COPY'}, 'head': {'ref': 'feature/example', 'sha': 'b' * 40},
                     'base': {'ref': 'main'}}]
        if path.startswith('actions/runs'):
            return {'workflow_runs': [{'id': 3, 'name': 'ERP CI', 'head_sha': 'a' * 40, 'status': 'completed',
                                       'conclusion': 'success', 'display_title': 'DO_NOT_COPY'}]}
        if path == 'deployments?per_page=10':
            return [{'id': 4, 'sha': 'a' * 40, 'environment': 'main', 'payload': {'password': 'DO_NOT_COPY'}}]
        if path.startswith('deployments/4/'):
            return [{'state': 'success', 'log_url': 'DO_NOT_COPY'}]
        raise AssertionError(path)

    def test_only_allowlisted_metadata_and_separate_lifecycle_states(self):
        snapshot = c.collect(self.get, now='2026-12-14T00:00:00Z')
        self.assertNotIn('DO_NOT_COPY', json.dumps(snapshot))
        self.assertFalse(snapshot['interpretation']['branch_heads_are_live_commits'])
        self.assertFalse(snapshot['interpretation']['merged_pr_is_owner_acceptance'])
        self.assertFalse(snapshot['interpretation']['ci_pass_is_deployment'])
        self.assertEqual('github_deployment_record', snapshot['deployments'][0]['evidence_kind'])

    def test_permission_error_stays_unknown_and_does_not_copy_error_body(self):
        def get(path):
            if path.startswith('deployments'):
                raise HTTPError('https://api.github.com', 403, 'DO_NOT_COPY', {}, None)
            return self.get(path)
        snapshot = c.collect(get)
        self.assertEqual(403, snapshot['collection_errors'][0]['status'])
        self.assertEqual([], snapshot['deployments'])
        self.assertNotIn('DO_NOT_COPY', json.dumps(snapshot))

    def test_closed_unmerged_is_not_recorded_as_merged(self):
        record = c.pr_record({'number': 1, 'state': 'closed', 'merge_commit_sha': 'a' * 40})
        self.assertFalse(record['merged'])
        self.assertIsNone(record['merge_sha'])

    def test_redirect_is_refused_before_forwarding_credentials(self):
        with self.assertRaises(HTTPError):
            c.NoRedirect().redirect_request(c.Request('https://api.github.com/repos/example/repo'), None, 302, 'redirect', {}, 'https://example.invalid')

    def test_paginated_truncation_is_explicit(self):
        def get(path):
            if path.startswith('pulls?'):
                return [{'number': i + 1} for i in range(100)]
            return self.get(path)
        self.assertTrue(c.collect(get, max_pages=1)['pull_requests_truncated'])

    def test_snapshot_write_is_atomic_and_valid_json(self):
        with tempfile.TemporaryDirectory() as directory:
            target = Path(directory) / 'status.json'
            c.write_snapshot(target, c.collect(self.get))
            self.assertEqual(1, json.loads(target.read_text())['schema_version'])
            self.assertEqual([target], list(Path(directory).iterdir()))


class KnowledgeLayout(unittest.TestCase):
    def fixture(self, root):
        spec = importlib.util.spec_from_file_location('layout', Path(__file__).parents[1] / 'validate_knowledge.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        docs = root / 'docs/project'
        (docs / 'data').mkdir(parents=True)
        for name in module.REQUIRED:
            (docs / name).write_text('# Page\n')
        (root / 'AGENTS.md').write_text('## Project continuity and knowledge management\ndocs/project/README.md\n')
        (root / 'README.md').write_text('# Repository\n')
        (root / 'scripts/project').mkdir(parents=True)
        (root / 'scripts/project/README.md').write_text('# Tooling\n')
        entry = dict(id='example', scope='docs', status='active', completed_work=[], current_task='resume',
                     decisions=[], prs=[], branches=[], commits={'base': 'a' * 40}, validation=[],
                     deployment=[], blockers=[], next_steps=[], updated_at='2026-12-14T00:00:00Z')
        (docs / 'data/sessions.json').write_text(json.dumps({'schema_version': 1, 'sessions': [entry]}))
        c.write_snapshot(docs / 'data/github-status.json', c.collect(KnowledgeCollector().get))
        return module

    def test_valid_layout_and_dangling_link(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            module = self.fixture(root)
            module.validate(root)
            (root / 'docs/project/README.md').write_text('[missing](missing.md)')
            with self.assertRaisesRegex(ValueError, 'Missing link target'):
                module.validate(root)

    def test_external_filesystem_link_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            module = self.fixture(root)
            (root / 'docs/project/README.md').write_text('[escape](../../../../etc/passwd)')
            with self.assertRaisesRegex(ValueError, 'escapes repository'):
                module.validate(root)

    def test_short_commit_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            module = self.fixture(root)
            path = root / 'docs/project/data/sessions.json'
            data = json.loads(path.read_text())
            data['sessions'][0]['commits']['base'] = 'abc123'
            path.write_text(json.dumps(data))
            with self.assertRaisesRegex(ValueError, 'exact'):
                module.validate(root)


if __name__ == '__main__':
    unittest.main()
