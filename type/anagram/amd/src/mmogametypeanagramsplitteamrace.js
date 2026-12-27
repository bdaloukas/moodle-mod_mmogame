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
 * Two teams race on a common screen. Each has a separate answer, vote and set of racks.
 *
 * @module mmogametype_anagram/mmogametypeanagramsplitteamrace
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mmogametype_anagram/mmogametypeanagramsplitcoop'], function(SplitCoop) {
    return class AnagramSplitTeamRace extends SplitCoop {
        get gameMode() {
            return 'splitteamrace';
        }

        nameFor(side) {
            return side === 0 ? this.labels.teamracea : this.labels.teamraceb;
        }

        groupFor(sp) {
            return this.groups[sp.index % 2];
        }

        gateCreateScreen() {
            super.gateCreateScreen();
            if (this.stopped || !this.splits) {
                return;
            }
            this.splits.forEach((sp, i) => {
                const side = i % 2;
                sp.panel.dataset.side = side;
                const name = sp.panel.querySelector('.an-name');
                this.element(name, 'span', 'an-team-tag', this.nameFor(side));
            });
        }

        shell(gate) {
            super.shell(gate);
            this.groups = [];
            this.display = null;
            if (!gate) {
                this.ribbon.className = 'an-race an-team-prompt';
                this.grid.className = 'an-dual';
            }
        }

        // Rebase unsent taps on the acknowledged revision, even if the other side just finished.
        updateCoop(data, moves, changed) {
            const {teamrace: race, players, teamscores: scores} = data;
            const key = JSON.stringify([data.state, data.numgame, scores, race?.number, race?.token]);
            const replaced = players.some((player, i) => player.attempts[0] &&
                player.attempts[0].attemptkey !== this.splits[i].board?.attemptkey);
            const redraw = changed || key !== this.display || replaced;
            if (redraw || race?.revision !== this.coop?.revision + moves.length) {
                this.queue.clear();
            }
            this.coop = race;
            if (redraw) {
                this.display = key;
                this.drawRace(data);
            }
            if (!race || race.token) {
                return;
            }

            race.teams.forEach((team, side) => {
                const group = this.groups[side];
                group.order = team.order.slice();
                group.votes = new Set(team.votes);
                group.finished = team.finished;
                if (team.finished) {
                    group.seats.forEach(index => {
                        this.splits[index].board = null;
                    });
                    group.racks.replaceChildren();
                    group.tiles = [];
                }
            });
            this.queue.forEach(event => this.preview(event));
            this.refresh();
        }

        drawRace({teamrace: race, teamscores: scores, players, state}) {
            this.ribbon.replaceChildren();
            this.grid.replaceChildren();
            this.groups = [];
            this.nextWord = null;
            const closed = Boolean(race?.token);
            this.grid.classList.toggle('an-team-final', !race || closed);
            if (race) {
                this.element(this.ribbon, 'strong', 'an-word-number', this.labels.word + ' ' + race.number);
                if (closed) {
                    this.element(this.ribbon, 'strong', 'an-solution', race.solution).setAttribute('role', 'status');
                    this.nextWord = this.nextButton(this.ribbon, race.token);
                } else {
                    const clue = players.find(p => p.attempts.length).attempts[0];
                    this.element(this.ribbon, 'div', 'an-clue', clue.definition || this.labels.teamraceanswer);
                    if (clue.tip) {
                        const help = this.element(this.ribbon, 'details', 'an-tip');
                        this.element(help, 'summary', '', this.labels.hint);
                        this.element(help, 'div', '', clue.tip);
                    }
                }
            } else {
                const empty = this.labels.teamraceempty + ' · ' + Math.ceil(this.countAll / 2);
                const message = state === 2 ? this.labels.results : state === 0 ? this.labels.waiting : empty;
                this.element(this.ribbon, 'strong', 'an-message', message).setAttribute('role', 'status');
            }
            if (closed || state === 2) {
                const leading = state === 2 ? this.labels.teamracewinner : this.labels.teamracelead;
                const title = scores[0] === scores[1] ? this.labels.teamracetie :
                    leading + ' · ' + this.nameFor(scores[0] > scores[1] ? 0 : 1);
                this.element(this.ribbon, 'strong', 'an-leading', title);
            }

            this.splits.forEach((sp, index) => {
                sp.board = players[index].attempts[0];
                sp.next = this.nextWord;
                sp.locked = false;
                sp.pad = false;
                sp.cursor = 0;
                sp.order = [];
            });
            scores.forEach((score, side) => {
                const info = race?.teams[side];
                const section = this.element(this.grid, 'section', 'an-side');
                section.dataset.side = side;
                section.setAttribute('aria-label', this.nameFor(side));
                const header = this.element(section, 'header', 'an-side-head');
                this.element(header, 'h2', 'an-side-name', this.nameFor(side));
                if (info) {
                    const seats = info.seats.map(i => i + 1).join(', ');
                    this.element(header, 'span', 'an-side-seats', this.labels.teamraceseats + ' ' + seats);
                }
                this.element(header, 'strong', 'an-side-score', this.labels.teamracepoints + ' · ' + score);
                if (!race) {
                    return;
                }
                if (closed) {
                    const result = info.result === 'raceskip' ? 'teamracepass' : info.result;
                    const correct = ['racefirst', 'racetie', 'correct'].includes(result);
                    const feedback = this.element(section, 'div', 'an-feedback' + (correct ? ' an-success' : ''));
                    this.element(feedback, 'strong', 'an-result', this.labels[result]);
                    if (info.answer) {
                        this.element(feedback, 'div', 'an-team-answer', info.answer);
                    }
                    return;
                }
                const answer = this.element(section, 'div', 'an-tiles an-answer');
                answer.setAttribute('role', 'group');
                answer.setAttribute('aria-label', this.labels.teamraceanswer + ' · ' + this.nameFor(side));
                answer.setAttribute('aria-live', 'polite');
                const status = this.element(section, 'div', 'an-coop-status');
                status.setAttribute('role', 'status');
                const racks = this.element(section, 'div', 'an-hands an-side-racks');
                const group = {section, seats: info.seats, tiles: [], answer, racks, status};
                this.groups.push(group);
                if (!info.finished) {
                    info.seats.forEach(index => {
                        const sp = this.splits[index];
                        racks.appendChild(sp.panel);
                        this.createRack(sp, players[index]);
                    });
                }
            });
        }

        // Conceal a completed side immediately, including while its final move is still queued.
        refresh() {
            this.groups.forEach(group => {
                const passing = group.votes.size === group.seats.length;
                const done = group.finished || passing || group.order.length === group.tiles.length;
                group.section.classList.toggle('an-side-done', done);
                if (done) {
                    group.answer.replaceChildren();
                    group.seats.forEach(index => {
                        this.splits[index].locked = true;
                    });
                    group.status.textContent = group.finished ? this.labels.teamracelocked : this.labels.checking;
                    return;
                }
                group.status.textContent = this.labels.coopvotes + ' ' + group.votes.size + ' / ' + group.seats.length;
                this.paintAnswer(group);
                group.seats.forEach(index => this.refreshRack(this.splits[index], group, false));
            });
        }
    };
});
