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
 * Shared WordSearch client for independent, asynchronous, competitive and cooperative play.
 *
 * @module mmogametype_wordsearch/mmogametypewordsearchsplit
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_mmogame/mmogamesplit', 'core/ajax'], function(Split, Ajax) {
    const t = key => M.util.get_string(key, 'mmogametype_wordsearch');
    const ns = 'http://www.w3.org/2000/svg';
    const modes = {split: 'Split', alone: 'Alone', aduel: 'ADuel', splitrace: 'SplitRace',
        cooperative: 'Cooperative', splitrelay: 'SplitRelay', splitteamrace: 'SplitTeamRace'};
    const accents = ['#006f68', '#6943ab', '#ac4230', '#235ba6', '#a03468', '#576c20', '#90510c', '#146078', '#475569'];
    const angles = {2: [0, 90], 3: [0, 90, 45], 8: [0, 90, 45, 135]};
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
        svg.setAttribute('class', 'ws-icon');
        const line = document.createElementNS(ns, 'path');
        line.setAttribute('d', path);
        svg.append(line);
        parent.prepend(svg);
    };
    const avatar = (parent, path) => {
        const img = add(parent, 'img', 'ws-avatar');
        img.alt = '';
        img.src = avatarUrl(path);
        return img;
    };
    const colours = raw => raw.split(',').map(Number).filter(n => n >= 0 && n <= 0xffffff)
        .map(n => '#' + n.toString(16).padStart(6, '0'));
    const straight = (size, a, b) => {
        const x = Math.abs(a % size - b % size);
        const y = Math.abs(Math.floor(a / size) - Math.floor(b / size));
        return (x === 0 || y === 0 || x === y) && Math.max(x, y) >= 2;
    };

    return class WordSearchSplit extends Split {
        /** Parent gate handles the browser GUID and Moodle identity exactly as in QuizSplit. */
        async gateOpen(id, pin, kind, user, params) {
            this.mode = this.constructor.rules || 'split';
            this.shared = ['cooperative', 'splitrelay', 'splitteamrace'].includes(this.mode);
            this.race = ['splitrace', 'splitteamrace'].includes(this.mode);
            this.settings = JSON.parse(params || '{}') || {};
            this.countAll = this.maxSeats === 1 ? 1 : (this.settings.seats || (this.mode === 'splitteamrace' ? 4 : 2));
            this.queue = Promise.resolve();
            this.pads = [];
            this.padSeats = new Map();
            this.root = add(this.body, 'main', 'ws-app');
            this.body.classList.add('ws-active');
            this.root.dataset.mode = this.mode;
            const header = add(this.root, 'header', 'ws-header');
            const brand = add(header, 'div', 'ws-brand');
            const mark = add(brand, 'span', 'ws-mark');
            icon(mark, 'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0ZM15 15l6 6M7 10h6M10 7v6');
            add(brand, 'strong', '', t('pluginname'));
            add(brand, 'span', 'ws-split', modes[this.mode]);
            add(header, 'span', 'ws-instruction', t('how'));
            const help = button(header, 'ws-help', t('help'), () => this.help.showModal());
            icon(help, 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM9 9a3 3 0 1 1 4.5 2.6Q12 12.4 12 14M12 17v.1');
            this.stage = add(this.root, 'div', 'ws-stage');
            this.help = add(this.root, 'dialog', 'ws-dialog');
            this.help.setAttribute('aria-label', t('help'));
            add(this.help, 'h2', '', t('help'));
            if (this.mode !== 'split') {
                add(this.help, 'p', 'ws-rule', t('intro_' + this.mode));
            }
            for (const key of ['how', 'controls', 'helpkeys', 'pad']) {
                add(this.help, 'p', '', t(key));
            }
            button(this.help, 'ws-primary', t('close'), () => this.help.close());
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
            const box = add(this.stage, 'section', 'ws-notice');
            add(box, 'h2', '', t(key)).setAttribute('role', 'status');
            return box;
        }

        failed() {
            clearTimeout(this.timer);
            const box = this.notice('failed');
            button(box, 'ws-primary', t('retry'), () => window.location.reload());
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
                    this.players.push({i, paths, ids, choice: 0, accent: accents[i], cursor: 0, first: null});
                });
                this.colours = info.colorpalettes.map(colours).filter(set => set.length);
                this.lobby();
            } catch {
                this.failed();
            }
        }

        panels(parent) {
            const panels = add(parent, 'div', 'ws-panels');
            panels.dataset.seats = this.countAll;
            if (this.phase === 'playing' && this.countAll >= 5) {
                panels.classList.add('ws-many');
            }
            return panels;
        }

        lobby() {
            this.phase = 'lobby';
            this.stage.replaceChildren();
            const intro = add(this.stage, 'div', 'ws-intro');
            add(intro, 'h1', '', t('choose'));
            if (this.mode !== 'split') {
                add(intro, 'div', 'ws-explain', t('intro_' + this.mode));
            }
            const group = add(intro, 'div', 'ws-count');
            add(group, 'span', '', t('players'));
            if (this.mode !== 'split') {
                add(group, 'b', '', this.countAll);
                group.classList.add('ws-fixed');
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
                const card = add(panels, 'section', 'ws-card ws-picker');
                card.style.setProperty('--accent', p.accent);
                add(card, 'h2', '', label(p.i) + (this.mode === 'splitteamrace' ? ' · ' + this.teamName(p.i % 2) : ''));
                const choices = add(card, 'div', 'ws-choices');
                p.buttons = p.paths.map((path, index) => {
                    const b = button(choices, '', '', () => this.pick(p, index));
                    b.setAttribute('aria-label', label(p.i) + ' · ' + (index + 1));
                    avatar(b, path);
                    return b;
                });
                this.pick(p, 0);
                if (this.colours.length) {
                    const bar = add(card, 'div', 'ws-palettes');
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
            button(this.stage, 'ws-primary ws-start', t('start') + '  →', () => this.start());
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

        /** Serialise different players' requests so an older snapshot cannot replace a newer score. */
        transmit(action, p, data = {}) {
            const args = {sessionkeys: this.keys, action, ...data};
            if (p) {
                if (p.pending || this.phase !== 'playing') {
                    return;
                }
                p.pending = true;
                p.submittedSeat = p.i;
                p.card.setAttribute('aria-busy', 'true');
                const board = this.shared ? this.snapshots[p.i] : p.board;
                Object.assign(args, {seat: p.i, attemptkey: board.key, revision: board.revision});
            } else if (action === 'open' && this.players.every(seat => seat.ids.length)) {
                args.avatarids = this.players.map(seat => seat.ids[seat.choice]).join(',');
            }
            clearTimeout(this.timer);
            const job = this.queue.then(async() => {
                if (this.phase === 'failed' || (p && this.phase !== 'playing')) {
                    return;
                }
                if (p && (this.shared ? this.snapshots[args.seat] : p.board).key !== args.attemptkey) {
                    return;
                }
                const res = JSON.parse(await this.request('mmogametype_wordsearch_play', args));
                if (p) {
                    p.pending = false;
                    p.card.removeAttribute('aria-busy');
                }
                this.receive(res, action, p);
            }).catch(() => this.failed());
            this.queue = job;
            job.then(() => {
                if (this.queue === job && this.phase !== 'failed') {
                    this.timer = setTimeout(() => this.transmit(['emptybank', 'shortbank'].includes(this.phase) ? 'open' : 'sync'), 5000);
                }
            });
        }

        /** Use a separate board for each racer, and one shared surface for each team. */
        receive(res, action, origin) {
            const changed = this.period !== res.period;
            this.period = res.period;
            this.grades = res.grades;
            if (res.state !== 1) {
                const phase = res.state === 2 ? 'results' : 'wait';
                if (changed || phase !== this.phase) {
                    const box = this.notice(phase);
                    this.scoreline = add(box, 'div', 'ws-summary');
                    this.players.forEach(p => this.playerHeader(add(box, 'div', 'ws-card'), p));
                    this.duelbox = add(box, 'div', 'ws-duel');
                }
                if (this.shared) {
                    const totals = this.mode === 'splitteamrace' ? [0, 0] : [0];
                    res.grades.forEach((value, i) => {
                        totals[i % totals.length] += value;
                    });
                    this.scoreline.textContent = totals.map((score, i) =>
                        this.teamName(i) + ' · ' + score).join('     /     ');
                }
            } else if (['emptybank', 'shortbank'].includes(res.feedback)) {
                this.notice(res.feedback);
                return;
            } else if ((changed || this.phase !== 'playing') && action !== 'open') {
                this.notice('loading');
                this.transmit('open');
                return;
            } else {
                const fresh = this.phase !== 'playing' || changed;
                if (fresh) {
                    this.phase = 'playing';
                    this.stage.replaceChildren();
                    this.match = null;
                    this.panelsNode = this.panels(this.stage);
                    this.duelbox = add(this.stage, 'div', 'ws-duel');
                    if (!this.shared) {
                        this.players.forEach(p => {
                            p.board = null;
                            p.ribbon = null;
                            this.playerHeader(add(this.panelsNode, 'section', 'ws-card'), p);
                        });
                    }
                }
                if (res.round) {
                    this.linked(res, origin, fresh);
                } else {
                    res.boards.forEach(board => this.paint(this.players[board.seat], board, res.feedback));
                }
            }
            if (res.duel) {
                this.showDuel(res.duel);
            }
            if (!this.shared || this.phase !== 'playing') {
                this.players.forEach((p, index) => {
                    p.points.textContent = res.grades[index] ?? 0;
                    p.rank.textContent = res.ranks[index] ? '#' + res.ranks[index] : '–';
                });
            }
        }

        teamName(index) {
            return t(this.mode === 'splitteamrace' ? (index ? 'teamb' : 'teama') : 'team');
        }

        showDuel(duel) {
            this.duelbox.replaceChildren();
            if (duel.number) {
                const outcome = duel.score === duel.rival ? 'draw' : (duel.score > duel.rival ? 'won' : 'lost');
                add(this.duelbox, 'strong', 'ws-outcome', t('duellast') + ' #' + duel.number + '   ·   ' +
                    t(outcome) + '  ' + duel.score + ' – ' + duel.rival + '   ·   ' + t('bonus') + ' +' + duel.bonus);
            }
            if (duel.status && this.phase === 'playing') {
                add(this.duelbox, 'span', '', t(duel.status));
            }
        }

        /** Each group has a single visible grid but credentials remain per seat. */
        linked(res, origin, fresh) {
            const justFinished = res.round.done && !this.match?.done;
            this.match = res.round;
            this.snapshots = res.boards;
            if (fresh && this.shared) {
                this.panelsNode.dataset.seats = this.match.groups.length;
                this.panelsNode.classList.remove('ws-many');
                this.surfaces = this.match.groups.map((group, i) => this.teamHeader(group, i));
            }
            this.match.groups.forEach((group, index) => {
                const first = group.members[0];
                const p = this.shared ? this.surfaces[index] : this.players[first];
                const board = {...res.boards[first], won: group.won};
                const newGrid = p.board?.key !== board.key;
                const updates = group.members.map(i => res.boards[i].revision).join(',');
                const repaint = newGrid || justFinished || p === origin || updates !== p.updates;
                p.updates = updates;
                p.group = group;
                if (this.shared) {
                    const available = board.clues.filter(c => !c.status).map(c => c.owner);
                    if (group.turn >= 0) {
                        p.i = group.turn;
                    } else if (newGrid || !available.includes(p.i)) {
                        p.i = available[0] ?? first;
                    }
                    this.markSeat(p);
                    p.roundTotal.textContent = group.won + ' / ' + board.clues.length;
                    p.total.textContent = group.members.reduce((sum, i) => sum + this.grades[i], 0);
                }
                if (repaint) {
                    this.paint(p, board, p === origin ? res.feedback : '');
                    this.raceSummary(p);
                }
            });
        }

        teamHeader(group, index) {
            const p = {i: group.members[0], group, cursor: 0, pointer: null, pending: false, first: null};
            p.card = add(this.panelsNode, 'section', 'ws-card ws-team');
            p.card.style.setProperty('--accent', accents[index]);
            const head = add(p.card, 'header', 'ws-person');
            const title = add(head, 'div', 'ws-identity');
            add(title, 'h2', '', this.teamName(index));
            p.round = add(title, 'span', 'ws-round');
            p.roundTotal = add(add(head, 'div', 'ws-stat', t('found')), 'b', 'ws-points');
            p.total = add(add(head, 'div', 'ws-stat', t('periodpoints')), 'b', 'ws-periodscore');
            const strip = add(p.card, 'div', 'ws-roster');
            p.badges = group.members.map(i => {
                const member = this.players[i];
                member.surface = p;
                const badge = button(strip, 'ws-badge', '', () => this.activate(p, i));
                badge.style.setProperty('--seat', member.accent);
                badge.title = label(i);
                badge.dataset.seat = i;
                if (member.paths[member.choice]) {
                    avatar(badge, member.paths[member.choice]);
                }
                add(badge, 'span', 'ws-shortname', label(i));
                member.contribution = add(badge, 'b', 'ws-contribution');
                return badge;
            });
            return p;
        }

        markSeat(p) {
            const turn = p.group.turn;
            p.card.style.setProperty('--seat', this.players[p.i].accent);
            p.card.dataset.active = p.i;
            p.badges.forEach((badge, j) => {
                const i = p.group.members[j];
                this.players[i].contribution.textContent = this.grades[i];
                badge.setAttribute('aria-pressed', i === p.i);
                badge.disabled = turn >= 0 && turn !== i;
            });
        }

        /** Never let another controller confirm an ongoing selection or reveal prompt. */
        activate(p, seat) {
            if (p.pending || (p.group.turn >= 0 && p.group.turn !== seat)) {
                return false;
            }
            if (p.board.complete) {
                return true;
            }
            if (p.i !== seat) {
                if (p.pointer !== null) {
                    return false;
                }
                this.players[p.i].cursor = p.cursor;
                this.cancel(p);
                p.i = seat;
                this.markSeat(p);
                this.move(p, Math.min(this.players[seat].cursor, p.cells.length - 1), true);
                const index = p.board.clues.findIndex(c => !c.status && c.owner === seat);
                p.active = Math.max(0, index);
                this.clues(p);
                if (index >= 0) {
                    this.focusClue(p);
                }
                this.say(p, 'hint');
            }
            return true;
        }

        raceSummary(p) {
            p.card.classList.toggle('ws-waiting', this.race && p.board.complete && !this.match.done);
            p.card.classList.toggle('ws-winner', p.group.place === 1);
            if (!this.race || !p.board.complete) {
                return;
            }
            if (!this.match.done) {
                this.say(p, 'roundwait');
            } else {
                const place = p.group.place === 1 ? t('winner') : t('place') + ' #' + p.group.place;
                p.note.textContent = place + '  ·  ' + p.board.won + ' / ' + p.board.clues.length;
                p.side.querySelector('.ws-complete').textContent = t('finish') + ' #' + p.group.finish;
            }
        }

        playerHeader(card, p) {
            p.card = card;
            if (this.mode === 'split' && this.phase === 'playing') {
                card.dataset.mmogameMultiSeat = String(p.i);
                card.addEventListener('mmogame-multi-key', event => this.keyDown(event, p.i));
            }
            p.pending = false;
            p.pointer = null;
            card.style.setProperty('--accent', p.accent);
            const head = add(card, 'header', 'ws-person');
            if (p.paths[p.choice]) {
                avatar(head, p.paths[p.choice]);
            }
            const identity = add(head, 'div', 'ws-identity');
            add(identity, 'h2', '', label(p.i));
            p.round = add(identity, 'span', 'ws-round');
            p.points = add(add(head, 'div', 'ws-stat', t('score')), 'b', 'ws-points');
            p.rank = add(add(head, 'div', 'ws-stat', t('rank')), 'b', 'ws-rank');
        }

        /** Keep the other players' DOM, focus and in-flight selections untouched. */
        paint(p, board, feedback) {
            const fresh = p.board?.key !== board.key;
            p.board = board;
            p.first = null;
            p.pointer = null;
            p.confirm = null;
            const size = board.size;
            if (fresh) {
                p.cursor = 0;
                p.round.textContent = t('board') + ' ' + board.number + '  ·  ' + size + ' × ' + size;
                p.area?.remove();
                p.area = add(p.card, 'div', 'ws-area');
                const left = add(p.area, 'div', 'ws-play');
                p.grid = add(left, 'div', 'ws-grid');
                p.grid.dir = 'ltr';
                p.grid.setAttribute('role', 'group');
                p.grid.setAttribute('aria-label', label(p.i) + ' · ' + t('board'));
                p.grid.style.setProperty('--size', size);
                p.ink = document.createElementNS(ns, 'svg');
                p.ink.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
                p.ink.setAttribute('aria-hidden', 'true');
                p.grid.append(p.ink);
                p.cells = board.cells.map((letter, index) => {
                    const el = add(p.grid, 'button', 'ws-cell', letter);
                    el.type = 'button';
                    el.tabIndex = index ? -1 : 0;
                    el.setAttribute('aria-label', (1 + Math.floor(index / size)) + ', ' + (index % size + 1) + ', ' + letter);
                    el.addEventListener('click', event => {
                        // Keyboard and assistive activation, pointer clicks are handled on release.
                        if (event.detail === 0) {
                            this.select(p, index);
                        }
                    });
                    return el;
                });
                this.bindPointer(p);
                p.note = add(left, 'div', 'ws-note');
                p.note.setAttribute('role', 'status');
                const foot = add(left, 'div', 'ws-tools');
                const arrows = add(foot, 'span', 'ws-arrows');
                angles[board.directions].forEach(angle => {
                    const path = 'M3 12H21M14 5L21 12L14 19' + (board.directions === 8 ? 'M10 5L3 12L10 19' : '');
                    const arrow = add(arrows, 'span', '');
                    icon(arrow, path);
                    arrow.style.transform = 'rotate(' + angle + 'deg)';
                });
                arrows.title = t('dir' + board.directions);
                arrows.setAttribute('aria-label', arrows.title);
                if (!this.shared && p.i < 2) {
                    add(foot, 'span', 'ws-keys', t(p.i === 0 ? 'keyleft' : 'keyright'));
                }
                p.side = add(p.area, 'div', 'ws-side');
            }
            p.ink.replaceChildren();
            board.clues.filter(c => c.status && c.start !== undefined).forEach(c => this.line(p, c.start, c.end, 'ws-' + c.status));
            this.move(p, p.cursor, false);
            if (this.shared) {
                const index = board.clues.findIndex(c => !c.status && (c.owner === undefined || c.owner === p.i));
                p.active = Math.max(0, index);
            } else if (fresh || board.clues[p.active]?.status) {
                p.active = Math.max(0, board.clues.findIndex(c => !c.status));
            }
            this.clues(p);
            this.say(p, feedback || (board.complete ? 'complete' : 'hint'));
        }

        clues(p) {
            const board = p.board;
            p.side.replaceChildren();
            const top = add(p.side, 'div', 'ws-listhead');
            add(top, 'h3', '', t('clues'));
            const done = board.clues.filter(c => c.status).length;
            add(top, 'span', 'ws-progress', done + ' / ' + board.clues.length);
            const nav = add(p.side, 'div', 'ws-switch');
            const prev = button(nav, '', '‹', () => this.browse(p, -1));
            const next = button(nav, '', '›', () => this.browse(p, 1));
            prev.setAttribute('aria-label', t('prevclue'));
            next.setAttribute('aria-label', t('nextclue'));
            const list = add(p.side, 'ol', 'ws-clues');
            board.clues.forEach((c, i) => {
                const row = add(list, 'li', 'ws-clue ws-' + (c.status || 'unseen'));
                row.classList.toggle('ws-current', i === p.active);
                if (c.owner !== undefined) {
                    const badge = button(row, 'ws-no ws-owner', c.owner + 1, () => this.activate(p, c.owner));
                    badge.style.setProperty('--seat', this.players[c.owner].accent);
                    badge.setAttribute('aria-label', label(c.owner));
                    row.dataset.owner = c.owner;
                    row.classList.toggle('ws-mine', c.owner === p.i);
                } else {
                    add(row, 'span', 'ws-no', c.status === 'found' ? '✓' : i + 1);
                }
                const box = add(row, 'div', 'ws-text');
                add(box, 'div', '', c.text);
                if (c.status) {
                    const word = add(box, 'strong', '', c.word || '');
                    if (c.by !== undefined && this.mode === 'splitrelay') {
                        add(box, 'small', '', label(c.by));
                    }
                    word.title = t(c.status === 'shown' ? 'shown' : 'correct');
                    if (c.status === 'shown') {
                        add(box, 'small', '', t('shown'));
                    }
                } else if (p.confirm === i) {
                    add(box, 'small', 'ws-confirm', t('confirm'));
                    const actions = add(box, 'div', 'ws-actions');
                    button(actions, 'ws-give', t('show'), () => this.transmit('reveal', p, {clue: i}));
                    button(actions, 'ws-cancel', t('cancel'), () => this.cancel(p));
                } else {
                    add(box, 'small', '', c.length + ' ' + t('letters'));
                    if (c.owner !== undefined && c.owner !== p.i) {
                        return;
                    }
                    const show = button(row, 'ws-eye', '', () => this.askReveal(p, i));
                    show.title = t('show');
                    show.setAttribute('aria-label', t('show') + ' · ' + (i + 1));
                    icon(show, 'M2 12Q12 -3 22 12Q12 27 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0Z');
                }
            });
            if (board.complete) {
                add(p.side, 'div', 'ws-complete', t('found') + ' ' + board.won + ' / ' + board.clues.length);
                if (!this.match || this.match.done) {
                    button(p.side, 'ws-primary ws-next', t(this.match ? 'nextround' : 'next') + '  →',
                        () => this.transmit('next', p));
                }
            }
        }

        /** Compact screens show one clue at a time. Scroll only the local list. */
        browse(p, step) {
            if (p.pending || (this.race && p.board.complete && !this.match.done)) {
                return;
            }
            const n = p.board.clues.length;
            p.active = (p.active + step + n) % n;
            p.confirm = null;
            this.clues(p);
            if (this.race && p.board.complete) {
                this.raceSummary(p);
            }
            this.focusClue(p);
        }

        askReveal(p, i) {
            if (p.board.clues[i].owner !== undefined && p.board.clues[i].owner !== p.i) {
                this.say(p, 'otherclue');
                return;
            }
            if (p.pending || p.board.clues[i].status) {
                return;
            }
            this.cancel(p);
            p.active = i;
            p.confirm = i;
            this.clues(p);
            this.focusClue(p);
        }

        focusClue(p) {
            const list = p.side.querySelector('.ws-clues');
            const row = list.querySelector('.ws-current');
            row.classList.add('ws-viewed');
            if (list.scrollHeight > list.clientHeight) {
                list.scrollTop = row.getBoundingClientRect().top - list.getBoundingClientRect().top;
            }
        }

        say(p, key) {
            const scored = key === 'correct' || key === 'shown';
            const player = this.shared && (scored || !p.board.complete) ? label(scored ? p.submittedSeat : p.i) + ' · ' : '';
            let message = player + t(key);
            if (this.mode === 'splitrelay' && !p.board.complete && (scored || key === 'hint')) {
                message = (scored ? t(key) + ' · ' : '') + t('turn') + ' ' + label(p.i);
            }
            p.note.textContent = message;
            p.note.dataset.status = key;
        }

        line(p, a, b, css) {
            const n = p.board.size;
            const line = document.createElementNS(ns, 'line');
            line.setAttribute('x1', (a % n) + .5);
            line.setAttribute('y1', Math.floor(a / n) + .5);
            line.setAttribute('x2', (b % n) + .5);
            line.setAttribute('y2', Math.floor(b / n) + .5);
            line.setAttribute('class', css);
            p.ink.append(line);
        }

        move(p, index, visible) {
            if (index < 0 || p.pending) {
                return;
            }
            p.cells[p.cursor].tabIndex = -1;
            p.cells[p.cursor].classList.remove('ws-cursor');
            p.cursor = index;
            p.cells[index].tabIndex = 0;
            p.cells[index].classList.toggle('ws-cursor', visible);
            p.ink.querySelector('.ws-preview')?.remove();
            p.grid.querySelector('.ws-anchor')?.classList.remove('ws-anchor');
            if (p.first !== null) {
                p.cells[p.first].classList.add('ws-anchor');
                if (straight(p.board.size, p.first, index)) {
                    this.line(p, p.first, index, 'ws-preview');
                }
            }
        }

        cancel(p) {
            if (p.pending) {
                return;
            }
            p.first = null;
            p.pointer = null;
            if (p.confirm !== null) {
                p.confirm = null;
                this.clues(p);
            }
            this.move(p, p.cursor, false);
            this.say(p, 'hint');
        }

        select(p, index) {
            if (p.pending || p.board.complete || index < 0) {
                return;
            }
            if (p.confirm !== null) {
                this.cancel(p);
            }
            if (p.first === null) {
                p.first = index;
                this.move(p, index, false);
                this.say(p, 'selectend');
            } else if (index === p.first) {
                this.cancel(p);
            } else if (!straight(p.board.size, p.first, index)) {
                this.cancel(p);
                this.say(p, 'invalidline');
            } else {
                this.move(p, index, false);
                this.transmit('select', p, {first: p.first, last: index});
            }
        }

        /** Each panel may capture a separate finger, even when both share one touch screen. */
        bindPointer(p) {
            const grid = p.grid;
            const cell = event => {
                const rect = grid.getBoundingClientRect();
                const n = p.board.size;
                const x = Math.floor(n * (event.clientX - rect.left) / rect.width);
                const y = Math.floor(n * (event.clientY - rect.top) / rect.height);
                return x < 0 || x >= n || y < 0 || y >= n ? -1 : y * n + x;
            };
            grid.addEventListener('pointerdown', e => {
                if (e.button !== 0 || p.pointer !== null || p.pending || p.board.complete) {
                    return;
                }
                e.preventDefault();
                grid.setPointerCapture(e.pointerId);
                p.anchored = p.first !== null;
                if (!p.anchored) {
                    this.select(p, cell(e));
                }
                p.pointer = e.pointerId;
            });
            grid.addEventListener('pointermove', e => {
                if (p.pointer === e.pointerId || (p.first !== null && p.pointer === null && e.pointerType === 'mouse')) {
                    this.move(p, cell(e), true);
                }
            });
            grid.addEventListener('pointerup', e => {
                if (p.pointer !== e.pointerId) {
                    return;
                }
                p.pointer = null;
                const last = cell(e);
                if (last < 0) {
                    this.cancel(p);
                } else if (p.anchored || p.first !== last) {
                    this.select(p, last);
                }
            });
            grid.addEventListener('lostpointercapture', e => {
                if (p.pointer === e.pointerId) {
                    this.cancel(p);
                }
            });
        }

        /** 1–9 in keypad geometry for both the number row and the numeric keypad. */
        keyDown(e, assignedSeat = null) {
            if (e.ctrlKey || e.metaKey || e.altKey || this.help.open || this.phase !== 'playing') {
                return;
            }
            const codes = {KeyQ: 11, KeyE: 12, KeyU: 11, KeyO: 12, KeyR: 13, KeyP: 13,
                KeyW: 8, KeyA: 4, KeyS: 2, KeyD: 6, Enter: 5, Escape: 0,
                ArrowLeft: 4, ArrowRight: 6, ArrowUp: 8, ArrowDown: 2, NumpadEnter: 5, ShiftRight: 5};
            const key = e.code;
            const digit = /^(Digit|Numpad)(\d)$/.exec(key);
            const cmd = digit ? Number(digit[2]) : codes[key];
            if (cmd === undefined || (key === 'Enter' && this.root.contains(e.target) && e.target.tagName === 'BUTTON'
                    && !e.target.classList.contains('ws-cell') && e.target.matches(':focus-visible'))) {
                return;
            }
            const right = /^(Numpad|Arrow|ShiftRight|KeyU|KeyO|KeyP)/.test(key);
            const seat = this.players[assignedSeat ?? (right && this.countAll > 1 ? 1 : 0)];
            if (!seat) {
                return;
            }
            e.preventDefault();
            if (!e.repeat || (cmd !== 0 && cmd !== 5 && cmd !== 13)) {
                this.command(seat, cmd);
            }
        }

        command(p, cmd) {
            if (p.pending || (p.pointer !== null && p.pointer !== undefined) || this.help.open) {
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
            if (this.shared) {
                const surface = p.surface;
                if (!this.activate(surface, p.i)) {
                    return;
                }
                p = surface;
            }
            if (this.race && p.board.complete && cmd !== 5) {
                return;
            }
            if (cmd === 11 || cmd === 12) {
                this.browse(p, cmd === 11 ? -1 : 1);
            } else if (cmd === 13) {
                this.askReveal(p, p.active);
            } else if (cmd === 0) {
                this.cancel(p);
            } else if (cmd === 5 && p.confirm !== null) {
                this.transmit('reveal', p, {clue: p.confirm});
            } else if (cmd === 5 && p.board.complete && (!this.match || this.match.done)) {
                this.transmit('next', p);
            } else if (!p.board.complete && cmd === 5) {
                this.select(p, p.cursor);
            } else if (!p.board.complete && p.confirm === null) {
                const n = p.board.size;
                const limit = v => Math.max(0, Math.min(n - 1, v));
                const x = limit(p.cursor % n + (cmd - 1) % 3 - 1);
                const y = limit(Math.floor(p.cursor / n) + 1 - Math.floor((cmd - 1) / 3));
                this.move(p, y * n + x, true);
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
                } else if (pressed(1)) {
                    cmd = 0;
                } else if (pressed(2)) {
                    cmd = 13;
                } else if (pressed(4) || pressed(5)) {
                    cmd = pressed(4) ? 11 : 12;
                } else if (pressed(9)) {
                    cmd = 10;
                }
                const last = this.pads[i];
                const repeat = ![0, 5, 10, 13].includes(cmd) && performance.now() > last?.until;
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
