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
 * Split Coop. One station, one answer and a separate rack for each player.
 *
 * @module mmogametype_anagram/mmogametypeanagramsplitcoop
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mmogametype_anagram/sharedword'], function(SharedWord) {
    return class AnagramSplitCoop extends SharedWord {
        get gameMode() {
            return 'splitcoop';
        }

        shell(gate) {
            super.shell(gate);
            this.sequence = 0;
            this.focusSlot = 0;
            this.statusReady = false;
            if (!gate) {
                this.grid.classList.add('an-hands');
                this.ribbon.className = 'an-common';
                this.ribbon.removeAttribute('aria-live');
                const help = this.element(this.bar, 'details', 'an-controls');
                this.element(help, 'summary', '', this.labels.coopcontrols);
                this.element(help, 'p', '', this.labels.coopkeys);
            }
        }

        service(moves, initial, begin) {
            if (!moves.length) {
                return super.service(moves, initial, begin);
            }
            return {
                methodname: 'mmogametype_anagram_send_moves_coop',
                args: {sessionkeys: this.sessionkeys, revision: this.coop.revision, actions: moves},
            };
        }

        // Reconcile immediate local feedback with the accepted revision. Never repeat an old action after a redraw.
        updateCoop(data, moves, changed) {
            const {coop, teamscore, players} = data;
            const key = players[0]?.attempts[0]?.attemptkey;
            if (!changed && !key && this.coop?.token === coop?.token && this.statusReady) {
                return;
            }
            this.statusReady = !key;
            const redraw = changed || !this.coop || key !== this.splits[0].board?.attemptkey || !key;
            if (redraw || coop.revision !== this.coop.revision + moves.length) {
                this.queue.clear();
            }
            this.coop = coop;
            if (redraw) {
                this.ribbon.replaceChildren();
                this.grid.hidden = !key;
                this.nextWord = null;
                const line = this.element(this.ribbon, 'div', 'an-teamline');
                if (coop) {
                    this.element(line, 'strong', 'an-word-number', this.labels.word + ' ' + coop.number);
                }
                this.element(line, 'strong', 'an-score', this.labels.coopscore + ' · ' + teamscore);
                if (!coop) {
                    const message = this.state === 2 ? this.labels.results : this.state === 0 ?
                        this.labels.waiting : this.labels.coopempty + ' · ' + this.countAll;
                    this.element(this.ribbon, 'p', 'an-message', message).setAttribute('role', 'status');
                } else if (coop.token) {
                    const result = coop.skipped ? this.labels.raceskip : this.labels.correct;
                    this.element(this.ribbon, 'strong', 'an-result' + (coop.skipped ? '' : ' an-success'), result);
                    this.element(this.ribbon, 'strong', 'an-solution', coop.solution).setAttribute('role', 'status');
                    this.nextWord = this.nextButton(this.ribbon, coop.token);
                    this.nextWord.disabled = Boolean(this.advance);
                } else {
                    this.createAnswer(players[0].attempts[0]);
                }
                this.tiles = [];
                this.splits.forEach((sp, index) => {
                    sp.board = players[index].attempts[0];
                    sp.next = this.nextWord;
                    sp.locked = false;
                    sp.cursor = 0;
                    sp.order = [];
                    if (sp.board) {
                        this.createRack(sp, players[index]);
                    }
                });
            }
            if (!key) {
                return;
            }
            this.order = coop.order.slice();
            this.votes = new Set(coop.votes);
            this.queue.forEach(event => this.preview(event));
            this.refresh();
        }

        createAnswer(board) {
            this.element(this.ribbon, 'div', 'an-clue', board.definition || this.labels.coopanswer);
            if (board.tip) {
                const help = this.element(this.ribbon, 'details', 'an-tip');
                this.element(help, 'summary', '', this.labels.hint);
                this.element(help, 'div', '', board.tip);
            }
            this.answer = this.element(this.ribbon, 'div', 'an-tiles an-answer');
            this.answer.setAttribute('role', 'group');
            this.answer.setAttribute('aria-label', this.labels.coopanswer);
            this.answer.setAttribute('aria-live', 'polite');
            this.message = this.element(this.ribbon, 'div', 'an-coop-status');
            this.message.setAttribute('role', 'status');
        }

        // Split Coop has one hand per station. A team race keeps one copy per side.
        groupFor() {
            return this;
        }

        createRack(sp, player) {
            const seat = sp.index + 1;
            sp.panel.dataset.seat = seat;
            sp.stats.replaceChildren();
            this.avatar(sp.stats, player.avatar);
            this.element(sp.stats, 'strong', 'an-name', this.labels.player + ' ' + seat);
            sp.remaining = this.element(sp.stats, 'strong', 'an-remaining');
            sp.content.replaceChildren();
            sp.pool = sp.board.letters.map((letter, i) => i);
            sp.bank = this.element(sp.content, 'div', 'an-tiles an-bank');
            sp.bank.setAttribute('aria-label', this.labels.tiles);
            sp.buttons = sp.board.letters.map((letter, i) => {
                const id = sp.board.tileids[i];
                this.groupFor(sp).tiles[id] = {letter, seat, i};
                const button = this.button(sp.bank, 'an-tile', letter === ' ' ? '␣' : letter, () => this.pick(sp, i));
                button.setAttribute('aria-label', letter === ' ' ? this.labels.space : letter);
                if (seat <= 2 && i < 9) {
                    button.dataset.key = i + 1;
                }
                return button;
            });
            const actions = this.element(sp.content, 'div', 'an-actions');
            sp.undo = this.button(actions, 'an-undo', '↶ ' + this.labels.coopundo, () => this.remove(sp));
            sp.vote = this.button(actions, 'an-vote', this.labels.coopvote, () => this.submit(sp));
        }

        // Keyboard and gamepad handling are shared with the other modes. Numbers address a fixed local tile.
        keydown(event) {
            if (this.screen === 1 && this.state === 1 && !this.stopped && !event.altKey && !event.ctrlKey &&
                    !event.metaKey && !event.isComposing && !event.repeat) {
                // Use the physical numeric pad even with Num Lock off (e.g. Numpad1 reports End).
                const pad = /^Numpad([0-9])$/.exec(event.code);
                if (pad) {
                    const sp = this.splits[1];
                    event.preventDefault();
                    if (pad[1] === '0') {
                        this.remove(sp);
                    } else if (sp.board) {
                        this.pick(sp, Number(pad[1]) - 1);
                    }
                    return;
                }
                if (event.key === '0') {
                    event.preventDefault();
                    this.remove(this.splits[event.location === KeyboardEvent.DOM_KEY_LOCATION_NUMPAD ? 1 : 0]);
                    return;
                }
                if (event.key === 'Tab') {
                    this.splits.forEach(sp => {
                        sp.pad = false;
                        if (sp.board) {
                            this.paint(sp);
                        }
                    });
                }
                if (['Enter', ' '].includes(event.key) && event.target.closest('summary, .an-back, .an-vote, .an-undo')) {
                    return;
                }
                if (event.key === 'Enter' && this.nextWord) {
                    event.preventDefault();
                    this.nextWord.click();
                    return;
                }
            }
            super.keydown(event);
        }

        pick(sp, index) {
            if (sp.board && sp.pool.includes(index) && !sp.order.includes(index)) {
                this.enqueue(sp, 'pick', sp.board.tileids[index]);
            }
        }

        remove(sp) {
            if (sp.board && sp.order.length) {
                sp.cursor = sp.order[sp.order.length - 1];
                this.enqueue(sp, 'undo');
            }
        }

        submit(sp) {
            this.enqueue(sp, this.groupFor(sp).votes.has(sp.index) ? 'unvote' : 'vote');
        }

        enqueue(sp, action, tile = -1) {
            if (this.stopped || !sp.board || sp.locked || this.queue.size >= 100) {
                return;
            }
            const event = {slot: sp.index, attemptkey: sp.board.attemptkey, action, tile};
            // Repeated letters, including successive moves by the same seat, have distinct tile IDs and queue entries.
            this.queue.set(this.sequence++, event);
            this.preview(event);
            this.refresh();
            this.request();
        }

        preview({slot, action, tile}) {
            const group = this.groupFor(this.splits[slot]);
            if (action === 'pick') {
                group.order.push(tile);
                group.votes.clear();
            } else if (action === 'undo') {
                const index = group.order.map(id => group.tiles[id].seat).lastIndexOf(slot + 1);
                if (index >= 0) {
                    group.order.splice(index, 1);
                }
                group.votes.clear();
            } else if (action === 'vote') {
                group.votes.add(slot);
            } else {
                group.votes.delete(slot);
            }
        }

        refresh() {
            const checking = this.order.length === this.tiles.length || this.votes.size === this.countAll;
            const status = this.labels.coopvotes + ' ' + this.votes.size + ' / ' + this.countAll;
            const retry = !this.order.length && !this.votes.size && this.coop.mistakes > 0;
            this.message.textContent = checking ? this.labels.checking : retry ? this.labels.coopretry : status;
            this.message.classList.toggle('an-retry', retry);
            this.paintAnswer(this);
            this.splits.forEach(sp => this.refreshRack(sp, this, checking));
        }

        paintAnswer(group) {
            group.answer.replaceChildren();
            group.tiles.forEach((tile, i) => {
                const placed = group.tiles[group.order[i]];
                if (placed) {
                    const text = placed.letter === ' ' ? '␣' : placed.letter;
                    const el = this.element(group.answer, 'span', 'an-tile an-placed', text);
                    el.dataset.seat = placed.seat;
                    el.title = this.labels.player + ' ' + placed.seat;
                } else {
                    this.element(group.answer, 'span', 'an-tile an-empty', '');
                }
            });
        }

        refreshRack(sp, group, checking) {
            sp.locked = checking;
            sp.order = group.order.map(id => group.tiles[id]).filter(t => t.seat === sp.index + 1).map(t => t.i);
            if (sp.order.includes(sp.cursor)) {
                this.moveCursor(sp, 1);
            }
            this.paint(sp);
        }

        paint(sp) {
            sp.buttons.forEach((button, i) => {
                const used = sp.order.includes(i);
                button.disabled = used || sp.locked;
                button.classList.toggle('an-used', used);
                button.classList.toggle('an-cursor', !used && Boolean(sp.pad) && i === sp.cursor);
            });
            sp.remaining.textContent = sp.order.length + ' / ' + sp.pool.length;
            sp.undo.disabled = !sp.order.length || sp.locked;
            sp.vote.disabled = sp.locked;
            const voted = this.groupFor(sp).votes.has(sp.index);
            sp.vote.setAttribute('aria-pressed', String(voted));
            sp.vote.textContent = voted ? '✓ ' + this.labels.coopunvote : this.labels.coopvote;
        }
    };
});
