const {test} = require('node:test');
const assert = require('node:assert/strict');
const authorize = require('../staging-review.cjs');
const baseline = 'a'.repeat(40), target = 'b'.repeat(40), head = 'c'.repeat(40);
function fixture(options = {}) {
    const pr = {number: 1, merged_at: '2026-12-10', merge_commit_sha: target,
        base: {ref: 'staging', repo: {full_name: 'owner/repo'}},
        head: {sha: head, repo: {full_name: 'owner/repo'}}, user: {login: 'developer'}, ...options.pr};
    const review = {user: {login: 'classifier'}, state: 'APPROVED', commit_id: head, body: '[staging-low-risk]', ...options.review};
    const prs = () => {}, reviews = () => {};
    return {baseline, target, reviewers: 'classifier', core: {info() {}},
        context: {repo: {owner: 'owner', repo: 'repo'}, payload: {repository: {full_name: 'owner/repo'}}},
        github: {rest: {repos: {
            getBranch: async () => ({data: {commit: {sha: options.stale ? head : target}, protected: !options.unprotected}}),
            compareCommits: async () => ({data: {status: 'ahead', total_commits: 1, commits: [{sha: target}], ...options.comparison}}),
            listPullRequestsAssociatedWithCommit: prs}, pulls: {listReviews: reviews}},
        paginate: async (method) => method === prs ? (options.direct ? [] : [pr]) : [review, ...(options.later || [])]}};
}
test('current trusted review permits the integrated release', async () => authorize(fixture()));
for (const [name, options] of [
    ['stale target', {stale: true}], ['unprotected staging', {unprotected: true}],
    ['direct push', {direct: true}], ['Main PR', {pr: {base: {ref: 'main'}}}],
    ['fork', {pr: {head: {sha: head, repo: {full_name: 'fork/repo'}}}}],
    ['stale review', {review: {commit_id: baseline}}], ['untrusted reviewer', {review: {user: {login: 'unknown'}}}],
    ['self approval', {pr: {user: {login: 'classifier'}}}], ['missing attestation', {review: {body: ''}}],
    ['dismissed review', {review: {state: 'DISMISSED'}}],
    ['later rejection', {later: [{user: {login: 'classifier'}, state: 'CHANGES_REQUESTED'}]}],
    ['missing integration', {pr: {merge_commit_sha: head}}],
    ['truncated range', {comparison: {total_commits: 101}}],
    ['diverged range', {comparison: {status: 'diverged'}}],
]) test(`rejects ${name}`, async () => assert.rejects(authorize(fixture(options))));
test('missing classifier configuration fails closed', async () => {
    const args = fixture(); args.reviewers = ''; await assert.rejects(authorize(args));
});
