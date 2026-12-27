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

namespace mmogametype_snakes\local;

/**
 * Maps, legacy movement rules and artwork adapted from mod_game Snakes by Vasilis Daloukas.
 *
 * @package mmogametype_snakes
 * @copyright 2007 onwards Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class board {
    /** @var string Eight by eight map in mod_game notation. */
    private const LARGE = 'L3-18,S5-19,S8-27,L24-39,L29-53,S32-62,S41-58,L48-63';

    /**
     * Accept small raster files from the current user's own Moodle draft area only.
     * Store a resampled, metadata-free JPEG with the portable board settings.
     *
     * @param int $draft Draft item.
     */
    public static function from_draft(int $draft): ?string {
        global $USER;
        $context = \core\context\user::instance($USER->id);
        $files = get_file_storage()->get_area_files($context->id, 'user', 'draft', $draft, 'id', false);
        if (!$files) {
            return null;
        }
        $file = reset($files);
        if (count($files) !== 1 || $file->get_filesize() > 2097152) {
            throw new \LogicException('Invalid background size');
        }
        return self::encode($file->get_content());
    }

    /**
     * Decode a bounded JPEG or PNG and discard metadata and any trailing bytes.
     * @param string $bytes Uploaded file.
     */
    public static function encode(string $bytes): string {
        $size = @getimagesizefromstring($bytes);
        if (
            !$size || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) ||
            min($size[0], $size[1]) < 60 || max($size[0], $size[1]) > 4096 ||
            $size[0] * $size[1] > 10000000 || !function_exists('imagecreatefromstring')
        ) {
            throw new \LogicException('Unsupported image dimensions or format');
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            throw new \LogicException('Unreadable image');
        }
        foreach ([1024, 800, 640, 480, 320] as $limit) {
            $factor = min(1, $limit / max($size[0], $size[1]));
            $width = (int)round($factor * $size[0]);
            $height = (int)round($factor * $size[1]);
            $image = imagecreatetruecolor($width, $height);
            imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
            imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
            ob_start();
            imagejpeg($image, null, 85);
            $jpeg = ob_get_clean();
            if ($jpeg && strlen($jpeg) <= 44000) {
                return base64_encode($jpeg);
            }
        }
        throw new \LogicException('Use a smaller background');
    }

    /**
     * A snake is S(lower)-(upper) and a ladder is L(lower)-(upper).
     * Coordinates are computed for the actual grid inside the four image margins.
     *
     * @param array $options Validated settings.
     */
    public static function describe(array $options): array {
        $art = $options['board'];
        $cols = $options['cols'];
        $rows = $options['rows'];
        $links = $options['links'];
        if ($art) {
            $cols = $rows = $art % 2 ? 8 : 6;
            $links = $cols === 8 ? self::LARGE : provider::DEFAULTS['links'];
            $insets = match ($art) {
                1 => [1.65, 1.64, 1.65, 1.64],
                2 => [1.6, 1.84, 1.6, 1.84],
                3 => [2.8, 1.5, 2.8, 1.5],
                4 => [2, 1.8, 2, 1.8],
            };
        } else {
            if (!preg_match('/^\d{1,2}(?:,\d{1,2}){3}$/D', $options['insets'])) {
                throw new \LogicException('Expected left, top, right, bottom percentages');
            }
            $insets = array_map('intval', explode(',', $options['insets']));
            if (max($insets) > 30) {
                throw new \LogicException('Margins must be between 0 and 30 percent');
            }
            if ($options['picture'] !== '') {
                $data = strlen($options['picture']) <= 59000 ? base64_decode($options['picture'], true) : false;
                $info = $data ? @getimagesizefromstring($data) : false;
                if (!$info || $info[2] !== IMAGETYPE_JPEG || max($info[0], $info[1]) > 1024) {
                    throw new \LogicException('Invalid portable image');
                }
            } else {
                $insets = [0, 0, 0, 0];
            }
        }
        $end = $cols * $rows;
        $snakes = $ladders = $used = [];
        if (strlen($links) > 800) {
            throw new \LogicException('Too many links');
        }
        foreach ($links === '' ? [] : explode(',', $links) as $pair) {
            if (!preg_match('/^([LS])([1-9]\d{0,2})-([1-9]\d{0,2})$/D', $pair, $m)) {
                throw new \LogicException('Expected L2-8 or S4-12');
            }
            $low = (int)$m[2];
            $high = (int)$m[3];
            if ($low >= $high || $high > $end || isset($used[$low]) || isset($used[$high])) {
                throw new \LogicException('Overlapping or invalid route');
            }
            if ($m[1] === 'L') {
                if ($low === 1) {
                    throw new \LogicException('Cannot start on a ladder');
                }
                $ladders[$low] = $high;
            } else {
                if ($high === $end) {
                    throw new \LogicException('Cannot place a snake on the finish');
                }
                $snakes[$high] = $low;
            }
            $used[$low] = $used[$high] = true;
        }
        $goalrule = $options['goalrule'] ?? 1;
        return compact('goalrule', 'cols', 'rows', 'links', 'insets', 'snakes', 'ladders', 'end', 'art');
    }

    /**
     * Legacy rule 1 tests the current square on an error. Rule 2 tests the landing square.
     * @param array $map Board geometry.
     * @param int $rule Movement policy.
     * @param int $from Previous square.
     * @param int $die Current die.
     * @param bool $correct Individual or team decision.
     */
    public static function move(array $map, int $rule, int $from, int $die, bool $correct): array {
        if ($from < 1 || $from > $map['end'] || $die < 1 || $die > 6 || !in_array($rule, [1, 2], true)) {
            throw new \LogicException('Invalid move');
        }
        $land = $correct ? min($map['end'], $from + $die) : $from;
        $to = $land;
        $checksnake = $rule === 1 ? !$correct : $correct;
        if ($correct && isset($map['ladders'][$land])) {
            $to = $map['ladders'][$land];
        } else if ($checksnake && isset($map['snakes'][$land])) {
            $to = $map['snakes'][$land];
        }
        $event = $to > $land ? 'ladder' : ($to < $land ? 'snake' : ($correct ? 'move' : 'stay'));
        $finished = ($map['goalrule'] ?? 1) === 2 ? $correct && $from + $die > $map['end'] : $to === $map['end'];
        return compact('from', 'land', 'to', 'event', 'finished');
    }
}
