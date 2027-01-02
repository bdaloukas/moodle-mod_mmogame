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
 * Crossword boards and controls for individual and shared MMOGame stations.
 *
 * @module mmogametype_crossword/mmogametypecrosswordsplit
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_mmogame/mmogamesplit', 'core/ajax'], function(MmoGameSplit, Ajax) {
    const t = name => M.util.get_string(name, 'mmogametype_crossword');
    const alphabets = {el: 'ΑΒΓΔΕΖΗΘΙΚΛΜΝΞΟΠΡΣΤΥΦΧΨΩ', en: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'};
    const letters = str => str.normalize('NFD').replace(/\p{M}/gu, '').toUpperCase();
    const element = (parent, tag, cls, text) => {
        const node = document.createElement(tag);
        node.className = cls;
        if (text !== undefined) {
            node.textContent = text;
        }
        parent.append(node);
        return node;
    };
    const button = (parent, cls, text, label, action) => {
        const btn = element(parent, 'button', cls, text);
        btn.type = 'button';
        btn.title = label;
        btn.setAttribute('aria-label', label);
        btn.addEventListener('click', action);
        return btn;
    };
    const avatar = (parent, file, label) => {
        const image = element(parent, 'img', 'cw-avatar');
        image.src = 'assets/avatars/' + file;
        image.alt = label;
        return image;
    };
    const positions = word => Array.from({length: word.length}, (_, i) =>
        (word.y + (word.dir === 2 ? i : 0)) * 16 + word.x + (word.dir === 1 ? i : 0)
    );
    const call = (method, args) => Ajax.call([{methodname: 'mmogametype_crossword_' + method, args}])[0];

    return class MmoGameCrosswordSplit extends MmoGameSplit {
        get variant() {
            return 'split';
        }

        /** Use the parent's Moodle or GUID login, avatar catalogue and session issuance. */
        async gateOpen(id, pin, kind, user, params) {
            const config = JSON.parse(params || '{}') || {};
            this.countAll = Math.max(1, Math.min(this.maxSeats || (this.variant === 'split' ? 9 : 8), Number(config.seats) || 2));
            this.coop = this.variant === 'cooperative';
            this.race = this.variant === 'splitrace';
            this.duel = this.variant === 'aduel';
            this.writes = Promise.resolve();
            const capacity = this.gateChoiceCapacity();
            this.countPalettes = capacity.palettes;
            this.countXavatars = capacity.avatars;
            this.countYavatars = 1;
            this.splits = [];
            this.active = 0;
            this.generation = 0;
            // Preserve the Moodle DOM while its AMD modules finish initialising.
            this.root = element(this.body, 'main', 'cw-app');
            this.body.classList.add('cw-active');
            this.root.setAttribute('dir', 'ltr');
            this.message('loading');
            window.addEventListener('resize', () => this.resize());
            document.addEventListener('keydown', event => this.keydown(event));
            window.addEventListener('gamepadconnected', () => this.listenPads());
            try {
                await super.gateOpen(id, pin, kind, user);
            } catch {
                this.showError();
            }
        }

        /** Render the common start_sessions result as a responsive avatar chooser. */
        gateCreateScreen() {
            if (this.sessionkeys?.length !== this.countAll || this.info.numavatars.some(n => !n)) {
                this.showError();
                return;
            }
            this.screen = 0;
            this.root.replaceChildren();
            this.root.className = 'cw-app cw-gate';
            const header = element(this.root, 'header', 'cw-top');
            const intro = element(header, 'div', 'cw-intro');
            element(intro, 'h1', '', t('mode_' + this.variant));
            element(intro, 'p', '', this.variant === 'split' ? t('choose') : t('intro_' + this.variant));
            if (this.variant === 'split') {
                const label = element(header, 'label', 'cw-count', t('seats'));
                const select = element(label, 'select', 'mmogame-select-split');
                for (let i = 1; i <= (this.maxSeats || (this.variant === 'split' ? 9 : 8)); i++) {
                    select.add(new Option(String(i), String(i), false, i === this.countAll));
                }
                select.addEventListener('change', () => {
                    this.countAll = Number(select.value);
                    this.countXavatars = this.gateChoiceCapacity().avatars;
                    this.message('loading');
                    this.splits = [];
                    this.gateSendStartSessions();
                });
            }
            this.tiles = element(this.root, 'div', 'cw-tiles');
            this.splits = [];
            for (let i = 0; i < this.countAll; i++) {
                const seat = {index: i, choices: [], avatarpos: 0};
                const panel = element(this.tiles, 'section', 'cw-choose');
                element(panel, 'h2', '', t('player') + ' ' + (i + 1) + (this.coop ? ' · ' + t(i ? 'down' : 'across') : ''));
                const choices = element(panel, 'div', 'cw-avatars');
                for (let j = 0; j < this.info.numavatars[i]; j++) {
                    const pos = this.gategetavatar(i, j);
                    const file = this.info.avatars[pos];
                    const name = file.split('/').pop().split('.')[0];
                    const btn = button(choices, 'cw-choice', '', name, () => this.chooseAvatar(seat, j));
                    avatar(btn, file, name);
                    seat.choices.push({button: btn, id: this.info.avatarids[pos]});
                }
                this.splits.push(seat);
                this.chooseAvatar(seat, seat.choices.findIndex(c => !this.splits.some(s => s.avatarid === c.id)));
            }
            const footer = element(this.root, 'footer', 'cw-bottom');
            const swatches = element(footer, 'div', 'cw-swatches');
            swatches.setAttribute('aria-label', t('palette'));
            this.paletteid = 0;
            this.info.colorpalettes.forEach((value, i) => {
                const colors = this.sortColors(value.split(',').map(Number));
                const btn = button(swatches, 'cw-swatch', '', t('palette') + ' ' + (i + 1), () => {
                    this.paletteid = this.info.colorpaletteids[i];
                    this.setColors(colors);
                    this.root.style.setProperty('--cw-bg', this.getColorHex(colors[0]));
                    Array.from(swatches.children).forEach(s => s.setAttribute('aria-pressed', String(s === btn)));
                });
                colors.forEach(color => {
                    element(btn, 'span', '').style.background = this.getColorHex(color);
                });
            });
            button(footer, 'cw-primary cw-start', t('start') + '  →', t('start'), () => this.play());
            const tips = element(this.root, 'details', 'cw-help');
            element(tips, 'summary', '', t('keyboard'));
            if (this.countAll >= 2) {
                element(tips, 'p', '', t('keyhelp'));
            }
            element(tips, 'p', '', t('controls'));
            this.resize();
            this.listenPads();
        }

        /** Retain a unique avatar per seat, even when the station receives overlapping lists. */
        chooseAvatar(seat, pos) {
            const choice = seat.choices[pos];
            if (!choice || this.splits.some(other => other !== seat && other.avatarid === choice.id)) {
                return;
            }
            seat.avatarid = choice.id;
            seat.avatarpos = pos;
            this.splits.forEach(player => player.choices.forEach(item => {
                item.button.setAttribute('aria-pressed', String(item.id === player.avatarid));
                item.button.disabled = this.splits.some(s => s !== player && s.avatarid === item.id);
            }));
        }

        /** Keep all panels on screen on classroom displays. Allow scrolling on narrow devices. */
        resize() {
            if (!this.tiles?.isConnected) {
                return;
            }
            const width = this.root.clientWidth;
            const height = this.root.clientHeight;
            const max = Math.max(1, Math.floor(width / (this.countAll >= 5 ? 250 : 290)));
            let cols = this.countAll <= 2 ? this.countAll : Math.ceil(Math.sqrt(this.countAll * width / height * 0.8));
            cols = Math.max(1, Math.min(max, cols, this.countAll));
            if (this.countAll === 9) {
                cols = Math.min(max, 3);
            } else if (max >= 4 && this.countAll >= 7 && height < 1050) {
                cols = 4;
            }
            const rows = Math.ceil(this.countAll / cols);
            this.tiles.style.setProperty('--cols', cols);
            this.tiles.style.setProperty('--rows', rows);
        }

        /** Keep transport errors visible and offer recovery without guessing the outcome of a write. */
        message(name, retry = null) {
            this.root.className = 'cw-app cw-message';
            this.root.replaceChildren();
            const panel = element(this.root, 'section', 'cw-notice');
            element(panel, 'h1', '', t('title'));
            element(panel, 'p', '', t(name)).setAttribute('role', 'status');
            if (retry) {
                button(panel, 'cw-primary', t('retry'), t('retry'), retry);
            }
        }

        showError() {
            this.message('error', () => window.location.reload());
        }

        play() {
            if (this.screen !== 0 || this.splits.some(s => !s.avatarid)) {
                return;
            }
            this.avatarids = this.splits.map(seat => seat.avatarid).join(',');
            this.screen = 1;
            this.load(true);
        }

        /** An explicit refresh resumes active boards and never advances completed ones. */
        async load(initial = false, advance = '') {
            clearTimeout(this.timer);
            const epoch = ++this.generation;
            this.screen = 1;
            this.message('loading');
            try {
                const data = await call('get_attempts_split', {
                    sessionkeys: this.sessionkeys.join(','),
                    avatarids: initial ? this.avatarids : '',
                    paletteid: initial ? this.paletteid : 0,
                    advance,
                });
                if (epoch !== this.generation) {
                    return;
                }
                this.state = data.state;
                this.period = data.period;
                if (data.state === 0) {
                    this.message('waiting');
                } else {
                    this.display(data);
                }
                this.schedule();
            } catch {
                this.message('error', () => this.load(initial));
            }
        }

        /** Status polls are read-only with respect to the boards and do not replace drafts. */
        schedule(delay = this.state === 1 ? 6000 : 3500) {
            clearTimeout(this.timer);
            const epoch = this.generation;
            this.timer = setTimeout(async() => {
                if (document.hidden || this.splits.some(s => s.busy)) {
                    this.schedule();
                    return;
                }
                try {
                    const data = await call('get_attempts_split', {sessionkeys: this.sessionkeys.join(','), statusonly: true});
                    if (epoch !== this.generation) {
                        return;
                    }
                    if (data.state !== this.state || data.period !== this.period) {
                        this.load();
                        return;
                    }
                    if (this.screen === 2 && !this.splits.some(s => s.busy)) {
                        if ((this.race || this.coop) && data.boards.some((b, i) => b.ready && !this.splits[i].board.ready)) {
                            this.load();
                            return;
                        }
                        data.boards.forEach((b, i) => {
                            const seat = this.splits[i];
                            if (!seat.busy && b.grade >= seat.board.grade) {
                                this.stats(seat, b);
                            }
                        });
                    }
                    this.root.classList.remove('cw-offline');
                } catch {
                    this.root.classList.add('cw-offline');
                }
                if (epoch === this.generation) {
                    this.schedule();
                }
            }, delay);
        }

        display(data) {
            this.root.replaceChildren();
            this.root.className = 'cw-app cw-play';
            this.screen = 2;
            this.tiles = element(this.root, 'div', 'cw-tiles');
            this.team = null;
            this.splits = data.boards.map((board, index) => {
                const panel = element(this.tiles, 'section', 'cw-panel');
                const seat = {index, panel, board, draft: {}, selected: 0, pad: 0, busy: false};
                panel.setAttribute('aria-label', t('player') + ' ' + (index + 1));
                if (this.variant === 'split') {
                    panel.dataset.mmogameMultiSeat = String(index);
                    panel.addEventListener('mmogame-multi-key', event => this.keydown(event, index));
                }
                panel.addEventListener('pointerdown', () => {
                    this.active = index;
                });
                return seat;
            });
            if (this.coop && this.state === 1 && data.boards.every(b => b.words.length)) {
                this.tiles.classList.add('cw-team');
                this.team = element(this.tiles, 'section', 'cw-center');
                this.renderTeam();
            } else {
                if (this.coop && this.state === 2) {
                    this.teamTotal = data.boards.reduce((total, b) => total + b.grade, 0);
                }
                this.splits.forEach(seat => this.render(seat));
            }
            this.resize();
        }

        stats(seat, board) {
            seat.grade.textContent = t('points') + ' ' + board.grade;
            seat.rank.textContent = t('rank') + ' ' + board.rank;
            if (this.coop) {
                seat.rank.hidden = true;
            }
            if (this.duel && seat.duelInfo) {
                const info = seat.duelInfo;
                info.replaceChildren();
                if (this.state === 1) {
                    const status = seat.board.complete ? (board.ready ? '' : 'duelwait') :
                        (board.challenger ? 'duelplay' : 'duelnew');
                    if (status) {
                        element(info, 'span', '', t(status));
                    }
                }
                if (board.duelround) {
                    const mine = board.lastscore;
                    const rival = board.lastrival;
                    const outcome = mine === rival ? 'draw' : (mine > rival ? 'win' : 'loss');
                    element(info, 'strong', 'cw-duel-result', t('duellast') + ' · ' + t('round') + ' ' +
                        board.duelround + ' · ' + t(outcome) + ' ' + mine + ' – ' + rival +
                        ' · ' + t('bonus') + ' +' + board.lastbonus);
                }
            }
        }

        /** In cooperative play each seat is responsible for one direction. */
        playable(seat, word) {
            return word?.result === 'open' && (!this.coop || word.dir === seat.index + 1);
        }

        /** Draw one grid with a separate controller and private draft per direction. */
        renderTeam() {
            this.drawing = true;
            this.team.replaceChildren();
            const board = this.splits[0].board;
            const bar = element(this.team, 'header', 'cw-team-info');
            element(bar, 'strong', '', t('round') + ' ' + board.round);
            element(bar, 'span', 'cw-team-score', t('teamscore') + ' ' + board.teamscore + '/' + board.words.length);
            this.splits.forEach(seat => this.render(seat));
            this.drawing = false;
            if (board.complete) {
                const actions = element(this.team, 'div', 'cw-team-actions');
                button(actions, 'cw-primary cw-joint', t('jointnext'), t('jointnext'), () => this.advance());
            } else {
                element(this.team, 'div', 'cw-role-help', t('roles'));
            }
            this.paintTeam();
        }

        /** Show a conflict in unsubmitted crossings explicitly. A verified letter always takes priority. */
        paintTeam() {
            if (this.drawing) {
                return;
            }
            const [a, b] = this.splits;
            a.cells.forEach((cell, pos) => {
                const x = a.draft[pos];
                const y = b.draft[pos];
                const conflict = !cell.fixed && x && y && x !== y;
                cell.letter.textContent = cell.fixed || (conflict ? x + '/' + y : x || y || '');
                cell.btn.classList.toggle('cw-conflict', Boolean(conflict));
                cell.btn.classList.toggle('cw-horizontal', !cell.fixed && a.path.includes(pos));
                cell.btn.classList.toggle('cw-vertical', !cell.fixed && b.path.includes(pos));
                cell.btn.classList.toggle('cw-active-a', a.cursor === pos);
                cell.btn.classList.toggle('cw-active-b', b.cursor === pos);
                cell.btn.setAttribute('aria-label', cell.btn.title + ' ' + cell.letter.textContent);
            });
            this.splits.forEach(seat => {
                if (seat.spelling) {
                    seat.spelling.textContent = seat.path.map(p => seat.cells.get(p).fixed || seat.draft[p] || '·').join(' ');
                }
            });
        }

        advance() {
            if (this.screen === 2 && this.splits.every(s => s.board.ready && s.board.complete && !s.busy)) {
                this.load(false, this.splits[0].board.attemptkey);
            }
        }

        /** Draw one panel. Other seats retain independent cursors, boards and pending actions. */
        render(seat) {
            const {board, panel, index} = seat;
            panel.replaceChildren();
            const top = element(panel, 'header', 'cw-meta');
            const name = t('player') + ' ' + (index + 1);
            avatar(top, board.avatar, name);
            const role = index ? '↓ ' + t('down') : '→ ' + t('across');
            element(top, 'strong', 'cw-player', this.coop ? role : name);
            seat.grade = element(top, 'span', 'cw-grade');
            seat.rank = element(top, 'span', 'cw-rank');
            if (this.duel) {
                seat.duelInfo = element(panel, 'div', 'cw-duel-info');
                seat.duelInfo.setAttribute('role', 'status');
            }
            this.stats(seat, board);
            if (this.state === 2 || !board.words.length) {
                const notice = element(panel, 'div', 'cw-summary');
                if (this.state === 2) {
                    element(notice, 'h2', '', t('results'));
                    avatar(notice, board.avatar, name);
                    element(notice, 'strong', '', t('points') + ' ' + board.grade);
                    if (this.coop) {
                        element(notice, 'strong', 'cw-team-total', t('teamscore') + ' ' + this.teamTotal);
                    } else if (this.race && board.place) {
                        element(notice, 'strong', 'cw-place', board.place === 1 ? t('winner') : t('place') + ' ' + board.place);
                    }
                } else {
                    element(notice, 'p', '', t(board.feedback || 'emptybank'));
                    button(notice, 'cw-primary', t('retry'), t('retry'), () => this.load());
                }
                return;
            }
            const mine = board.words.filter(w => !this.coop || w.dir === index + 1);
            const solved = mine.filter(w => w.result !== 'open').length;
            const progress = element(top, 'span', 'cw-progress', solved + '/' + mine.length);
            progress.title = t('round') + ' ' + board.round;
            if (this.team && index === 1) {
                seat.cells = this.splits[0].cells;
            } else {
                this.drawGrid(seat);
            }
            seat.path = [];
            seat.cursor = undefined;
            seat.spelling = null;
            seat.roleDone = this.coop && solved === mine.length;
            if (board.complete || seat.roleDone) {
                const done = element(panel, 'div', 'cw-done');
                const title = board.complete ? t('complete') : t('rolecomplete');
                element(done, 'strong', '', title + ' · ' + board.score + '/' + mine.length);
                if (this.race) {
                    element(done, 'span', 'cw-finish', t('finish') + ' ' + board.finishpos);
                    if (board.ready) {
                        const place = board.place === 1 ? t('winner') : t('place') + ' ' + board.place;
                        element(done, 'strong', 'cw-place', place);
                        button(done, 'cw-primary cw-joint', t('jointnext'), t('jointnext'), () => this.advance());
                    } else {
                        element(done, 'span', 'cw-wait', t('racewait'));
                    }
                } else if (!this.coop) {
                    button(done, 'cw-primary', t('another') + ' →', t('another'), () => this.send(seat, 'next'));
                }
                if (board.complete) {
                    seat.cells.forEach(cell => {
                        // Keep a finished panel from displaying the complete answer key to the other racers.
                        cell.letter.textContent = this.race && !board.ready ? '' : cell.fixed;
                        cell.btn.disabled = true;
                    });
                }
                seat.feedback = element(done, 'span', 'cw-status');
                return;
            }
            const deck = element(panel, 'div', 'cw-deck');
            const row = element(deck, 'div', 'cw-cluebar');
            button(row, 'cw-arrow', '‹', t('previous'), () => this.navigate(seat, -1));
            const text = button(row, 'cw-question', '', t('expand'), () => {
                const expanded = text.classList.toggle('cw-expanded');
                text.setAttribute('aria-expanded', String(expanded));
                text.scrollTop = 0;
            });
            text.setAttribute('aria-expanded', 'false');
            seat.number = element(text, 'strong', 'cw-direction');
            seat.clue = element(text, 'span', 'cw-clue');
            button(row, 'cw-arrow', '›', t('next'), () => this.navigate(seat, 1));
            if (this.team) {
                seat.spelling = element(deck, 'div', 'cw-spelling');
            }
            seat.keyboard = element(deck, 'div', 'cw-keyboard');
            this.keyboard(seat);
            seat.controls = element(deck, 'div', 'cw-actions');
            seat.feedback = element(deck, 'div', 'cw-status');
            seat.feedback.setAttribute('role', 'status');
            this.actions(seat);
            if (!this.playable(seat, board.words[seat.selected])) {
                seat.selected = board.words.findIndex(w => this.playable(seat, w));
            }
            this.select(seat, seat.selected);
            if (board.feedback) {
                this.notify(seat, board.feedback);
            }
        }

        drawGrid(seat) {
            const {board, panel} = seat;
            const field = element(this.team || panel, 'div', 'cw-field');
            const grid = element(field, 'div', 'cw-grid');
            grid.setAttribute('aria-label', t('grid'));
            let width = 0;
            let height = 0;
            seat.cells = new Map();
            board.words.forEach((word, i) => {
                positions(word).forEach((pos, j) => {
                    const x = pos % 16;
                    const y = Math.floor(pos / 16);
                    width = Math.max(width, x + 1);
                    height = Math.max(height, y + 1);
                    if (!seat.cells.has(pos)) {
                        const btn = button(grid, 'cw-cell', '', (x + 1) + ', ' + (y + 1), () => this.pickCell(seat, pos));
                        btn.style.gridColumn = x + 1;
                        btn.style.gridRow = y + 1;
                        const letter = element(btn, 'span', 'cw-letter');
                        seat.cells.set(pos, {btn, letter, words: []});
                    }
                    const cell = seat.cells.get(pos);
                    cell.words.push(i);
                    if (!j && !cell.number) {
                        cell.number = element(cell.btn, 'small', '', word.number);
                    }
                    if (word.result !== 'open') {
                        cell.fixed = word.letters[j];
                        cell.btn.classList.add('cw-' + word.result);
                        delete seat.draft[pos];
                        if (this.team) {
                            delete this.splits[1].draft[pos];
                        }
                    }
                });
            });
            grid.style.setProperty('--w', width);
            grid.style.setProperty('--h', height);
        }

        /** Keep the alphabet independent of the hidden letters. */
        keyboard(seat) {
            seat.keyboard.replaceChildren();
            seat.keys = Array.from(alphabets[seat.board.alphabet], letter =>
                button(seat.keyboard, 'cw-key', letter, letter, () => this.typeLetter(seat, letter))
            );
            seat.keys.push(button(seat.keyboard, 'cw-key cw-back', '⌫', t('erase'), () => this.erase(seat)));
            seat.pad = Math.min(seat.pad, seat.keys.length - 1);
            this.highlightPad(seat);
        }

        actions(seat, ask = false) {
            seat.confirming = ask;
            seat.controls.replaceChildren();
            if (ask) {
                button(seat.controls, 'cw-cancel', t('cancel'), t('cancel'), () => this.actions(seat));
                button(seat.controls, 'cw-confirm', t('confirm'), t('confirm'), () => this.send(seat, 'reveal'));
            } else {
                button(seat.controls, 'cw-reveal', t('reveal'), t('reveal'), () => this.actions(seat, true));
                button(seat.controls, 'cw-primary cw-check', t('check') + '  ✓', t('check'), () => this.send(seat, 'check'));
            }
        }

        notify(seat, name) {
            seat.feedback.textContent = name ? t(name) : '';
            seat.feedback.dataset.result = name;
        }

        select(seat, index, pos = null) {
            if ((seat.busy && !this.drawing) || !this.playable(seat, seat.board.words[index])) {
                return;
            }
            seat.selected = index;
            if (seat.confirming) {
                this.actions(seat);
            }
            const word = seat.board.words[index];
            seat.path = positions(word);
            const blanks = seat.path.filter(p => !seat.cells.get(p).fixed);
            seat.cursor = blanks.includes(pos) ? pos : blanks.find(p => !seat.draft[p]) ?? blanks[0];
            seat.number.textContent = word.number + ' ' + (word.dir === 1 ? '→ ' + t('across') : '↓ ' + t('down')) +
                ' · ' + word.length + ' ' + t('letters');
            seat.clue.textContent = word.clue;
            const text = seat.clue.parentNode;
            text.classList.remove('cw-expanded');
            text.setAttribute('aria-expanded', 'false');
            text.setAttribute('aria-label', seat.number.textContent + ' · ' + word.clue + ' · ' + t('expand'));
            text.scrollTop = 0;
            this.notify(seat, '');
            this.paint(seat);
        }

        pickCell(seat, pos) {
            if (this.team) {
                const eligible = seat.cells.get(pos).words.filter(i => seat.board.words[i].result === 'open');
                if (eligible.length) {
                    const n = this.lastCell === pos ? (this.lastChoice + 1) % eligible.length : 0;
                    this.lastCell = pos;
                    this.lastChoice = n;
                    const idx = eligible[n];
                    this.select(this.splits[seat.board.words[idx].dir - 1], idx, pos);
                }
                return;
            }
            const options = seat.cells.get(pos).words.filter(i => seat.board.words[i].result === 'open');
            if (options.length) {
                const index = options.indexOf(seat.selected);
                this.select(seat, options[(index + 1) % options.length], pos);
            }
        }

        navigate(seat, direction) {
            const count = seat.board.words.length;
            for (let step = 1; step <= count; step++) {
                const i = (seat.selected + step * direction + count) % count;
                if (this.playable(seat, seat.board.words[i])) {
                    this.select(seat, i);
                    return;
                }
            }
        }

        paint(seat) {
            if (this.team) {
                this.paintTeam();
                return;
            }
            seat.cells.forEach((cell, pos) => {
                cell.letter.textContent = cell.fixed || seat.draft[pos] || '';
                cell.btn.classList.toggle('cw-selected', seat.path.includes(pos));
                cell.btn.classList.toggle('cw-cursor', pos === seat.cursor);
                cell.btn.setAttribute('aria-label', cell.btn.title + ' ' + cell.letter.textContent);
            });
        }

        typeLetter(seat, letter) {
            if (seat.busy || seat.cursor === undefined || !alphabets[seat.board.alphabet].includes(letter)) {
                return;
            }
            if (seat.confirming) {
                this.actions(seat);
            }
            seat.clue.parentNode.classList.remove('cw-expanded');
            seat.clue.parentNode.setAttribute('aria-expanded', 'false');
            seat.draft[seat.cursor] = letter;
            const start = seat.path.indexOf(seat.cursor);
            const after = seat.path.slice(start + 1).concat(seat.path.slice(0, start));
            seat.cursor = after.find(pos => !seat.cells.get(pos).fixed && !seat.draft[pos]) ?? seat.cursor;
            this.notify(seat, '');
            this.paint(seat);
        }

        erase(seat) {
            if (seat.busy || seat.cursor === undefined) {
                return;
            }
            const here = seat.path.indexOf(seat.cursor);
            const previous = seat.path.slice(0, here + 1).reverse().find(p => seat.draft[p]);
            if (previous !== undefined) {
                seat.cursor = previous;
                delete seat.draft[previous];
                this.notify(seat, '');
                this.paint(seat);
            }
        }

        /** Send one seat at a time. Never apply older responses after a period or screen change. */
        async send(seat, action) {
            if (action === 'next' && (this.race || this.coop)) {
                this.advance();
                return;
            }
            if (seat.roleDone) {
                return;
            }
            if (seat.busy || !seat.board.attemptkey || (seat.board.complete && action !== 'next')) {
                return;
            }
            const board = seat.board;
            const answer = action === 'check' ? seat.path.map(p => seat.cells.get(p).fixed || seat.draft[p] || '').join('') : '';
            if (action === 'check' && answer.length !== board.words[seat.selected].length) {
                this.notify(seat, 'incomplete');
                return;
            }
            const epoch = this.generation;
            seat.busy = true;
            seat.panel.setAttribute('aria-busy', 'true');
            try {
                const request = {
                    sessionkey: this.sessionkeys[seat.index],
                    attemptkey: board.attemptkey,
                    revision: board.revision,
                    word: seat.selected,
                    action,
                    answer,
                };
                const perform = () => epoch === this.generation ? call('send_answers_split', request) : null;
                // Serialise team responses so a delayed reply cannot undo a partner's solved crossing.
                const pending = this.team ? this.writes.then(perform) : perform();
                if (this.team) {
                    this.writes = pending.catch(() => null);
                }
                const data = await pending;
                if (epoch !== this.generation) {
                    return;
                }
                if (data.period !== this.period || data.state !== 1) {
                    this.load();
                    return;
                }
                const next = data.boards[0];
                if (next.attemptkey !== board.attemptkey) {
                    seat.draft = {};
                    seat.selected = 0;
                } else if (next.feedback === 'again') {
                    seat.path.forEach(p => delete seat.draft[p]);
                }
                seat.board = next;
                seat.busy = false;
                if (this.team) {
                    if (!next.words.length) {
                        this.load();
                        return;
                    }
                    const mate = this.splits[1 - seat.index];
                    Object.assign(mate.board, {
                        words: next.words,
                        complete: next.complete,
                        ready: next.ready,
                        teamscore: next.teamscore,
                        feedback: '',
                    });
                    this.renderTeam();
                } else if (this.race && next.ready) {
                    this.load();
                    return;
                } else {
                    this.render(seat);
                }
                if (next.grade !== board.grade) {
                    this.schedule(300);
                }
            } catch {
                if (epoch === this.generation) {
                    this.notify(seat, 'error');
                    button(seat.feedback, 'cw-reconnect', t('retry'), t('retry'), () => this.load());
                }
            } finally {
                seat.busy = false;
                seat.panel.removeAttribute('aria-busy');
            }
        }

        /** Split routing: top-row and numpad clue keys, lowercase and uppercase on a shared keyboard. */
        keydown(event, assignedSeat = null) {
            if (event.ctrlKey || event.altKey || event.metaKey || event.isComposing || this.screen !== 2 || this.state !== 1) {
                return;
            }
            const key = event.key;
            if (assignedSeat === null && key === 'Enter' && document.activeElement?.tagName === 'BUTTON'
                    && event.location !== 3 && !event.shiftKey && this.tabFocus) {
                return;
            }
            if (key === 'Tab') {
                if (assignedSeat === null) {
                    this.tabFocus = true;
                }
                return;
            }
            if (assignedSeat === null) {
                this.tabFocus = false;
            }
            const normal = letters(key);
            const alpha = /^[A-ZΑ-ΡΣ-Ω]$/u.test(normal);
            const second = event.location === 3 || (alpha ? key === key.toUpperCase() : event.shiftKey);
            const index = assignedSeat ?? (this.countAll === 2 ? Number(second) : this.active);
            const seat = this.splits[index];
            if (!seat || seat.busy || !seat.board.words.length) {
                return;
            }
            if (seat.board.complete) {
                if (key === 'Enter' && !event.repeat) {
                    event.preventDefault();
                    this.send(seat, 'next');
                }
                return;
            }
            if (seat.roleDone) {
                return;
            }
            if (alpha) {
                this.typeLetter(seat, normal);
            } else if (key === 'Backspace' || key === 'Delete') {
                this.erase(seat);
            } else if (key === 'Enter' && !event.repeat) {
                this.send(seat, 'check');
            } else if (key === 'Escape') {
                this.actions(seat);
            } else if (key.startsWith('Arrow')) {
                this.navigate(seat, ['ArrowDown', 'ArrowRight'].includes(key) ? 1 : -1);
            } else if (/^[1-8]$/.test(key)) {
                const matches = seat.board.words.map((w, i) => w.number === Number(key) && this.playable(seat, w) ? i : -1)
                    .filter(i => i >= 0);
                if (matches.length) {
                    this.select(seat, matches[(matches.indexOf(seat.selected) + 1) % matches.length]);
                }
            } else {
                return;
            }
            event.preventDefault();
        }

        /** Reuse the Split animation loop for all connected controllers. */
        listenPads() {
            if (this.listening || !navigator.getGamepads) {
                return;
            }
            try {
                if (!Array.from(navigator.getGamepads()).some(Boolean)) {
                    return;
                }
                this.listening = true;
                this.updateScreen();
            } catch {
                // Embedded pages may disable the Gamepad API. Keyboard and touch remain available.
                this.listening = false;
            }
        }

        highlightPad(seat) {
            seat.keys.forEach((btn, i) => btn.classList.toggle('cw-pad', Boolean(seat.padViewed) && i === seat.pad));
        }

        updateGamepad(timestamp, index, gamepad) {
            const seat = this.splits[index];
            if (!seat || seat.busy || this.screen === 1) {
                return;
            }
            const down = i => Boolean(gamepad.buttons[i]?.pressed);
            const dx = (down(15) || gamepad.axes[0] > 0.55 ? 1 : 0) - (down(14) || gamepad.axes[0] < -0.55 ? 1 : 0);
            const dy = (down(13) || gamepad.axes[1] > 0.55 ? 1 : 0) - (down(12) || gamepad.axes[1] < -0.55 ? 1 : 0);
            const pressed = i => down(i) && !seat.buttons?.[i];
            const move = (dx || dy) && (!seat.lastMove || timestamp - seat.lastMove > 190);
            if (move || (!dx && !dy)) {
                seat.lastMove = move ? timestamp : 0;
            }
            if (this.screen === 0) {
                if (move) {
                    const n = seat.choices.length;
                    this.chooseAvatar(seat, (seat.avatarpos + dx + dy * 5 + n) % n);
                }
                if (pressed(9)) {
                    this.play();
                }
            } else if (this.state === 1 && seat.board.words.length) {
                if (seat.board.complete) {
                    if (pressed(0)) {
                        this.send(seat, 'next');
                    }
                } else if (!seat.roleDone) {
                    const first = !seat.padViewed;
                    seat.padViewed = true;
                    if (move) {
                        const n = seat.keys.length;
                        seat.pad = (seat.pad + dx + dy * 9 + n) % n;
                    }
                    if (move || first) {
                        this.highlightPad(seat);
                    }
                    if (pressed(0)) {
                        seat.keys[seat.pad].click();
                    } else if (pressed(1)) {
                        this.erase(seat);
                    } else if (pressed(2)) {
                        this.send(seat, 'check');
                    } else if (pressed(3)) {
                        if (seat.confirming) {
                            this.send(seat, 'reveal');
                        } else {
                            this.actions(seat, true);
                        }
                    } else if (pressed(4) || pressed(5)) {
                        this.navigate(seat, pressed(4) ? -1 : 1);
                    }
                }
            }
            seat.buttons = gamepad.buttons.map(b => b.pressed);
        }
    };
});
