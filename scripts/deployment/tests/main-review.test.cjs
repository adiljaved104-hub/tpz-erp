const test = require('node:test');
const assert = require('node:assert/strict');
const review = require('../main-review.cjs');
const target = 'a'.repeat(40), baseline = 'b'.repeat(40), now = Date.parse('2026-12-13T05:00:00Z');
const name = 'adiljaved104-hub/tpz-erp';
function fixture() {
    const comment = {id:1, user:{type:'User',login:'adiljaved104-hub'},author_association:'OWNER',performed_via_github_app:null,updated_at:'2026-12-13T04:59:00Z',body:`[main-owner-authorized] target=${target} baseline=${baseline} start=2026-12-13T04:59:00Z end=2026-12-13T06:29:00Z`};
    const data = {comments:[comment], branch:{protected:true,commit:{sha:target}}, pr:{merged:true,merge_commit_sha:target,base:{ref:'main',repo:{full_name:name}},head:{repo:{full_name:name}}}};
    return {data, args:{target,baseline,prNumber:316,now,context:{repo:{owner:'adiljaved104-hub',repo:'tpz-erp'}},github:{rest:{repos:{get:async()=>({data:{full_name:name,owner:{type:'User',login:'adiljaved104-hub'}}}),getBranch:async()=>({data:data.branch}),compareCommits:async()=>({data:{status:'ahead'}})},pulls:{get:async()=>({data:data.pr})},issues:{listComments(){}}},paginate:async()=>data.comments}}};
}
test('genuine exact-commit Owner authorization in an active window', async()=>{const f=fixture();const r=await review(f.args);assert.equal(r.deployment_performed,false);assert.equal(r.owner_decision_id,1);});
for (const [name,change] of [
    ['missing receipt',d=>d.comments=[]], ['bot',d=>d.comments[0].user.type='Bot'],
    ['app-issued receipt',d=>d.comments[0].performed_via_github_app={id:1}],
    ['wrong baseline',d=>d.comments[0].body=d.comments[0].body.replace(baseline,'c'.repeat(40))],
    ['stale Main',d=>d.branch.commit.sha='c'.repeat(40)], ['unprotected Main',d=>d.branch.protected=false],
    ['unmerged PR',d=>d.pr.merged=false], ['expired window',d=>d.comments[0].body=d.comments[0].body.replace('06:29:00','04:59:30')],
    ['revocation',d=>d.comments.push({...d.comments[0],id:2,body:d.comments[0].body.replace('authorized','revoked')})]
]) test(`denies ${name}`,async()=>{const f=fixture();change(f.data);await assert.rejects(review(f.args));});
