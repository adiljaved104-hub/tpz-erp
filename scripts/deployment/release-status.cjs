// Stable, secret-free history artifact for future B9.6 consumption. No ERP writes.
const states = new Set(['success', 'failure', 'cancelled', 'skipped', 'unknown']);
function report(env) {
    const sha = value => /^[a-f0-9]{40}$/.test(value || '') ? value : null;
    const state = value => states.has(value) ? value : 'unknown';
    if (!['staging', 'main'].includes(env.RELEASE_ENVIRONMENT)) throw Error('Invalid environment');
    const jobs = Object.fromEntries(['SCOPE', 'VALIDATION', 'AUTHORIZATION', 'DEPLOYMENT'].map(k => [k.toLowerCase(), state(env[k])]));
    const deployed = Object.values(jobs).every(v => v === 'success') && Boolean(sha(env.TARGET)) && Boolean(sha(env.BASELINE));
    return {version: 1, environment: env.RELEASE_ENVIRONMENT, baseline: sha(env.BASELINE), target: sha(env.TARGET),
        run_id: /^\d+$/.test(env.GITHUB_RUN_ID || '') ? env.GITHUB_RUN_ID : null,
        run_attempt: /^\d+$/.test(env.GITHUB_RUN_ATTEMPT || '') ? env.GITHUB_RUN_ATTEMPT : null,
        status: deployed ? 'deployed' : jobs.deployment === 'failure' ? 'failed_review_required' : 'not_deployed',
        jobs, automatic_retry: false, acceptance: 'owner_browser_acceptance_separate'};
}
module.exports = report;
if (require.main === module) process.stdout.write(JSON.stringify(report(process.env), null, 2) + '\n');
