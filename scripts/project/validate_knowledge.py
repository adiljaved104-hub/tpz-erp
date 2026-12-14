#!/usr/bin/env python3
"""Fast offline integrity check for the central documentation; no application boot."""
import argparse
import json
from pathlib import Path
import re

REQUIRED = ('README.md', 'roadmap.md', 'status.md', 'decisions-and-rules.md',
            'releases-and-issues.md', 'sessions.md', 'handover.md', 'architecture-decisions.md')


def validate(root, tracked=None):
    root = Path(root).resolve()
    directory = root / 'docs/project'
    for name in REQUIRED:
        if not (directory / name).is_file():
            raise ValueError('Missing central page: ' + name)
    agents = (root / 'AGENTS.md').read_text()
    if '## Project continuity and knowledge management' not in agents or 'docs/project/README.md' not in agents:
        raise ValueError('Permanent AGENTS continuity entry missing')
    for source in [*directory.glob('*.md'), root / 'scripts/project/README.md', root / 'README.md']:
        for target in re.findall(r'\[[^\]]*\]\(([^)]+)\)', source.read_text()):
            if re.match(r'^[a-zA-Z][a-zA-Z0-9+.-]*:', target) or target.startswith('#'):
                continue
            path = (source.parent / target.split('#', 1)[0]).resolve()
            if not path.is_relative_to(root):
                raise ValueError('Link escapes repository: ' + str(source))
            relative = str(path.relative_to(root))
            if not path.exists() and (tracked is None or relative not in tracked):
                raise ValueError('Missing link target: ' + relative)
    data = json.loads((directory / 'data/sessions.json').read_text())
    if data.get('schema_version') != 1:
        raise ValueError('Unknown session schema')
    required = {'id', 'scope', 'status', 'completed_work', 'current_task', 'decisions', 'prs',
                'branches', 'commits', 'validation', 'deployment', 'blockers', 'next_steps', 'updated_at'}
    if not isinstance(data.get('sessions'), list) or not data['sessions']:
        raise ValueError('Session registry needs at least one checkpoint')
    seen = set()
    for entry in data['sessions']:
        if not required <= entry.keys() or entry['id'] in seen:
            raise ValueError('Incomplete or duplicate session checkpoint')
        seen.add(entry['id'])
        for sha in entry['commits'].values():
            if sha is not None and not re.fullmatch('[a-f0-9]{40}', sha):
                raise ValueError('Session commit must be exact or explicitly unknown')
    snapshot = json.loads((directory / 'data/github-status.json').read_text())
    if snapshot.get('schema_version') != 1 or snapshot['interpretation']['branch_heads_are_live_commits'] is not False:
        raise ValueError('GitHub/runtime evidence boundary missing')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', default='.')
    args = parser.parse_args()
    validate(args.root)
    print('Project knowledge integrity: PASS (offline; no application or deployment actions)')


if __name__ == '__main__':
    main()
