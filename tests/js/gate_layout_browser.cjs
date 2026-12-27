// GNU GPL v3 or later. Real Chromium layout with mocked Moodle admission.
// NODE_PATH=... CHROMIUM_PATH=... node tests/js/gate_layout_browser.cjs
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const types = {anagram: 'an', crossword: 'cw', hangman: 'hm', pwn: 'pwn',
    snakes: 'snk', syllable: 'syl', wordsearch: 'ws'};
const avatars = fs.readdirSync(path.join(root, 'assets/avatars'), {recursive: true})
    .filter(x => x.endsWith('.svg')).map(x => x.replace(/\\/g, '/'));
const moduleName = type => type === 'anagram' || type === 'hangman' ? type : 'mmogametype' + type + 'split';
const capacities = [48, 32, 24, 20, 16, 14, 12, 12, 12];
const selector = (type, prefix) => ({
    anagram: ['.an-gate', '.an-choice', '.an-palette', '.an-start', '.an-root'],
    crossword: ['.cw-choose', '.cw-choice', '.cw-swatch', '.cw-start', '.cw-app'],
    hangman: ['.hm-picker', '.hm-avatar', '.hm-swatch', '.hm-setup .hm-primary', '#olg-hangman'],
})[type] || ['.' + prefix + '-picker', '.' + prefix + '-choices button', '.' + prefix + '-palettes button',
    '.' + prefix + '-start', '.' + prefix + '-app'];

async function run(browser, type, format, count, width, height) {
    const prefix = types[type];
    const [panels, choices, palettes, start, surface] = selector(type, prefix);
    const page = await browser.newPage({viewport: {width, height}});
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    try {
        await page.route('http://gate.test/**', route => {
            const url = new URL(route.request().url());
            const asset = url.pathname.indexOf('/assets/avatars/');
            if (asset !== -1) {
                const file = path.join(root, decodeURIComponent(url.pathname.slice(asset + 1)));
                return fs.existsSync(file) ? route.fulfill({path: file, contentType: 'image/svg+xml'}) :
                    route.fulfill({status: 404});
            }
            return route.fulfill({contentType: 'text/html',
                body: '<!doctype html><html lang="el"><meta charset="utf-8"><body></body></html>'});
        });
        await page.goto('http://gate.test/mod/mmogame/gate.php');
        await page.addStyleTag({path: path.join(root, 'type', type,
            ['anagram', 'crossword', 'hangman'].includes(type) ? 'styles.css' : 'board.css')});
        await page.evaluate(({type, avatars}) => {
            window.mods = {};
            window.calls = [];
            const labels = {player: 'Παίκτης', players: 'Παίκτες', choose: 'Επιλογή avatar και χρωματικής παλέτας',
                start: 'Έναρξη', palette: 'Παλέτα χρωμάτων', avatars: 'Επιλογή avatar', seats: 'Παίκτες',
                left: 'Αριστερά', right: 'Δεξιά', one: 'Ένας παίκτης', two: 'Δύο παίκτες',
                js_palette: 'Παλέτα χρωμάτων', mode_split: 'Split', mode_alone: 'Alone',
                intro_split: 'Επιλέξτε το avatar και τα χρώματά σας.'};
            const t = name => labels[name] || name;
            window.M = {cfg: {wwwroot: 'http://gate.test'}, util: {get_string: t}};
            window.mods['core/str'] = {get_strings: async keys => keys.map(k => t(k.key))};
            function info(n, a, p, hm) {
                const values = Array.from({length: p}, (_, i) =>
                    [0x385040 + i * 0x383, 0x7fa7c0, 0xf6d014, 0x385a93, 0xffffff]);
                const ids = [], paths = [];
                for (let i = 0; i < n; i++) {
                    for (let j = 0; j < a; j++) {
                        const id = (i * a + j) % avatars.length;
                        ids.push(id + 1); paths.push(avatars[id]);
                    }
                }
                return {sessionkeys: Array.from({length: n}, (_, i) => String(i + 1).repeat(64)),
                    numavatars: Array(n).fill(a), avatars: paths, avatarids: ids, current: Array(n).fill(0),
                    colorpaletteids: Array.from({length: p}, (_, i) => i + 1),
                    colorpalettes: hm ? values : values.map(x => x.join(','))};
            }
            window.mods['core/ajax'] = {call(requests) {
                const {methodname, args} = requests[0];
                window.calls.push({methodname, args});
                let result = {};
                if (methodname === 'mod_mmogame_start_sessions') {
                    result = info(args.countsplit, args.countavatars, args.countpalettes, false);
                } else if (methodname === 'mmogametype_hangman_play') {
                    let payload;
                    if (args.action === 'intro') {
                        payload = {mode: 'alone', title: 'Hangman', strings: labels};
                    } else if (args.action === 'open') {
                        payload = info(args.countsplit, args.countsplit === 1 ? 48 : 32, 24, true);
                    } else {
                        const guessed = args.action === 'guess';
                        payload = {state: 'play', lang: 'en', clue: 'Browser clue', word: guessed ? 'A___' : '____',
                            errors: 0, used: guessed ? ['A'] : [], attemptkey: 'a'.repeat(64), done: false,
                            position: 1, length: 4, grade: 0, rank: 1};
                    }
                    result = {payload: JSON.stringify(payload)};
                }
                const promise = Promise.resolve(result);
                promise.done = fn => {promise.then(fn); return promise;};
                promise.fail = () => promise;
                return [promise];
            }};
            window.define = (...args) => {
                const [id, deps, fn] = args.length === 3 ? args : [window.loadingModule, ...args];
                window.mods[id] = fn(...deps.map(x => window.mods[x]));
            };
            window.require = (deps, fn) => fn(...deps.map(x => window.mods[x]));
        }, {type, avatars});
        const list = [['mod_mmogame/mmogame', 'amd'], ['mod_mmogame/mmogamesplit', 'amd']];
        if (type === 'snakes') {list.push(['mmogametype_snakes/board', 'type/snakes/amd']);}
        list.push(['mmogametype_' + type + '/' + moduleName(type), 'type/' + type + '/amd']);
        for (const [id, folder] of list) {
            await page.evaluate(id => {window.loadingModule = id;}, id);
            await page.addScriptTag({path: path.join(root, folder, format,
                id.split('/')[1] + (format === 'build' ? '.min.js' : '.js'))});
        }
        await page.evaluate(async ({type, name, count}) => {
            const Base = window.mods['mmogametype_' + type + '/' + name];
            const Game = type === 'anagram' ? class extends Base {get gameMode() {return 'split';}} : Base;
            window.game = new Game();
            window.game.getOption = async () => ({value: '1'});
            window.game.setOption = async () => {};
            const params = JSON.stringify({seats: count, splitx: count, splity: 1});
            await game.gateOpen(1, 123456, 'moodle', '1', params);
            if (type === 'hangman') {await game.open(count);}
        }, {type, name: moduleName(type), count});
        await page.locator(panels).last().waitFor({state: 'visible', timeout: 5000});
        const expected = capacities[count - 1];
        const perSeat = !['anagram', 'crossword', 'hangman'].includes(type);
        const pc = perSeat && count > 2 ? count > 4 ? 12 : 16 : 24;
        assert.equal(await page.locator(panels).count(), count);
        assert.equal(await page.locator(choices).count(), count * expected);
        assert.equal(await page.locator(palettes).count(), perSeat ? count * (pc + 1) : pc);
        if (type !== 'hangman') {
            const call = await page.evaluate(() => calls.find(x => x.methodname === 'mod_mmogame_start_sessions').args);
            assert.equal(call.countavatars, expected);
            assert.equal(call.countpalettes, pc);
        }
        const metrics = await page.evaluate(({panels, choices, palettes, surface}) => {
            const box = document.querySelector(surface);
            const buttons = [...document.querySelectorAll(choices), ...document.querySelectorAll(palettes)];
            const panelWidths = [...document.querySelectorAll(panels)].map(el => el.getBoundingClientRect().width);
            return {width: box.clientWidth, scrollWidth: box.scrollWidth, scrollHeight: box.scrollHeight,
                viewportHeight: box.clientHeight, minButton: Math.min(...buttons.map(el => el.getBoundingClientRect().width)),
                panelWidths, outside: buttons.filter(el => {
                    const b = el.getBoundingClientRect();return b.left < -2 || b.right > box.clientWidth + 2;
                }).length};
        }, {panels, choices, palettes, surface});
        assert.ok(metrics.scrollWidth <= metrics.width + 2, JSON.stringify(metrics));
        assert.equal(metrics.outside, 0, JSON.stringify(metrics));
        assert.ok(metrics.minButton >= 29, JSON.stringify(metrics));
        if (count === 1) {assert.ok(metrics.panelWidths[0] >= width * .88, JSON.stringify(metrics));}
        // Select an actual avatar and a new palette, including options at the end of the expanded list.
        const firstCard = page.locator(panels).first();
        const target = firstCard.locator(choices).last();
        if (await target.isEnabled()) {await target.click(); assert.equal(await target.getAttribute('aria-pressed'), 'true');}
        await page.locator(palettes).last().click();
        assert.equal(await page.locator(palettes).last().getAttribute('aria-pressed'), 'true');
        await page.locator(start).scrollIntoViewIfNeeded();
        if (type === 'hangman') {
            await page.locator(start).click();
            await page.locator('.hm-clue').last().waitFor({state: 'visible', timeout: 5000});
            assert.equal(await page.locator('.hm-board').count(), count);
            const firstBoard = page.locator('.hm-board').first();
            const letter = firstBoard.locator('.hm-key').filter({hasText: /^a$/i});
            await letter.click();
            await firstBoard.locator('.hm-key.hm-correct:disabled').waitFor({state: 'visible', timeout: 5000});
            assert.match(await firstBoard.locator('.hm-word').innerText(), /^A/);
            const starts = await page.evaluate(() => calls.filter(c => c.args.action === 'start').length);
            assert.equal(starts, count);
        } else {
            await assert.doesNotReject(() => page.locator(start).click({trial: true}));
        }
        assert.deepEqual(errors, []);
        console.log('PASS', format, type, count, width+'x'+height, expected+' avatars/seat', pc+' palettes',
            'width '+metrics.panelWidths.map(Math.round).join('/'), 'scroll '+metrics.scrollHeight+'/'+metrics.viewportHeight);
    } finally {await page.close();}
}
(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_PATH || undefined,
        headless: true, args: ['--no-sandbox']});
    try {
        for (const format of ['src', 'build']) {
            for (const type of Object.keys(types)) {
                for (const count of type === 'hangman' ? [1, 2] : [1, 2, 9]) {
                    await run(browser, type, format, count, 1366, 768);
                }
                await run(browser, type, format, 1, 390, 844);
                if (type === 'hangman') {
                    await run(browser, type, format, 1, 800, 600);
                    await run(browser, type, format, 1, 390, 500);
                }
            }
        }
    } finally {await browser.close();}
})().catch(error => {console.error(error);process.exitCode = 1;});
