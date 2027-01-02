// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Shared PWN client for independent, asynchronous, competitive and cooperative play.
 *
 * @module mmogametype_pwn/mmogametypepwnsplit
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_mmogame/mmogamesplit', 'core/ajax'], function(Split, Ajax) {
    const t = key => M.util.get_string(key, 'mmogametype_pwn');
    const ns = 'http://www.w3.org/2000/svg';
    const modes = {"aduel": "ADuel", "alone": "Alone", "classchallenge": "ClassChallenge", "cooperative": "Cooperative", "majority": "Majority", "marathon": "Marathon", "puzzle": "Puzzle", "split": "Split", "splitcoop": "SplitCoop", "splitrace": "SplitRace", "splitrelay": "SplitRelay", "splitsurvival": "SplitSurvival", "splitteamrace": "SplitTeamRace", "sprint": "Sprint", "step": "Step", "unanimity": "Unanimity"};
    const accents = ['#006f68', '#6943ab', '#ac4230', '#235ba6', '#a03468', '#576c20', '#90510c', '#146078', '#475569'];
    const label = i => t('player') + ' ' + (i + 1);
    const avatarUrl = path => M.cfg.wwwroot + '/mod/mmogame/assets/avatars/' + path;

    // Translation text never enter the HTML parser.
    const add = (parent, tag, css, text) => {
        const el = document.createElement(tag);
        el.className = css;
        if (text !== undefined) {
            el.textContent = text;
        }
        parent.append(el);
        return el;
    };
    const button = (parent, css, text, callback) => {
        const el = add(parent, 'button', css, text);
        el.type = 'button';
        el.addEventListener('click', callback);
        return el;
    };
    const icon = (parent, path) => {
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'pwn-icon');
        const line = document.createElementNS(ns, 'path');
        line.setAttribute('d', path);
        svg.append(line);
        parent.prepend(svg);
    };
    const avatar = (parent, path) => {
        const img = add(parent, 'img', 'pwn-avatar');
        img.alt = '';
        img.src = avatarUrl(path);
        return img;
    };
    const colours = raw => raw.split(',').map(Number).filter(n => n >= 0 && n <= 0xffffff)
        .map(n => '#' + n.toString(16).padStart(6, '0'));
    return class PWNSplit extends Split {
        /** Parent gate handles the browser GUID and Moodle identity exactly as in QuizSplit. */
        async gateOpen(id, pin, kind, user, params) {
            this.mode = this.constructor.rules || 'split';
            this.settings = {sum: 9, height: 10, ...JSON.parse(params || '{}')};
            this.maxSeats = this.maxSeats || (this.mode === 'split' ? 9 : this.settings.seats || 1);
            this.voting = ['majority', 'unanimity'].includes(this.mode);
            this.tables = new Map();
            this.countAll = this.maxSeats === 1 ? 1 : (this.settings.seats || (this.mode === 'splitteamrace' ? 4 : 2));
            this.queue = Promise.resolve();
            this.pads = [];
            this.padSeats = new Map();
            this.root = add(this.body, 'main', 'pwn-app');
            this.body.classList.add('pwn-active');
            this.root.dataset.mode = this.mode;
            this.root.dataset.layout = this.settings.layout || 0;
            const header = add(this.root, 'header', 'pwn-header');
            const brand = add(header, 'div', 'pwn-brand');
            const mark = add(brand, 'span', 'pwn-mark');
            icon(mark, 'M2 7H12M7 2V12M12 15H22M12 20H22');
            add(brand, 'strong', '', 'PWN');
            add(brand, 'span', 'pwn-split', modes[this.mode]);
            add(header, 'span', 'pwn-instruction', t('how') + ' ' + this.settings.sum);
            const help = button(header, 'pwn-help', t('help'), () => this.help.showModal());
            icon(help, 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM9 9a3 3 0 1 1 4.5 2.6Q12 12.4 12 14M12 17v.1');
            this.stage = add(this.root, 'div', 'pwn-stage');
            this.help = add(this.root, 'dialog', 'pwn-dialog');
            this.help.setAttribute('aria-label', t('help'));
            this.help.addEventListener('close', () => {
                if (this.phase === 'playing') {
                    const selector = '.pwn-drop:enabled, .pwn-next';
                    const active = this.stage.querySelector(selector);
                    active?.focus({preventScroll: true});
                }
            });
            add(this.help, 'h2', '', t('help'));
            add(this.help, 'p', 'pwn-rule', t('intro_' + this.mode));
            for (const key of ['rules', 'keys', 'pads']) {
                add(this.help, 'p', '', t(key));
            }
            button(this.help, 'pwn-primary', t('close'), () => this.help.close());
            this.example(this.help);
            this.notice('loading');
            document.addEventListener('keydown', event => this.keyDown(event));
            this.frame(performance.now());
            try {
                await super.gateOpen(id, pin, kind, user);
            } catch {
                this.failed();
            }
        }

        /** Render station status without retaining live controls from a previous period. */
        notice(key) {
            this.phase = key;
            this.stage.replaceChildren();
            const box = add(this.stage, 'section', 'pwn-notice');
            add(box, 'h2', '', t(key)).setAttribute('role', 'status');
            return box;
        }

        failed() {
            clearTimeout(this.timer);
            const box = this.notice('failed');
            button(box, 'pwn-primary', t('retry'), () => window.location.reload());
        }

        /** Use the public AJAX endpoint only for PIN admission. */
        request(methodname, args) {
            return Ajax.call([{methodname, args}], true, this.kinduser !== 'guid', false, 20000)[0];
        }

        async gateSendStartSessions() {
            this.notice('loading');
            try {
                const info = await this.request('mod_mmogame_start_sessions', {
                    mmogameid: this.mmogameid, kinduser: this.kinduser, user: String(this.user), pin: this.pin,
                    countsplit: this.countAll, countpalettes: this.gateChoiceCapacity(true).palettes,
                    countavatars: this.gateChoiceCapacity(true).avatars,
                });
                if (info.sessionkeys.length !== this.countAll) {
                    throw new Error('sessions');
                }
                this.keys = info.sessionkeys.join(',');
                this.players = [];
                let offset = 0;
                info.numavatars.forEach((count, i) => {
                    const paths = info.avatars.slice(offset, offset + count);
                    const ids = info.avatarids.slice(offset, offset + count);
                    offset += count;
                    this.players.push({i, paths, ids, choice: 0, accent: accents[i], cursor: 0});
                });
                this.colours = info.colorpalettes.map(colours).filter(set => set.length);
                this.lobby();
            } catch {
                this.failed();
            }
        }

        panels(parent) {
            const panels = add(parent, 'div', 'pwn-panels');
            panels.dataset.seats = this.countAll;
            if (this.phase === 'playing' && this.countAll >= 5) {
                panels.classList.add('pwn-many');
            }
            return panels;
        }

        lobby() {
            this.phase = 'lobby';
            this.stage.replaceChildren();
            const intro = add(this.stage, 'div', 'pwn-intro');
            add(intro, 'h1', '', t('choose'));
            add(intro, 'div', 'pwn-explain', t('intro_' + this.mode));
            this.example(intro);
            const group = add(intro, 'div', 'pwn-count');
            add(group, 'span', '', t('players'));
            if (this.mode !== 'split') {
                add(group, 'b', '', this.countAll);
                group.classList.add('pwn-fixed');
            }
            for (let n = 1; this.mode === 'split' && n <= this.maxSeats; n++) {
                const pick = button(group, '', n, () => {
                    if (n !== this.countAll) {
                        this.countAll = n;
                        this.root.scrollTop = 0;
                        this.gateSendStartSessions();
                    }
                });
                pick.setAttribute('aria-pressed', n === this.countAll);
            }
            const panels = this.panels(this.stage);
            this.players.forEach(p => {
                const card = add(panels, 'section', 'pwn-card pwn-picker');
                card.style.setProperty('--accent', p.accent);
                add(card, 'h2', '', label(p.i) + (this.mode === 'splitteamrace' ? ' · ' + this.teamName(p.i % 2) : ''));
                const choices = add(card, 'div', 'pwn-choices');
                p.buttons = p.paths.map((path, index) => {
                    const b = button(choices, '', '', () => this.pick(p, index));
                    b.setAttribute('aria-label', label(p.i) + ' · ' + (index + 1));
                    avatar(b, path);
                    return b;
                });
                this.pick(p, 0);
                if (this.colours.length) {
                    const bar = add(card, 'div', 'pwn-palettes');
                    add(bar, 'span', '', t('palette'));
                    const sets = [[accents[p.i]], ...this.colours];
                    sets.forEach((set, index) => {
                        const b = button(bar, '', '', () => {
                            // Darken bright palette swatches for white text and focus rings.
                            const value = 'color-mix(in srgb, ' + set[0] + ' 60%, #102139)';
                            p.accent = index ? value : accents[p.i];
                            card.style.setProperty('--accent', p.accent);
                            bar.querySelector('[aria-pressed="true"]').setAttribute('aria-pressed', false);
                            b.setAttribute('aria-pressed', true);
                        });
                        b.setAttribute('aria-label', t('palette') + ' ' + (index + 1));
                        b.setAttribute('aria-pressed', index === 0);
                        set.slice(0, 4).forEach(color => {
                            add(b, 'span', '').style.backgroundColor = color;
                        });
                    });
                }
            });
            button(this.stage, 'pwn-primary pwn-start', t('start') + '  →', () => this.start());
        }

        pick(p, index) {
            p.choice = index;
            p.buttons.forEach((el, i) => el.setAttribute('aria-pressed', i === index));
        }

        start() {
            if (this.phase !== 'lobby') {
                return;
            }
            this.root.scrollTop = 0;
            this.notice('loading');
            this.transmit('open');
        }

        /** Serialize station writes and retain each original key and revision while it waits. */
        transmit(action, p, data = {}) {
            const args = {action, sessionkeys: this.keys, ...data};
            if (p) {
                if (p.pending || this.phase !== 'playing') {
                    return;
                }
                Object.assign(args, {seat: p.i, attemptkey: p.board.key, revision: p.board.revision});
                p.pending = true;
                p.panel?.setAttribute('aria-busy', 'true');
            } else if (action === 'open' && this.players.every(person => person.ids.length)) {
                args.avatarids = this.players.map(person => person.ids[person.choice]).join(',');
            }
            clearTimeout(this.timer);
            const job = this.queue.then(async() => {
                if (this.phase === 'failed' || (p && (this.phase !== 'playing' || p.board.key !== args.attemptkey ||
                        p.board.revision !== args.revision))) {
                    if (p) {
                        p.pending = false;
                        p.panel?.removeAttribute('aria-busy');
                    }
                    return;
                }
                const res = JSON.parse(await this.request('mmogametype_pwn_play', args));
                if (p) {
                    p.pending = false;
                }
                this.receive(res, action);
            }).catch(() => this.failed());
            this.queue = job;
            job.then(() => {
                if (this.queue === job && this.phase !== 'failed') {
                    this.timer = setTimeout(() => this.transmit('sync'), 4000);
                }
            });
        }

        teamName(index) {
            return t(index === 0 ? 'teama' : 'teamb');
        }

        /** A worked example stays valid for any teacher-selected sum. */
        example(parent) {
            const row = add(parent, 'div', 'pwn-example');
            const total = this.settings.sum;
            const ns = [Math.floor(total / 4), Math.floor(total / 3)];
            ns.push(total - ns[0] - ns[1]);
            ns.forEach((n, idx) => {
                if (idx) {
                    add(row, 'span', '', '+');
                }
                add(row, 'b', 'pwn-colour', n).dataset.n = n;
            });
            add(row, 'span', '', '= ' + total);
            add(row, 'strong', '', '+3 ' + t('score').toLowerCase());
        }

        /** A station can contain independent rounds or one round with several boards. */
        receive(res, action) {
            const changed = res.period !== this.period;
            this.period = res.period;
            this.grades = res.grades;
            this.ranks = res.ranks;
            if (res.state !== 1) {
                this.tables.clear();
                this.players.forEach(p => {
                    p.task = null;
                    p.pending = false;
                });
                const box = this.notice(res.state === 2 ? 'results' : 'wait');
                this.players.forEach(p => this.summary(box, p));
                this.duelbox = add(box, 'div', 'pwn-duel');
            } else if (action !== 'open' && (changed || this.phase !== 'playing')) {
                this.notice('loading');
                this.transmit('open');
                return;
            } else if (action !== 'sync') {
                if (action === 'open') {
                    this.tables.clear();
                    this.phase = 'playing';
                    this.stage.replaceChildren();
                    this.duelbox = add(this.stage, 'div', 'pwn-duel');
                    this.grid = add(this.stage, 'div', 'pwn-grid');
                    const count = res.tables.reduce((n, tab) => n + tab.wells.length, 0);
                    const cols = this.settings.layout || (count === 9 ? 3 : count > 4 ? Math.ceil(count / 2) : count);
                    this.grid.style.setProperty('--across', Math.min(cols, count));
                    this.grid.style.setProperty('--lines', Math.ceil(count / cols));
                    this.grid.dataset.count = count;
                    this.grid.classList.toggle('pwn-dense', count > 4 || count > cols);
                }
                for (const table of res.tables) {
                    this.install(table, res.feedback, action === 'open');
                }
            }
            if (res.duel) {
                const d = res.duel;
                const line = [];
                if (d.outcome) {
                    line.push(t('duellast') + ' #' + d.number + ' · ' + d.mine + ' – ' + d.rival +
                        ' · ' + t(d.outcome === 'lost' ? 'defeat' : d.outcome));
                }
                if (d.status) {
                    line.push(t(d.status));
                }
                this.duelbox.textContent = line.join('  /  ');
            }
            this.players.forEach(p => {
                if (p.totals) {
                    p.totals.textContent = this.totalText(p);
                }
            });
        }

        totalText(p) {
            return t('periodpoints') + ' ' + (this.grades[p.i] || 0) +
                (this.ranks[p.i] ? '  ·  ' + t('rank') + ' ' + this.ranks[p.i] : '');
        }

        summary(parent, p) {
            const row = add(parent, 'div', 'pwn-scoreline');
            avatar(row, p.paths[p.choice]);
            add(row, 'b', '', label(p.i));
            p.totals = add(row, 'span', '', this.totalText(p));
        }

        /** Keep the other players' positions and fall timers when a single proposal is acknowledged. */
        install(table, feedback, fresh) {
            const previous = this.tables.get(table.leader);
            table.nodes = previous?.nodes || table.wells.map(() => add(this.grid, 'section', 'pwn-panel'));
            if (!previous && this.mode === 'split') {
                table.nodes.forEach(node => node.addEventListener('mmogame-multi-key', event => {
                    if (node.onmmogamemultikey) {
                        node.onmmogamemultikey(event);
                    }
                }));
            }
            this.tables.set(table.leader, table);
            for (const user of table.users) {
                const p = this.players[user.seat];
                const task = table.tasks.find(a => a.seat === p.i);
                const same = !fresh && p.board?.key === user.key && p.board.revision === user.revision;
                if (!same) {
                    p.elapsed = 0;
                    p.cursor = task ? Math.max(task.left, Math.min(task.right, task.number)) : 0;
                    p.pending = false;
                }
                p.table = table;
                p.task = task;
                p.board = user;
                p.sprite = null;
                p.clock = null;
                p.totals = null;
            }
            table.wells.forEach((well, index) => this.render(table, well, index, feedback));
        }

        render(table, well, idx, feedback) {
            const panel = table.nodes[idx];
            const active = table.tasks.filter(a => a.index === idx).map(a => this.players[a.seat]);
            const main = active[0] || this.players[well.members[0]];
            const teams = this.mode === 'splitteamrace';
            const race = ['splitrace', 'splitsurvival', 'splitteamrace'].includes(this.mode);
            const playing = !well.lost && !table.end;
            const hadFocus = panel.contains(document.activeElement);
            panel.replaceChildren();
            well.members.forEach(seat => {
                this.players[seat].panel = panel;
            });
            if (this.mode === 'split' && well.members.length === 1) {
                panel.dataset.mmogameMultiSeat = String(well.members[0]);
                panel.onmmogamemultikey = event => this.keyDown(event, well.members[0]);
            }
            panel.setAttribute('aria-busy', active.some(p => p.pending));
            panel.style.setProperty('--accent', main.accent);
            panel.style.setProperty('--rows', this.settings.height + 2);
            const top = add(panel, 'div', 'pwn-top');
            avatar(top, main.paths[main.choice]);
            const who = add(top, 'div', 'pwn-who');
            const title = teams ? this.teamName(idx) : well.members.length > 1 && this.mode !== 'splitrelay' ?
                t('players') + ' × ' + well.members.length : label(main.i);
            add(who, 'h2', '', title);
            const turn = well.lost ? well.steps : table.turn + (table.end ? 0 : 1);
            add(who, 'span', '', t('turn') + ' ' + turn + (table.limit ? ' / ' + table.limit : ''));
            const score = add(top, 'div', 'pwn-badge');
            add(score, 'span', '', t('score'));
            add(score, 'strong', '', well.score);
            const content = add(panel, 'div', 'pwn-content');
            const field = add(content, 'div', 'pwn-field');
            const sky = add(field, 'div', 'pwn-well');
            const lanes = [];
            const nums = add(field, 'div', 'pwn-numbers');
            well.cols.forEach((col, i) => {
                const click = () => {
                    const p = active.find(p => this.available(p) && p.task.left <= i + 1 && p.task.right >= i + 1);
                    if (p && !this.voting) {
                        this.aim(p, i + 1);
                    }
                };
                const lane = button(sky, 'pwn-lane', '', click);
                lanes.push(lane);
                lane.setAttribute('aria-label', t('column') + ' ' + (i + 1) + ' · ' + (col.join(', ') || '–'));
                lane.disabled = !playing || this.voting;
                const num = button(nums, '', i + 1, click);
                num.tabIndex = -1;
                num.disabled = lane.disabled;
                col.forEach((n, j) => {
                    const tile = this.tile(lane, n, 'pwn-fixed');
                    tile.style.bottom = 100 * j / (this.settings.height + 2) + '%';
                });
            });
            add(sky, 'div', 'pwn-line').title = t('danger');
            const rail = add(content, 'div', 'pwn-rail');
            const target = add(rail, 'div', 'pwn-facts');
            this.fact(target, t('target'), this.settings.sum);
            if (table.goal) {
                const shared = this.mode === 'cooperative';
                const total = shared ? table.wells.reduce((s, w) => s + w.score, 0) : well.score;
                this.fact(target, t(shared ? 'total' : 'pointsgoal'), total + '/' + table.goal);
            } else if (race) {
                this.fact(target, t('rank'), well.rank);
            } else {
                this.fact(target, t('round'), table.round);
            }
            if (active[0]?.task.next && this.mode !== 'splitcoop') {
                this.fact(target, t('next'), active[0].task.next);
            }
            if (table.best) {
                add(rail, 'strong', 'pwn-best', t('bestturns') + ' ' + table.best);
            }
            const result = add(rail, 'div', 'pwn-feedback');
            result.setAttribute('role', 'status');
            if (feedback === 'revote' || feedback === 'stale') {
                add(result, 'span', '', t(feedback));
            } else {
                well.last.filter(m => m.cleared.length).forEach(m => {
                    add(result, 'strong', 'pwn-gain', m.cleared.join(' + ') + ' = ' + this.settings.sum + '  ·  +' + m.cleared.length);
                });
            }
            if (Object.keys(table.votes).length) {
                const tally = Object.entries(table.votes).map(([col, n]) => col + ' × ' + n);
                add(result, 'span', '', t('tally') + ' · ' + tally.join(', '));
            }
            if (playing) {
                if (this.voting) {
                    const common = this.tile(sky, main.task.number, 'pwn-common');
                    common.style.left = 100 * (main.task.number - 1) / 9 + '%';
                }
                const controllers = add(rail, 'div', 'pwn-controllers');
                if (active.length > 4) {
                    controllers.classList.add('pwn-multivote');
                }
                active.forEach(p => this.controller(controllers, p, sky, lanes, well));
                if (this.mode === 'step') {
                    button(rail, 'pwn-hint', t('hint'), () => {
                        let found = false;
                        well.cols.forEach((col, i) => {
                            let sum = main.task.number;
                            for (let j = col.length - 1; j >= 0 && sum < this.settings.sum; j--) {
                                sum += col[j];
                            }
                            const good = col.length < this.settings.height && sum === this.settings.sum;
                            lanes[i].classList.toggle('pwn-good', good);
                            found ||= good;
                        });
                        result.textContent = t(found ? 'hintcols' : 'nohint');
                    });
                }
            } else {
                const finish = add(rail, 'div', 'pwn-end');
                add(finish, 'h3', '', t(table.end || 'lost'));
                if (race && table.end) {
                    const tied = table.wells.filter(w => w.rank === 1).length > 1;
                    add(finish, 'b', '', well.rank === 1 ? t(tied ? 'draw' : 'winner') : t('rank') + ' ' + well.rank);
                }
                if (table.end && this.mode === 'classchallenge') {
                    add(finish, 'p', '', t('complete'));
                } else if (table.end && idx === 0) {
                    button(finish, 'pwn-primary pwn-next', t('again'), () => this.transmit('next', this.players[table.leader]));
                }
            }
            if (well.members.length === 1) {
                main.totals = add(rail, 'div', 'pwn-totals', this.totalText(main));
            } else if (!playing) {
                well.members.forEach(i => this.summary(rail, this.players[i]));
            } else if (teams || this.mode === 'splitrelay') {
                const order = well.members.map(i => i === main.i ? '[' + (i + 1) + ']' : i + 1);
                add(rail, 'div', 'pwn-totals', t('players') + '  ' + order.join(' → '));
            }
            if (playing && this.grid.dataset.count === '1' && active.length === 1 && !teams) {
                const guide = add(rail, 'aside', 'pwn-guide');
                add(guide, 'strong', '', t('how') + ' ' + this.settings.sum);
                add(guide, 'p', '', t('intro_' + this.mode));
                this.example(guide);
                if (table.speed) {
                    const bar = add(guide, 'div', 'pwn-clock');
                    main.clock = add(bar, 'span', '');
                }
            }
            if (hadFocus) {
                panel.querySelector('.pwn-drop:enabled, .pwn-next')?.focus({preventScroll: true});
            }
        }

        fact(el, label, value) {
            const block = add(el, 'div', '');
            add(block, 'span', '', label);
            add(block, 'b', '', value);
        }

        tile(el, number, css) {
            const tile = add(el, 'span', 'pwn-tile pwn-colour ' + css, number);
            tile.dataset.n = number;
            tile.setAttribute('aria-hidden', 'true');
            return tile;
        }

        controller(parent, p, sky, lanes, well) {
            const {number, left, right, locked, next} = p.task;
            const control = add(parent, 'div', 'pwn-control');
            control.style.setProperty('--accent', p.accent);
            const line = add(control, 'div', 'pwn-piece');
            if (well.members.length > 1) {
                avatar(line, p.paths[p.choice]);
                add(line, 'strong', '', label(p.i));
            } else {
                add(line, 'span', '', t('move'));
            }
            add(line, 'b', 'pwn-colour', number).dataset.n = number;
            if (this.mode === 'splitcoop') {
                add(line, 'span', '', left + '–' + right + (next ? ' · ' + t('next') + ' ' + next : ''));
            }
            if (locked || p.pending) {
                add(control, 'div', 'pwn-locked', t(this.voting ? 'voted' : 'waitothers'));
                return;
            }
            const row = add(control, 'div', 'pwn-actions');
            const arrow = (offset, key, glyph) => {
                const btn = button(row, 'pwn-direction', glyph, () => this.aim(p, p.cursor + offset));
                btn.setAttribute('aria-label', label(p.i) + ' · ' + t(key));
            };
            arrow(-1, 'left', '←');
            p.drop = button(row, 'pwn-drop', '', () => this.drop(p));
            p.drop.setAttribute('aria-label', label(p.i) + ' · ' + t(this.voting ? 'vote' : 'drop'));
            arrow(1, 'right', '→');
            if (!this.voting) {
                p.lanes = lanes;
                p.ghost = this.tile(sky, number, 'pwn-ghost');
                p.sprite = this.tile(sky, number, 'pwn-moving');
                if (this.mode === 'splitcoop') {
                    for (let i = left; i <= right; i++) {
                        lanes[i - 1].style.setProperty('--zone', p.accent);
                        lanes[i - 1].classList.add('pwn-zone');
                    }
                }
            }
            this.aim(p, p.cursor);
        }

        available(p) {
            return this.phase === 'playing' && !this.help.open && p?.task && !p.task.locked && !p.pending;
        }

        /** A horizontal move may not pass through an occupied stack. */
        aim(p, col) {
            if (!p?.task || p.task.locked || p.pending || col < p.task.left || col > p.task.right) {
                return;
            }
            const dir = Math.sign(col - p.cursor);
            const stacks = p.table.wells[p.task.index].cols;
            if (p.sprite) {
                for (let i = p.cursor; i !== col; i += dir) {
                    if (this.depth(p) > this.settings.height + 1 - stacks[i + dir - 1].length) {
                        return;
                    }
                }
                p.lanes[p.cursor - 1].classList.remove('pwn-aim');
                p.lanes[col - 1].classList.add('pwn-aim');
                const left = 100 * (col - 1) / 9 + '%';
                p.sprite.style.left = left;
                p.ghost.style.left = left;
                p.ghost.style.bottom = 100 * stacks[col - 1].length / (this.settings.height + 2) + '%';
            }
            p.cursor = col;
            p.drop.textContent = this.voting ? t('vote') + '  ' + col : '↓  ' + t('drop') + '  ' + col;
        }

        depth(p) {
            return p.table.speed ? p.elapsed * (this.settings.height + 1) / p.table.speed : 0;
        }

        drop(p) {
            if (this.available(p)) {
                p.drop.disabled = true;
                this.transmit('drop', p, {column: p.cursor});
            }
        }

        /** One clock per moving piece, even if a different board is awaiting an AJAX reply. */
        frame(now) {
            if (!this.root.isConnected) {
                clearTimeout(this.timer);
                return;
            }
            const dt = Math.min(120, Math.max(0, now - (this.lastTime || now)));
            this.lastTime = now;
            if (!document.hidden && !this.help.open) {
                this.watchPads(now);
                if (this.phase === 'playing') {
                    for (const p of this.players) {
                        if (this.available(p) && p.sprite && p.table.speed) {
                            p.elapsed += dt;
                            const depth = this.depth(p);
                            const stack = p.table.wells[p.task.index].cols[p.cursor - 1];
                            const bottom = this.settings.height + 1 - stack.length;
                            p.sprite.style.transform = 'translateY(' + 100 * Math.min(depth, bottom) + '%)';
                            if (p.clock) {
                                p.clock.style.transform = 'scaleX(' + Math.max(0, 1 - depth / bottom) + ')';
                            }
                            if (depth >= bottom) {
                                this.drop(p);
                            }
                        }
                    }
                }
            }
            window.requestAnimationFrame(time => this.frame(time));
        }
        keyDown(e, assignedSeat = null) {
            if (e.ctrlKey || e.metaKey || e.altKey || this.help.open || !this.players || e.target.tagName === 'SELECT') {
                return;
            }
            if (e.code === 'Enter' && this.phase === 'lobby' && e.target.tagName !== 'BUTTON') {
                this.start();
                return;
            }
            const code = e.code;
            const key = {KeyA: -1, KeyD: 1, KeyS: 0, ArrowLeft: -1, ArrowRight: 1, ArrowDown: 0, NumpadEnter: 0};
            const digit = /^(Digit|Numpad)[1-9]$/.test(code);
            if (!(code in key) && !digit) {
                return;
            }
            e.preventDefault();
            const side = Number(code.startsWith('Arrow') || code.startsWith('Numpad'));
            let p = this.players[assignedSeat ?? (this.players.length === 1 ? 0 : side)];
            if (this.phase === 'playing' && ['splitrelay', 'splitteamrace'].includes(this.mode)) {
                p = this.players.find(person => person.task && (this.mode === 'splitrelay' || person.task.index === side));
            }
            if (this.phase === 'lobby' && p?.buttons.length) {
                const pos = digit ? Number(code.slice(-1)) - 1 : p.choice + key[code];
                this.pick(p, (pos + p.buttons.length) % p.buttons.length);
            } else if (this.available(p)) {
                if (digit || key[code]) {
                    this.aim(p, digit ? Number(code.slice(-1)) : p.cursor + key[code]);
                } else if (!e.repeat) {
                    this.drop(p);
                }
            }
        }

        /** Stable controller assignment. A release is required before a second drop. */
        watchPads(now) {
            if (!navigator.getGamepads || !this.players) {
                return;
            }
            let pads;
            try {
                pads = Array.from(navigator.getGamepads()).filter(Boolean);
            } catch {
                return;
            }
            const count = this.settings.dual && this.countAll > 1 ? 2 : 1;
            this.padSeats.forEach((seat, index) => {
                if (!pads.some(pad => pad.index === index)) {
                    this.padSeats.delete(index);
                    this.pads[seat * count] = null;
                    if (count === 2) {
                        this.pads[seat * count + 1] = null;
                    }
                }
            });
            for (const pad of pads) {
                if (!this.padSeats.has(pad.index)) {
                    const used = new Set(this.padSeats.values());
                    let available = 0;
                    while (used.has(available)) {
                        available++;
                    }
                    this.padSeats.set(pad.index, available);
                }
                const pressed = n => Boolean(pad.buttons[n]?.pressed);
                for (let side = 0; side < count; side++) {
                    const i = count * this.padSeats.get(pad.index) + side;
                    const p = this.players[i];
                    if (!p) {
                        continue;
                    }
                    const axis = pad.axes[side * 2];
                    const left = axis < -.58 || (!side && pressed(14));
                    const right = axis > .58 || (!side && pressed(15));
                    const drop = pad.axes[side * 2 + 1] > .62 || (!side && (pressed(0) || pressed(13))) ||
                        (count === 2 && pressed(4 + side));
                    const cmd = pressed(9) ? 3 : drop ? 2 : Number(right) - Number(left);
                    const last = this.pads[i];
                    if (!cmd) {
                        this.pads[i] = null;
                    } else if (cmd !== last?.cmd || (cmd < 2 && now >= last.until)) {
                        this.pads[i] = {cmd, until: now + (cmd === last?.cmd ? 140 : 310)};
                        if (cmd === 3 && this.phase === 'lobby') {
                            this.start();
                        } else if (cmd === 3 && p.table?.end && this.mode !== 'classchallenge') {
                            this.transmit('next', this.players[p.table.leader]);
                        } else if (this.phase === 'lobby' && p.buttons.length && cmd < 2) {
                            this.pick(p, (p.choice + cmd + p.buttons.length) % p.buttons.length);
                        } else if (this.available(p)) {
                            if (cmd === 2) {
                                this.drop(p);
                            } else if (cmd < 2) {
                                this.aim(p, p.cursor + cmd);
                            }
                        }
                    }
                }
            }
        }
    };
});
