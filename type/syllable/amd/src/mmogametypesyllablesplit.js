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
 * Shared Syllable client for independent, asynchronous, competitive and cooperative play.
 *
 * @module mmogametype_syllable/mmogametypesyllablesplit
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_mmogame/mmogamesplit', 'core/ajax'], function(Split, Ajax) {
    const t = key => M.util.get_string(key, 'mmogametype_syllable');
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
        svg.setAttribute('class', 'syl-icon');
        const line = document.createElementNS(ns, 'path');
        line.setAttribute('d', path);
        svg.append(line);
        parent.prepend(svg);
    };
    const avatar = (parent, path) => {
        const img = add(parent, 'img', 'syl-avatar');
        img.alt = '';
        img.src = avatarUrl(path);
        return img;
    };
    const colours = raw => raw.split(',').map(Number).filter(n => n >= 0 && n <= 0xffffff)
        .map(n => '#' + n.toString(16).padStart(6, '0'));
    return class SyllableSplit extends Split {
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
            this.root = add(this.body, 'main', 'syl-app');
            this.body.classList.add('syl-active');
            this.root.dataset.mode = this.mode;
            this.root.addEventListener('pointerdown', () => {
                for (const seat of this.players || []) {
                    (seat.surface || seat).keyboard = false;
                }
            });
            const header = add(this.root, 'header', 'syl-header');
            const brand = add(header, 'div', 'syl-brand');
            const mark = add(brand, 'span', 'syl-mark');
            icon(mark, 'M3 4h7v7H3zM14 4h7v7h-7zM5 16h14M8 20h8');
            add(brand, 'strong', '', t('pluginname'));
            add(brand, 'span', 'syl-split', modes[this.mode]);
            add(header, 'span', 'syl-instruction', t('how'));
            const help = button(header, 'syl-help', t('help'), () => this.help.showModal());
            icon(help, 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM9 9a3 3 0 1 1 4.5 2.6Q12 12.4 12 14M12 17v.1');
            this.stage = add(this.root, 'div', 'syl-stage');
            this.help = add(this.root, 'dialog', 'syl-dialog');
            this.help.setAttribute('aria-label', t('help'));
            this.help.addEventListener('close', () => {
                if (this.phase === 'playing') {
                    const selector = '.syl-tile[tabindex="0"]:enabled, .syl-next, .syl-verify:not([hidden]) .syl-cancel';
                    const active = this.stage.querySelector(selector);
                    active?.focus({preventScroll: true});
                }
            });
            add(this.help, 'h2', '', t('help'));
            if (this.mode !== 'split') {
                add(this.help, 'p', 'syl-rule', t('intro_' + this.mode));
            }
            for (const key of ['how', 'controls', 'helpkeys', 'pad']) {
                add(this.help, 'p', '', t(key));
            }
            button(this.help, 'syl-primary', t('close'), () => this.help.close());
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
            const box = add(this.stage, 'section', 'syl-notice');
            add(box, 'h2', '', t(key)).setAttribute('role', 'status');
            return box;
        }

        failed() {
            clearTimeout(this.timer);
            const box = this.notice('failed');
            button(box, 'syl-primary', t('retry'), () => window.location.reload());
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
            const panels = add(parent, 'div', 'syl-panels');
            panels.dataset.seats = this.countAll;
            if (this.phase === 'playing' && this.countAll >= 5) {
                panels.classList.add('syl-many');
            }
            return panels;
        }

        lobby() {
            this.phase = 'lobby';
            this.stage.replaceChildren();
            const intro = add(this.stage, 'div', 'syl-intro');
            add(intro, 'h1', '', t('choose'));
            if (this.mode !== 'split') {
                add(intro, 'div', 'syl-explain', t('intro_' + this.mode));
            }
            const group = add(intro, 'div', 'syl-count');
            add(group, 'span', '', t('players'));
            if (this.mode !== 'split') {
                add(group, 'b', '', this.countAll);
                group.classList.add('syl-fixed');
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
                const card = add(panels, 'section', 'syl-card syl-picker');
                card.style.setProperty('--accent', p.accent);
                add(card, 'h2', '', label(p.i) + (this.mode === 'splitteamrace' ? ' · ' + this.teamName(p.i % 2) : ''));
                const choices = add(card, 'div', 'syl-choices');
                p.buttons = p.paths.map((path, index) => {
                    const b = button(choices, '', '', () => this.pick(p, index));
                    b.setAttribute('aria-label', label(p.i) + ' · ' + (index + 1));
                    avatar(b, path);
                    return b;
                });
                this.pick(p, 0);
                if (this.colours.length) {
                    const bar = add(card, 'div', 'syl-palettes');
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
            button(this.stage, 'syl-primary syl-start', t('start') + '  →', () => this.start());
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
                const res = JSON.parse(await this.request('mmogametype_syllable_play', args));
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
                    this.scoreline = add(box, 'div', 'syl-summary');
                    this.players.forEach(p => this.playerHeader(add(box, 'div', 'syl-card'), p));
                    this.duelbox = add(box, 'div', 'syl-duel');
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
                    this.duelbox = add(this.stage, 'div', 'syl-duel');
                    if (!this.shared) {
                        this.players.forEach(p => {
                            p.board = null;
                            this.playerHeader(add(this.panelsNode, 'section', 'syl-card'), p);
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
                add(this.duelbox, 'strong', 'syl-outcome', t('duellast') + ' #' + duel.number + '   ·   ' +
                    t(outcome) + '  ' + duel.score + ' – ' + duel.rival + '   ·   ' + t('bonus') + ' +' + duel.bonus);
            }
            if (duel.status && this.phase === 'playing') {
                add(this.duelbox, 'span', '', t(duel.status));
            }
        }

        /** Each group has a single visible tray but credentials remain per seat. */
        linked(res, origin, fresh) {
            const justFinished = res.round.done && !this.match?.done;
            this.match = res.round;
            this.snapshots = res.boards;
            if (fresh && this.shared) {
                this.panelsNode.dataset.seats = this.match.groups.length;
                this.panelsNode.classList.remove('syl-many');
                this.surfaces = this.match.groups.map((group, i) => this.teamHeader(group, i));
            }
            this.match.groups.forEach((group, index) => {
                const first = group.members[0];
                const p = this.shared ? this.surfaces[index] : this.players[first];
                const board = {...res.boards[first], won: group.won};
                const newBoard = p.board?.key !== board.key;
                const updates = group.members.map(i => res.boards[i].revision).join(',');
                const repaint = newBoard || justFinished || p === origin || updates !== p.updates;
                p.updates = updates;
                p.group = group;
                if (this.shared) {
                    const available = board.clues.filter(c => !c.status).map(c => c.owner);
                    if (group.turn >= 0) {
                        p.i = group.turn;
                    } else if (newBoard || !available.includes(p.i)) {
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
            const p = {i: group.members[0], group, cursor: 0, pending: false};
            p.card = add(this.panelsNode, 'section', 'syl-card syl-team');
            p.card.style.setProperty('--accent', accents[index]);
            const head = add(p.card, 'header', 'syl-person');
            const title = add(head, 'div', 'syl-identity');
            add(title, 'h2', '', this.teamName(index));
            p.round = add(title, 'span', 'syl-round');
            p.roundTotal = add(add(head, 'div', 'syl-stat', t('found')), 'b', 'syl-points');
            p.total = add(add(head, 'div', 'syl-stat', t('periodpoints')), 'b', 'syl-periodscore');
            const strip = add(p.card, 'div', 'syl-roster');
            p.badges = group.members.map(i => {
                const member = this.players[i];
                member.surface = p;
                const badge = button(strip, 'syl-badge', '', () => this.activate(p, i));
                badge.style.setProperty('--seat', member.accent);
                badge.title = label(i);
                badge.dataset.seat = i;
                if (member.paths[member.choice]) {
                    avatar(badge, member.paths[member.choice]);
                }
                add(badge, 'span', 'syl-shortname', label(i));
                member.contribution = add(badge, 'b', 'syl-contribution');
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
                badge.disabled = turn >= 0 ? turn !== i :
                    !this.snapshots[i].clues.some(clue => !clue.status && clue.owner === i);
            });
        }

        /** A seat may only work on its current role. Changing hands clears the local draft. */
        activate(p, seat) {
            if (p.pending || (p.group.turn >= 0 && p.group.turn !== seat)) {
                return false;
            }
            if (p.board.complete || p.i === seat) {
                return true;
            }
            const i = p.board.clues.findIndex(c => !c.status && c.owner === seat);
            if (i < 0) {
                return false;
            }
            this.chooseClue(p, i);
            return true;
        }

        raceSummary(p) {
            p.card.classList.toggle('syl-waiting', this.race && p.board.complete && !this.match.done);
            p.card.classList.toggle('syl-winner', p.group.place === 1);
            if (this.race && p.board.complete && this.match.done) {
                const place = p.group.place === 1 ? t('winner') : t('place') + ' #' + p.group.place;
                p.note.textContent = place + '  ·  ' + t('finish') + ' #' + p.group.finish;
            }
        }

        playerHeader(card, p) {
            p.card = card;
            if (this.mode === 'split' && this.phase === 'playing') {
                card.dataset.mmogameMultiSeat = String(p.i);
                card.addEventListener('mmogame-multi-key', event => this.keyDown(event, p.i));
            }
            p.pending = false;
            card.style.setProperty('--accent', p.accent);
            const head = add(card, 'header', 'syl-person');
            if (p.paths[p.choice]) {
                avatar(head, p.paths[p.choice]);
            }
            const identity = add(head, 'div', 'syl-identity');
            add(identity, 'h2', '', label(p.i));
            p.round = add(identity, 'span', 'syl-round');
            p.points = add(add(head, 'div', 'syl-stat', t('score')), 'b', 'syl-points');
            p.rank = add(add(head, 'div', 'syl-stat', t('rank')), 'b', 'syl-rank');
        }

        /** Repaint the submitting panel, preserving other pupils' in-progress answers. */
        paint(p, board, feedback) {
            const fresh = p.board?.key !== board.key;
            const last = fresh ? null : board.clues[p.active];
            const restore = p.area?.contains(document.activeElement) && document.activeElement.matches(':focus-visible');
            p.board = board;
            p.round.textContent = t('board') + ' ' + board.number;
            p.draft = [];
            p.confirm = null;
            p.area?.remove();
            p.area = add(p.card, 'div', 'syl-area');
            p.note = add(p.area, 'div', 'syl-note');
            p.note.setAttribute('role', 'status');
            if (board.complete) {
                const waiting = this.race && !this.match.done;
                const end = add(p.area, 'section', 'syl-final');
                add(end, 'h3', '', t('found') + '  ' + board.won + ' / ' + board.clues.length);
                if (!waiting) {
                    const review = add(end, 'ol', 'syl-review');
                    board.clues.forEach(c => {
                        const row = add(review, 'li', 'syl-' + c.status);
                        add(row, 'span', 'syl-no', c.status === 'found' ? '✓' : '–');
                        const text = add(row, 'div', '');
                        add(text, 'strong', '', c.word);
                        add(text, 'span', '', c.parts.join(' · '));
                        add(text, 'small', '', c.text);
                        if (c.by !== undefined) {
                            add(row, 'small', '', label(c.by));
                        }
                        row.title = t(c.status === 'shown' ? 'shown' : 'correct');
                    });
                    const next = button(end, 'syl-primary syl-next', t(this.match ? 'nextround' : 'next') + '  →',
                        () => this.transmit('next', p));
                    if (restore) {
                        next.focus({preventScroll: true});
                    }
                }
                this.say(p, waiting ? 'roundwait' : 'complete');
                return;
            }
            if (!last || last.status || (last.owner !== undefined && last.owner !== p.i)) {
                p.active = board.clues.findIndex(c => !c.status && (c.owner === undefined || c.owner === p.i));
            }
            const play = add(p.area, 'div', 'syl-play');
            const prompt = add(play, 'div', 'syl-prompt');
            const prev = button(prompt, 'syl-arrow', '', () => this.browse(p, -1, true));
            icon(prev, 'M15 5l-7 7 7 7');
            prev.setAttribute('aria-label', t('prevclue'));
            p.prompt = add(prompt, 'h3', 'syl-question');
            p.prompt.setAttribute('aria-live', 'polite');
            const next = button(prompt, 'syl-arrow', '', () => this.browse(p, 1, true));
            icon(next, 'M9 5l7 7-7 7');
            next.setAttribute('aria-label', t('nextclue'));
            prev.disabled = next.disabled = board.clues.filter(c => !c.status).length < 2;
            p.answer = add(play, 'div', 'syl-answer');
            p.answer.setAttribute('role', 'group');
            p.answer.setAttribute('aria-label', t('answer'));
            p.tray = add(play, 'div', 'syl-tray');
            p.tray.setAttribute('role', 'group');
            p.tray.setAttribute('aria-label', t('tiles'));
            p.tray.dir = 'ltr';
            p.tray.style.setProperty('--tile-size', Math.max(3, ...board.tiles.map(tile => tile.length)) + 'ch');
            p.tiles = board.tiles.map((tile, i) => {
                const b = button(p.tray, 'syl-tile', '', () => this.select(p, i));
                b.dataset.index = i;
                add(b, 'span', '', tile);
                b.qty = add(b, 'small', 'syl-qty');
                return b;
            });
            const tools = add(play, 'div', 'syl-tools');
            p.undo = button(tools, 'syl-undo', t('undo'), () => this.cancel(p));
            icon(p.undo, 'M9 5L3 11l6 6M4 11h10a7 7 0 0 1 7 7');
            p.clear = button(tools, 'syl-clear', t('clear'), () => this.cancel(p, true));
            icon(p.clear, 'M6 6l12 12M6 18L18 6');
            p.show = button(tools, 'syl-show', t('show'), () => this.askReveal(p));
            icon(p.show, 'M2 12Q12 -3 22 12Q12 27 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0Z');
            p.verify = add(play, 'div', 'syl-verify');
            add(p.verify, 'strong', '', t('confirm'));
            p.no = button(p.verify, 'syl-cancel', t('cancel'), () => this.cancel(p));
            button(p.verify, 'syl-give', t('show'), () => this.transmit('reveal', p, {clue: p.confirm}));
            p.side = add(p.area, 'section', 'syl-side');
            const heading = add(p.side, 'div', 'syl-listhead');
            add(heading, 'h3', '', t('clues'));
            const done = board.clues.filter(c => c.status).length;
            add(heading, 'span', 'syl-progress', done + ' / ' + board.clues.length);
            const list = add(p.side, 'div', 'syl-clues');
            p.rows = board.clues.map((c, i) => {
                const row = button(list, 'syl-clue syl-' + (c.status || 'unseen'), '', () => this.chooseClue(p, i));
                row.disabled = Boolean(c.status);
                const owner = c.owner ?? c.by;
                const sign = c.status === 'found' ? '✓' : (c.status === 'shown' ? '–' : i + 1);
                add(row, 'span', 'syl-no', sign);
                const box = add(row, 'span', 'syl-text');
                add(box, 'span', '', c.text);
                const detail = c.status ? (c.parts?.join(' · ') || t(c.status === 'shown' ? 'shown' : 'correct')) :
                    c.length + ' ' + t('syllables');
                add(box, 'small', '', detail);
                row.title = c.text + ' · ' + detail;
                if (owner !== undefined) {
                    const badge = add(row, 'span', 'syl-owner', owner + 1);
                    badge.setAttribute('aria-label', label(owner));
                    badge.style.setProperty('--seat', this.players[owner].accent);
                    row.dataset.owner = owner;
                    row.title = label(owner) + ' · ' + row.title;
                }
                row.setAttribute('aria-label', row.title);
                return row;
            });
            if (!this.shared && p.i < 2) {
                add(p.side, 'small', 'syl-keys', t(p.i === 0 ? 'keyleft' : 'keyright'));
            }
            p.cursor = fresh ? board.counts.findIndex(n => n > 0) : p.cursor;
            this.renderDraft(p);
            this.say(p, feedback || 'hint', last);
            if (restore) {
                p.tiles[p.cursor].focus({preventScroll: true});
            }
        }

        /** Display the current clue, the chosen sequence and the remaining uses of each tile. */
        renderDraft(p) {
            const c = p.board.clues[p.active];
            p.prompt.textContent = c.text;
            p.rows.forEach((row, i) => row.setAttribute('aria-pressed', i === p.active));
            p.answer.replaceChildren();
            const left = p.board.counts.slice();
            p.draft.forEach(i => left[i]--);
            for (let i = 0; i < c.length; i++) {
                const filled = i < p.draft.length;
                const slot = add(p.answer, 'span', 'syl-slot', filled ? p.board.tiles[p.draft[i]] : '');
                slot.classList.toggle('syl-filled', filled);
                slot.classList.toggle('syl-target', i === p.draft.length);
                slot.setAttribute('aria-label', (i + 1) + ' / ' + c.length + ' ' + slot.textContent);
            }
            const hasFocus = p.tray.contains(document.activeElement);
            p.tiles.forEach((el, i) => {
                el.disabled = left[i] <= 0 || p.confirm !== null;
                el.qty.textContent = left[i] > 1 ? '×' + left[i] : '';
                el.setAttribute('aria-label', p.board.tiles[i] + ' · ' + t('remaining') + ' ' + left[i]);
            });
            p.undo.disabled = p.clear.disabled = !p.draft.length || p.confirm !== null;
            p.show.disabled = p.confirm !== null;
            p.verify.hidden = p.confirm === null;
            if (p.confirm === null && !left[p.cursor]) {
                p.cursor = left.findIndex(n => n > 0);
            }
            this.move(p, p.cursor, p.keyboard);
            if (hasFocus && p.keyboard && p.confirm === null) {
                p.tiles[p.cursor]?.focus({preventScroll: true});
            }
        }

        chooseClue(p, i) {
            const clue = p.board.clues[i];
            if (p.pending || p.board.complete || !clue || clue.status || i === p.active) {
                return;
            }
            if (clue.owner !== undefined && p.i !== clue.owner) {
                this.players[p.i].cursor = p.cursor;
                p.i = clue.owner;
                p.cursor = this.players[p.i].cursor;
                this.markSeat(p);
            }
            p.active = i;
            p.confirm = null;
            p.draft = [];
            this.renderDraft(p);
            this.say(p, 'hint');
        }

        browse(p, step, anySeat = false) {
            if (p.pending || p.board.complete) {
                return;
            }
            const n = p.board.clues.length;
            for (let offset = 1; offset < n; offset++) {
                const i = (p.active + offset * step + n) % n;
                const c = p.board.clues[i];
                if (!c.status && (anySeat || c.owner === undefined || c.owner === p.i)) {
                    this.chooseClue(p, i);
                    return;
                }
            }
        }

        say(p, key, last = null) {
            const scored = key === 'correct' || key === 'shown';
            const solution = scored && last?.parts ? '  ' + last.parts.join(' · ') : '';
            let message = t(key) + solution;
            if (this.shared && !p.board.complete) {
                const next = (this.mode === 'splitrelay' ? t('turn') + ' ' : '') + label(p.i);
                message = scored ? t(key) + solution + '   →   ' + next : next + ' · ' + t(key);
            }
            p.note.textContent = message;
            p.note.dataset.status = key;
        }

        askReveal(p) {
            if (p.pending || p.board.complete || p.confirm !== null) {
                return;
            }
            p.confirm = p.active;
            this.renderDraft(p);
            if (p.keyboard) {
                p.verify.querySelector('.syl-give').focus({preventScroll: true});
            } else {
                p.no.focus({preventScroll: true});
            }
        }

        cancel(p, all = false) {
            if (p.pending || p.board.complete) {
                return;
            }
            const closing = p.confirm !== null;
            if (closing) {
                p.confirm = null;
            } else if (all) {
                p.draft = [];
            } else if (p.draft.length) {
                p.cursor = p.draft.pop();
            }
            this.renderDraft(p);
            if (closing && p.keyboard) {
                p.tiles[p.cursor].focus({preventScroll: true});
            }
            this.say(p, 'hint');
        }

        select(p, i) {
            if (p.pending || p.board.complete || p.confirm !== null || !p.tiles[i] || p.tiles[i].disabled) {
                return;
            }
            p.cursor = i;
            p.draft.push(i);
            this.renderDraft(p);
            if (p.draft.length === p.board.clues[p.active].length) {
                this.transmit('select', p, {clue: p.active, order: p.draft.join(',')});
            } else {
                this.say(p, 'hint');
            }
        }

        move(p, index, visible) {
            p.cursor = index;
            p.tiles.forEach((el, i) => {
                el.tabIndex = i === index ? 0 : -1;
                el.classList.toggle('syl-cursor', i === index && Boolean(visible));
            });
        }

        /** Follow the actual responsive tray geometry and skip exhausted tiles. */
        navigate(p, cmd) {
            const dx = (cmd - 1) % 3 - 1;
            const dy = 1 - Math.floor((cmd - 1) / 3);
            const current = p.tiles[p.cursor];
            const options = [];
            p.tiles.forEach((el, i) => {
                if (el.disabled || i === p.cursor) {
                    return;
                }
                const x = el.offsetLeft - current.offsetLeft;
                const y = el.offsetTop - current.offsetTop;
                const along = x * dx + y * dy;
                const across = Math.abs(x * dy - y * dx);
                if (along > 0) {
                    options.push({i, distance: along + 3 * across});
                }
            });
            options.sort((a, b) => a.distance - b.distance);
            this.move(p, options[0]?.i ?? p.cursor, true);
            const tile = p.tiles[p.cursor];
            tile.focus({preventScroll: true});
            if (p.tray.scrollHeight > p.tray.clientHeight) {
                p.tray.scrollTop = tile.offsetTop - p.tray.clientHeight / 2 + tile.offsetHeight / 2;
            }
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
                    && !e.target.classList.contains('syl-tile') && e.target.matches(':focus-visible')
                    && !(e.target.closest('.syl-verify') && e.target.classList.contains('syl-give')))) {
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
            if (this.shared) {
                const surface = p.surface;
                if (!this.activate(surface, p.i)) {
                    return;
                }
                p = surface;
            }
            p.keyboard = true;
            if (p.board.complete && cmd !== 5) {
                return;
            }
            if (cmd === 11 || cmd === 12) {
                this.browse(p, cmd === 11 ? -1 : 1);
            } else if (cmd === 13) {
                this.askReveal(p);
            } else if (cmd === 0) {
                this.cancel(p);
            } else if (cmd === 5 && p.confirm !== null) {
                this.transmit('reveal', p, {clue: p.confirm});
            } else if (cmd === 5 && p.board.complete && (!this.match || this.match.done)) {
                this.transmit('next', p);
            } else if (!p.board.complete && cmd === 5) {
                this.select(p, p.cursor);
            } else if (!p.board.complete && p.confirm === null) {
                this.navigate(p, cmd);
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
