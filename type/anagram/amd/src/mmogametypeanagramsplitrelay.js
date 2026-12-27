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
 * One playable rack shared in turn by two to eight local players.
 *
 * @module mmogametype_anagram/mmogametypeanagramsplitrelay
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mmogametype_anagram/sharedword'], function(SharedWord) {
    return class AnagramSplitRelay extends SharedWord {
        get gameMode() {
            return 'splitrelay';
        }

        shell(gate) {
            super.shell(gate);
            this.signature = null;
            this.activeSeat = -1;
            this.nextWord = null;
            if (!gate) {
                this.grid.classList.add('an-relay-stage');
                this.grid.hidden = true;
                this.ribbon.className = 'an-relay-header';
                this.ribbon.removeAttribute('aria-live');
                const help = this.element(this.bar, 'details', 'an-controls');
                this.element(help, 'summary', '', this.labels.coopcontrols);
                this.element(help, 'p', '', this.labels.relaykeys);
            }
        }

        // Idle refreshes keep the partially assembled word and the keyboard or gamepad cursor intact.
        updateRelay({numgame, state, teamscore, players, relay}) {
            const seat = relay?.seat ?? -1;
            const key = players[seat]?.attempts[0]?.attemptkey;
            const signature = JSON.stringify([numgame, state, teamscore, relay, key]);
            if (signature === this.signature) {
                return;
            }
            this.signature = signature;
            this.queue.clear();
            this.nextWord = null;
            this.activeSeat = seat;
            this.focusSlot = seat;
            this.ribbon.replaceChildren();
            this.grid.hidden = !relay;
            const line = this.element(this.ribbon, 'div', 'an-teamline');
            if (relay) {
                this.element(line, 'strong', 'an-word-number', this.labels.word + ' ' + relay.number);
                const turn = relay.done + (relay.token ? 0 : 1);
                const label = this.labels.relayattempt + ' ' + turn + ' / ' + this.countAll;
                this.element(line, 'span', 'an-relay-turn', label);
            }
            this.element(line, 'strong', 'an-score', this.labels.coopscore + ' · ' + teamscore);
            this.splits.forEach((sp, i) => {
                sp.board = players[i]?.attempts[0];
                sp.next = null;
                sp.locked = i !== seat;
                sp.panel.hidden = sp.locked;
                sp.content.replaceChildren();
                sp.stats.replaceChildren();
                sp.order = [];
                sp.pad = false;
                sp.cursor = 0;
            });
            if (!relay) {
                const message = state === 2 ? this.labels.results : state === 0 ? this.labels.waiting : this.labels.emptybank;
                this.element(this.ribbon, 'p', 'an-message', message).setAttribute('role', 'status');
                return;
            }
            const roster = this.element(this.ribbon, 'ol', 'an-relay-roster');
            roster.setAttribute('aria-label', this.labels.players);
            players.forEach((player, index) => {
                const item = this.element(roster, 'li', 'an-relay-player');
                item.dataset.seat = index + 1;
                this.avatar(item, player.avatar);
                this.element(item, 'span', 'an-relay-number', String(index + 1));
                item.setAttribute('aria-label', this.labels.player + ' ' + (index + 1));
                if (index === seat) {
                    item.setAttribute('aria-current', 'step');
                } else if (!relay.token && (seat - index + this.countAll) % this.countAll <= relay.done) {
                    item.classList.add('an-turn-used');
                }
            });
            const sp = this.splits[seat];
            sp.panel.dataset.seat = seat + 1;
            const heading = this.labels.player + ' ' + (seat + 1);
            const status = relay.token ? this.labels.relaynext : this.labels.relayturn;
            this.avatar(sp.stats, players[seat].avatar);
            this.element(sp.stats, 'strong', 'an-name', heading + ' · ' + status).setAttribute('role', 'status');
            if (relay.token) {
                const solved = relay.last === 'correct';
                const feedback = this.element(sp.content, 'div', 'an-feedback' + (solved ? ' an-success' : ''));
                feedback.setAttribute('role', 'status');
                this.element(feedback, 'strong', 'an-result', solved ? this.labels.correct : this.labels.relayend);
                this.element(feedback, 'p', 'an-solution', relay.solution);
                this.nextWord = this.nextButton(sp.content, relay.token);
                sp.next = this.nextWord;
                return;
            }
            if (relay.done) {
                const note = relay.last === 'passed' ? this.labels.relaypassed : this.labels.relaymiss;
                this.element(this.ribbon, 'p', 'an-relay-note', note).setAttribute('role', 'status');
            }
            if (relay.done + 1 === this.countAll) {
                this.element(sp.stats, 'strong', 'an-relay-last', this.labels.relaylast);
            }
            this.draw(sp, 0, false);
            sp.content.querySelector('.an-clue').removeAttribute('title');
            sp.content.querySelector('.an-skip').textContent = this.labels.relaypass;
        }

        keydown(event) {
            if (this.screen !== 1 || this.state !== 1 || this.stopped || event.repeat || event.isComposing ||
                    event.altKey || event.ctrlKey || event.metaKey || this.activeSeat < 0) {
                return;
            }
            const sp = this.splits[this.activeSeat];
            if (sp.locked) {
                return;
            }
            if (event.key === 'Escape' && sp.board) {
                event.preventDefault();
                this.submit(sp, true);
                return;
            }
            if (['Enter', ' '].includes(event.key) && event.target.closest('summary, .an-back, .an-actions button')) {
                return;
            }
            if (event.key === 'Tab') {
                sp.pad = false;
                sp.panel.querySelectorAll('.an-cursor').forEach(el => el.classList.remove('an-cursor'));
            }
            super.keydown(event);
        }
    };
});
