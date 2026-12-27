// Hangman for Octopus Learning Games. GNU GPL v3 or later.
define(['mod_mmogame/mmogamesplit', 'core/ajax'], function(Split, Ajax) {
    'use strict';
    const EL = 'ΑΒΓΔΕΖΗΘΙΚΛΜΝΞΟΠΡΣΤΥΦΧΨΩ';
    const EN = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    const SCANS = 'QWERTYUIOPASDFGHJKLZXCVBNM';
    const GREEK = '-ΣΕΡΤΥΘΙΟΠΑΣΔΦΓΗΞΚΛΖΧΨΩΒΝΜ';
    const config = document.documentElement.dataset;
    const element = (parent, tag, cls, label) => {
        const node = document.createElement(tag);
        node.className = cls || '';
        if (label !== undefined) {
            node.textContent = label;
        }
        parent.appendChild(node);
        return node;
    };
    const btn = (parent, cls, text, click) => {
        const b = element(parent, 'button', cls, text);
        b.type = 'button';
        b.addEventListener('click', click);
        return b;
    };
    const avatar = (parent, path) => {
        const img = element(parent, 'img', 'hm-icon');
        img.alt = '';
        img.src = M.cfg.wwwroot + '/mod/mmogame/assets/avatars/' + path;
        return img;
    };
    const normal = (key) => key.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase();
    const alphabet = (lang) => lang === 'el' ? EL : EN;

    function figure(parent, errors) {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', '0 0 116 118');
        svg.setAttribute('aria-hidden', 'true');
        const parts = ['M8 111H105M27 110V9H78V24M27 33L51 9',
            'M90 36a12 12 0 1 1-24 0 12 12 0 1 1 24 0', 'M78 48V78',
            'M78 54L59 69', 'M78 54L97 69', 'M78 78L61 99', 'M78 78L95 99'];
        parts.forEach((shape, i) => {
            const path = document.createElementNS(ns, 'path');
            path.setAttribute('d', shape);
            path.setAttribute('stroke', i === 0 ? '#64819b' : (i <= errors ? '#bd493d' : '#e0e9ed'));
            svg.appendChild(path);
        });
        parent.appendChild(svg);
    }

    return class Hangman extends Split {
        async gateOpen(id, pin, kinduser) {
            this.mmogameid = id;
            this.pin = pin;
            this.kinduser = kinduser;
            this.countAll = 1;
            this.padding = 3;
            this.generation = 0;
            this.splits = [];
            this.sessionkeys = [];
            this.root = element(document.body, 'main', 'hm-root');
            this.root.id = 'olg-hangman';
            config.olgGame = 'hangman';
            config.olgScreen = 'choose';
            this.root.setAttribute('aria-busy', 'true');
            try {
                const name = 'guid' + id;
                let saved;
                try {
                    saved = await this.getOption(name);
                    this.user = saved && saved.value ? saved.value : this.createUuid();
                    if (!saved) {
                        await this.setOption(name, {value: this.user});
                    }
                } catch (error) {
                    const local = 'mmogame.' + name;
                    this.user = window.localStorage.getItem(local) || this.createUuid();
                    window.localStorage.setItem(local, this.user);
                }
                const intro = await this.request('intro');
                this.s = intro.strings;
                this.mode = intro.mode;
                this.title = intro.title;
                this.root.setAttribute('aria-busy', 'false');
                document.addEventListener('keydown', (event) => this.keyDown(event));
                document.addEventListener('mmogame:input', (event) => {
                    const move = event.detail;
                    if (move && (move.player === 1 || move.player === 2)) {
                        this.input(move.player - 1, move.letter, move.next === true, true);
                    }
                });
                document.addEventListener('mmogame:connected', () => this.legend());
                this.choose();
            } catch (e) {
                this.failed(this.root, e, () => window.location.reload());
            }
        }

        async request(action, seat = 0, data = {}) {
            const args = Object.assign({
                mmogameid: this.mmogameid, pin: this.pin, device: this.user, countsplit: this.countAll,
                action: action, seat: seat, sessionkey: this.sessionkeys[seat] || '',
                attemptkey: '', letter: '', avatarid: 0, paletteid: 0
            }, data);
            const response = await Ajax.call([{methodname: 'mmogametype_hangman_play', args: args}],
                true, this.kinduser === 'moodle')[0];
            return JSON.parse(response.payload);
        }

        failed(box, error, retry) {
            box.replaceChildren();
            const p = element(box, 'div', 'hm-message');
            p.setAttribute('role', 'alert');
            element(p, 'p', '', error && error.message || 'Moodle');
            btn(p, 'hm-primary', this.s ? this.s.retry : '↻', retry);
        }

        frame(screen) {
            this.generation++;
            clearInterval(this.timer);
            this.root.replaceChildren();
            config.olgScreen = screen;
            config.olgCount = String(this.countAll);
            config.olgLanguage = 'en';
            const header = element(this.root, 'header', 'hm-top');
            const title = element(header, 'div', 'hm-brand');
            element(title, 'span', 'hm-symbol', 'Αβ');
            element(title, 'h1', '', this.title);
            if (screen !== 'choose') {
                btn(header, 'hm-quiet', screen === 'play' ? this.s.setup : this.s.back, () => this.choose());
            }
            this.layout = element(this.root, 'div', 'hm-layout');
        }

        choose() {
            this.splits = [];
            this.sessionkeys = [];
            this.countAll = 1;
            this.frame('choose');
            const box = element(this.layout, 'section', 'hm-intro');
            element(box, 'div', 'hm-tag', 'Octopus Learning Games · ' + (this.mode === 'aduel' ? 'ADuel' :
                (this.mode === 'step' ? 'Step' : 'Alone / Split')));
            element(box, 'h2', '', this.mode === 'step' ? this.s.one : this.s.choose);
            element(box, 'p', '', this.s[this.mode + 'intro']);
            const actions = element(box, 'div', 'hm-actions');
            btn(actions, 'hm-primary', this.mode === 'step' ? this.s.more : this.s.one, () => this.open(1));
            if (this.mode !== 'step') {
                btn(actions, 'hm-second', this.s.two, () => this.open(2));
            }
        }

        async open(count) {
            this.countAll = count;
            this.frame('confirm');
            const current = this.generation;
            this.sessionkeys = [];
            this.splits = [];
            element(this.layout, 'div', 'hm-message', '…');
            try {
                const info = await this.request('open');
                if (current !== this.generation) {
                    return;
                }
                this.info = info;
                this.sessionkeys = info.sessionkeys;
                this.gateCreateScreen();
            } catch (e) {
                if (current === this.generation) {
                    this.failed(this.layout, e, () => this.open(count));
                }
            }
        }

        label(i) {
            return this.countAll === 1 ? this.s.player : (i ? this.s.right : this.s.left);
        }

        gateCreateScreen() {
            this.layout.replaceChildren();
            const setup = element(this.layout, 'div', 'hm-setup');
            element(setup, 'h2', '', this.s.avatars);
            const seats = element(setup, 'div', 'hm-seats hm-count-' + this.countAll);
            this.canvasColor = undefined;
            for (let i = 0; i < this.countAll; i++) {
                const panel = element(seats, 'section', 'hm-picker');
                element(panel, 'h3', '', this.label(i));
                const choices = element(panel, 'div', 'hm-avatars');
                const sp = {index: i, pending: new Set(), queue: Promise.resolve()};
                this.splits.push(sp);
                let first;
                for (let j = 0; j < this.info.numavatars[i]; j++) {
                    const pos = this.gategetavatar(i, j);
                    const id = this.info.avatarids[pos];
                    const file = this.info.avatars[pos];
                    const select = () => {
                        if (this.splits.some(other => other !== sp && other.avatarid === id)) {
                            return;
                        }
                        if (sp.avatar) {
                            sp.avatar.setAttribute('aria-pressed', 'false');
                        }
                        this.gateUpdateAvatar(i, icon, id);
                        icon.setAttribute('aria-pressed', 'true');
                        sp.file = file;
                    };
                    const icon = btn(choices, 'hm-avatar', '', select);
                    icon.setAttribute('aria-label', this.s.player + ' ' + (i + 1) + ' · ' + file.split('/').pop().split('.')[0]);
                    icon.setAttribute('aria-pressed', 'false');
                    avatar(icon, file);
                    if (!this.splits.some(other => other.avatarid === id) && (!first || id === this.info.current[i])) {
                        first = select;
                    }
                }
                first();
            }
            const palettes = element(setup, 'div', 'hm-palettes');
            element(palettes, 'span', '', this.s.palette);
            this.info.colorpalettes.forEach((colors, i) => {
                const values = colors.map(Number);
                const select = () => {
                    if (this.canvasColor) {
                        this.canvasColor.setAttribute('aria-pressed', 'false');
                    }
                    this.gateUpdateColorPalette(swatch, this.info.colorpaletteids[i], values);
                    swatch.setAttribute('aria-pressed', 'true');
                    this.root.style.setProperty('--hm-accent', this.getColorHex(values[0]));
                    this.root.style.setProperty('--hm-ink', this.getContrastingColor(values[0]));
                };
                const swatch = btn(palettes, 'hm-swatch', '', select);
                swatch.setAttribute('aria-label', this.s.palette + ' ' + (i + 1));
                swatch.setAttribute('aria-pressed', 'false');
                const paint = element(swatch, 'canvas', '');
                paint.width = 90;
                paint.height = 46;
                this.showColorPalette(paint, values);
                if (!i) {
                    select();
                }
            });
            btn(setup, 'hm-primary', this.s.start, () => this.play());
        }

        play() {
            this.frame('play');
            this.hint = element(this.layout, 'div', 'hm-legend');
            this.legend();
            const panels = element(this.layout, 'div', 'hm-seats hm-count-' + this.countAll);
            this.splits.forEach((sp) => {
                sp.box = element(panels, 'section', 'hm-board mmogame-hangman-split');
                sp.box.setAttribute('aria-label', this.label(sp.index));
                element(sp.box, 'div', 'hm-message', '…');
                this.send(sp, 'start', {avatarid: sp.avatarid, paletteid: this.paletteid});
            });
            this.timer = setInterval(() => {
                if (document.hidden) {
                    return;
                }
                this.splits.forEach(sp => {
                    if (!sp.busy && !sp.error && sp.state) {
                        this.send(sp, 'sync', {});
                    }
                });
            }, this.mode === 'step' ? 2300 : 6500);
        }

        legend() {
            if (this.hint) {
                this.hint.textContent = this.countAll === 1 ? this.s.single :
                    (window.OLGKeys ? this.s.physical : this.s.keyboard);
            }
        }

        // Per-seat queues let both USB keyboards send a burst without dropping letters.
        send(sp, action, data) {
            const current = this.generation;
            const key = data.attemptkey || '';
            const tag = [action, key, data.letter].join('|');
            if (sp.pending.has(tag)) {
                return;
            }
            sp.pending.add(tag);
            sp.busy = true;
            sp.queue = sp.queue.then(async() => {
                try {
                    if (current !== this.generation || (key && (!sp.state || key !== sp.state.attemptkey)) ||
                            (action === 'guess' && (sp.state.done || sp.state.used.includes(data.letter)))) {
                        return;
                    }
                    const result = await this.request(action, sp.index, data);
                    if (current !== this.generation) {
                        return;
                    }
                    if (sp.error || JSON.stringify(result) !== JSON.stringify(sp.state)) {
                        sp.state = result;
                        sp.error = false;
                        this.render(sp);
                    }
                } catch (e) {
                    if (current === this.generation) {
                        sp.error = true;
                        sp.state = null;
                        this.failed(sp.box, e, () => this.send(sp, action === 'start' ? 'start' : 'sync', action === 'start' ? data : {}));
                    }
                } finally {
                    sp.pending.delete(tag);
                    sp.busy = sp.pending.size > 0;
                }
            });
        }

        keyDown(e) {
            if (config.olgScreen !== 'play' || window.OLGKeys || e.repeat || e.altKey || e.ctrlKey || e.metaKey ||
                    e.isComposing || /^(INPUT|TEXTAREA|SELECT)$/.test(e.target && e.target.tagName)) {
                return;
            }
            if (e.key === 'Enter') {
                const i = this.countAll === 2 && (e.location === 3 || e.shiftKey) ? 1 : 0;
                if (this.splits[i].state && this.splits[i].state.done && this.mode !== 'step') {
                    e.preventDefault();
                    this.input(i, '', true, false);
                }
                return;
            }
            if (!/^[a-zA-ZΑ-ΡΣ-Ωα-ωάέήίόύώϊϋΐΰΆΈΉΊΌΎΏΪΫ]$/u.test(e.key)) {
                return;
            }
            const i = this.countAll === 2 && e.key === e.key.toUpperCase() ? 1 : 0;
            e.preventDefault();
            this.input(i, e.key, false, false);
        }

        input(index, key, next, physical) {
            const sp = this.splits[index];
            if (config.olgScreen !== 'play' || !sp || !sp.state || sp.state.state !== 'play') {
                return;
            }
            const state = sp.state;
            if (next && state.done && this.mode !== 'step') {
                this.send(sp, 'next', {attemptkey: state.attemptkey});
            } else if (!next && !state.done && typeof key === 'string') {
                let letter = normal(key);
                if (physical && state.lang === 'el' && SCANS.includes(letter)) {
                    letter = GREEK[SCANS.indexOf(letter)];
                }
                if (letter && alphabet(state.lang).includes(letter) && !state.used.includes(letter)) {
                    this.send(sp, 'guess', {attemptkey: state.attemptkey, letter: letter});
                }
            }
        }

        render(sp) {
            const s = this.s;
            const d = sp.state;
            const i = sp.index;
            const panel = sp.box;
            panel.replaceChildren();
            const head = element(panel, 'div', 'hm-boardhead');
            avatar(head, sp.file);
            const person = element(head, 'div', 'hm-person');
            element(person, 'strong', '', this.label(i));
            if (d.state !== 'play') {
                element(panel, 'div', 'hm-message', d.state === 'wait' ? s.wait :
                    (this.mode === 'aduel' ? s.insufficient : s.emptybank));
                return;
            }
            const step = this.mode === 'step';
            const duel = this.mode === 'aduel';
            element(person, 'small', '', step ? s.round + ' ' + d.round :
                (duel ? s.duel + ' ' + d.duelpoints + '/32 · ' : '') + d.position + '/' + d.length);
            const totals = element(head, 'div', 'hm-totals');
            element(totals, 'strong', '', s.points + ' ' + d.grade);
            element(totals, 'small', '', s.rank + ' #' + d.rank);
            const challenge = element(panel, 'div', 'hm-challenge');
            const drawing = element(challenge, 'div', 'hm-drawing');
            figure(drawing, d.errors);
            element(drawing, 'small', '', s.errors + ' ' + d.errors + '/6');
            element(challenge, 'p', 'hm-clue', d.clue);
            const word = element(panel, 'div', 'hm-word', d.word);
            word.setAttribute('aria-live', 'polite');
            word.lang = d.lang;
            if (d.done) {
                const result = element(panel, 'div', 'hm-result ' + (d.won ? 'hm-win' : 'hm-loss'));
                result.setAttribute('role', 'status');
                element(result, 'strong', '', (d.won ? s.solved : s.lost) + '  +' + d.points +
                    (d.bonus ? ' + ' + d.bonus : ''));
                if (duel) {
                    const outcome = d.errors === d.other ? s.tie : (d.errors < d.other ? s.win : s.lose);
                    element(result, 'p', '', d.other === null ? s.pending : outcome + ' · ' + s.opponent + ' ' + d.other);
                }
                if (step) {
                    element(result, 'p', '', !d.closed && !d.won ? s.waitingreveal : s.paused);
                } else {
                    btn(result, 'hm-primary', duel && d.position === 4 ? s.nextduel : s.next,
                        () => this.input(i, '', true, false));
                    if (!window.OLGKeys && this.countAll === 2) {
                        element(result, 'small', '', i ? s.nextright : s.nextleft);
                    }
                }
                return;
            }
            const keyboard = element(panel, 'div', 'hm-keys');
            keyboard.lang = d.lang;
            for (const letter of alphabet(d.lang)) {
                const label = this.countAll === 2 && !i ? letter.toLowerCase() : letter;
                const button = btn(keyboard, 'hm-key', label, () => this.input(i, letter, false, false));
                if (d.used.includes(letter)) {
                    button.disabled = true;
                    button.classList.add(d.word.includes(letter) ? 'hm-correct' : 'hm-wrong');
                }
            }
        }
    };
});
