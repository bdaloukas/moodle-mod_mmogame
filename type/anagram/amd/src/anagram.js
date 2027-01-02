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
 * Common Anagram board, admission, feedback and asynchronous duel display.
 *
 * @module mmogametype_anagram/anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_mmogame/mmogamesplit', 'core/ajax', 'core/str'], function(MmoGameSplit, Ajax, Str) {
    const component = 'mmogametype_anagram';
    const names = ['pluginname', 'players', 'player', 'start', 'points', 'rank', 'progress', 'hint', 'skip', 'shuffle',
        'clear', 'next', 'correct', 'retry', 'skipped', 'waiting', 'emptybank', 'error', 'reload', 'instruction', 'space',
        'answer', 'tiles', 'checking', 'difficulty', 'back', 'results', 'mode_split', 'mode_alone', 'mode_aduel',
        'you', 'opponent', 'backsolo', 'practice', 'duelhelp', 'nextduel', 'wrong', 'bonus', 'recent', 'challenge',
        'replay', 'won', 'lost', 'draw', 'pending', 'ready', 'round', 'roundpoints', 'word',
        'mode_splitteamrace', 'teamracea', 'teamraceb', 'teamracehelp', 'teamracepoints', 'teamraceanswer',
        'teamracelead', 'teamracewinner', 'teamracetie', 'teamraceempty', 'teamracepass', 'teamracelocked', 'teamraceseats',
        'mode_majority', 'majorityhelp', 'majorityneed', 'majorityvotes', 'majoritypass', 'majoritydiscuss',
        'mode_unanimity', 'unanimityhelp', 'unanimitykeys', 'voteballot', 'votecount', 'votediscuss', 'votefirst',
        'votekeep', 'votelocked', 'voteold', 'votepass', 'votesaving', 'votewrong',
        'mode_splitrelay', 'relayhelp', 'relayturn', 'relaynext', 'relaymiss', 'relaypassed', 'relaypass',
        'relaylast', 'relayend', 'relayattempt', 'relaykeys',
        'mode_splitcoop', 'coopcontrols', 'coophelp', 'coopanswer', 'coopempty', 'coopundo', 'coopvote', 'coopunvote', 'coopscore',
        'coopvotes', 'coopretry', 'coopkeys',
        'mode_splitrace', 'racefirst', 'racehelp', 'racelocked', 'racerequired', 'raceskip', 'racetie', 'racewrong', 'answered'];

    return class MmoGameAnagram extends MmoGameSplit {
        async gateOpen(mmogameid, pin, kinduser, user, modeparams) {
            this.labels = {};
            this.countAll = 1;
            this.controls = [];
            this.queue = new Map();
            this.focusSlot = 0;
            this.stopped = false;
            this.racing = this.gameMode === 'splitrace';
            this.teamRace = this.gameMode === 'splitteamrace';
            this.cooperative = this.gameMode === 'splitcoop' || this.teamRace;
            this.relaying = this.gameMode === 'splitrelay';
            this.voting = ['unanimity', 'majority'].includes(this.gameMode);
            this.teamMode = this.cooperative || this.relaying || this.voting;
            this.sharedWord = this.racing || this.teamMode;
            this.shared = this.gameMode === 'split' || this.sharedWord;
            this.duelling = this.gameMode === 'aduel';
            this.beginRound = false;
            // Moodle still needs its page nodes while initialising the activity header.
            this.body.classList.add('mmogame-anagram', 'an-mode-' + this.gameMode);
            this.root = this.element(this.body, 'div', 'an-root');
            try {
                const labels = await Str.get_strings(names.map(key => ({key, component})));
                names.forEach((key, index) => {
                    this.labels[key] = labels[index];
                });
                const params = this.shared && modeparams ? JSON.parse(modeparams) : {};
                const count = Number(params?.splitx || 1) * Number(params?.splity || 1);
                this.countAll = Number.isInteger(count) && count > 0 && count <= (this.gameMode === 'split' ? 9 : 8) ? count : 1;
                this.prepareGate();
                document.addEventListener('keydown', event => this.keydown(event));
                window.addEventListener('resize', () => this.resizeGrid());
                window.addEventListener('gamepadconnected', () => this.listenPads());
                this.listenPads();
                await super.gateOpen(mmogameid, pin, kinduser, user);
            } catch (error) {
                this.showError();
            }
        }

        prepareGate() {
            this.countY = this.countAll === 9 ? 3 : this.countAll <= 2 ? 1 : 2;
            this.countX = Math.ceil(this.countAll / this.countY);
            const capacity = this.gateChoiceCapacity();
            this.countPalettes = capacity.palettes;
            this.countXavatars = capacity.avatars;
            this.countYavatars = 1;
        }

        element(parent, tag, classnames, text) {
            const node = this.createDOMElement(tag, {parent, classnames});
            if (text !== undefined) {
                node.textContent = text;
            }
            return node;
        }

        button(parent, classnames, label, action) {
            const node = this.element(parent, 'button', classnames, label);
            node.type = 'button';
            node.addEventListener('click', action);
            return node;
        }

        avatar(parent, path) {
            const image = this.element(parent, 'img', 'an-avatar');
            image.src = 'assets/avatars/' + path;
            image.alt = '';
            image.draggable = false;
            return image;
        }

        setColors(colors) {
            super.setColors(colors);
            this.body.style.setProperty('--an-bg', this.getColorHex(colors[0]));
            this.body.style.setProperty('--an-on-bg', this.getContrastingColor(colors[0]));
            this.body.style.setProperty('--an-accent', this.getColorHex(colors[3]));
            this.body.style.setProperty('--an-on-accent', this.getContrastingColor(colors[3]));
            this.body.style.setProperty('--an-light', this.getColorHex(colors[4]));
        }

        resizeGrid() {
            if (!this.grid) {
                return;
            }
            const landscape = window.innerWidth >= window.innerHeight;
            const maxColumns = Math.max(1, Math.floor(window.innerWidth / 264));
            const columns = Math.min(maxColumns, landscape ? this.countX : this.countY);
            this.grid.style.setProperty('--an-cols', columns);
            this.grid.classList.toggle('an-many', this.countAll > 2);
            this.grid.style.setProperty('--an-rows', Math.ceil(this.countAll / columns));
        }

        shell(gate) {
            this.root.replaceChildren();
            const main = this.element(this.root, 'main', 'an-shell');
            this.bar = this.element(main, 'header', 'an-bar');
            const title = this.element(this.bar, 'h1', 'an-title', this.labels['mode_' + this.gameMode]);
            if (!gate) {
                title.title = this.cooperative ? this.labels.coopkeys : this.labels.instruction;
                this.button(this.bar, 'an-back', this.shared ? this.labels.back : this.labels.backsolo,
                    () => window.location.reload());
            }
            this.grid = this.element(main, 'div', 'an-grid');
            this.resizeGrid();
        }

        gateCreateScreen() {
            if (!this.sessionkeys || this.sessionkeys.length !== this.countAll || this.info.numavatars.some(n => !n)) {
                this.showError();
                return;
            }
            this.shell(true);
            this.screen = 0;
            if (this.shared) {
                const label = this.element(this.bar, 'label', 'an-count', this.labels.players);
                const select = this.element(label, 'select', 'mmogame-select-split');
                const minimum = this.teamRace ? 4 : this.sharedWord ? 2 : 1;
                for (let count = minimum; count <= (this.gameMode === 'split' ? 9 : 8); count++) {
                    select.add(new Option(count, count, false, count === this.countAll));
                }
                select.addEventListener('change', () => {
                    select.disabled = true;
                    this.countAll = Number(select.value);
                    this.prepareGate();
                    this.grid.replaceChildren();
                    this.start.disabled = true;
                    this.gateSendStartSessions();
                });
            }
            const palettes = this.element(this.bar, 'div', 'an-palettes');
            this.info.colorpalettes.forEach((values, i) => {
                const colors = this.sortColors(values.split(',').map(Number));
                const btn = this.button(palettes, 'an-palette', '', () => {
                    this.setColors(colors);
                    for (const other of palettes.children) {
                        other.setAttribute('aria-pressed', String(other === btn));
                    }
                });
                btn.setAttribute('aria-label', this.getStringM('js_palette') + ' ' + (i + 1));
                const canvas = this.element(btn, 'canvas', 'an-swatches');
                canvas.width = 75;
                canvas.height = 36;
                this.showColorPalette(canvas, colors);
            });
            this.start = this.button(this.bar, 'an-start mmogame-button-run', this.labels.start + '  ▶', () => this.play());
            this.splits = [];
            for (let pos = 0; pos < this.countAll; pos++) {
                const panel = this.element(this.grid, 'section', 'an-panel an-gate');
                const heading = this.shared ? this.labels.player + ' ' + (pos + 1) : this.labels.you;
                this.element(panel, 'h2', 'an-name', heading);
                if (!this.shared) {
                    this.element(panel, 'p', 'an-intro', this.duelling ? this.labels.duelhelp : this.labels.practice);
                }
                const choices = this.element(panel, 'div', 'an-choices');
                const sp = {panel, choices, avatarbuttons: [], order: []};
                this.splits.push(sp);
                for (let i = 0; i < this.info.numavatars[pos]; i++) {
                    const offset = this.gategetavatar(pos, i);
                    const btn = this.button(choices, 'an-choice', '', () => this.chooseAvatar(pos, i));
                    btn.setAttribute('aria-label', heading + ' · ' + (i + 1));
                    this.avatar(btn, this.info.avatars[offset]);
                    sp.avatarbuttons.push(btn);
                }
                this.chooseAvatar(pos, 0);
            }
        }

        chooseAvatar(pos, index) {
            const sp = this.splits[pos];
            sp.avatarpos = index;
            sp.avatarid = this.info.avatarids[this.gategetavatar(pos, index)];
            sp.avatarbuttons.forEach((button, i) => button.setAttribute('aria-pressed', String(i === index)));
        }

        play() {
            if (this.screen !== 0 || this.start.disabled) {
                return;
            }
            this.screen = 1;
            this.start.disabled = true;
            this.shell(false);
            this.splits.forEach((sp, index) => {
                sp.panel = this.element(this.grid, 'section', 'an-panel mmogame-split');
                sp.panel.setAttribute('aria-label', this.shared ? this.labels.player + ' ' + (index + 1) : this.labels.you);
                if (this.gameMode === 'split') {
                    sp.panel.dataset.mmogameMultiSeat = String(index);
                    sp.panel.addEventListener('mmogame-multi-key', event => this.keydown(event, index));
                }
                sp.panel.addEventListener('pointerdown', () => {
                    this.focusSlot = index;
                });
                sp.panel.addEventListener('focusin', () => {
                    this.focusSlot = index;
                });
                sp.index = index;
                sp.cursor = 0;
                sp.stats = this.element(sp.panel, 'header', 'an-stats');
                if (this.duelling) {
                    sp.round = this.element(sp.panel, 'div', 'an-round');
                    sp.round.setAttribute('aria-live', 'polite');
                    sp.recent = this.element(sp.panel, 'div', 'an-recent');
                }
                sp.content = this.element(sp.panel, 'div', 'an-play');
            });
            this.request(true);
        }

        // Serialize station requests. A second player's move may arrive while the first move is being saved.
        async request(initial = false) {
            if (this.busy || this.stopped) {
                return;
            }
            clearTimeout(this.timer);
            this.busy = true;
            const moves = Array.from(this.queue.values());
            this.queue.clear();
            const begin = initial || this.beginRound || this.state !== 1;
            this.beginRound = false;
            const call = this.service(moves, initial, begin);
            try {
                const data = await Ajax.call([call], true, true, false)[0];
                const changed = this.period !== data.numgame || this.state !== data.state;
                this.period = data.numgame;
                this.state = data.state;
                if (changed) {
                    this.queue.clear();
                }
                if (this.sharedWord && !this.checkRoster(data.required)) {
                    return;
                }
                if (this.relaying) {
                    this.updateRelay(data);
                    return;
                }
                if (this.cooperative) {
                    this.updateCoop(data, moves, changed);
                    return;
                }
                if (this.racing) {
                    this.updateRace(data);
                } else if (this.voting) {
                    this.updateVote(data);
                }
                data.players.forEach((player, pos) => {
                    const sp = this.splits[pos];
                    this.stats(sp, player, data.countqueries);
                    const current = player.attempts[0];
                    if (this.duelling) {
                        this.roundStats(sp, player);
                        if (changed && this.state === 1 && data.countqueries && !current && !player.duel) {
                            this.beginRound = true;
                        }
                    }
                    const submitted = moves.some(move => move.slot === pos);
                    if (changed || submitted || current?.attemptkey !== sp.board?.attemptkey || !sp.rendered ||
                            ((this.racing || this.voting) && sp.result !== player.result)) {
                        sp.result = player.result;
                        this.queue.delete(pos);
                        sp.board = current;
                        sp.rendered = true;
                        sp.locked = false;
                        sp.order = [];
                        sp.cursor = 0;
                        this.render(sp, player, data.countqueries);
                    }
                });
            } catch (error) {
                this.showError();
            } finally {
                this.busy = false;
                if (!this.stopped) {
                    this.timer = setTimeout(() => this.request(), this.queue.size || this.beginRound ? 0 :
                        (this.state === 1 && !this.duelling ? 12000 : 4000));
                }
            }
        }

        service(moves, initial, begin) {
            if (this.shared) {
                const args = {sessionkeys: this.sessionkeys};
                if (moves.length) {
                    args.answers = moves;
                } else if (initial) {
                    args.avatarids = this.splits.map(sp => sp.avatarid);
                }
                return {methodname: component + (moves.length ? '_send_answers_split' : '_get_attempts_split'), args};
            }
            const sessionkey = this.sessionkeys[0];
            if (moves.length) {
                const {attemptkey, order, skip} = moves[0];
                return {methodname: component + '_set_answer', args: {sessionkey, attemptkey, order, skip}};
            }
            const avatarid = initial ? this.splits[0].avatarid : 0;
            return {methodname: component + '_get_attempt', args: {sessionkey, avatarid, begin}};
        }

        outcome(duel) {
            if (duel.mine === duel.other) {
                return this.labels.draw;
            }
            return duel.mine > duel.other ? this.labels.won : this.labels.lost;
        }

        roundStats(sp, player) {
            const {duel, recent} = player;
            const signature = JSON.stringify([duel, recent, this.state]);
            if (sp.roundSignature === signature) {
                return;
            }
            sp.roundSignature = signature;
            sp.round.replaceChildren();
            sp.recent.replaceChildren();
            if (duel) {
                const complete = duel.done === duel.total;
                const matched = duel.other >= 0;
                let title = matched ? this.labels.replay : this.labels.challenge;
                if (complete) {
                    title = matched ? this.outcome(duel) : this.labels.pending;
                }
                const summary = this.element(sp.round, 'div', 'an-duel-summary');
                this.element(summary, 'strong', 'an-duel-title', title);
                if (!complete) {
                    const step = this.labels.word + ' ' + (duel.done + 1) + ' / ' + duel.total;
                    this.element(summary, 'span', 'an-duel-step', step);
                }
                const score = this.element(sp.round, 'div', 'an-duel-score');
                this.element(score, 'span', 'an-score-label', matched ? this.labels.you : this.labels.roundpoints);
                this.element(score, 'strong', 'an-round-value', matched ? duel.mine + ' – ' + duel.other : duel.mine);
                if (matched) {
                    this.element(score, 'span', 'an-score-label', this.labels.opponent);
                    if (duel.avatar) {
                        this.avatar(score, duel.avatar);
                    }
                }
            }
            if (recent) {
                this.element(sp.recent, 'span', 'an-previous', this.labels.recent);
                this.element(sp.recent, 'strong', 'an-previous-score', recent.mine + ' – ' + recent.other);
                this.element(sp.recent, 'span', 'an-outcome', this.outcome(recent));
            }
        }

        stats(sp, player, total) {
            sp.stats.replaceChildren();
            this.avatar(sp.stats, player.avatar);
            this.element(sp.stats, 'strong', 'an-name', this.shared ? this.labels.player + ' ' + (sp.index + 1) : this.labels.you);
            const values = [[this.labels.points, player.grade], [this.labels.rank, '#' + player.rank],
                [this.labels.progress, player.mastered + '/' + total]];
            values.forEach(([caption, value]) => {
                const box = this.element(sp.stats, 'div', 'an-stat');
                this.element(box, 'span', 'an-caption', caption);
                this.element(box, 'strong', 'an-value', value);
            });
        }

        render(sp, player, total) {
            const el = sp.content;
            el.replaceChildren();
            sp.next = null;
            if (this.state !== 1 || (!sp.board && (!this.duelling || !total))) {
                const message = this.state === 2 ? this.labels.results : (this.state === 0 ? this.labels.waiting : this.labels.emptybank);
                this.element(el, 'p', 'an-message', message).setAttribute('role', 'status');
                return;
            }
            if (['correct', 'bonus', 'wrong', 'skipped'].includes(player.result)) {
                const solved = player.result === 'correct' || player.result === 'bonus';
                const feedback = this.element(el, 'div', 'an-feedback' + (solved ? ' an-success' : ''));
                feedback.setAttribute('role', 'status');
                this.element(feedback, 'strong', 'an-result', this.labels[player.result]);
                this.element(feedback, 'p', 'an-solution', player.solution);
                if (sp.board) {
                    sp.next = this.button(el, 'an-primary', this.labels.next + '  →', () => this.draw(sp, total, false));
                    return;
                }
            }
            if (!sp.board) {
                const label = player.duel ? this.labels.nextduel : this.labels.ready;
                sp.next = this.button(el, 'an-primary an-next-round', label + '  →', () => {
                    sp.next.disabled = true;
                    this.beginRound = true;
                    this.request();
                });
                return;
            }
            this.draw(sp, total, player.result === 'retry');
        }

        draw(sp, total, retry) {
            const board = sp.board;
            sp.content.replaceChildren();
            sp.next = null;
            sp.pool = board.letters.map((letter, i) => i);
            const clue = this.element(sp.content, 'div', 'an-clue', board.definition || this.labels.instruction);
            clue.title = this.labels.difficulty + ' ' + board.difficulty + '/' + total;
            const instruction = this.voting && this.countAll > 2 ? '' : this.labels.instruction;
            sp.message = this.element(sp.content, 'div', 'an-message' + (retry ? ' an-retry' : ''),
                retry ? this.labels.retry : instruction);
            sp.message.setAttribute('aria-live', 'polite');
            sp.bank = this.element(sp.content, 'div', 'an-tiles an-bank');
            sp.bank.setAttribute('aria-label', this.labels.tiles);
            sp.answer = this.element(sp.content, 'div', 'an-tiles an-answer');
            sp.answer.setAttribute('aria-label', this.labels.answer);
            const actions = this.element(sp.content, 'div', 'an-actions');
            this.button(actions, 'an-clear', this.labels.clear, () => {
                if (!sp.locked) {
                    sp.order = [];
                    this.paint(sp);
                }
            });
            this.button(actions, 'an-shuffle', this.labels.shuffle, () => {
                if (!sp.locked) {
                    for (let i = sp.pool.length - 1; i > 0; i--) {
                        const j = Math.floor(Math.random() * (i + 1));
                        [sp.pool[i], sp.pool[j]] = [sp.pool[j], sp.pool[i]];
                    }
                    this.paint(sp);
                }
            });
            if (board.tip) {
                this.button(actions, 'an-hint', this.labels.hint, () => {
                    if (!sp.locked) {
                        sp.message.textContent = sp.message.textContent === board.tip ? instruction : board.tip;
                    }
                });
            }
            this.button(actions, 'an-skip', this.labels.skip, () => this.submit(sp, true));
            this.paint(sp);
        }

        paint(sp) {
            sp.bank.replaceChildren();
            sp.answer.replaceChildren();
            const tile = (row, index, action) => {
                const letter = sp.board.letters[index];
                const btn = this.button(row, 'an-tile', letter === ' ' ? '␣' : letter, action);
                if (letter === ' ') {
                    btn.setAttribute('aria-label', this.labels.space);
                }
                return btn;
            };
            sp.pool.forEach((index, i) => {
                const btn = tile(sp.bank, index, () => this.pick(sp, index));
                if (sp.order.includes(index)) {
                    btn.disabled = true;
                    btn.classList.add('an-used');
                }
                if (sp.pad && i === sp.cursor) {
                    btn.classList.add('an-cursor');
                }
            });
            sp.board.letters.forEach((letter, i) => {
                if (i < sp.order.length) {
                    tile(sp.answer, sp.order[i], () => this.remove(sp, i));
                } else {
                    this.element(sp.answer, 'span', 'an-tile an-empty', '');
                }
            });
        }

        pick(sp, index) {
            if (sp.locked || sp.next || sp.order.includes(index) || !sp.pool.includes(index)) {
                return;
            }
            sp.order.push(index);
            if (sp.order.length < sp.pool.length) {
                this.moveCursor(sp, 1);
            }
            this.paint(sp);
            if (sp.order.length === sp.pool.length) {
                this.submit(sp, false);
            }
        }

        remove(sp, i) {
            if (!sp.locked && !sp.next && i >= 0) {
                sp.cursor = sp.pool.indexOf(sp.order[i]);
                sp.order.splice(i, 1);
                this.paint(sp);
            }
        }

        submit(sp, skip) {
            if (sp.locked || !sp.board || sp.next) {
                return;
            }
            sp.locked = true;
            sp.message.textContent = this.labels.checking;
            sp.content.querySelectorAll('button').forEach(button => {
                button.disabled = true;
            });
            this.queue.set(sp.index, {
                slot: sp.index, attemptkey: sp.board.attemptkey, order: skip ? [] : sp.order.slice(), skip,
            });
            this.request();
        }

        moveCursor(sp, direction) {
            const n = sp.pool.length;
            for (let i = 0; i < n; i++) {
                sp.cursor = (sp.cursor + n + direction) % n;
                if (!sp.order.includes(sp.pool[sp.cursor])) {
                    return;
                }
            }
        }

        keydown(event, assignedSeat = null) {
            if (event.altKey || event.ctrlKey || event.metaKey || event.isComposing || event.repeat || this.screen !== 1 ||
                this.stopped || this.state !== 1) {
                return;
            }
            // In voting modes the second player uses the physical keypad even with Num Lock off.
            const padDigit = this.voting && /^Numpad[1-9]$/.test(event.code);
            const digit = padDigit ? event.code.slice(-1) : event.key;
            const number = /^[1-9]$/.test(digit);
            const numpad = padDigit || event.location === KeyboardEvent.DOM_KEY_LOCATION_NUMPAD;
            if (padDigit) {
                event.preventDefault();
            }
            let pos = this.focusSlot;
            if (assignedSeat !== null) {
                pos = assignedSeat;
            } else if (this.relaying) {
                pos = this.activeSeat;
            } else if (numpad && this.splits.length > 1) {
                pos = 1;
            } else if (number) {
                pos = 0;
            }
            const sp = this.splits[pos];
            if (!sp || sp.locked) {
                return;
            }
            if (sp.next) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    sp.next.click();
                }
                return;
            }
            if (!sp.board) {
                return;
            }
            if (event.key === 'Backspace') {
                event.preventDefault();
                this.remove(sp, sp.order.length - 1);
            } else if (number) {
                event.preventDefault();
                this.pick(sp, sp.pool[Number(digit) - 1]);
            } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                event.preventDefault();
                sp.pad = true;
                this.moveCursor(sp, event.key === 'ArrowLeft' ? -1 : 1);
                this.paint(sp);
            } else if (event.key === 'Enter' && sp.pad) {
                event.preventDefault();
                this.pick(sp, sp.pool[sp.cursor]);
            } else if (event.key.length === 1) {
                const fold = letter => letter.normalize('NFC').toUpperCase();
                const plain = letter => fold(letter).normalize('NFD').replace(/\p{M}/gu, '');
                const available = sp.pool.filter(i => !sp.order.includes(i));
                const index = available.find(i => fold(sp.board.letters[i]) === fold(event.key))
                    ?? available.find(i => plain(sp.board.letters[i]) === plain(event.key));
                if (index !== undefined) {
                    event.preventDefault();
                    this.pick(sp, index);
                }
            }
        }

        listenPads() {
            if (this.padLoop || !navigator.getGamepads) {
                return;
            }
            const frame = () => {
                let pads;
                try {
                    pads = Array.from(navigator.getGamepads()).filter(Boolean);
                } catch {
                    // An embedded page can disallow gamepads via Permissions Policy.
                    this.padLoop = null;
                    return;
                }
                if (!pads.length || this.stopped) {
                    this.padLoop = null;
                    return;
                }
                pads.forEach((pad, index) => {
                    if (this.teamMode) {
                        // A disconnected controller must not transfer its neighbour to a different seat.
                        this.padSlots = this.padSlots || new Map();
                        if (!this.padSlots.has(pad.index)) {
                            this.padSlots.set(pad.index, this.padSlots.size);
                        }
                        index = this.padSlots.get(pad.index);
                    }
                    const sp = this.splits?.[index];
                    if (!sp) {
                        return;
                    }
                    const pressed = i => pad.buttons[i]?.pressed;
                    const left = pressed(14) || pressed(12) || pad.axes[0] < -0.5 || pad.axes[1] < -0.5;
                    const right = pressed(15) || pressed(13) || pad.axes[0] > 0.5 || pad.axes[1] > 0.5;
                    const action = pressed(9) ? 'start' : pressed(0) ? 'pick' : pressed(1) ? 'undo' :
                        pressed(3) ? 'skip' : this.voting && pressed(2) ? 'keep' : left ? -1 : right ? 1 : null;
                    const previous = this.controls[index];
                    this.controls[index] = action;
                    // Track button edges on waiting controllers too. Holding A cannot play on entry to a new turn.
                    if (!action || action === previous || sp.locked) {
                        return;
                    }
                    if (this.screen === 0) {
                        if (action === 'start') {
                            this.play();
                        } else if (typeof action === 'number') {
                            const n = sp.avatarbuttons.length;
                            const next = (sp.avatarpos + n + action) % n;
                            this.chooseAvatar(index, next);
                            sp.avatarbuttons[next].scrollIntoView({block: 'nearest'});
                        }
                    } else if (this.state !== 1) {
                        return;
                    } else if (action === 'keep' && sp.keep) {
                        sp.keep.click();
                    } else if (this.teamMode && action === 'start' && sp.next) {
                        sp.next.click();
                    } else if (sp.board && typeof action === 'number' && !sp.next) {
                        sp.pad = true;
                        this.moveCursor(sp, action);
                        this.paint(sp);
                    } else if ((sp.board || sp.next) && action === 'pick') {
                        if (sp.next) {
                            sp.next.click();
                        } else {
                            sp.pad = true;
                            this.pick(sp, sp.pool[sp.cursor]);
                        }
                    } else if (sp.board && action === 'undo') {
                        this.remove(sp, sp.order.length - 1);
                    } else if (sp.board && action === 'skip') {
                        this.submit(sp, true);
                    }
                });
                this.padLoop = requestAnimationFrame(frame);
            };
            this.padLoop = requestAnimationFrame(frame);
        }

        showError() {
            this.stopped = true;
            clearTimeout(this.timer);
            this.root.replaceChildren();
            const main = this.element(this.root, 'main', 'an-error');
            this.element(main, 'p', 'an-message', this.labels.error || this.getStringM('js_help')).setAttribute('role', 'alert');
            this.button(main, 'an-primary', this.labels.reload || '↻', () => window.location.reload());
        }
    };
});
