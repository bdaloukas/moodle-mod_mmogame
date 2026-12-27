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
 * Select the bank-free source while editing a PWN game.
 *
 * @module mmogametype_pwn/settings
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    return {
        init: () => {
            const mode = document.getElementById('id_typemode');
            const bank = document.getElementById('id_qbank');
            if (!mode || !bank) {
                return;
            }
            let previous = null;
            const update = () => {
                let value = bank.value;
                if (mode.value.startsWith('pwn-')) {
                    previous = previous ?? (value || 'moodlequestion');
                    value = '';
                } else if (previous !== null) {
                    value = previous;
                    previous = null;
                }
                if (value !== bank.value && Array.from(bank.options).some(option => option.value === value)) {
                    bank.value = value;
                    bank.dispatchEvent(new Event('change', {bubbles: true}));
                }
            };
            mode.addEventListener('change', update);
            bank.addEventListener('change', update);
            update();
        },
    };
});
