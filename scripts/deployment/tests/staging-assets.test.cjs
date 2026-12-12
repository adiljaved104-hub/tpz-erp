const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const verifier = path.resolve(__dirname, '../verify-assets.cjs');
for (const [name, file, content, imports, allowed] of [
    ['valid manifest', 'assets/app-abc.js', 'built', [], true],
    ['missing output', 'assets/missing.js', null, [], false],
    ['valid empty Vite JS module', 'assets/app.js', '', [], true],
    ['path traversal', 'assets/../../secret.js', null, [], false],
    ['unknown import', 'assets/app.js', 'built', ['absent'], false],
]) test(name, () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tpz-assets-'));
    try {
        fs.mkdirSync(path.join(root, 'public/build/assets'), {recursive: true});
        fs.writeFileSync(path.join(root, 'public/build/manifest.json'), JSON.stringify({app: {file, imports}}));
        if (content !== null) fs.writeFileSync(path.join(root, 'public/build', file), content);
        const run = spawnSync(process.execPath, [verifier], {cwd: root, encoding: 'utf8'});
        assert.equal(run.status === 0, allowed, run.stderr);
    } finally { fs.rmSync(root, {recursive: true, force: true}); }
});
