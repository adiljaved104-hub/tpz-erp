// Run only against merged GitHub Staging code, with a read-only token.
module.exports = async ({github, context, core, baseline, target, reviewers}) => {
    const repo = context.repo;
    if (!/^[a-f0-9]{40}$/.test(baseline) || !/^[a-f0-9]{40}$/.test(target)) throw Error('Invalid release SHA');
    const trusted = new Set(reviewers.split(',').map(s => s.trim().toLowerCase()).filter(Boolean));
    if (!trusted.size) throw Error('Owner-designated risk reviewers are not configured');
    const {data: branch} = await github.rest.repos.getBranch({...repo, branch: 'staging'});
    if (branch.commit.sha !== target || !branch.protected) throw Error('Stale target or unprotected Staging');
    const {data: comparison} = await github.rest.repos.compareCommits({...repo, base: baseline, head: target, per_page: 100});
    if (comparison.status !== 'ahead' || comparison.total_commits < 1 || comparison.total_commits > 100 || comparison.commits.length !== comparison.total_commits) throw Error('Incomplete or invalid release range');
    const checked = new Set();
    for (const commit of comparison.commits) {
        const prs = await github.paginate(github.rest.repos.listPullRequestsAssociatedWithCommit, {...repo, commit_sha: commit.sha, per_page: 100});
        const candidates = prs.filter(p => p.merged_at && p.base.ref === 'staging' && p.base.repo.full_name === context.payload.repository.full_name && p.head.repo?.full_name === context.payload.repository.full_name);
        let accepted = false;
        for (const p of candidates) {
            if (checked.has(p.number)) { accepted = true; break; }
            // Only a PR whose integration commit is in THIS release may authorize it.
            if (!comparison.commits.some(c => c.sha === p.merge_commit_sha)) continue;
            const reviews = await github.paginate(github.rest.pulls.listReviews, {...repo, pull_number: p.number, per_page: 100});
            const latest = new Map();
            for (const r of reviews) {
                const login = r.user.login.toLowerCase();
                if (trusted.has(login) && ['APPROVED', 'CHANGES_REQUESTED', 'DISMISSED'].includes(r.state)) latest.set(login, r);
            }
            const votes = [...latest.values()];
            if (votes.some(r => r.state === 'CHANGES_REQUESTED')) throw Error(`Risk reviewer blocked PR #${p.number}`);
            if (!votes.some(r => r.state === 'APPROVED' && r.commit_id === p.head.sha && r.user.login.toLowerCase() !== p.user.login.toLowerCase() && r.body.includes('[staging-low-risk]'))) continue;
            checked.add(p.number);
            accepted = true;
            break;
        }
        if (!accepted) throw Error(`Commit ${commit.sha} lacks a current trusted low-risk review`);
    }
    core.info(`Verified ${comparison.total_commits} commits across ${checked.size} reviewed PRs`);
};
