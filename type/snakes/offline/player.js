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
 * Start the embedded board module locally. There are no external scripts, user accounts or server calls.
 *
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const define = (dependencies, factory) => {
    const data = JSON.parse(document.getElementById('practice').textContent);
    const {map, cards, picture, strings, limit} = data;
    const t = key => strings[key];
    const add = (parent, tag, css, text) => {
        const element = document.createElement(tag);
        element.className = css;
        if (text !== undefined) {
            element.textContent = text;
        }
        parent.append(element);
        return element;
    };
    const button = (parent, css, text, callback) => {
        const element = add(parent, 'button', css, text);
        element.type = 'button';
        element.addEventListener('click', callback);
        return element;
    };
    const {drawMap, drawDie, drawPawns} = factory().create(add, t);
    const shuffle = values => {
        const list = [...values];
        for (let i = list.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [list[i], list[j]] = [list[j], list[i]];
        }
        return list;
    };
    const root = document.querySelector('.snk-app');
    root.dataset.layout = data.placement;
    const header = add(root, 'header', 'snk-header');
    const brand = add(header, 'div', 'snk-brand');
    add(brand, 'b', 'snk-mark', '⚄');
    add(brand, 'strong', '', t('pluginname'));
    add(brand, 'span', 'snk-split', t('offline'));
    add(header, 'span', 'snk-instruction', t('how'));
    const help = add(root, 'dialog', 'snk-dialog');
    add(help, 'h2', '', t('help'));
    for (const key of ['how', 'rule' + data.rules, 'endrule' + map.goalrule, 'controls', 'offlinenote']) {
        add(help, 'p', '', t(key));
    }
    button(help, 'snk-primary', t('close'), () => help.close());
    button(header, 'snk-help', t('help'), () => help.showModal()).style.fontSize = '15px';

    const stage = add(root, 'div', 'snk-stage');
    const panels = add(stage, 'div', 'snk-panels snk-games');
    panels.dataset.seats = 1;
    const game = add(panels, 'section', 'snk-card snk-game');
    const bar = add(game, 'div', 'snk-bar');
    add(bar, 'span', 'snk-round', t('offlinenote'));
    const stats = add(bar, 'div', 'snk-stats');
    const layout = add(game, 'div', 'snk-layout');
    const side = add(layout, 'div', 'snk-side');
    const paper = add(side, 'div', 'snk-picture');
    paper.setAttribute('role', 'img');
    if (picture) {
        const img = add(paper, 'img', 'snk-map');
        img.alt = '';
        img.src = 'data:image/jpeg;base64,' + picture;
    } else {
        drawMap(paper, map);
    }
    const layer = add(paper, 'div', 'snk-layer');
    const [left, top, right, bottom] = map.insets;
    layer.style.inset = [top, right, bottom, left].map(n => n + '%').join(' ');
    const info = add(side, 'div', 'snk-summaries');
    const qa = add(layout, 'div', 'snk-qa');
    let position, score, turns, deck, card, die, locked;
    const paint = move => {
        stats.replaceChildren();
        const stat = (name, value) => add(add(stats, 'span', '', t(name)), 'b', '', value);
        stat('position', position + ' / ' + map.end);
        stat('score', score);
        stat('accuracy', turns ? Math.round(score * 100 / turns) + '%' : '–');
        layer.replaceChildren();
        const board = {square: position, move};
        drawPawns(layer, map, [{board, colour: '#07634f', marker: '1', name: t('pluginname')}], !!move);
        paper.setAttribute('aria-label', t('boardlabel') + ' · ' + t('position') + ' ' + position + ' · ' + map.links);
        info.replaceChildren();
        if (move) {
            const path = [move.from, move.land, move.to].filter((n, i, a) => !i || n !== a[i - 1]);
            add(info, 'div', 'snk-route', t(move.event) + '  ' + path.join(' → '));
            if (move.finished || (limit && turns >= limit)) {
                return;
            }
        }
        if (data.rules === 1 && map.snakes[position]) {
            add(info, 'div', 'snk-alert', t('risk'));
        }
        if (map.goalrule === 2 && position === map.end) {
            add(info, 'div', 'snk-alert', t('passhint'));
        }
    };
    const check = answer => {
        if (locked) {
            return;
        }
        locked = true;
        const normal = s => {
            const value = s.trim().normalize('NFC');
            return card.usecase ? value : value.toLowerCase();
        };
        const correct = card.choices.length ? answer === card.solutions[0] :
            card.solutions.some(s => normal(s) === normal(answer));
        const [land, to, event, finished] = data.moves[position][correct ? die : 0];
        const from = position;
        position = to;
        turns++;
        score += Number(correct);
        paint({from, land, to, event, finished});
        qa.querySelector('.snk-lane').remove();
        const review = add(qa, 'div', 'snk-review');
        review.setAttribute('role', 'status');
        const verdict = add(review, 'div', correct ? 'snk-right' : 'snk-wrong', t(correct ? 'correct' : 'miss'));
        if (!correct && card.specificfeedback) {
            const explanation = card.specificfeedback[card.choices.indexOf(answer)];
            if (explanation) {
                add(verdict, 'p', 'snk-specificfeedback', explanation);
            }
        }
        add(add(review, 'div', 'snk-solution', t('solution')), 'strong', '', card.solutions[0]);
        const over = finished || (limit && turns >= limit);
        if (over) {
            add(review, 'div', 'snk-finish', t(finished ? 'complete' : 'limitreached'));
        }
        const next = button(qa, 'snk-primary snk-next', t(over ? 'again' : 'next') + ' →', () => over ? start() : ask());
        next.focus({preventScroll: true});
        next.scrollIntoView({block: 'nearest'});
    };
    const ask = () => {
        locked = false;
        if (!deck.length) {
            deck = shuffle(cards);
        }
        card = deck.pop();
        die = 1 + Math.floor(Math.random() * 6);
        paint(null);
        qa.replaceChildren();
        const title = add(qa, 'div', 'snk-title');
        add(title, 'span', '', t('question') + ' ' + (turns + 1) + (limit ? ' / ' + limit : ''));
        const roll = add(title, 'div', 'snk-roll', t('die') + ' ' + die);
        drawDie(roll, die);
        add(qa, 'h2', 'snk-prompt', card.prompt);
        const lane = add(qa, 'div', 'snk-lane');
        if (card.choices.length) {
            const choices = card.shuffle ? shuffle(card.choices) : card.choices;
            choices.forEach((value, i) => {
                const item = button(lane, 'snk-answer', '', () => check(value));
                add(item, 'b', 'snk-digit', i + 1);
                add(item, 'span', '', value);
            });
        } else {
            const form = add(lane, 'form', 'snk-text');
            const input = add(form, 'input', 'snk-input');
            input.setAttribute('aria-label', t('answer'));
            input.placeholder = t('hinttext');
            input.autocomplete = 'off';
            input.maxLength = 250;
            input.required = true;
            add(form, 'button', 'snk-primary', t('submit')).type = 'submit';
            form.addEventListener('submit', event => {
                event.preventDefault();
                if (input.value.trim()) {
                    check(input.value);
                }
            });
        }
        if (turns) {
            title.scrollIntoView({block: 'nearest'});
        } else {
            root.scrollTop = 0;
        }
    };
    const start = () => {
        position = 1;
        turns = score = 0;
        deck = [];
        ask();
    };
    document.addEventListener('keydown', e => {
        if (e.repeat || e.altKey || e.ctrlKey || e.metaKey || help.open || e.target.tagName === 'INPUT') {
            return;
        }
        if (!locked && /^[1-8]$/.test(e.key)) {
            qa.querySelectorAll('.snk-answer')[Number(e.key) - 1]?.click();
        }
    });
    start();
};
