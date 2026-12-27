// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
// Check relocated Quiz modules, files, paths and ArgueGraph transport using the actual AMD clients.
// Run: node tests/js/quiz_relocation_regression.cjs
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const read = p => fs.readFileSync(path.join(root, p), 'utf8');
const exists = p => fs.existsSync(path.join(root, p));
const aids = ['cutred.svg', 'skip.svg', 'wizard.svg', 'idea.svg'];
const port = 'mmogametype_quiz/arguegraph_phase1';
const shared = 'mod_mmogame/collaboration_ui';

function layout() {
    const moved = ['amd/src/arguegraph_phase1.js', 'amd/build/arguegraph_phase1.min.js'];
    for (const p of [...moved, ...aids.map(x => 'assets/' + x)]) {
        assert.ok(!exists(p), 'Obsolete root path: ' + p);
        assert.ok(exists('type/quiz/' + p), 'Missing Quiz path: ' + p);
    }
    assert.ok(!exists('classes/local/mode/mmogame_arguegraph_report.php'));
    const output = read('type/quiz/classes/output/mmogame_arguegraph_report.php');
    assert.ok(output.includes('namespace mmogametype_quiz\\output;'));
    const player = read('type/quiz/arguegraph.php');
    assert.ok(player.includes("js_call_amd('" + port + "'"));
    for (const page of ['arguegraph.php', 'arguegraph_results.php', 'arguegraph_teacher.php']) {
        const php = read('type/quiz/' + page);
        const css = php.indexOf("requires->css('/mod/mmogame/type/quiz/styles.css')");
        assert.ok(css >= 0 && css < php.indexOf('echo $OUTPUT->header()'), 'Stylesheet not loaded on ' + page);
    }
    const common = read('styles.css'), local = read('type/quiz/styles.css');
    assert.ok(!common.includes('ArgueGraph-only phase'));
    assert.ok(!common.includes('body:has(.mmogame-arguegraph-report)'));
    assert.ok(common.includes('Shared station viewport'));
    assert.ok(local.includes('ArgueGraph-only phase') && local.includes('@media print'));
    assert.ok(local.includes('.mmogame-collab-arguegraph:fullscreen .mmogame-collab-game-panel .mmogame-voting-question'));
    const fixtures = fs.readdirSync(path.join(root, 'tests/local/mode/fixtures')).filter(n => n.endsWith('_scenario.php'));
    assert.equal(fixtures.length, 15);
    assert.ok(fixtures.every(n => !exists('tests/' + n)));
    assert.ok(!exists('upgrade.txt'));
    console.log('PASS Quiz layout, stylesheet registration, report namespace and 15 relocated scenario helpers');
}

async function transport(format) {
    const modules = new Map(), suffix = format === 'build' ? '.min.js' : '.js';
    let expected;
    const context = vm.createContext({define(...args) {
        const [id, dependencies, factory] = args.length === 3 ? args : [expected, ...args];
        assert.equal(id, expected);
        if (id === port) {
            assert.deepEqual(Array.from(dependencies), [shared]);
        }
        modules.set(id, factory(...dependencies.map(dep => {
            assert.ok(modules.has(dep), 'Unresolved AMD dependency: ' + dep);
            return modules.get(dep);
        })));
    }});
    for (const [id, base] of [[shared, 'amd'], [port, 'type/quiz/amd']]) {
        expected = id;
        const file = base + '/' + format + '/' + id.split('/')[1] + suffix;
        vm.runInContext(read(file), context, {filename: file});
    }
    const mod = modules.get(port);
    assert.equal(typeof mod.init, 'function');
    const storage = new Map();
    const browserStorage = {getItem: k => storage.get(k), setItem: (k, v) => storage.set(k, v)};
    const config = {key: 'fixture', epoch: 2, pin: 123456, cmid: 42, url: 'https://example.invalid/mod/mmogame/collaboration_guid_ajax.php'};
    const calls = [];
    let accept = true;
    const fetcher = async(url, options) => {
        calls.push({url, options, body: JSON.parse(options.body)});
        return {ok: accept, json: async() => ({ok: accept, data: {phase: 'unconfigured'}})};
    };
    const call = mod.transport(config, browserStorage, fetcher, () => 'a'.repeat(64));
    assert.deepEqual(await call('arg_status'), {phase: 'unconfigured'});
    assert.equal(storage.get('mmogame-arguegraph-fixture-epoch-2'), 'a'.repeat(64));
    assert.equal(calls[0].url, config.url);
    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.equal(calls[0].options.redirect, 'error');
    assert.deepEqual(calls[0].body, {cmid: 42, pin: 123456, credential: 'a'.repeat(64), action: 'arg_status', args: {epoch: 2}});
    accept = false;
    await assert.rejects(call('arg_status'), /Request denied or failed/);
    console.log('PASS ' + format + ' Quiz ArgueGraph AMD ownership, shared UI dependency and preserved GUID transport');
}

function assetPaths(format) {
    const suffix = format === 'build' ? '.min.js' : '.js';
    const paths = [];
    for (const mode of ['aduel', 'split']) {
        const content = read('type/quiz/amd/' + format + '/mmogametypequiz' + mode + suffix);
        const matches = [...content.matchAll(/(?:type\/quiz\/)?assets\/(?:cutred|skip|wizard|idea)\.svg/g)].map(m => m[0]);
        assert.equal(matches.length, mode === 'aduel' ? 9 : 3);
        for (const p of matches) {
            assert.ok(p.startsWith('type/quiz/assets/'), 'Old asset URL: ' + p);
            assert.ok(exists(p), 'Missing asset: ' + p);
            const url = new URL(p, 'https://example.invalid/moodle/mod/mmogame/gate.php?id=1');
            assert.equal(url.pathname, '/moodle/mod/mmogame/' + p);
        }
        paths.push(...matches);
        if (format === 'build') {
            const map = JSON.parse(read('type/quiz/amd/build/mmogametypequiz' + mode + suffix + '.map'));
            assert.equal(map.sourcesContent[0].replace(/\r\n/g, '\n'),
                read('type/quiz/amd/src/mmogametypequiz' + mode + '.js').replace(/\r\n/g, '\n'));
        }
    }
    for (const name of aids) {
        assert.ok(paths.includes('type/quiz/assets/' + name), 'No reference to ' + name);
    }
    console.log('PASS ' + format + ' all 12 Quiz help/aid asset references resolve under the module gate');
}

(async() => {
    layout();
    for (const format of ['src', 'build']) {
        await transport(format);
        assetPaths(format);
    }
})().catch(err => {console.error(err); process.exitCode = 1;});
