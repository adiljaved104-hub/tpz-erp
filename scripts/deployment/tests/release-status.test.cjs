const test=require('node:test'),assert=require('node:assert/strict'),report=require('../release-status.cjs');
const valid={RELEASE_ENVIRONMENT:'staging',BASELINE:'b'.repeat(40),TARGET:'a'.repeat(40),SCOPE:'success',VALIDATION:'success',AUTHORIZATION:'success',DEPLOYMENT:'success',GITHUB_RUN_ID:'12',GITHUB_RUN_ATTEMPT:'1'};
test('successful delivery is distinct from browser acceptance',()=>{const r=report(valid);assert.equal(r.status,'deployed');assert.equal(r.acceptance,'owner_browser_acceptance_separate');});
for(const key of ['SCOPE','VALIDATION','AUTHORIZATION','DEPLOYMENT'])test(`skipped ${key} never reports deployed`,()=>assert.equal(report({...valid,[key]:'skipped'}).status,'not_deployed'));
test('failure is not retried automatically',()=>{const r=report({...valid,DEPLOYMENT:'failure'});assert.equal(r.status,'failed_review_required');assert.equal(r.automatic_retry,false);});
test('raw errors and secrets cannot enter the status schema',()=>{const r=report({...valid,TARGET:'SECRET',ERROR:'password=SECRET',SSH_KEY:'SECRET',DEPLOYMENT:'raw secret error'});assert.equal(r.target,null);assert.ok(!JSON.stringify(r).includes('SECRET'));});
