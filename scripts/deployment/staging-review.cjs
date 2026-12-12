// Explicit single-owner authorization, not an independent human review.
// Run with a read-only token against the exact integrated Staging push.
module.exports = async ({github, context, core, baseline, target, governance}) => {
    const repo = context.repo;
    if (governance !== 'single-owner-v1') throw Error('Single-owner governance is not explicitly commissioned');
    if (!/^[a-f0-9]{40}$/.test(baseline) || !/^[a-f0-9]{40}$/.test(target)) throw Error('Invalid release SHA');
    if (context.eventName !== 'push' || context.ref !== 'refs/heads/staging' || context.sha !== target) throw Error('Requires the exact Staging push');
    const repository = context.payload.repository;
    const owner = repository.owner;
    if (owner?.type !== 'User' || typeof owner.login !== 'string'
        || owner.login.toLowerCase() !== repo.owner.toLowerCase()
        || repository.full_name.toLowerCase() !== `${repo.owner}/${repo.repo}`.toLowerCase()) throw Error('Requires the configured personal repository Owner');
    const {data: branch} = await github.rest.repos.getBranch({...repo, branch: 'staging'});
    if (branch.commit.sha !== target || !branch.protected) throw Error('Stale target or unprotected Staging');
    const {data: comparison} = await github.rest.repos.compareCommits({...repo, base: baseline, head: target, per_page: 100});
    if (comparison.status !== 'ahead' || comparison.total_commits < 1 || comparison.total_commits > 100 || comparison.commits.length !== comparison.total_commits) throw Error('Incomplete or invalid release range');
    const checked = new Set();
    for (const commit of comparison.commits) {
        const prs = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {...repo, commit_sha: commit.sha, per_page: 100});
        const candidates = prs.filter(p => p.merged_at && p.base.ref === 'staging'
            && p.base.repo?.full_name === repository.full_name && p.head.repo?.full_name === repository.full_name);
        let accepted = false;
        for (const p of candidates) {
            if (checked.has(p.number)) { accepted = true; break; }
            if (!comparison.commits.some(c => c.sha === p.merge_commit_sha)) continue;
            const comments = await github.paginate(github.rest.issues.listComments, {...repo, issue_number: p.number, per_page: 100});
            const decisions = [];
            for (const comment of comments) {
                if (comment.user?.type !== 'User' || comment.user.login.toLowerCase() !== owner.login.toLowerCase()
                    || comment.author_association !== 'OWNER' || comment.performed_via_github_app) continue;
                const lines = String(comment.body ?? '').trim().split(/\r?\n/);
                const first = lines[0];
                const marker = first.match(/^\[staging-owner-(authorized|revoked)\] head=([a-f0-9]{40})$/);
                if (!marker || marker[2] !== p.head.sha) continue;
                if (lines.filter(line => /^\[staging-owner-(authorized|revoked)\] head=[a-f0-9]{40}$/.test(line.trim())).length !== 1) throw Error('Ambiguous Owner decision');
                const time = Date.parse(comment.updated_at);
                if (!Number.isFinite(time) || !Number.isSafeInteger(comment.id) || comment.id <= 0) throw Error('Invalid Owner decision identity');
                decisions.push({state: marker[1], time, id: comment.id});
            }
            decisions.sort((a, b) => a.time - b.time || a.id - b.id);
            const decision = decisions.at(-1);
            if (decision?.state === 'revoked') throw Error(`Owner revoked authorization for PR #${p.number}`);
            if (decision?.state !== 'authorized') continue;
            core.info(`Single-owner authorization: PR #${p.number}, head ${p.head.sha}, Owner ${owner.login}, decision comment ${decision.id}; not an independent review`);
            checked.add(p.number);
            accepted = true;
            break;
        }
        if (!accepted) throw Error(`Commit ${commit.sha} lacks current exact-head Owner authorization`);
    }
    core.info(`Verified ${comparison.total_commits} commits across ${checked.size} Owner-authorized PRs`);
};
