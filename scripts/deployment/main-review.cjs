// Main authorization preparation only. This module never obtains SSH credentials
// or deploys. A genuine, exact-commit Owner receipt is required for every release.
module.exports = async ({github, context, target, baseline, prNumber, now = Date.now()}) => {
    if (!/^[a-f0-9]{40}$/.test(target) || !/^[a-f0-9]{40}$/.test(baseline) || target === baseline) throw Error('Invalid release range');
    const repo = context.repo;
    const {data: repository} = await github.rest.repos.get(repo);
    if (repository.owner?.type !== 'User' || repository.owner.login.toLowerCase() !== repo.owner.toLowerCase()) throw Error('Personal repository Owner required');
    const {data: branch} = await github.rest.repos.getBranch({...repo, branch: 'main'});
    if (!branch.protected || branch.commit.sha !== target) throw Error('Stale or unprotected Main');
    const {data: pr} = await github.rest.pulls.get({...repo, pull_number: prNumber});
    if (!pr.merged || pr.merge_commit_sha !== target || pr.base.ref !== 'main'
        || pr.base.repo?.full_name !== repository.full_name || pr.head.repo?.full_name !== repository.full_name) throw Error('Exact protected Main PR required');
    const {data: diff} = await github.rest.repos.compareCommits({...repo, base: baseline, head: target});
    if (diff.status !== 'ahead') throw Error('Baseline must precede release');
    const comments = await github.paginate(github.rest.issues.listComments, {...repo, issue_number: prNumber, per_page: 100});
    const decisions = [];
    for (const comment of comments) {
        if (comment.user?.type !== 'User' || comment.user.login.toLowerCase() !== repository.owner.login.toLowerCase()
            || comment.author_association !== 'OWNER' || comment.performed_via_github_app) continue;
        const lines = String(comment.body || '').trim().split(/\r?\n/);
        const marker = lines[0].match(/^\[main-owner-(authorized|revoked)\] target=([a-f0-9]{40}) baseline=([a-f0-9]{40}) start=(\S+) end=(\S+)$/);
        if (!marker || marker[2] !== target || marker[3] !== baseline) continue;
        if (lines.filter(l => /^\[main-owner-(authorized|revoked)\]/.test(l.trim())).length !== 1) throw Error('Ambiguous decision');
        const updated = Date.parse(comment.updated_at), start = Date.parse(marker[4]), end = Date.parse(marker[5]);
        if (![updated, start, end].every(Number.isFinite) || !Number.isSafeInteger(comment.id) || comment.id <= 0) throw Error('Invalid decision identity');
        decisions.push({state: marker[1], updated, id: comment.id, start, end});
    }
    decisions.sort((a, b) => a.updated - b.updated || a.id - b.id);
    const d = decisions.at(-1);
    if (!d || d.state !== 'authorized') throw Error('Current genuine Owner authorization required');
    if (d.start > now || d.end <= now || d.end - d.start > 10800000 || d.end - now < 600000) throw Error('Active bounded release window required');
    return {version: 1, environment: 'main', target, baseline, pr: prNumber, owner_decision_id: d.id,
        window_start: new Date(d.start).toISOString(), window_end: new Date(d.end).toISOString(), deployment_performed: false};
};
