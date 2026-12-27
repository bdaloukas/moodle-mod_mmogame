// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
// Exercise the actual AMD clients (both source and production builds) with a minimal DOM.
// Run: node tests/js/split_nine_regression.cjs
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');

function node(tag = 'div') {
    return {
        tag, children: [], attrs: {}, listeners: {}, dataset: {}, isConnected: true,
        clientWidth: 1440, clientHeight: 900,
        classList: {add() {}, toggle() {}},
        style: {setProperty(k, v) {this[k] = v;}},
        append(...items) {this.children.push(...items);},
        appendChild(item) {this.children.push(item);return item;},
        querySelector(selector) {
            assert.equal(selector, '[aria-pressed="true"]');
            return find(this, n => String(n.attrs?.['aria-pressed']) === 'true');
        },
        add(item) {this.children.push(item);},
        replaceChildren() {this.children = [];},
        setAttribute(k, v) {this.attrs[k] = v;},
        addEventListener(k, fn) {this.listeners[k] = fn;},
    };
}
function find(n, predicate) {
    if (predicate(n)) {return n;}
    for (const child of n.children || []) {
        const match = find(child, predicate);
        if (match) {return match;}
    }
    return undefined;
}
class Split {
    constructor() {this.body = node();}
    createDOMElement(tag, {parent, classnames}) {
        const n = node(tag);
        n.className = classnames;
        parent.append(n);
        return n;
    }
    gategetavatar(i, j) {
        return this.info.numavatars.slice(0, i).reduce((a, b) => a + b, 0) + j;
    }
    async gateOpen() {}
    sortColors(colors) {return colors;}
    getColorHex(color) {return '#' + Number(color).toString(16).padStart(6, '0');}
    getContrastingColor() {return '#000000';}
    setColors() {}
    getStringM(key) {return key;}
    showColorPalette() {}
}
const info = {
    sessionkeys: Array.from({length: 9}, (_, i) => String(i).repeat(64)),
    numavatars: Array(9).fill(1),
    avatars: Array.from({length: 9}, (_, i) => i + '.png'),
    avatarids: Array.from({length: 9}, (_, i) => i + 1),
    colorpalettes: [],
    colorpaletteids: [],
};

function load(type, format) {
    const mod = type === 'anagram' ? 'anagram' : 'mmogametype' + type + 'split';
    const filename = path.join(root, 'type', type, 'amd', format, mod + (format === 'build' ? '.min.js' : '.js'));
    let loaded;
    const context = {
        console, document: {createElement: node, addEventListener() {}},
        window: {innerWidth: 1440, innerHeight: 900, addEventListener() {}},
        M: {util: {get_string: k => k}, cfg: {wwwroot: ''}},
        Option: class {constructor(text, value) {this.text = text;this.value = value;}},
        define(...args) {
            const deps = args.length === 3 ? args[1] : args[0];
            const factory = args.at(-1);
            loaded = factory(...deps.map(d => {
                if (d === 'mod_mmogame/mmogamesplit') {return Split;}
                if (d === 'core/str') {return {get_strings: async keys => keys.map(k => k.key)};}
                if (d === 'mmogametype_snakes/board') {return {create: () => ({})};}
                return {};
            }));
        },
    };
    // Load the capacity helper from the real common source/build rather than duplicating it.
    const shared = path.join(root, 'amd', format, 'mmogamesplit' + (format === 'build' ? '.min.js' : '.js'));
    let Common;
    vm.runInNewContext(fs.readFileSync(shared, 'utf8'), {
        define(...args) {Common = args.at(-1)(class {});}
    });
    Split.prototype.gateChoiceCapacity = Common.prototype.gateChoiceCapacity;
    vm.runInNewContext(fs.readFileSync(filename, 'utf8'), context, {filename});
    return loaded;
}
async function testAnagram(format) {
    const Base = load('anagram', format);
    const game = new class extends Base {get gameMode() {return 'split';}}();
    game.listenPads = () => {};
    await game.gateOpen(1, 123, 'moodle', '2', '{"splitx":3,"splity":3}');
    assert.equal(game.countAll, 9);
    assert.equal(game.countX, 3);
    assert.equal(game.countY, 3);
    game.sessionkeys = info.sessionkeys;
    game.info = info;
    game.gateCreateScreen();
    assert.equal(game.splits.length, 9);
    assert.equal(game.splits[8].avatarid, 9);
    assert.equal(game.grid.style['--an-cols'], 3);
    assert.equal(game.grid.style['--an-rows'], 3);
    assert.equal(find(game.root, n => n.tag === 'select').children.length, 9);
    const race = new class extends Base {get gameMode() {return 'splitrace';}}();
    race.listenPads = () => {};
    await race.gateOpen(1, 123, 'moodle', '2', '{"splitx":4,"splity":2}');
    race.sessionkeys = info.sessionkeys.slice(0, 8);
    race.info = {...info, numavatars: info.numavatars.slice(0, 8)};
    race.gateCreateScreen();
    assert.equal(find(race.root, n => n.tag === 'select').children.at(-1).value, 8);
    console.log('PASS ' + format + ' Anagram nine seats, 3x3 and unchanged race limit');
}
function testCrossword(format) {
    const Game = load('crossword', format);
    const game = new Game();
    Object.assign(game, {root: node(), countAll: 9, maxSeats: 9, sessionkeys: info.sessionkeys, info});
    game.listenPads = () => {};
    game.gateCreateScreen();
    assert.equal(game.splits.length, 9);
    assert.equal(game.splits[8].avatarid, 9);
    assert.equal(game.tiles.style['--cols'], 3);
    assert.equal(game.tiles.style['--rows'], 3);
    assert.equal(find(game.root, n => n.tag === 'select').children.length, 9);
    console.log('PASS ' + format + ' Crossword nine seats and 3x3');
}
async function testBoardGame(type, format) {
    const Game = load(type, format);
    const game = new Game();
    Object.assign(game, {mode: 'split', maxSeats: 9, countAll: 9, stage: node(), root: node(), settings: {}});
    game.notice = () => {};
    game.failed = () => {throw new Error('admission failed');};
    game.example = () => {};
    game.request = async () => info;
    await game.gateSendStartSessions();
    assert.equal(game.players.length, 9);
    assert.equal(game.players[8].ids[0], 9);
    assert.match(game.players[8].accent, /^#[a-f0-9]{6}$/i);
    const count = find(game.stage, n => n.className?.endsWith('-count'));
    assert.equal(count.children.filter(n => n.tag === 'button').length, 9);
    assert.ok(find(game.stage, n => n.dataset?.seats === 9));
    if (type === 'pwn') {
        game.tables = new Map();
        game.install = () => {};
        game.receive({period: 1, state: 1, grades: [], ranks: [], tables: Array(9).fill({wells: [{}]})}, 'open');
        assert.equal(game.grid.style['--across'], 3);
        assert.equal(game.grid.style['--lines'], 3);
    } else {
        const css = fs.readFileSync(path.join(root, 'type', type, 'board.css'), 'utf8');
        assert.match(css, /@media \(min-width: 940px\)[\s\S]*?grid-template-columns: repeat\(3, minmax\(0, 1fr\)\)/);
    }
    console.log('PASS ' + format + ' ' + type + ' nine seats, ninth accent and grid layout');
}
// Exercise the real renderers against the full new admission response, not only the old one-avatar fixture.
const expectedAvatars = [48, 32, 24, 20, 16, 14, 12, 12, 12];
function catalogue(count, avatars, palettes) {
    return {
        sessionkeys: info.sessionkeys.slice(0, count),
        numavatars: Array(count).fill(avatars),
        avatars: Array.from({length: count * avatars}, (_, i) => i + '.svg'),
        avatarids: Array.from({length: count * avatars}, (_, i) => i + 1),
        colorpaletteids: Array.from({length: palettes}, (_, i) => i + 1),
        colorpalettes: Array.from({length: palettes}, () => '100,200,300,400,500'),
    };
}
async function testExpandedGate(type, format) {
    const Base = load(type, format);
    const perSeat = !['anagram', 'crossword'].includes(type);
    const game = type === 'anagram' ? new class extends Base {get gameMode() {return 'split';}}() : new Base();
    game.listenPads = () => {};
    for (const count of [1, 2, 4, 9]) {
        const a = expectedAvatars[count - 1];
        const p = perSeat && count > 2 ? count > 4 ? 12 : 16 : 24;
        const response = catalogue(count, a, p);
        if (!perSeat) {
            await game.gateOpen(1, 123, 'moodle', '2', JSON.stringify({seats: count, splitx: count, splity: 1}));
            assert.equal(game.countXavatars * game.countYavatars, a);
            assert.equal(game.countPalettes, p);
            game.sessionkeys = response.sessionkeys;
            game.info = response;
            game.gateCreateScreen();
            assert.equal(game.splits.length, count);
            for (const sp of game.splits) {
                assert.equal(type === 'anagram' ? sp.avatarbuttons.length : sp.choices.length, a);
            }
            const bar = find(game.root, n => n.className === (type === 'anagram' ? 'an-palettes' : 'cw-swatches'));
            assert.equal(bar.children.length, p);
            bar.children.at(-1).listeners.click();
            assert.equal(String(bar.children.at(-1).attrs['aria-pressed']), 'true');
            const final = game.splits.at(-1);
            const last = type === 'anagram' ? final.avatarbuttons.at(-1) : final.choices.at(-1).button;
            last.listeners.click();
            assert.equal(String(last.attrs['aria-pressed']), 'true');
            // Changing the number of seats recalculates the catalogue request.
            const select = find(game.root, n => n.tag === 'select');
            game.gateSendStartSessions = () => {};
            select.value = String(count === 1 ? 9 : 1);
            select.listeners.change();
            assert.equal(game.countXavatars * game.countYavatars, count === 1 ? 12 : 48);
        } else {
            Object.assign(game, {mode: 'split', maxSeats: 9, countAll: count, stage: node(), root: node(), settings: {}});
            game.notice = () => {};
            game.failed = () => {throw new Error('admission failed');};
            game.example = () => {};
            game.request = async (method, args) => {
                assert.equal(method, 'mod_mmogame_start_sessions');
                assert.equal(args.countsplit, count);
                assert.equal(args.countavatars, a);
                assert.equal(args.countpalettes, p);
                return response;
            };
            await game.gateSendStartSessions();
            assert.equal(game.players.length, count);
            assert.equal(game.colours.length, p);
            for (const sp of game.players) {
                assert.equal(sp.buttons.length, a);
            }
            const last = game.players.at(-1).buttons.at(-1);
            last.listeners.click();
            assert.equal(String(last.attrs['aria-pressed']), 'true');
            const bar = find(game.stage, n => n.className?.endsWith('-palettes'));
            assert.equal(bar.children.length, p + 2); // Label, default and server palettes.
            bar.children.at(-1).listeners.click();
            assert.equal(String(bar.children.at(-1).attrs['aria-pressed']), 'true');
        }
    }
    console.log('PASS ' + format + ' ' + type + ' expanded avatar/palette requests, render and selection at 1/2/4/9 seats');
}
function testGamepadAvatar(format) {
    const file = path.join(root, 'amd', format, 'mmogamesplit' + (format === 'build' ? '.min.js' : '.js'));
    let Common;
    vm.runInNewContext(fs.readFileSync(file, 'utf8'), {
        define(...args) { Common = args.at(-1)(class {}); }
    });
    const game = new Common();
    const buttons = Array.from({length: 4}, () => ({}));
    const selected = [];
    Object.assign(game, {
        countXavatars: 2, countYavatars: 2,
        info: {numavatars: [4, 4], avatarids: [1, 2, 3, 4, 1, 2, 3, 4]},
        splits: [
            {avatarpos: 0, avatarid: 1, avatarbuttons: buttons, lastUpdateTime: 0},
            {avatarpos: 1, avatarid: 2, avatarbuttons: buttons, lastUpdateTime: 0}
        ],
        gateUpdateAvatar(seat, button, id) { selected.push([seat, button, id]); }
    });
    game.moveX(1000, 0, 1, 1, 1); // Skip seat 2's occupied avatar.
    assert.equal(game.splits[0].avatarpos, 2);
    assert.equal(game.splits[0].avatarid, 3);
    assert.deepEqual(selected[0], [0, buttons[2], 3]);
    game.moveX(1300, 0, 1, -1, 1); // Skip occupied avatar in reverse.
    assert.equal(game.splits[0].avatarpos, 0);
    game.moveX(1600, 0, 1, -1, 1); // Wrap from first to last position.
    assert.equal(game.splits[0].avatarpos, 3);
    assert.equal(game.splits[0].avatarid, 4);
    game.moveY(1900, 0, 1, 1, 1); // Move a row; skip the occupied position.
    assert.equal(game.splits[0].avatarpos, 3);
    assert.equal(game.splits[1].avatarid, 2);
    console.log('PASS ' + format + ' shared Split avatar gamepad navigation, occupied-avatar skipping and wrap');
}

(async () => {
    for (const format of ['src', 'build']) {
        testGamepadAvatar(format);
        await testAnagram(format);
        testCrossword(format);
        for (const type of ['pwn', 'snakes', 'syllable', 'wordsearch']) {
            await testBoardGame(type, format);
        }
        for (const type of ['anagram', 'crossword', 'pwn', 'snakes', 'syllable', 'wordsearch']) {
            await testExpandedGate(type, format);
        }
    }
})().catch(error => {console.error(error);process.exitCode = 1;});
