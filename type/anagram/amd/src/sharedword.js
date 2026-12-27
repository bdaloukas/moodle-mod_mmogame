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
 * Lobby, player roster and explicit word advancement for shared puzzles.
 *
 * @module mmogametype_anagram/sharedword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mmogametype_anagram/anagram'], function(Anagram) {
    return class SharedWord extends Anagram {
        async gateOpen(mmogameid, pin, kinduser, user, modeparams) {
            this.countKey = 'mmogame.anagram.' + this.gameMode + '.' + mmogameid;
            try {
                const count = Number(sessionStorage.getItem(this.countKey));
                if (Number.isInteger(count) && count >= 2 && count <= 8) {
                    modeparams = JSON.stringify({splitx: count, splity: 1});
                }
            } catch {
                // Storage may be unavailable in an embedded activity.
            }
            await super.gateOpen(mmogameid, pin, kinduser, user, modeparams);
        }

        prepareGate() {
            this.countAll = Math.max(this.teamRace ? 4 : 2, this.countAll);
            super.prepareGate();
        }

        shell(gate) {
            super.shell(gate);
            this.race = null;
            this.coop = null;
            this.advance = '';
            this.ribbon = this.element(this.bar.parentNode, 'div', 'an-race');
            this.grid.before(this.ribbon);
            if (gate) {
                const rules = this.teamRace ? 'teamracehelp' : this.voting ? this.gameMode + 'help' :
                    this.relaying ? 'relayhelp' : this.cooperative ? 'coophelp' : 'racehelp';
                this.element(this.ribbon, 'p', 'an-rules', this.labels[rules]);
                if (this.required) {
                    const warning = this.labels.racerequired + ' · ' + this.required;
                    this.element(this.ribbon, 'strong', 'an-required', warning).setAttribute('role', 'alert');
                }
            } else {
                this.ribbon.setAttribute('aria-live', 'polite');
                try {
                    sessionStorage.setItem(this.countKey, String(this.countAll));
                } catch {
                    // The server can also recover the size of an unfinished word.
                }
            }
        }

        service(moves, initial, begin) {
            const call = super.service(moves, initial, begin);
            if (this.advance && !moves.length) {
                call.args.advance = this.advance;
                this.advance = '';
            }
            return call;
        }

        gateCreateScreen() {
            super.gateCreateScreen();
            if (this.required) {
                this.stopped = false;
                this.listenPads();
            }
        }

        checkRoster(required) {
            if (required) {
                // Reopen the gate with the original slots. Never drop a player from a live word.
                this.stopped = true;
                this.screen = 0;
                this.required = required;
                this.queue.clear();
                this.countAll = required;
                this.prepareGate();
                this.gateSendStartSessions();
                return false;
            }
            return true;
        }

        nextButton(parent, token) {
            return this.button(parent, 'an-primary an-next-word', this.labels.next + '  →', () => {
                this.nextWord.disabled = true;
                this.advance = token;
                this.beginRound = true;
                this.request();
            });
        }

        play() {
            this.stopped = false;
            this.required = null;
            super.play();
        }
    };
});
