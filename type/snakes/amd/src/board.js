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
 * Shared board graphics for the Moodle gate, instructor preview and offline practice.
 *
 * @module mmogametype_snakes/board
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    const ns = 'http://www.w3.org/2000/svg';
    const create = (add, t) => {
        // The grid starts at the lower left. Reverse every other row, including on rectangular boards.
        const cell = (map, square) => {
            const row = Math.floor((square - 1) / map.cols);
            const col = (square - 1) % map.cols;
            return [row % 2 ? map.cols - 1 - col : col, map.rows - 1 - row];
        };
        const shape = (parent, tag, attributes) => {
            const element = document.createElementNS(ns, tag);
            Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
            parent.append(element);
            return element;
        };

        /** Draw a teacher-defined map at any screen density without a server-side image generator. */
        const drawMap = (parent, map) => {
            const svg = shape(parent, 'svg', {viewBox: '0 0 ' + (map.cols * 100) + ' ' + (map.rows * 100), 'aria-hidden': true});
            const centre = n => cell(map, n).map(x => x * 100 + 55);
            for (let i = 1; i <= map.end; i++) {
                const [x, y] = cell(map, i);
                const fill = i === map.end ? '#ffdb71' : (x + y) % 2 ? '#f0f9e8' : '#ccebdc';
                shape(svg, 'rect', {x: 100 * x + 2, y: 100 * y + 2, width: 96, height: 96, rx: 12, fill});
            }
            for (const [low, high] of Object.entries(map.ladders)) {
                const [x, y] = centre(low);
                const [u, v] = centre(high);
                const length = Math.hypot(u - x, v - y);
                const angle = Math.atan2(v - y, u - x) * 180 / Math.PI;
                const group = shape(svg, 'g', {transform: 'translate(' + x + ' ' + y + ') rotate(' + angle + ')',
                    stroke: '#83411c', 'stroke-width': 7, 'stroke-linecap': 'round'});
                for (const offset of [-13, 13]) {
                    shape(group, 'line', {x1: -6, x2: length + 6, y1: offset, y2: offset});
                }
                const n = Math.round(length / 24);
                for (let i = 0; i <= n; i++) {
                    shape(group, 'line', {x1: i * length / n, x2: i * length / n, y1: -13, y2: 13, stroke: '#c97833'});
                }
            }
            for (const [head, tail] of Object.entries(map.snakes)) {
                const [x, y] = centre(head);
                const [u, v] = centre(tail);
                const length = Math.hypot(u - x, v - y);
                const angle = Math.atan2(v - y, u - x) * 180 / Math.PI;
                const g = shape(svg, 'g', {transform: 'translate(' + x + ' ' + y + ') rotate(' + angle + ')'});
                let path = 'M0 0';
                const bends = Math.max(2, Math.round(length / 80));
                for (let i = 0; i < bends; i++) {
                    const mid = (i + .5) * length / bends;
                    path += ' Q' + mid + ' ' + (i % 2 ? 31 : -31) + ' ' + ((i + 1) * length / bends) + ' 0';
                }
                shape(g, 'path', {d: path, fill: 'none', stroke: '#164e66', 'stroke-width': 18, 'stroke-linecap': 'round'});
                shape(g, 'path', {d: path, fill: 'none', stroke: '#4bb7aa', 'stroke-width': 12, 'stroke-dasharray': '11 5'});
                shape(g, 'ellipse', {cx: 0, cy: 0, rx: 24, ry: 20, fill: '#164e66'});
                for (const offset of [-9, 9]) {
                    shape(g, 'circle', {cx: -7, cy: offset, r: 7, fill: 'white'});
                    shape(g, 'circle', {cx: -10, cy: offset, r: 3.5, fill: '#123047'});
                }
                shape(g, 'path', {d: 'M-22 0h-9l-5 -4m5 4l-5 4', fill: 'none', stroke: '#d53b49', 'stroke-width': 3});
            }
            for (let i = 1; i <= map.end; i++) {
                const [x, y] = cell(map, i);
                shape(svg, 'text', {x: 100 * x + 9, y: 100 * y + 26, fill: '#152e43', stroke: '#f9fff8',
                    'paint-order': 'stroke', 'stroke-width': 5, 'font-weight': 750, 'font-size': 23}).textContent = i;
            }
        };
        const drawDie = (parent, number) => {
            const die = add(parent, 'span', 'snk-die');
            die.setAttribute('role', 'img');
            die.setAttribute('aria-label', t('die') + ' ' + number);
            const faces = ['', '4', '08', '048', '0268', '02468', '023568'];
            for (let i = 0; i < 9; i++) {
                add(die, 'i', faces[number].includes(String(i)) ? 'snk-pip' : '');
            }
        };
        const location = (map, square) => {
            const [x, y] = cell(map, square);
            return [(x + .52) * 100 / map.cols, (y + .56) * 100 / map.rows];
        };

        /** Keep co-located pawns distinct. Walk the numbered squares, then follow the link. */
        const drawPawns = (layer, map, groups, animate) => {
            groups.forEach((group, i) => {
                const square = group.board.square;
                const together = groups.filter(g => g.board.square === square);
                const displacement = together.indexOf(group);
                const angle = 2 * Math.PI * displacement / together.length;
                const radius = together.length > 1 ? (together.length > 4 ? .33 : .24) : 0;
                const [cx, cy] = location(map, square);
                const pawn = add(layer, 'span', 'snk-pawn', group.marker);
                const diameter = together.length > 4 ? .26 : (together.length > 1 ? .43 : .62);
                pawn.style.setProperty('--token', group.colour);
                const size = 100 * diameter / map.cols;
                pawn.style.width = size + '%';
                pawn.style.fontSize = size * .5 + 'cqw';
                pawn.style.borderWidth = 'max(1px, ' + size * .07 + 'cqw)';
                pawn.style.left = (cx + radius * Math.cos(angle) * 100 / map.cols) + '%';
                pawn.style.top = (cy + radius * Math.sin(angle) * 100 / map.rows) + '%';
                pawn.style.zIndex = i + 1;
                pawn.title = group.name + ' · ' + t('position') + ' ' + square;
                const motion = group.board.move;
                if (animate && motion && motion.event !== 'stay' && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    const frames = [];
                    const at = (n, hop) => {
                        const [x, y] = location(map, n);
                        return {left: x + '%', top: y + '%', transform: 'translate(-50%, ' + (hop ? '-70%' : '-50%') + ')'};
                    };
                    for (let s = motion.from; s <= motion.land; s++) {
                        const start = at(s, false);
                        frames.push(start);
                        if (s < motion.land) {
                            const next = at(s + 1, true);
                            frames.push({...next, left: (parseFloat(start.left) + parseFloat(next.left)) / 2 + '%',
                                top: (parseFloat(start.top) + parseFloat(next.top)) / 2 + '%'});
                        }
                    }
                    if (motion.to !== motion.land) {
                        const a = location(map, motion.land);
                        const b = location(map, motion.to);
                        for (let n = 1; n <= 5; n++) {
                            frames.push({left: a[0] + (b[0] - a[0]) * n / 5 + '%', top: a[1] + (b[1] - a[1]) * n / 5 + '%'});
                        }
                    }
                    frames.push({left: pawn.style.left, top: pawn.style.top});
                    pawn.animate(frames, {duration: Math.min(1150, frames.length * 82), easing: 'ease-in-out'});
                }
            });
        };

        return {drawMap, drawDie, drawPawns};
    };
    const preview = (id, map) => {
        const container = document.getElementById(id);
        if (container) {
            create().drawMap(container, map);
        }
    };
    return {create, preview};
});
