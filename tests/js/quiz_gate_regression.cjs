// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
// Focused client-side regression; uses Node's built-in VM with mocked Moodle/DOM services.
// Run: node tests/js/quiz_gate_regression.cjs [path-to-mmogame]
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(process.argv[2] || path.join(__dirname, '../..'));
const modulePaths = {
    'mod_mmogame/mmogame': 'amd',
    'mod_mmogame/mmogameui': 'amd',
    'mod_mmogame/mmogamesplit': 'amd',
    'mmogametype_quiz/mmogametypequiz': 'type/quiz/amd',
    'mmogametype_quiz/mmogametypequizalone': 'type/quiz/amd',
    'mmogametype_quiz/mmogametypequizaduel': 'type/quiz/amd',
    'mmogametype_quiz/mmogametypequizsplit': 'type/quiz/amd',
};
// Minimal DOM with real child-removal semantics. Moodle's header must survive game redraws.
function element(tag) {
    const node = {
        tag, style: {}, children: [], attributes: {}, listeners: {}, parentNode: null,
        classList: {add() {}},
        setAttribute(name, value) {this.attributes[name] = value;},
        addEventListener(name, callback) {this.listeners[name] = callback;},
        appendChild(child) {this.children.push(child);child.parentNode = this;return child;},
        removeChild(child) {
            assert.ok(this.children.includes(child), 'Cannot remove a node from the wrong parent');
            this.children.splice(this.children.indexOf(child), 1);child.parentNode = null;return child;
        },
        get firstChild() {return this.children[0] || null;},
        set textContent(value) {
            assert.equal(value, '', 'This mock supports emptying a container');
            for (const child of [...this.children]) this.removeChild(child);
        },
    };
    return node;
}
function load(format, kind) {
    const calls = [];
    const modules = {};
    const body = element('body');
    const header = body.appendChild(element('moodle-activity-header'));
    const context = vm.createContext({
        window: {innerWidth: 1280, innerHeight: 800, crypto: require('node:crypto').webcrypto},
        getComputedStyle: () => ({fontSize: '16px'}),
        document: {
            body, documentElement: {}, getElementsByTagName: () => [body], createElement: element,
            getElementById: (id) => body.children.find(child => child.id === id) || null,
        },
        M: {util: {get_string(name, component) {
            assert.equal(component, 'mmogame');
            return {js_name: 'Όνομα', js_code: 'Κωδικός', js_palette: 'Παλέτα χρωμάτων'}[name] || name;
        }}},
        console,
        require: (deps, callback) => callback(...deps.map(x => modules[x])),
    });
    modules['core/ajax'] = {call(requests, async = true, loginrequired = true) {
        const [{methodname, args}] = requests;
        calls.push({methodname, args, async, loginrequired});
        const promise = {done() {return promise;}, fail(fn) {promise.error = fn; return promise;}};
        calls[calls.length - 1].promise = promise;
        return [promise];
    }};
    let active;
    context.define = (...args) => {
        const [id, deps, factory] = args.length === 3 ? args : [active, ...args];
        modules[id] = factory(...deps.map(x => modules[x]));
    };
    for (const [id, dir] of Object.entries(modulePaths)) {
        active = id;
        const filename = path.join(root, dir, format, id.split('/')[1] + (format === 'build' ? '.min' : '') + '.js');
        vm.runInContext(fs.readFileSync(filename, 'utf8'), context, {filename});
    }
    function check(index, methodname) {
        assert.equal(calls[index].methodname, methodname);
        assert.equal(calls[index].async, true);
        assert.equal(calls[index].loginrequired, kind === 'moodle');
    }
    return {modules, calls, check, body, header};
}
async function test(format, mode, kind) {
    const {modules, calls, check, body, header} = load(format, kind);
    const Game = modules['mmogametype_quiz/mmogametypequiz' + mode];
    const unmounted = load(format, kind);
    const Base = unmounted.modules['mod_mmogame/mmogame'];
    assert.equal(new Base().body, unmounted.body);
    Game.mountGameRoot();
    const game = new Game();
    const gameRoot = game.body;
    assert.equal(gameRoot.id, 'mmogame-legacy-root');
    assert.equal(gameRoot.parentNode, body);
    assert.equal(gameRoot.style.position, 'fixed');
    assert.equal(gameRoot.style.zIndex, '1040');
    game.setColors([0xffffff, 0xeeeeee, 0x888888, 0x00ff00, 0x000000]);
    assert.equal(gameRoot.style.backgroundColor.toLowerCase(), '#ffffff');
    assert.equal(body.style.backgroundColor, undefined);
    gameRoot.appendChild(element('old-game-content'));
    let labels, rendered = false;
    game.getOption = async() => null;
    game.setOption = async() => true;
    game.gateCompute = () => {game.areaRect = {height: 800, width: 1280};game.padding = 8;game.iconSize = 64;};
    game.findbest = (min, max, step) => {step(16);return 16;};
    game.gateComputeLabelSize = (fontSize, values) => {labels = Array.from(values);return [150, 16];};
    game.gateCreateScreenDo = () => {rendered = true;};
    // Real gateOpen -> real gateCreateScreen, no WordPress global available.
    await game.gateOpen(3, 123456, kind, kind === 'moodle' ? '12' : '', null);
    assert.deepEqual(labels, ['Όνομα: ', 'Κωδικός', 'Παλέτα χρωμάτων']);
    assert.equal(rendered, true);
    assert.equal(game.body, gameRoot);
    assert.deepEqual(body.children, [header, gameRoot]);
    assert.equal(gameRoot.children.length, 0);
    // Refresh and later clear the game only; never clear Moodle's parent DOM.
    gameRoot.appendChild(element('old-gate-content'));
    game.gateCreateScreen();
    assert.deepEqual(body.children, [header, gameRoot]);
    assert.equal(gameRoot.children.length, 0);
    gameRoot.appendChild(element('old-screen'));
    game.clearBodyChildren();
    assert.deepEqual(body.children, [header, gameRoot]);
    assert.equal(gameRoot.children.length, 0);
    assert.equal(game.pin, 123456);
    if (kind === 'guid') assert.match(game.user, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i);
    else assert.equal(game.user,'12');
    game.gateSendStartSession(0, 0, 1, 1, 0, 0, 1, 1);
    check(0, 'mod_mmogame_start_session');assert.equal(calls[0].args.pin,123456);
    let failure;
    game.showError = (name, error) => {failure = [name, error.message];};
    calls[0].promise.error(new Error('synthetic failure'));
    assert.deepEqual(failure, ['mmogameui.gateEndGetColorsAvatars', 'synthetic failure']);
    game.gateSendStartSessions();check(1,'mod_mmogame_start_sessions');
    game.sessionkey = 'a'.repeat(64);await game.callGetAttempt({nickname: 'Test', colorpaletteid: 2, avatarid: 3});
    check(2,'mmogametype_quiz_get_attempt');assert.equal(calls[2].args.sessionkey,game.sessionkey);
    game.attemptkey = 'test-attempt';game.callSetAnswer();check(3,'mmogametype_quiz_set_answer');
    if (mode === 'aduel') {game.highScore = undefined;game.sendGetHighScore();check(4,'mmogametype_quiz_get_highscore');}
    console.log(`PASS ${format} ${mode} ${kind}: DOM isolation, labels, admission, attempted play, answer routing and admission error handler`);
}
async function splitTest(format,kind) {
    const {modules,calls,check,body,header}=load(format,kind);
    const Game=modules['mmogametype_quiz/mmogametypequizsplit'];
    Game.mountGameRoot();
    const game=new Game();
    const gameRoot = game.body;
    gameRoot.appendChild(element('old-split-content'));
    game.createArea = () => {};
    const realSidebar = game.gateCreateSidebar.bind(game);
    game.gateCreateSidebar = () => {};
    game.gateShowColorPalettes = (parent) => assert.equal(parent, gameRoot);
    game.gateCreateScreenSplit = () => {};
    game.gateCreateScreenSplitSelect = () => {};
    game.countX = 1;game.countY = 1;game.countAll = 1;
    game.info = {colorpaletteids: [], colorpalettes: []};
    game.gateCreateScreen();
    assert.equal(game.body, gameRoot);
    assert.deepEqual(body.children, [header, gameRoot]);
    assert.equal(gameRoot.children.length, 0);
    gameRoot.appendChild(element('old-split-screen'));
    game.gateCreateScreen();
    assert.deepEqual(body.children, [header, gameRoot]);
    assert.equal(gameRoot.children.length, 0);
    // Real Split seat selector: change must clear only the mounted game container.
    game.setColors([0xffffff, 0xeeeeee, 0x888888, 0x00ff00, 0x000000]);
    realSidebar();
    const select = gameRoot.children.find(child => child.tag === 'select');
    assert.ok(select);
    let resized = false, restarted = false;
    game.computeSizes = () => {resized = true;};
    const send = game.gateSendStartSessions.bind(game);
    game.gateSendStartSessions = () => {restarted = true;};
    select.value = 2;
    select.listeners.change();
    assert.equal(game.countAll, 2);
    assert.ok(resized && restarted);
    assert.equal(game.body, gameRoot);
    assert.deepEqual(body.children, [header, gameRoot]);
    assert.equal(gameRoot.children.length, 0);
    // Nine is selectable, but ten is not. Selecting nine must produce a 3x3 grid.
    game.maxSeats = 9;
    realSidebar();
    const nineSelect = gameRoot.children.find(child => child.tag === 'select');
    assert.equal(nineSelect.children.length, 9);
    assert.equal(nineSelect.children[8].value, 9);
    nineSelect.value = 9;
    nineSelect.listeners.change();
    assert.equal(game.countAll, 9);
    assert.equal(game.countX, 3);
    assert.equal(game.countY, 3);
    game.gateCreateScreenSplit = (slot, x, y) => game.splits.push({slot, x, y});
    game.gateCreateScreen();
    assert.equal(game.splits.length, 9);
    assert.deepEqual(game.splits[8], {slot: 8, x: 2, y: 2});
    game.gateSendStartSessions = send;
    game.kinduser=kind;game.mmogameid=3;game.pin=123456;game.user='test';game.countPalettes=1;game.countXavatars=1;game.countYavatars=1;
    game.gateSendStartSessions();check(0,'mod_mmogame_start_sessions');
    assert.equal(calls[0].args.countsplit, 9);
    game.splits=[];game.info={avatars:[]};game.sessionkeys=['a'.repeat(64)];game.callGetAttemptsSplit();check(1,'mmogametype_quiz_get_attempts_split');
    assert.equal(calls[1].args.sessionkeys,game.sessionkeys[0]);
    game.showCursor=()=>{};game.splits=[{server:[]}];game.askNextQuestions({position:0});check(2,'mmogametype_quiz_send_answers_split');
    console.log(`PASS ${format} split ${kind}: DOM isolation, nine-seat 3x3 admission and attempts routing`);
}
function checkGateDispatch() {
    const php = fs.readFileSync(path.join(root, 'gate.php'), 'utf8');
    assert.ok(php.includes("$mountquizroot = json_encode($rgame->type === 'quiz', $flags);"));
    const match = php.match(/if \(\$mountquizroot && typeof Game\.mountGameRoot === 'function'\) \{\s*Game\.mountGameRoot\(\);\s*\}/);
    assert.ok(match, 'Expected Quiz-only root mount before game construction');
    assert.ok(php.indexOf(match[0]) < php.indexOf('const obj = new Game();'));
    const gameTypes = ['quiz', 'anagram', 'crossword', 'hangman', 'pwn', 'snakes', 'syllable', 'wordsearch'];
    for (const type of gameTypes) {
        let mounts = 0;
        const Game = {mountGameRoot() {mounts++;}};
        vm.runInNewContext(match[0].replace('$mountquizroot', JSON.stringify(type === 'quiz')), {Game});
        assert.equal(mounts, type === 'quiz' ? 1 : 0, type);
    }
    const css = fs.readFileSync(path.join(root, 'type/anagram/styles.css'), 'utf8');
    const anagramRoot = css.match(/\.mmogame-anagram \.an-root\s*\{([^}]+)\}/);
    assert.ok(anagramRoot);
    for (const rule of ['position: fixed;', 'inset: 0;', 'z-index: 1040;', 'overflow: auto;', 'background-color: var(--an-bg);']) {
        assert.ok(anagramRoot[1].includes(rule), rule);
    }
    console.log('PASS gate routing: mount only Quiz; Anagram viewport and stacking rules');
}
(async()=>{
    checkGateDispatch();
    for(const format of ['src','build']) {
        for(const kind of ['moodle','guid']) {
            for(const mode of ['alone','aduel']) await test(format,mode,kind);
            await splitTest(format,kind);
        }
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
