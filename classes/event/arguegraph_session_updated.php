<?php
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

namespace mod_mmogame\event;

/**
 * A successful authenticated ArgueGraph teacher command.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class arguegraph_session_updated extends \core\event\base {
    /**
     * {@inheritdoc}
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'mmogame';
    }

    /**
     * {@inheritdoc}
     */
    public static function get_name(): string {
        return get_string('eventarguegraphsessionupdated', 'mod_mmogame');
    }

    /**
     * {@inheritdoc}
     */
    public function get_description(): string {
        return "The user with id '{$this->userid}' completed an ArgueGraph teacher command in course module " .
            "id '{$this->contextinstanceid}': " . json_encode($this->other, JSON_UNESCAPED_SLASHES);
    }

    /**
     * {@inheritdoc}
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/mod/mmogame/type/quiz/arguegraph_teacher.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * {@inheritdoc}
     */
    public static function get_objectid_mapping() {
        return ['db' => 'mmogame', 'restore' => 'mmogame'];
    }

    /**
     * {@inheritdoc}
     */
    public static function get_other_mapping() {
        // A bank entry is a source-site reference; do not silently remap it to an unrelated entry.
        return ['entryid' => self::NOT_MAPPED];
    }
}
