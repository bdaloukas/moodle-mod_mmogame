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

async function collaborativeStation(format) {
    // Exercise the real render path with a deterministic server and local input history.
    const modules = new Map(), frames = new Map(), listeners = new Map();
    const document = {hidden: false, hasFocus: () => true, activeElement: null,
        addEventListener(type, cb) { listeners.set(type, cb); },
        removeEventListener(type) { listeners.delete(type); }};
    let frameId = 0, pads = [];
    document.defaultView = {
        navigator: {getGamepads: () => pads},
        requestAnimationFrame(cb) { frames.set(++frameId, cb); return frameId; },
        cancelAnimationFrame(id) { frames.delete(id); },
        addEventListener() {}, removeEventListener() {}
    };
    function makeNode(tag) {
        const node = {
            tag, children: [], attrs: {}, events: {}, dataset: {}, isConnected: true, ownerDocument: document,
            value: '', disabled: false, hidden: false,
            style: {setProperty(k, v) { this[k] = v; }, removeProperty(k) { delete this[k]; }},
            className: '',
            appendChild(child) { this.children.push(child); return child; },
            append(...items) { this.children.push(...items); },
            replaceChildren() { this.children = []; this.textContent = ''; },
            setAttribute(key, value) { this.attrs[key] = value; },
            getAttribute(key) { return this.attrs[key] ?? null; },
            addEventListener(type, cb) { this.events[type] = cb; }
        };
        node.classList = {
            add(...names) { node.className += ' ' + names.join(' '); },
            toggle(name, flag) { if (flag) this.add(name); }
        };
        Object.defineProperty(node, 'options', {get: () => node.children});
        Object.defineProperty(node, 'textContent', {
            get() { return this.text || ''; },
            set(v) { this.text = String(v); }
        });
        return node;
    }
    const rootNode = makeNode('main');
    document.createElement = makeNode;
    document.getElementById = id => id === 'station' ? rootNode : null;
    const findAll = (node, filter) => [
        ...(filter(node) ? [node] : []), ...node.children.flatMap(n => findAll(n, filter))
    ];
    const byClass = name => findAll(rootNode, n => n.className.split(/\s+/).includes(name));
    const textOf = node => node.textContent + node.children.map(textOf).join('');
    let revision = 0, phase = 'initial', answerids = [0, 0];
    const rpcCalls = [];
    function view() {
        return {revision, phase, choicesvisible: phase !== 'initial',
            resultanswerid: phase === 'agreed' ? 1 : 0,
            slots: answerids.map((answerid, slot) => ({slot, submitted: answerid !== 0, answerid}))};
    }
    function question() {
        const graded = phase === 'agreed';
        return {graded, text: 'Question', options: [{id: 1, text: 'First'}, {id: 2, text: 'Second'}],
            ...(graded ? {correctanswerid: 1, groupscore: 1,
                slotscores: [{slot: 0, initialcorrect: 0, finalcorrect: 1, initialfeedback: 'Explain initial choice'},
                    {slot: 1, initialcorrect: 1, finalcorrect: 1}],
                progress: {agreed: 1, groupcorrect: 1, unresolved: 0, slots: [
                    {slot: 0, initialcorrect: 0, finalcorrect: 1}, {slot: 1, initialcorrect: 1, finalcorrect: 1}]} } : {})};
    }
    const Ajax = {call(requests) {
        return requests.map(({methodname, args}) => {
            const action = methodname.replace('mod_mmogame_collaboration_', '');
            rpcCalls.push({action, args});
            if (action === 'start') return Promise.resolve({roundid: 42});
            if (action === 'read') return Promise.resolve(view());
            if (action === 'question') return Promise.resolve(question());
            if (action === 'vote') {
                assert.equal(args.expectedrevision, revision);
                answerids[args.slot] = args.answerid;
                revision++;
                if (answerids.every(Boolean)) phase = 'agreed';
                return Promise.resolve(view());
            }
            throw new Error('Unexpected mocked RPC ' + action);
        });
    }};
    const storage = new Map();
    const localStorage = {getItem: k => storage.get(k), setItem: (k, v) => storage.set(k, v)};
    const win = document.defaultView;
    win.sessionStorage = localStorage;
    let expected;
    const context = vm.createContext({document, window: win, crypto: require('node:crypto').webcrypto,
        define(...args) {
            const [id, deps, factory] = args.length === 3 ? args : [expected, ...args];
            assert.equal(id, expected);
            modules.set(id, factory(...deps.map(x => x === 'core/ajax' ? Ajax : modules.get(x))));
        }});
    for (const id of ['mod_mmogame/collaboration_ui', 'mod_mmogame/collaboration_dev']) {
        expected = id;
        const file = 'amd/' + format + '/' + id.split('/')[1] + (format === 'build' ? '.min.js' : '.js');
        vm.runInContext(read(file), context, {filename: file});
    }
    const catalog = {avatars: [], palettes: [], scope: 'test', localization: {
        messages: {'Submitting…': 'Sending', 'Initial: ': 'Initial: ', ' [correct]': ' [correct]'}
    }};
    modules.get('mod_mmogame/collaboration_dev').init(42, 'station', '', catalog);
    const select = findAll(rootNode, n => n.tag === 'select');
    select[0].value = 'majority'; select[1].value = '2';
    const start = findAll(rootNode, n => n.tag === 'button' && n.textContent === 'Start / resume')[0];
    assert.ok(start);
    await start.events.click();
    assert.equal(byClass('mmogame-collab-game-panel').length, 2);
    assert.ok(byClass('mmogame-voting-question').some(n => n.textContent === 'Question'));
    assert.equal(byClass('mmogame-voting-selected').length, 0);
    // Browser-indexed gamepad must see a neutral sample before an answer.
    const poll = () => { const [id, cb] = frames.entries().next().value; frames.delete(id); cb(); };
    const gamepad = pressed => ({id: 'test controller', index: 0, mapping: 'standard',
        buttons: [0, 1, 2, 3].map(i => ({pressed: i === pressed}))});
    pads = [gamepad(1)]; poll(); // Held button on initial observation does not submit.
    assert.equal(rpcCalls.filter(x => x.action === 'vote').length, 0);
    pads = [gamepad(-1)]; poll();
    pads = [gamepad(1)]; poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(answerids, [2, 0]);
    assert.equal(byClass('mmogame-voting-selected').length, 0);
    assert.ok(!textOf(rootNode).includes('Explain initial choice'));
    poll(); // Held press must not vote twice.
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(rpcCalls.filter(x => x.action === 'vote').length, 1);
    // NumPad routes to the second fixed slot, completing the server-agreed round.
    let prevented = false;
    listeners.get('keydown')({key: '1', location: 3, preventDefault() { prevented = true; }});
    await new Promise(resolve => setImmediate(resolve));
    assert.ok(prevented);
    assert.deepEqual(answerids, [2, 1]);
    assert.equal(byClass('mmogame-voting-selected').length, 2);
    assert.ok(textOf(rootNode).includes('Explain initial choice'));
    assert.ok(textOf(rootNode).includes('Collective answer: First'));
    assert.ok(byClass('mmogame-voting-group-score').length);
    assert.equal(rpcCalls.filter(x => x.action === 'vote').length, 2);
    console.log('PASS ' + format + ' collaborative rendering, hidden choices, gamepad neutral barrier, keyboard, feedback and scores');
}

(async() => {
    layout();
    for (const format of ['src', 'build']) {
        await transport(format);
        assetPaths(format);
        await collaborativeStation(format);
    }
})().catch(err => {console.error(err); process.exitCode = 1;});
