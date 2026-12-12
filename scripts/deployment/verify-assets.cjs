const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve('public/build');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'manifest.json'), 'utf8'));
if (!manifest || Array.isArray(manifest) || !Object.keys(manifest).length) throw Error('Empty Vite manifest');
for (const entry of Object.values(manifest)) {
    for (const key of [...(entry.imports || []), ...(entry.dynamicImports || [])]) {
        if (!Object.hasOwn(manifest, key)) throw Error('Missing Vite import');
    }
    for (const file of [entry.file, ...(entry.css || []), ...(entry.assets || [])]) {
        if (typeof file !== 'string' || !/^assets\/[A-Za-z0-9_./-]+$/.test(file) || file.includes('..')) throw Error('Unsafe Vite asset');
        const absolute = path.resolve(root, file);
        // Vite legitimately emits an empty JS module for comment-only entries.
        if (!fs.lstatSync(absolute).isFile() || fs.realpathSync(absolute) !== absolute) throw Error('Missing or linked Vite asset');
    }
}
console.log('VITE_MANIFEST_AND_FILES=PASS');
