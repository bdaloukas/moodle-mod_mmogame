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
 * Shared Snakes client for independent, asynchronous, competitive and cooperative play.
 *
 * @module mmogametype_snakes/mmogametypesnakessplit
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_mmogame/mmogamesplit', 'core/ajax', 'mmogametype_snakes/board'], function(Split, Ajax, Board) {
    const t = key => M.util.get_string(key, 'mmogametype_snakes');
    const ns = 'http://www.w3.org/2000/svg';
    const modes = {split: 'Split', alone: 'Alone', aduel: 'ADuel', splitrace: 'SplitRace',
        cooperative: 'Cooperative', splitrelay: 'SplitRelay', splitteamrace: 'SplitTeamRace'};
    const accents = ['#006f68', '#6943ab', '#ac4230', '#235ba6', '#a03468', '#576c20', '#90510c', '#146078', '#475569'];
    const label = i => t('player') + ' ' + (i + 1);
    const avatarUrl = path => M.cfg.wwwroot + '/mod/mmogame/assets/avatars/' + path;

    // Question and translation text never enter the HTML parser.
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
        svg.setAttribute('class', 'snk-icon');
        const line = document.createElementNS(ns, 'path');
        line.setAttribute('d', path);
        svg.append(line);
        parent.prepend(svg);
    };
    const avatar = (parent, path) => {
        const img = add(parent, 'img', 'snk-avatar');
        img.alt = '';
        img.src = avatarUrl(path);
        return img;
    };
    const colours = raw => raw.split(',').map(Number).filter(n => n >= 0 && n <= 0xffffff)
        .map(n => '#' + n.toString(16).padStart(6, '0'));
    const {drawMap, drawDie, drawPawns} = Board.create(add, t);
    return class SnakesSplit extends Split {
        /** Parent gate handles the browser GUID and Moodle identity exactly as in QuizSplit. */
        async gateOpen(id, pin, kind, user, params) {
            this.mode = this.constructor.rules || 'split';
            this.settings = JSON.parse(params || '{}') || {};
            this.countAll = this.maxSeats === 1 ? 1 : (this.settings.seats || (this.mode === 'splitteamrace' ? 4 : 2));
            this.queue = Promise.resolve();
            this.pads = [];
            this.padSeats = new Map();
            this.root = add(this.body, 'main', 'snk-app');
            this.body.classList.add('snk-active');
            this.root.dataset.mode = this.mode;
            this.root.dataset.layout = this.settings.placement || 0;
            const header = add(this.root, 'header', 'snk-header');
            const brand = add(header, 'div', 'snk-brand');
            const mark = add(brand, 'span', 'snk-mark');
            icon(mark, 'M4 20L12 3M12 21L20 4M6 16L14 17M8 11L16 12M10 6L18 7');
            add(brand, 'strong', '', t('pluginname'));
            add(brand, 'span', 'snk-split', modes[this.mode]);
            add(header, 'span', 'snk-instruction', t('how'));
            const help = button(header, 'snk-help', t('help'), () => this.help.showModal());
            icon(help, 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM9 9a3 3 0 1 1 4.5 2.6Q12 12.4 12 14M12 17v.1');
            this.stage = add(this.root, 'div', 'snk-stage');
            this.help = add(this.root, 'dialog', 'snk-dialog');
            this.help.setAttribute('aria-label', t('help'));
            this.help.addEventListener('close', () => {
                if (this.phase === 'playing') {
                    const selector = '.snk-answer:enabled, .snk-next, .snk-input';
                    const active = this.stage.querySelector(selector);
                    active?.focus({preventScroll: true});
                }
            });
            add(this.help, 'h2', '', t('help'));
            if (this.mode !== 'split') {
                add(this.help, 'p', 'snk-rule', t('intro_' + this.mode));
            }
            for (const key of ['how', 'rule' + (this.settings.rules || 1), 'endrule' + (this.settings.goalrule || 1), 'controls', 'helpkeys', 'pad']) {
                add(this.help, 'p', '', t(key));
            }
            button(this.help, 'snk-primary', t('close'), () => this.help.close());
            this.notice('loading');
            document.addEventListener('keydown', event => this.keyDown(event));
            if (navigator.getGamepads) {
                this.watchPads();
            }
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
            const box = add(this.stage, 'section', 'snk-notice');
            add(box, 'h2', '', t(key)).setAttribute('role', 'status');
            return box;
        }

        failed() {
            clearTimeout(this.timer);
            const box = this.notice('failed');
            button(box, 'snk-primary', t('retry'), () => window.location.reload());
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
            const panels = add(parent, 'div', 'snk-panels');
            panels.dataset.seats = this.countAll;
            if (this.phase === 'playing' && this.countAll >= 5) {
                panels.classList.add('snk-many');
            }
            return panels;
        }

        lobby() {
            this.phase = 'lobby';
            this.stage.replaceChildren();
            const intro = add(this.stage, 'div', 'snk-intro');
            add(intro, 'h1', '', t('choose'));
            if (this.mode !== 'split') {
                add(intro, 'div', 'snk-explain', t('intro_' + this.mode));
            }
            const group = add(intro, 'div', 'snk-count');
            add(group, 'span', '', t('players'));
            if (this.mode !== 'split') {
                add(group, 'b', '', this.countAll);
                group.classList.add('snk-fixed');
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
                const card = add(panels, 'section', 'snk-card snk-picker');
                card.style.setProperty('--accent', p.accent);
                add(card, 'h2', '', label(p.i) + (this.mode === 'splitteamrace' ? ' · ' + this.teamName(p.i % 2) : ''));
                const choices = add(card, 'div', 'snk-choices');
                p.buttons = p.paths.map((path, index) => {
                    const b = button(choices, '', '', () => this.pick(p, index));
                    b.setAttribute('aria-label', label(p.i) + ' · ' + (index + 1));
                    avatar(b, path);
                    return b;
                });
                this.pick(p, 0);
                if (this.colours.length) {
                    const bar = add(card, 'div', 'snk-palettes');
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
            button(this.stage, 'snk-primary snk-start', t('start') + '  →', () => this.start());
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
                const res = JSON.parse(await this.request('mmogametype_snakes_play', args));
                if (p) {
                    p.pending = false;
                }
                this.receive(res, action);
            }).catch(() => this.failed());
            this.queue = job;
            job.then(() => {
                if (this.queue === job && this.phase !== 'failed') {
                    this.timer = setTimeout(() => this.transmit(this.phase === 'emptybank' ? 'open' : 'sync'), 5000);
                }
            });
        }

        receive(res, action) {
            const changed = this.period !== res.period;
            this.period = res.period;
            this.grades = res.grades;
            if (res.state !== 1) {
                const phase = res.state === 2 ? 'results' : 'wait';
                if (changed || phase !== this.phase || JSON.stringify(res.grades) !== this.lastGrades) {
                    this.lastGrades = JSON.stringify(res.grades);
                    const box = this.notice(phase);
                    this.players.forEach(p => {
                        p.pending = false;
                        const line = add(box, 'div', 'snk-scoreline');
                        avatar(line, p.paths[p.choice]);
                        add(line, 'strong', '', label(p.i));
                        add(line, 'span', '', t('periodpoints') + ' ' + res.grades[p.i]);
                    });
                    this.duelbox = add(box, 'div', 'snk-duel');
                }
            } else if (res.feedback === 'emptybank') {
                this.notice('emptybank');
                return;
            } else if ((changed || this.phase !== 'playing') && action !== 'open') {
                this.notice('loading');
                this.transmit('open');
                return;
            } else if (action !== 'sync') {
                const fresh = this.phase !== 'playing' || changed || action === 'open';
                if (fresh) {
                    this.phase = 'playing';
                    this.stage.replaceChildren();
                    this.duelbox = add(this.stage, 'div', 'snk-duel');
                    this.grid = this.panels(this.stage);
                    this.grid.dataset.seats = this.mode === 'split' ? this.countAll : 1;
                    this.players.forEach(p => {
                        p.pending = false;
                        p.panel = null;
                    });
                    this.grid.classList.add('snk-games');
                }
                this.map = res.map;
                for (const board of res.boards) {
                    const p = this.players[board.seat];
                    if (p.board?.key !== board.key || p.board?.step !== board.step || board.review || board.locked) {
                        p.cursor = 0;
                        p.draft = '';
                    }
                    p.board = board;
                }
                if (this.mode === 'split') {
                    res.boards.forEach(b => this.render([this.players[b.seat]], action));
                } else {
                    this.render(this.players, action);
                }
                if (['stale', 'turnwait'].includes(res.feedback)) {
                    const note = add(this.stage, 'div', 'snk-toast', t(res.feedback));
                    note.setAttribute('role', 'status');
                    setTimeout(() => note.remove(), 3200);
                }
            }
            if (res.duel && this.duelbox) {
                this.duelbox.replaceChildren();
                if (res.duel.outcome) {
                    const side = side => t('position') + ' ' + side.square + ' · ' + t('step') + ' ' + side.steps +
                        ' · ' + t('score') + ' ' + side.score;
                    add(this.duelbox, 'strong', '', t('duellast') + ' ' + res.duel.number + ' · ' + t(res.duel.outcome));
                    add(this.duelbox, 'span', '', side(res.duel.mine) + '  /  ' + side(res.duel.rival));
                }
                if (res.duel.status) {
                    add(this.duelbox, 'span', '', t(res.duel.status));
                }
            }
        }

        teamName(index) {
            return t(this.mode === 'splitteamrace' ? (index ? 'teamb' : 'teama') : 'team');
        }

        /** One numbered pawn per side. Seats retain separate names, credentials and scores. */
        groups(players) {
            const teams = new Map();
            players.forEach(p => {
                const index = p.board.group;
                const team = ['cooperative', 'splitrelay', 'splitteamrace'].includes(this.mode);
                if (!teams.has(index)) {
                    teams.set(index, {board: p.board, members: [], colour: p.accent,
                        marker: team ? (index ? 'B' : 'A') : String(p.i + 1),
                        name: team ? this.teamName(index) : label(p.i)});
                }
                teams.get(index).members.push(p);
            });
            return [...teams.values()];
        }

        render(players, action) {
            const owner = players[0];
            const b = owner.board;
            const groups = this.groups(players);
            const old = owner.panel;
            const focused = old?.contains(document.activeElement) ? document.activeElement.dataset.seat : null;
            const panel = add(this.grid, 'section', 'snk-card snk-game');
            if (old?.isConnected) {
                old.replaceWith(panel);
            }
            panel.style.setProperty('--accent', owner.accent);
            panel.setAttribute('aria-label', groups.map(g => g.name).join(' · '));
            if (this.mode === 'split' && players.length === 1) {
                panel.dataset.mmogameMultiSeat = String(owner.i);
                panel.addEventListener('mmogame-multi-key', event => this.keyDown(event, owner.i));
            }
            for (const p of players) {
                p.panel = panel;
                p.options = [];
                p.input = null;
            }
            const bar = add(panel, 'div', 'snk-bar');
            const left = add(bar, 'div', 'snk-caption');
            if (players.length === 1) {
                avatar(left, owner.paths[owner.choice]);
                add(left, 'strong', '', label(owner.i));
            }
            add(left, 'span', 'snk-round', t('board') + ' ' + b.number);
            const stats = add(bar, 'div', 'snk-stats');
            const points = players.reduce((sum, p) => sum + p.board.score, 0);
            const attempts = points + players.reduce((sum, p) => sum + p.board.mistakes, 0);
            const stat = (name, value) => {
                const el = add(stats, 'span', '', t(name));
                add(el, 'b', '', value);
            };
            if (groups.length === 1) {
                stat('position', b.square + ' / ' + this.map.end);
                stat('score', points);
                stat('accuracy', attempts ? Math.round(points * 100 / attempts) + '%' : '–');
            } else {
                stat('goal', this.map.end);
            }
            const layout = add(panel, 'div', 'snk-layout');
            const side = add(layout, 'div', 'snk-side');
            const picture = add(side, 'div', 'snk-picture');
            picture.setAttribute('role', 'img');
            picture.setAttribute('aria-label', t('boardlabel') + ' ' + this.map.cols + ' × ' + this.map.rows +
                '. ' + groups.map(g => g.name + ' ' + g.board.square).join(', ') + '. ' + this.map.links);
            if (this.map.art || this.settings.picture) {
                const img = add(picture, 'img', 'snk-map');
                img.alt = '';
                img.draggable = false;
                const suffix = this.map.art === 1 ? '' : this.map.art;
                img.src = this.map.art ? M.cfg.wwwroot + '/mod/mmogame/type/snakes/pix/fidaki' + suffix + '.jpg' :
                    'data:image/jpeg;base64,' + this.settings.picture;
            } else {
                drawMap(picture, this.map);
            }
            const layer = add(picture, 'div', 'snk-layer');
            const [x, y, right, bottom] = this.map.insets;
            layer.style.inset = [y, right, bottom, x].map(n => n + '%').join(' ');
            drawPawns(layer, this.map, groups, action === 'answer' && b.review);
            const summaries = add(side, 'div', 'snk-summaries');
            groups.forEach(g => {
                const line = add(summaries, 'div', 'snk-sideinfo');
                line.style.setProperty('--accent', g.colour);
                add(line, 'b', 'snk-dot', g.marker);
                add(line, 'strong', '', g.name);
                if (groups.length > 1 || g.members.length > 1) {
                    const total = g.members.reduce((v, p) => v + p.board.score, 0);
                    add(line, 'span', '', t('position') + ' ' + g.board.square + ' · ' + t('score') + ' ' + total);
                } else {
                    add(line, 'span', '', t('periodpoints') + ' ' + this.grades[owner.i]);
                }
                if (this.settings.goalrule === 2 && g.board.square === this.map.end && !b.complete) {
                    add(line, 'span', 'snk-alert', t('passhint'));
                }
                if (g.board.move) {
                    const m = g.board.move;
                    const path = [m.from, m.land, m.to].filter((n, i, a) => !i || n !== a[i - 1]);
                    add(line, 'span', 'snk-route', t(m.event) + '  ' + path.join(' → '));
                }
                if (this.settings.rules !== 2 && this.map.snakes[g.board.square] && !b.complete) {
                    add(line, 'span', 'snk-alert', t('risk'));
                }
            });
            const qa = add(layout, 'div', 'snk-qa');
            const title = add(qa, 'div', 'snk-title');
            const count = this.settings.limit ? ' / ' + this.settings.limit : '';
            add(title, 'span', '', t('question') + ' ' + b.step + count);
            const roll = add(title, 'div', 'snk-roll');
            add(roll, 'span', '', t('die') + ' ' + b.die);
            drawDie(roll, b.die);
            add(qa, 'h2', 'snk-prompt', b.question);
            const active = players.filter(p => p.board.active);
            if (b.review) {
                this.review(qa, groups, active, owner);
            } else {
                const compact = active.length >= 3 && b.choices.length > 0;
                if (compact) {
                    const list = add(qa, 'ol', 'snk-options');
                    b.choices.forEach((choice, n) => {
                        const li = add(list, 'li', '');
                        add(li, 'b', 'snk-digit', n + 1);
                        add(li, 'span', '', choice);
                    });
                }
                const lanes = add(qa, 'div', 'snk-lanes');
                lanes.dataset.many = active.length >= 2 ? 'yes' : 'no';
                lanes.classList.toggle('snk-compact', compact);
                active.forEach(p => this.answers(lanes, p, players.length > 1, compact));
            }
            if (focused && !b.review) {
                this.players[Number(focused)]?.input?.focus({preventScroll: true});
            }
            if (this.mode !== 'split' && action !== 'open' && (b.review || action === 'next')) {
                const target = b.review ? panel.querySelector('.snk-next') : panel.querySelector('.snk-prompt');
                target?.scrollIntoView({block: 'nearest', behavior: 'instant'});
            }
        }

        answers(parent, p, showName, compact) {
            const b = p.board;
            const lane = add(parent, 'div', 'snk-lane');
            lane.style.setProperty('--accent', p.accent);
            if (showName) {
                const who = add(lane, 'div', 'snk-who');
                avatar(who, p.paths[p.choice]);
                const team = this.mode === 'splitteamrace' ? this.teamName(b.group) + ' · ' : '';
                add(who, 'strong', '', team + label(p.i));
                add(who, 'span', '', t('score') + ' ' + b.score);
            }
            if (b.locked) {
                add(lane, 'div', 'snk-locked', t('waiting')).setAttribute('role', 'status');
                return;
            }
            if (b.choices.length) {
                const buttons = compact ? add(lane, 'div', 'snk-buttons') : lane;
                p.options = b.choices.map((choice, n) => {
                    const el = button(buttons, 'snk-answer', '', () => this.transmit('answer', p, {choice: n}));
                    const digit = add(el, 'b', 'snk-digit', n + 1);
                    digit.setAttribute('aria-hidden', 'true');
                    if (!compact) {
                        add(el, 'span', '', choice);
                    }
                    el.dataset.seat = p.i;
                    el.setAttribute('aria-label', compact ? label(p.i) + ' · ' + (n + 1) + ' · ' + choice : choice);
                    return el;
                });
            } else {
                const form = add(lane, 'form', 'snk-text');
                const input = add(form, 'input', 'snk-input');
                input.type = 'text';
                input.dataset.seat = p.i;
                input.autocomplete = 'off';
                input.spellcheck = false;
                input.maxLength = 250;
                input.placeholder = t('hinttext');
                input.value = p.draft || '';
                input.setAttribute('aria-label', label(p.i) + ' · ' + t('answer'));
                input.addEventListener('input', () => {
                    p.draft = input.value;
                });
                p.input = input;
                const submit = add(form, 'button', 'snk-primary', t('submit'));
                submit.type = 'submit';
                form.addEventListener('submit', event => {
                    event.preventDefault();
                    if (input.value.trim()) {
                        this.transmit('answer', p, {response: input.value.trim()});
                    } else {
                        input.focus();
                    }
                });
            }
        }

        review(parent, groups, active, owner) {
            const b = owner.board;
            const box = add(parent, 'div', 'snk-review');
            box.setAttribute('role', 'status');
            for (const p of active) {
                const answer = p.board.answer;
                const name = this.countAll > 1 ? label(p.i) + ' · ' : '';
                const row = add(box, 'div', answer.correct ? 'snk-right' : 'snk-wrong');
                add(row, 'strong', '', name + t(answer.correct ? 'correct' : 'miss'));
                if (!answer.correct && answer.choice >= 0) {
                    add(row, 'span', '', p.board.choices[answer.choice]);
                }
                if (!answer.correct && answer.specificfeedback) {
                    add(row, 'p', 'snk-specificfeedback', answer.specificfeedback);
                }
            }
            const solution = add(box, 'div', 'snk-solution', t('solution'));
            add(solution, 'strong', '', b.solution);
            if (b.complete) {
                const winners = groups.filter(g => g.board.place === 1);
                const reached = groups.some(g => g.board.move.finished);
                const result = add(box, 'div', 'snk-finish');
                if (groups.length > 1) {
                    const outcome = winners.length > 1 ? 'draw' : 'winner';
                    add(result, 'strong', '', t(outcome) + ' · ' + winners.map(g => g.name).join(', '));
                }
                add(result, 'span', '', t(reached ? (groups.length > 1 ? 'done' : 'complete') : 'limitreached'));
            }
            button(parent, 'snk-primary snk-next', t(b.complete ? 'nextround' : 'next') + '  →',
                () => this.transmit('next', owner));
        }

        keyDown(e, assignedSeat = null) {
            if (e.ctrlKey || e.metaKey || e.altKey || this.help.open || this.phase !== 'playing' ||
                    e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') {
                return;
            }
            const key = e.code;
            const right = /^(Numpad|Arrow|ShiftRight)/.test(key);
            const p = this.players[assignedSeat ?? (right && this.countAll > 1 ? 1 : 0)];
            if (!p) {
                return;
            }
            // Native keyboards are assigned explicitly; do not move the browser's
            // common text focus between participants' short-answer fields.
            if (assignedSeat !== null && p.input && !p.pending && p.board.active && !p.board.locked) {
                if (e.key === 'Enter' && p.input.value.trim()) {
                    e.preventDefault();
                    this.transmit('answer', p, {response: p.input.value.trim()});
                } else if (e.key === 'Backspace' || e.key === 'Delete') {
                    e.preventDefault();
                    p.input.value = Array.from(p.input.value).slice(0, -1).join('');
                    p.draft = p.input.value;
                } else if (/^[\p{L}\p{N} ]$/u.test(e.key) && p.input.value.length < p.input.maxLength) {
                    e.preventDefault();
                    p.input.value += e.key;
                    p.draft = p.input.value;
                }
                return;
            }
            const digit = /^(Digit|Numpad)([1-8])$/.exec(key);
            const codes = {KeyW: 8, KeyA: 4, KeyS: 2, KeyD: 6, Enter: 5, ArrowLeft: 4, ArrowRight: 6,
                ArrowUp: 8, ArrowDown: 2, NumpadEnter: 5, ShiftRight: 5};
            const cmd = codes[key];
            if (digit) {
                e.preventDefault();
                if (!e.repeat) {
                    p.options?.[Number(digit[2]) - 1]?.click();
                }
            } else if (cmd !== undefined) {
                if (key === 'Enter' && e.target.tagName === 'BUTTON' && e.target.matches(':focus-visible')) {
                    return;
                }
                e.preventDefault();
                if (!e.repeat || cmd !== 5) {
                    this.command(p, cmd);
                }
            }
        }

        command(p, cmd) {
            if (p.pending || this.help.open) {
                return;
            }
            if (this.phase === 'lobby' && cmd < 10 && p.buttons.length) {
                const delta = [0, -1, 4, 1, -1, 0, 1, -1, -4, 1][cmd];
                this.pick(p, (p.choice + delta + 4 * p.buttons.length) % p.buttons.length);
                return;
            }
            if (this.phase !== 'playing') {
                return;
            }
            if (p.board.review) {
                if (cmd === 5) {
                    p.panel.querySelector('.snk-next')?.click();
                }
                return;
            }
            if (!p.board.active || p.board.locked) {
                return;
            }
            if (p.input) {
                p.input.focus();
            } else if (cmd === 5) {
                p.options[p.cursor]?.click();
            } else if (p.options.length) {
                const delta = [0, -1, 1, 1, -1, 0, 1, -1, -1, 1][cmd];
                p.cursor = (p.cursor + delta + p.options.length) % p.options.length;
                p.options.forEach((el, i) => el.classList.toggle('snk-current', i === p.cursor));
                p.options[p.cursor].scrollIntoView({block: 'nearest'});
            }
        }

        /** One controller per connected position. Repeat motion, never repeat a submission. */
        watchPads() {
            if (!this.root.isConnected) {
                return;
            }
            let pads;
            try {
                pads = Array.from(navigator.getGamepads()).filter(Boolean);
            } catch {
                return;
            }
            // Disconnecting one controller must never shift its neighbour to a different player.
            this.padSeats.forEach((seat, index) => {
                if (!pads.some(pad => pad.index === index)) {
                    this.padSeats.delete(index);
                    this.pads[seat] = null;
                }
            });
            pads.forEach(pad => {
                if (!this.padSeats.has(pad.index)) {
                    const occupied = new Set(this.padSeats.values());
                    let seat = 0;
                    while (occupied.has(seat)) {
                        seat++;
                    }
                    this.padSeats.set(pad.index, seat);
                }
                const i = this.padSeats.get(pad.index);
                const p = this.players?.[i];
                if (!p) {
                    return;
                }
                const pressed = n => pad.buttons[n]?.pressed;
                const dx = Number(pressed(15) || pad.axes[0] > .55) - Number(pressed(14) || pad.axes[0] < -.55);
                const dy = Number(pressed(13) || pad.axes[1] > .55) - Number(pressed(12) || pad.axes[1] < -.55);
                let cmd = dx || dy ? 5 + dx - 3 * dy : null;
                if (pressed(0) || pressed(10)) {
                    cmd = 5;
                } else if (pressed(9)) {
                    cmd = 10;
                }
                const last = this.pads[i];
                const repeat = ![5, 10].includes(cmd) && performance.now() > last?.until;
                if (cmd === null) {
                    this.pads[i] = null;
                } else if (cmd !== last?.cmd || repeat) {
                    this.pads[i] = {cmd, until: performance.now() + (cmd === last?.cmd ? 140 : 310)};
                    if (cmd === 10) {
                        this.start();
                    } else {
                        this.command(p, cmd);
                    }
                }
            });
            window.requestAnimationFrame(() => this.watchPads());
        }
    };
});
