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
 * Independent proposals, discussion and a team decision on a single anagram.
 *
 * @module mmogametype_anagram/votingword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mmogametype_anagram/sharedword'], function(SharedWord) {
    return class VotingWord extends SharedWord {
        shell(gate) {
            super.shell(gate);
            this.vote = null;
            this.voteSignature = null;
            this.nextWord = null;
            if (!gate) {
                this.grid.classList.add('an-ballot');
                this.grid.hidden = true;
                const help = this.element(this.bar, 'details', 'an-controls');
                this.element(help, 'summary', '', this.labels.coopcontrols);
                this.element(help, 'p', '', this.labels.unanimitykeys);
            }
        }

        // Refresh the shared status independently of each player's unfinished rack.
        updateVote(data) {
            const {state, numgame, teamscore} = data;
            const ballot = data[this.gameMode];
            const signature = JSON.stringify([state, numgame, teamscore, ballot]);
            if (signature === this.voteSignature) {
                return;
            }
            this.voteSignature = signature;
            this.vote = ballot;
            this.nextWord = null;
            this.ribbon.replaceChildren();
            this.grid.hidden = !ballot || Boolean(ballot.token);
            this.ribbon.classList.toggle('an-vote-final', this.grid.hidden);
            const line = this.element(this.ribbon, 'div', 'an-teamline');
            if (ballot) {
                this.element(line, 'strong', 'an-word-number', this.labels.word + ' ' + ballot.number);
                this.element(line, 'span', 'an-ballot-number', this.labels.voteballot + ' ' + ballot.round);
            }
            if (ballot?.threshold) {
                const label = ballot.token ? this.labels.majorityvotes : this.labels.majorityneed;
                const count = ballot.token ? ballot.support : ballot.threshold;
                this.element(line, 'strong', 'an-quorum', label + ' ' + count + ' / ' + this.countAll);
            }
            this.element(line, 'strong', 'an-score', this.labels.coopscore + ' · ' + teamscore);
            if (!ballot) {
                const text = state === 2 ? this.labels.results : state === 0 ? this.labels.waiting : this.labels.emptybank;
                this.element(this.ribbon, 'p', 'an-message', text);
                return;
            }
            if (ballot.token) {
                const correct = ballot.result === 'correct';
                const feedback = this.element(this.ribbon, 'div', 'an-feedback' + (correct ? ' an-success' : ''));
                const pass = this.gameMode === 'majority' ? 'majoritypass' : 'votepass';
                const label = correct ? 'correct' : ballot.result === 'skipped' ? pass : 'votewrong';
                this.element(feedback, 'strong', 'an-result', this.labels[label]);
                if (ballot.result === 'wrong') {
                    this.element(feedback, 'p', 'an-agreed', this.labels.coopanswer + ' · ' + ballot.answer);
                }
                if (!correct) {
                    this.element(feedback, 'span', 'an-caption', this.labels.skipped);
                }
                this.element(feedback, 'p', 'an-solution', ballot.solution);
                this.nextWord = this.nextButton(this.ribbon, ballot.token);
                return;
            }
            const counter = this.element(this.ribbon, 'div', 'an-race-counter');
            const total = this.labels.votecount + ' ' + ballot.done + ' / ' + this.countAll;
            this.element(counter, 'strong', 'an-race-label', total);
            const progress = this.element(counter, 'progress', 'an-race-progress');
            progress.max = this.countAll;
            progress.value = ballot.done;
            progress.setAttribute('aria-label', total);
            const discuss = ballot.proposals.length > 0;
            const prompt = this.gameMode === 'majority' ? this.labels.majoritydiscuss : this.labels.votediscuss;
            const message = discuss ? prompt : this.labels.votefirst;
            this.element(this.ribbon, 'p', discuss ? 'an-discuss' : 'an-rules', message);
        }

        stats(sp, player) {
            sp.stats.replaceChildren();
            this.avatar(sp.stats, player.avatar);
            this.element(sp.stats, 'strong', 'an-name', this.labels.player + ' ' + (sp.index + 1));
            const previous = this.vote?.proposals[sp.index];
            if (previous) {
                const box = this.element(sp.stats, 'div', 'an-previous');
                this.element(box, 'span', 'an-caption', this.labels.voteold);
                this.element(box, 'strong', 'an-proposal', previous.word || this.labels.relaypass);
            }
        }

        render(sp) {
            sp.content.replaceChildren();
            sp.keep = null;
            sp.next = this.nextWord;
            if (!sp.board) {
                if (this.vote && !this.vote.token) {
                    this.element(sp.content, 'p', 'an-locked', this.labels.votelocked).setAttribute('role', 'status');
                }
                return;
            }
            this.draw(sp, 0, false);
            sp.content.querySelector('.an-clue').removeAttribute('title');
            sp.content.querySelector('.an-skip').textContent = this.labels.relaypass;
            const previous = this.vote.proposals[sp.index];
            if (previous?.order.length) {
                sp.keep = this.button(sp.content, 'an-keep', this.labels.votekeep, () => {
                    if (!sp.locked) {
                        sp.order = previous.order.slice();
                        this.submit(sp, false);
                    }
                });
                sp.bank.before(sp.keep);
            }
        }

        submit(sp, skip) {
            if (sp.locked || !sp.board || sp.next) {
                return;
            }
            super.submit(sp, skip);
            // Do not display a submitted proposal while another player is thinking.
            sp.message.textContent = this.labels.votesaving;
            sp.content.replaceChildren(sp.message);
        }

        keydown(event) {
            if (['Enter', ' '].includes(event.key) &&
                    event.target.closest('summary, .an-back, .an-keep, .an-actions button, .an-next-word')) {
                return;
            }
            super.keydown(event);
        }
    };
});
