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
 * Anagram Split Race game entry point.
 *
 * @module mmogametype_anagram/mmogametypeanagramsplitrace
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mmogametype_anagram/sharedword'], function(SharedWord) {
    return class AnagramSplitRace extends SharedWord {
        get gameMode() {
            return 'splitrace';
        }

        updateRace({race}) {
            if (JSON.stringify(race) === JSON.stringify(this.race)) {
                return;
            }
            this.race = race;
            this.ribbon.replaceChildren();
            this.nextWord = null;
            if (!race) {
                return;
            }
            this.element(this.ribbon, 'strong', 'an-word-number', this.labels.word + ' ' + race.number);
            const counter = this.element(this.ribbon, 'div', 'an-race-counter');
            const total = this.labels.answered + ' ' + race.done + ' / ' + this.countAll;
            this.element(counter, 'span', 'an-race-label', total);
            const progress = this.element(counter, 'progress', 'an-race-progress');
            progress.max = this.countAll;
            progress.value = race.done;
            progress.setAttribute('aria-label', this.labels.answered);
            if (race.token) {
                this.element(this.ribbon, 'strong', 'an-solution', race.solution);
                this.nextWord = this.nextButton(this.ribbon, race.token);
            }
        }

        submit(sp, skip) {
            if (sp.locked || !sp.board || sp.next) {
                return;
            }
            super.submit(sp, skip);
            // Remove the assembled word immediately, including while queued behind another player.
            sp.content.replaceChildren(sp.message);
        }

        render(sp, player, total) {
            if (!this.race || sp.board) {
                super.render(sp, player, total);
                return;
            }
            sp.content.replaceChildren();
            sp.next = this.nextWord;
            if (!this.race.token) {
                this.element(sp.content, 'p', 'an-locked', this.labels.racelocked).setAttribute('role', 'status');
                return;
            }
            const first = ['racefirst', 'racetie'].includes(player.result);
            const solved = first || player.result === 'correct';
            const feedback = this.element(sp.content, 'div', 'an-feedback' + (solved ? ' an-success' : ''));
            feedback.setAttribute('role', 'status');
            if (first) {
                this.element(feedback, 'span', 'an-place', '1').setAttribute('aria-hidden', 'true');
            }
            this.element(feedback, 'strong', 'an-result', this.labels[player.result]);
        }
    };
});
