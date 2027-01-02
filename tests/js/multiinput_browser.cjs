// GNU GPL v3 or later. Chromium integration test with simulated native bridge frames.
// The real Windows native host and physical devices require separate acceptance testing.
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs/promises');
const http = require('node:http');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');

async function run(browser, format, origin, language) {
    const page = await browser.newPage({viewport: {width: 1000, height: 800}});
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    try {
        const archive = path.join(root, 'assets', 'multiinput', 'mmoGame_MultiInput_Windows_1.4.0.zip');
        const downloadurl = origin + '/mod/mmogame/assets/multiinput/mmoGame_MultiInput_Windows_1.4.0.zip';
        await page.goto(origin + '/mod/mmogame/gate.php');
        await page.setContent('<style>body{margin:0}section{position:absolute;width:480px;height:370px}' +
            'button.answer{position:absolute;inset:0;width:100%;height:100%}</style>');
        await page.addStyleTag({path: path.join(root, 'styles.css')});
        await page.evaluate(() => {
            window.events = [];
            window.controls = [];
            window.makePanels = n => {
                document.querySelectorAll('section').forEach(node => node.remove());
                for (let i = 0; i < n; i++) {
                    const panel = document.createElement('section');
                    panel.dataset.mmogameMultiSeat = i;
                    panel.style.left = (i % 2 * 500) + 'px';
                    panel.style.top = (Math.floor(i / 2) * 400) + 'px';
                    const button = document.createElement('button');
                    button.className = 'answer';
                    button.dataset.mmogameMultiOption = '1';
                    button.textContent = 'Seat ' + i;
                    button.addEventListener('click', () => events.push(['click', i]));
                    panel.addEventListener('mmogame-multi-key', event => {
                        if (event.key === 'ArrowLeft') {
                            events.push(['key', i]);
                            event.preventDefault();
                        }
                    });
                    panel.append(button);
                    document.body.append(panel);
                }
            };
            makePanels(4);
            // Use the real DOM and pointer hit-testing, with deterministic pointer lock
            // and simulated native messages to avoid requiring four USB devices on CI.
            let lock = null;
            Object.defineProperty(document, 'pointerLockElement', {get: () => lock});
            document.documentElement.requestPointerLock = () => {
                lock = document.documentElement;
                document.dispatchEvent(new Event('pointerlockchange'));
                return Promise.resolve();
            };
            document.exitPointerLock = () => {
                lock = null;
                document.dispatchEvent(new Event('pointerlockchange'));
            };
            document.hasFocus = () => true;
            window.define = (...args) => {window.adapter = args.at(-1)();};
            document.addEventListener('mmogame-multi-control', event => controls.push(JSON.parse(event.detail)));
            window.native = data => document.dispatchEvent(new CustomEvent('mmogame-multi-event', {
                detail: JSON.stringify(data)
            }));
        });
        await page.addScriptTag({path: path.join(root, 'amd', format,
            format === 'src' ? 'multiinput.js' : 'multiinput.min.js')});
        // Exercise the new Moodle string cache path using the real English/Greek language pack.
        const strings = await fs.readFile(path.join(root, 'lang', language, 'mmogame.php'), 'utf8');
        const labels = Object.fromEntries([...strings.matchAll(/^\$string\['multiinput_([^']+)'\] = '(.*)';$/gm)]
            .map(match => [match[1], match[2].replace(/\\'/g, "'")]));
        assert.equal(Object.keys(labels).length, 34);
        await page.evaluate(({downloadurl, labels}) => {
            window.M = {util: {get_string: (identifier, component) => {
                if (component !== 'mod_mmogame' || !identifier.startsWith('multiinput_') ||
                        !Object.hasOwn(labels, identifier.slice(11))) {
                    throw new Error('Unregistered language string ' + identifier);
                }
                return labels[identifier.slice(11)];
            }}};
            adapter.init(Object.keys(labels), {downloadurl, version: '1.4.0'});
        }, {downloadurl, labels});
        const toolbar = page.locator('.mmogame-multi-toolbar');
        assert.equal(await toolbar.count(), 1);
        assert.equal(await toolbar.locator('a').isVisible(), false);
        await toolbar.locator('summary').click();
        assert.equal(await toolbar.locator('a').getAttribute('href'),
            downloadurl);
        assert.equal(await toolbar.locator('a').isVisible(), true);
        const [download] = await Promise.all([page.waitForEvent('download'), toolbar.locator('a').click()]);
        assert.equal(download.suggestedFilename(), 'mmoGame_MultiInput_Windows_1.4.0.zip');
        assert.deepEqual(await fs.readFile(await download.path()), await fs.readFile(archive));
        assert.equal(await toolbar.locator('button').first().isVisible(), false);
        assert.equal(await toolbar.locator('p').textContent(), labels.notactivated);
        await page.locator('section').first().locator('button').click();
        assert.deepEqual(await page.evaluate(() => events), [['click', 0]], 'Ordinary input before extension activation');
        await page.evaluate(() => {
            events.length = 0;
            native({type: 'bridge', extensionVersion: '1.4.0'});
        });
        assert.equal(await toolbar.locator('p').textContent(), labels.checking);
        await page.evaluate(() => native({type: 'status', extensionVersion: '1.4.0', nativeVersion: '1.3.0'}));
        assert.equal(await toolbar.locator('p').textContent(), labels.updateavailable.replace('{extension}', '1.4.0')
            .replace('{native}', '1.3.0').replace('{version}', '1.4.0'));
        await page.evaluate(() => native({type: 'status', extensionVersion: '1.4.0', nativeVersion: '1.4.0'}));
        assert.equal(await toolbar.locator('p').textContent(), labels.verified.replace('{extension}', '1.4.0')
            .replace('{native}', '1.4.0'));
        await page.evaluate(() => native({type: 'status', extensionVersion: '1.4.0', nativeVersion: null}));
        assert.equal(await toolbar.locator('p').textContent(), labels.unknown.replace('{version}', '1.4.0'));
        await page.evaluate(() => native({type: 'bridge'}));
        assert.equal(await toolbar.locator('p').textContent(), labels.unknown.replace('{version}', '1.4.0'), 'Legacy bridge remains usable');
        assert.equal(await page.evaluate(() => controls.length), 0, 'Status must never start capture');
        await page.locator('.mmogame-multi-toolbar button').first().click();
        await page.evaluate(() => {
            native({type: 'ready'});
            const ids = [12, 9, 7, 3];
            for (const id of ids) {
                native({type:'mouse', device:id, dx:0, dy:0, button:1});
                native({type:'mouse', device:id, dx:0, dy:0, button:-1});
            }
            for (const id of ids) native({type:'key', device:id, key:'Enter', code:'Enter'});
        });
        assert.deepEqual(await page.evaluate(() => events), [], 'Calibration must not answer');
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 4);
        await page.evaluate(() => {
            // Different physical keyboards use identical number-row keys.
            for (const id of [3, 12, 9, 7]) native({type:'key', device:id, key:'1', code:'Digit1'});
            native({type:'key', device:7, key:'ArrowLeft', code:'ArrowLeft'});
            native({type:'key', device:99, key:'1', code:'Digit1'}); // Unassigned keyboard.
            native({type:'key', device:12, key:'invalid', code:'Digit1'});
            // Force mouse #1 towards its neighbor; the click must stay in seat 0.
            native({type:'mouse', device:12, dx:2000, dy:0, button:0});
            native({type:'mouse', device:12, dx:0, dy:0, button:1});
            native({type:'mouse', device:12, dx:0, dy:0, button:-1});
            native({type:'mouse', device:3, dx:0, dy:0, button:1});
            native({type:'mouse', device:3, dx:0, dy:0, button:-1});
        });
        assert.deepEqual(await page.evaluate(() => events), [
            ['click', 3], ['click', 0], ['click', 1], ['click', 2], ['key', 2], ['click', 0], ['click', 3]
        ]);
        // An ordinary trusted click on the real mouse must be swallowed during capture.
        await page.locator('section').nth(1).locator('button').click({force:true});
        assert.equal(await page.evaluate(() => events.length), 7);
        await page.evaluate(() => native({type:'disconnect'}));
        assert.equal(await page.locator('.mmogame-multi-cursor').count(), 0);
        await page.evaluate(() => native({type:'key', device:12, key:'1', code:'Digit1'}));
        assert.equal(await page.evaluate(() => events.length), 7);
        await page.locator('section').nth(1).locator('button').click({force:true});
        assert.equal(await page.evaluate(() => events.length), 8, 'Ordinary input restored');
        // A mice-only session reports why assignment is still waiting, then shows
        // each assigned cursor. Do not infer identity or assign from diagnostics.
        await page.evaluate(() => {events.length = 0; makePanels(2);});
        await toolbar.locator('select').selectOption('mice');
        await toolbar.locator('button').first().click();
        await page.evaluate(() => native({type:'ready'}));
        const diagnostic = toolbar.locator('.mmogame-multi-diagnostic');
        assert.equal(await diagnostic.isVisible(), true);
        assert.equal(await diagnostic.textContent(), labels.mousewaiting);
        const info = {type:'mouseinfo', packets:12, devices:0, presses:3, unidentified:12, absolute:4, errors:0};
        await page.evaluate(info => native(info), info);
        const diagnosticText = Object.keys(info).filter(key => key !== 'type')
            .reduce((text, key) => text.replace('{' + key + '}', String(info[key])), labels.mouseinfo);
        assert.equal(await diagnostic.textContent(), diagnosticText);
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 0, 'Unidentified reports must not assign');
        await page.evaluate(() => native({type:'disconnect'}));
        assert.equal(await diagnostic.isVisible(), true, 'Keep incomplete assignment diagnostics after release');
        assert.equal(await diagnostic.textContent(), diagnosticText);
        await toolbar.locator('button').first().click();
        await page.evaluate(() => native({type:'ready'}));
        assert.equal(await diagnostic.textContent(), labels.mousewaiting, 'Fresh assignment clears old diagnostics');
        await page.evaluate(() => native({type:'mouse', device:5, dx:0, dy:0, button:1}));
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 1);
        assert.equal(await toolbar.locator('span[role=status]').textContent(), labels.mouseassign.replace('{n}', '2'));
        await page.evaluate(() => {
            native({type:'mouse', device:5, dx:0, dy:0, button:-1});
            native({type:'mouse', device:8, dx:0, dy:0, button:1});
            native({type:'mouse', device:8, dx:0, dy:0, button:-1});
        });
        assert.equal(await diagnostic.isVisible(), false);
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 2);
        assert.deepEqual(await page.evaluate(() => events), [], 'Assignment clicks do not answer');
        await page.evaluate(() => {
            for (const id of [5,8]) {
                native({type:'mouse', device:id, dx:1, dy:1, button:1});
                native({type:'mouse', device:id, dx:0, dy:0, button:-1});
            }
            native({type:'key', device:5, key:'1', code:'Digit1'});
        });
        assert.deepEqual(await page.evaluate(() => events), [['click',0],['click',1]]);
        await page.evaluate(() => native({type:'disconnect'}));
        assert.equal(await diagnostic.isVisible(), false);
        assert.equal(await page.locator('.mmogame-multi-cursor').count(), 0);
        // Verify the user's working keyboard-only mode remains unchanged.
        await page.evaluate(() => {events.length = 0;});
        await toolbar.locator('select').selectOption('keyboards');
        await toolbar.locator('button').first().click();
        await page.evaluate(() => {
            native({type:'ready'});
            for (const id of [5,8]) native({type:'key', device:id, key:'Enter', code:'Enter'});
            for (const id of [5,8]) native({type:'key', device:id, key:'1', code:'Digit1'});
        });
        assert.equal(await diagnostic.isVisible(), false);
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 0);
        assert.deepEqual(await page.evaluate(() => events), [['click',0],['click',1]]);
        await page.evaluate(() => native({type:'disconnect'}));
        assert.deepEqual(await page.evaluate(() => controls.filter(x=>x.type==='start').slice(-2)), [
            {type:'start',mice:true,keyboards:false}, {type:'start',mice:false,keyboards:true}
        ]);
        // A precision touchpad is one opt-in merged anonymous source, not a
        // physical identity that can be guessed or allocated to multiple seats.
        await page.evaluate(() => {
            events.length = 0;
            makePanels(3);
            native({type:'bridge',extensionVersion:'1.4.0'});
            native({type:'status',extensionVersion:'1.4.0',nativeVersion:'1.4.0'});
        });
        await toolbar.locator('select').selectOption('mice');
        const touchpad = toolbar.locator('input[type=checkbox]');
        assert.equal(await touchpad.isVisible(), true);
        assert.equal(await touchpad.isChecked(), false, 'Anonymous input is opt-in');
        await toolbar.locator('button').first().click();
        await page.evaluate(() => {
            native({type:'ready',touchpad:false});
            native({type:'mouse',device:32,dx:0,dy:0,button:1});
        });
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 0, 'Anonymous input is ignored by default');
        await page.evaluate(() => native({type:'disconnect'}));
        await touchpad.check();
        await toolbar.locator('button').first().click();
        await page.evaluate(() => native({type:'ready',touchpad:false}));
        assert.equal(await page.locator('.mmogame-multi-cursor').count(), 0, 'Missing handshake fails closed');
        assert.equal(await toolbar.locator('span[role=status]').textContent(), labels.touchpadunsupported);
        await toolbar.locator('button').first().click();
        await page.evaluate(() => {
            native({type:'ready',touchpad:true});
            native({type:'mouseinfo',packets:12,devices:1,presses:2,unidentified:5,absolute:0,errors:0,touchpad:5});
            // USB mouse 1, then the touchpad.
            native({type:'mouse',device:5,dx:0,dy:0,button:1});
            native({type:'mouse',device:5,dx:0,dy:0,button:-1});
            native({type:'mouse',device:32,dx:0,dy:0,button:1});
            native({type:'mouse',device:32,dx:0,dy:0,button:-1});
            native({type:'mouse',device:32,dx:0,dy:0,button:1});
            native({type:'mouse',device:32,dx:0,dy:0,button:-1});
        });
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 2, 'The same unidentified source cannot assign again');
        assert.equal(await toolbar.locator('span[role=status]').textContent(), labels.mouseassign.replace('{n}', '3'));
        assert.ok((await diagnostic.textContent()).includes(labels.touchpadinfo.replace('{touchpad}', '5')));
        await page.evaluate(() => {
            native({type:'mouse',device:8,dx:0,dy:0,button:1});
            native({type:'mouse',device:8,dx:0,dy:0,button:-1});
        });
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 3);
        assert.deepEqual(await page.evaluate(() => events), [], 'Touchpad assignment does not answer');
        await page.evaluate(() => {
            for (const id of [5,32,8]) {
                native({type:'mouse',device:id,dx:1,dy:1,button:1});
                native({type:'mouse',device:id,dx:0,dy:0,button:-1});
            }
        });
        assert.deepEqual(await page.evaluate(() => events), [['click',0],['click',1],['click',2]]);
        assert.deepEqual(await page.evaluate(() => controls.filter(x=>x.type==='start').at(-1)), {
            type:'start',mice:true,keyboards:false,touchpad:true
        });
        await page.evaluate(() => native({type:'disconnect'}));
        await toolbar.locator('select').selectOption('keyboards');
        assert.equal(await touchpad.isVisible(), false, 'Keyboard-only mode has no touchpad option');
        // Save a complete two-seat mapping, including one merged touchpad and
        // physical keyboards, then reload it with changed native device indices.
        const restore = toolbar.locator('.mmogame-multi-restore');
        const status = toolbar.locator('span[role=status]');
        assert.equal(await restore.isVisible(), true);
        await page.evaluate(() => {events.length = 0; makePanels(2);});
        const startCount = await page.evaluate(() => controls.filter(x=>x.type==='start').length);
        await restore.click();
        assert.equal(await status.textContent(), labels.restorenone.replace('{n}', '2'));
        assert.equal(await page.evaluate(() => controls.filter(x=>x.type==='start').length), startCount);
        await toolbar.locator('select').selectOption('both');
        await touchpad.check();
        await toolbar.locator('button').first().click();
        const tokens = ['a','b','c','d'].map(x => x.repeat(64));
        await page.evaluate(tokens => {
            native({type:'ready',touchpad:true});
            for (const [device, token] of [[5,tokens[0]],[32,tokens[1]]]) {
                native({type:'mouse',device,token,dx:0,dy:0,button:1});
                native({type:'mouse',device,token,dx:0,dy:0,button:-1});
            }
            for (const [device, token] of [[7,tokens[2]],[8,tokens[3]]]) {
                native({type:'key',device,token,key:'Enter',code:'Enter'});
            }
        }, tokens);
        assert.ok((await status.textContent()).includes(labels.saved));
        const key = 'mod_mmogame.multiinput.assignment.v1::2';
        const record = await page.evaluate(key => JSON.parse(localStorage.getItem(key)), key);
        assert.deepEqual(record, {schema:1,count:2,mode:'both',touchpad:true,mice:tokens.slice(0,2),keys:tokens.slice(2)});
        assert.deepEqual(await page.evaluate(() => events), []);
        await page.keyboard.press('Escape');
        assert.equal(await page.locator('.mmogame-multi-cursor').count(), 0);
        assert.equal(await restore.isEnabled(), true);
        await toolbar.locator('select').selectOption('keyboards');
        await restore.click();
        assert.deepEqual(await page.evaluate(() => controls.filter(x=>x.type==='start').at(-1)),
            {type:'start',mice:true,keyboards:true,touchpad:true,restore:true});
        assert.equal(await toolbar.locator('select').inputValue(), 'both');
        assert.equal(await touchpad.isChecked(), true);
        const inventory = [
            {kind:'keyboard',device:12,token:tokens[3]}, {kind:'mouse',device:32,token:tokens[1]},
            {kind:'keyboard',device:21,token:tokens[2]}, {kind:'mouse',device:19,token:tokens[0]}
        ];
        await page.evaluate(inventory => native({type:'ready',touchpad:true,inventory}), inventory);
        assert.equal(await status.textContent(), labels.restored);
        assert.equal(await page.locator('.mmogame-multi-cursor:visible').count(), 2);
        await page.evaluate(tokens => {
            native({type:'key',device:21,token:tokens[3],key:'1',code:'Digit1'}); // Wrong source.
            native({type:'key',device:7,token:tokens[2],key:'1',code:'Digit1'}); // Old index.
            for (const [device,token] of [[12,tokens[3]],[21,tokens[2]]]) {
                native({type:'key',device,token,key:'1',code:'Digit1'});
            }
            for (const [device,token] of [[19,tokens[0]],[32,tokens[1]]]) {
                native({type:'mouse',device,token,dx:0,dy:0,button:1});
                native({type:'mouse',device,token,dx:0,dy:0,button:-1});
            }
        }, tokens);
        assert.deepEqual(await page.evaluate(() => events), [['click',1],['click',0],['click',0],['click',1]]);
        await page.keyboard.press('Escape');
        // Missing and ambiguous sources must not silently swap seats or erase the saved layout.
        for (const badInventory of [inventory.slice(0,3), [...inventory,{...inventory[3],device:20}]]) {
            await restore.click();
            await page.evaluate(inventory => native({type:'ready',touchpad:true,inventory}), badInventory);
            assert.equal(await status.textContent(), labels.restoremissing);
            assert.equal(await page.locator('.mmogame-multi-cursor').count(), 0);
            assert.deepEqual(await page.evaluate(key => JSON.parse(localStorage.getItem(key)), key), record);
        }
        await toolbar.locator('button').first().click();
        await page.evaluate(tokens => {
            native({type:'ready',touchpad:true});
            native({type:'mouse',device:5,token:tokens[3],dx:0,dy:0,button:1});
        }, tokens);
        await page.keyboard.press('Escape');
        assert.deepEqual(await page.evaluate(key => JSON.parse(localStorage.getItem(key)), key), record);
        // Seat-count isolation and version gating.
        await page.evaluate(() => makePanels(3));
        await restore.click();
        assert.equal(await status.textContent(), labels.restorenone.replace('{n}', '3'));
        await page.evaluate(() => native({type:'status',extensionVersion:'1.4.0',nativeVersion:'1.3.0'}));
        await restore.click();
        assert.equal(await status.textContent(), labels.restoreunsupported);
        await page.evaluate(() => native({type:'status',extensionVersion:'1.4.0',nativeVersion:'1.4.0'}));
        const previousStartCount = await page.evaluate(() => controls.filter(x=>x.type==='start').length);
        // Duplicate slot markers must never establish a station.
        await page.evaluate(() => document.querySelectorAll('section')[1].dataset.mmogameMultiSeat = '0');
        await page.locator('.mmogame-multi-toolbar button').first().click();
        assert.equal(await page.evaluate(() => controls.filter(x=>x.type==='start').length), previousStartCount);
        await page.reload();
        assert.deepEqual(await page.evaluate(key => JSON.parse(localStorage.getItem(key)), key), record);
        assert.deepEqual(errors, []);
        console.log('PASS ' + format + ' ' + language + ': download, status, legacy bridge, ordinary input, four mice/keyboards, same digit, isolation, calibration, invalid events, disconnect, mouse-only diagnostics, keyboard-only, opt-in touchpad, saved mapping, Esc, renumbered devices, missing/ambiguous inventory, persistence, duplicate seat');
    } finally {
        await page.close();
    }
}

(async () => {
    const archive = await fs.readFile(path.join(root, 'assets', 'multiinput', 'mmoGame_MultiInput_Windows_1.4.0.zip'));
    const server = http.createServer((req, res) => {
        if (req.url === '/mod/mmogame/assets/multiinput/mmoGame_MultiInput_Windows_1.4.0.zip') {
            res.writeHead(200, {
                'Content-Type': 'application/zip',
                'Content-Length': archive.length
            });
            res.end(archive);
        } else {
            res.writeHead(200, {'Content-Type': 'text/html'});
            res.end('<html><body></body></html>');
        }
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = 'http://127.0.0.1:' + server.address().port;
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_PATH || undefined,
        headless: true, args: ['--no-sandbox']});
    try {
        for (const format of ['src', 'build']) {
            for (const language of ['en', 'el']) await run(browser, format, origin, language);
        }
    } finally {
        await browser.close();
        server.close();
    }
})().catch(error => {console.error(error);process.exit(1);});
