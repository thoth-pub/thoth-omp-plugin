import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const script = readFileSync(new URL('../../js/ThothCatalogFiles.js', import.meta.url), 'utf8');

async function loadCatalog(content) {
    const writes = [];
    runInNewContext(script, {
        window: {thothCatalogFiles: {url: '/catalogFiles'}},
        document: {readyState: 'complete', querySelector: () => null, querySelectorAll: () => []},
        localStorage: {getItem: () => null, setItem: (key, value) => writes.push(JSON.parse(value).content)},
        fetch: async () => ({json: async () => ({status: true, content})}),
    });
    await new Promise(setImmediate);
    return writes;
}

test('does not store an incomplete download list in the browser', async () => {
    assert.deepEqual(await loadCatalog({monograph: [], chapters: {}, cacheable: false}), []);
});

test('caches a successfully loaded catalog with no downloads', async () => {
    const content = {monograph: [], chapters: {}};
    assert.deepEqual(await loadCatalog(content), [content]);
});
