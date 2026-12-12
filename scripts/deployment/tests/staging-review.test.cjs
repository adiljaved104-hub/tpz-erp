const {test} = require('node:test');
const assert = require('node:assert/strict');
const authorize = require('../staging-review.cjs');
const baseline = 'a'.repeat(40), target = 'b'.repeat(40), head = 'c'.repeat(40);
function fixture(options = {}) {
    const pr = {number: 1, merged_at: '2026-12-10', merge_commit_sha: target,
        base: {ref: 'staging', repo: {full_name: 'owner/repo'}},
        head: {sha: head, repo: {full_name: 'owner/repo'}}, user: {login: 'owner'}, ...options.pr};
    const receipt = {id: 10, user: {login: 'owner', type: 'User'}, author_association: 'OWNER',
        body: `[staging-owner-authorized] head=${head}`, updated_at: '2026-12-11T10:00:00Z',
        performed_via_github_app: null, ...options.receipt};
    const prs = () => {}, comments = () => {};
    return {baseline, target, governance: 'single-owner-v1', core: {info() {}},
        context: {repo: {owner: 'owner', repo: 'repo'}, eventName: 'push', ref: 'refs/heads/staging', sha: target,
            payload: {repository: {full_name: 'owner/repo', owner: {login: 'owner', type: 'User'}}}, ...options.context},
        github: {rest: {repos: {
            getBranch: async () => ({data: {commit: {sha: options.stale ? head : target}, protected: !options.unprotected}}),
            compareCommits: async () => ({data: {status: 'ahead', total_commits: 1, commits: [{sha: target}], ...options.comparison}}),
            listPullRequestsAssociatedWithCommit: prs}, issues: {listComments: comments}},
        paginate: async (method) => method === prs ? (options.direct ? [] : [pr]) : options.comments ?? [receipt, ...(options.later || [])]}};
}
test('explicit Owner receipt permits an Owner-authored PR without claiming independent review', async () => authorize(fixture()));
test('Owner may authorize a bot-authored PR, but a bot may not issue the authorization', async () => authorize(fixture({pr: {user: {login: 'automation[bot]'}}})));
for (const [name, options] of [
    ['stale target', {stale: true}], ['unprotected staging', {unprotected: true}],
    ['direct push', {direct: true}], ['Main PR', {pr: {base: {ref: 'main'}}}],
    ['fork', {pr: {head: {sha: head, repo: {full_name: 'fork/repo'}}}}],
    ['stale authorization', {receipt: {body: `[staging-owner-authorized] head=${baseline}`}}],
    ['untrusted person', {receipt: {user: {login: 'unknown', type: 'User'}}}],
    ['bot identity', {receipt: {user: {login: 'owner', type: 'Bot'}}}],
    ['app-issued receipt', {receipt: {performed_via_github_app: {id: 123}}}],
    ['wrong association', {receipt: {author_association: 'CONTRIBUTOR'}}],
    ['missing attestation', {receipt: {body: ''}}],
    ['legacy reviewer marker', {receipt: {body: '[staging-low-risk]'}}],
    ['self-approved review without explicit receipt', {comments: []}],
    ['conflicting markers', {receipt: {body: `[staging-owner-authorized] head=${head}\n[staging-owner-revoked] head=${head}`}}],
    ['quoted marker', {receipt: {body: `> [staging-owner-authorized] head=${head}`}}],
    ['revocation', {receipt: {body: `[staging-owner-revoked] head=${head}`}}],
    ['later revocation', {later: [{id: 11, user: {login: 'owner', type: 'User'}, author_association: 'OWNER', body: `[staging-owner-revoked] head=${head}`, updated_at: '2026-12-11T11:00:00Z'}]}],
    ['missing integration', {pr: {merge_commit_sha: head}}],
    ['truncated range', {comparison: {total_commits: 101}}],
    ['empty range', {comparison: {total_commits: 0, commits: []}}],
    ['partial range', {comparison: {total_commits: 2}}],
    ['diverged range', {comparison: {status: 'diverged'}}],
    ['PR event', {context: {eventName: 'pull_request'}}],
    ['Main push', {context: {ref: 'refs/heads/main'}}],
    ['wrong event SHA', {context: {sha: head}}],
    ['organization transition', {context: {payload: {repository: {full_name: 'owner/repo', owner: {login: 'owner', type: 'Organization'}}}}}],
    ['invalid decision timestamp', {receipt: {updated_at: 'invalid'}}],
    ['invalid decision ID', {receipt: {id: 0}}],
]) test(`rejects ${name}`, async () => assert.rejects(authorize(fixture(options))));
test('uncommissioned replacement policy fails closed', async () => {
    const args = fixture(); args.governance = ''; await assert.rejects(authorize(args));
});
test('old reviewer configuration cannot silently commission the new policy', async () => {
    const args = fixture(); delete args.governance; args.reviewers = 'owner'; await assert.rejects(authorize(args));
});
test('a later genuine exact-head Owner decision may explicitly reauthorize after a hold', async () => {
    await authorize(fixture({receipt: {body: `[staging-owner-revoked] head=${head}`}, later: [
        {id: 11, user: {login: 'owner', type: 'User'}, author_association: 'OWNER', body: `[staging-owner-authorized] head=${head}`, updated_at: '2026-12-11T11:00:00Z'}
    ]}));
});
test('untrusted revocation cannot overrule a genuine Owner decision', async () => {
    await authorize(fixture({later: [{id: 12, user: {login: 'unknown', type: 'User'}, author_association: 'OWNER', body: `[staging-owner-revoked] head=${head}`, updated_at: '2026-12-11T11:00:00Z'}]}));
});
