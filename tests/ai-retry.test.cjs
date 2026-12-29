const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const source = readFileSync(__dirname + '/../templates/ai/_steps.html.twig', 'utf8')
    .replace('<script>', '').replace('</script>', '');
const start = {id: 5, url: '/rapport?ai=5'};
const progress = {total: 0, completed: [], analyzed: 0, batchSize: 3};
const done = {...start, done: true};

async function simulate(responses) {
    const calls = [], delays = [], nodes = new Map();
    let destination, submit;
    const root = {
        querySelector(name) {
            if (!nodes.has(name)) nodes.set(name, Object.create(root));
            return nodes.get(name);
        },
        addEventListener(type, handler) { if (type === 'submit') submit = handler; },
        classList: {add() {}, remove() {}}, focus() {}, replaceChildren() {},
        dataset: {step: '/step', token: 'test'}, action: '/start', isConnected: true,
    };
    vm.runInNewContext(source, {
        document: {currentScript: {closest: () => root}, addEventListener() {}},
        window: {history: {replaceState() {}}, location: {replace(url) { destination = url; }}},
        crypto: require('node:crypto').webcrypto, AbortController, URLSearchParams,
        FormData: class extends Map { constructor() { super(); } },
        setTimeout(callback, ms) { if (ms < 200000) { delays.push(ms / 1000); callback(); } },
        clearTimeout() {},
        async fetch(url, {body}) {
            calls.push(body.get('check') === '1' ? url + '/check' : url);
            const value = responses.shift();
            return typeof value === 'number'
                ? {status: value, ok: false}
                : {status: 200, ok: true, json: async () => value};
        },
    });
    await submit({preventDefault() {}});
    return {calls, delays, destination, retryHidden: nodes.get('[data-retry]').hidden};
}

test('Réponses de création et de fin perdues : aucune opération répétée', async () => {
    const result = await simulate([504, start, 502, done]);
    assert.deepEqual(result.calls, ['/start', '/start/check', '/step', '/step/check']);
    assert.equal(result.destination, start.url);
});

test('Interruption persistante : trois reprises maximum avec vérification', async () => {
    const result = await simulate([start, 500, progress, 500, progress, 500, progress, 500]);
    assert.deepEqual(result.delays, [10, 20, 30]);
    assert.equal(result.calls.filter(url => url === '/step/check').length, 3);
    assert.equal(result.retryHidden, false);
});

test('Reprise après indisponibilité de Gemini', async () => {
    const result = await simulate([start, {...progress, retry: true}, progress, done]);
    assert.deepEqual(result.calls, ['/start', '/step', '/step/check', '/step']);
    assert.equal(result.destination, start.url);
});

test('Accès refusé : aucun nouvel appel', async () => {
    const result = await simulate([start, 403]);
    assert.deepEqual(result.delays, []);
});
