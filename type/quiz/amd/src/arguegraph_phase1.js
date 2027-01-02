// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
define(['mod_mmogame/collaboration_ui'], function(UI) {
    'use strict';
    function transport(config, storage, fetcher, random = () => {
        const bytes = new Uint8Array(32);
        crypto.getRandomValues(bytes);
        return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    }) {
        const key = 'mmogame-arguegraph-' + config.key + (config.epoch > 1 ? '-epoch-' + config.epoch : '');
        let credential = storage.getItem(key);
        if (!credential || !/^[0-9a-f]{64}$/.test(credential)) {
            credential = random();
            if (!/^[0-9a-f]{64}$/.test(credential)) { throw Error('Invalid random credential'); }
            storage.setItem(key, credential);
            if (storage.getItem(key) !== credential) { throw Error('Browser storage required'); }
        }
        return async(action, args = {}) => {
            const response = await fetcher(config.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
                redirect: 'error', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({cmid: config.cmid, pin: config.pin, credential, action, args: {...args, epoch: config.epoch}})});
            if (!response.ok) { throw Error('Request denied or failed.'); }
            const payload = await response.json();
            if (!payload || payload.ok !== true) { throw Error('Request failed.'); }
            return payload.data;
        };
    }
    function init(rootId) {
        const root = document.getElementById(rootId);
        if (!root) { return; }
        let config, call;
        let t = UI.translator();
        try {
            config = JSON.parse(root.dataset.config);
            t = UI.translator(config.localization);
            call = transport(config, localStorage, window.fetch.bind(window));
        } catch (e) { root.textContent = t('Browser storage or configuration unavailable.'); return; }
        let view = null, saved = null, busy = false, fault = '', draft = null;
        let voting = false, activeSlot = -1, feedback = null;
        const queued = new Map();
        const blank = () => ({nickname: '', avatar: 0, palette: 0});
        root.classList.add('mmogame-collab-ui', 'mmogame-collab-arguegraph');
        const element = UI.element;
        const display = UI.displayToolbar(root, t('GUID mode: PIN-protected browser identity, no Moodle login. Keep browser storage; clearing it loses access to this station. Scores are not sent to Moodle grades.'), t);
        const help = element('details', undefined, 'mmogame-voting-help mb-3');
        help.append(element('summary', t('Controls and privacy')));
        help.append(element('p', t('Left player: number row 1–9 or gamepad slot 1. Right player: NumPad 1–9 (Num Lock on) or gamepad slot 2. Gamepad face buttons select options 1–4 only. Release all face buttons before another answer. For more choices use the panel. Keep the game tab active. A single shared display hides submitted choices, not physical hand movements.')));
        const devices = element('p', '', 'small text-muted');
        function button(label, fn, cls = 'btn btn-secondary m-1') {
            const b = element('button', label, cls); b.type = 'button'; b.disabled = busy;
            b.addEventListener('click', fn); return b;
        }
        function loadDraft() {
            draft = [0, 1].map(i => ({...blank(), ...(saved.profiles[i] || {})}));
        }
        async function refresh() {
            feedback = null;
            const next = await call('arg_status');
            if (['enrolling', 'initial', 'matched', 'relocated', 'collaborative', 'collaborative_complete'].includes(next.phase)) {
                const profiles = await call('arg_profiles');
                // A teacher release between the two requests must not mix original and current profiles.
                const verified = await call('arg_status');
                if (verified.phase !== next.phase) { throw Error('Phase changed; refresh again'); }
                saved = profiles; loadDraft(); view = verified;
                if (verified.phase === 'collaborative_complete') { feedback = await call('arg_feedback'); }
            } else { view = next; saved = null; draft = null; }
        }
        async function run(fn) {
            if (busy) { return; }
            busy = true; fault = ''; draw();
            try { await fn(); } catch (e) { fault = t('Request failed. Refresh to check the latest state.'); }
            finally { busy = false; draw(); }
        }
        // Presentation only: keep the original controller and server projections unchanged.
        function appearance(panel, p, slot, heading = 'h4') {
            const avatar = config.avatars.find(a => a.id === p.avatar);
            const palette = config.palettes.find(a => a.id === p.palette);
            UI.gamePanel(panel, palette);
            const head = element('div', undefined, 'mmogame-voting-player-head');
            UI.avatar(head, avatar, 88);
            head.append(element(heading, (slot === 0 ? t('Left player') : t('Right player')) + (p.nickname ? ': ' + p.nickname : '')));
            panel.append(head);
            UI.swatches(panel, palette);
        }
        function status(panel, label, kind = 'waiting') {
            const node = element('p', label, 'mmogame-voting-status');
            node.dataset.status = kind;
            panel.append(node);
        }
        function progress(parent, value, max, label) {
            // A count of completed work, never a correctness or score indicator.
            if (!(max > 0)) { return; }
            const bar = element('progress', undefined, 'mmogame-arg-progress');
            bar.max = max;
            bar.value = value;
            bar.setAttribute('aria-label', label);
            parent.append(bar);
        }
        function question(text, heading = 'h4') {
            return element(heading, text, 'mmogame-voting-question');
        }
        function answers(panel) {
            const list = element('div', undefined, 'mmogame-voting-answers');
            panel.append(list);
            return list;
        }
        function selector(label, values, field, p, panel) {
            const wrap = element('label', label, 'd-block mb-2');
            const sel = element('select', undefined, 'form-select');
            sel.setAttribute('aria-label', label);
            [{id: 0, label: t('None')}, ...values].forEach(v => {
                const opt = element('option', v.label); opt.value = v.id; sel.append(opt);
            });
            sel.value = String(p[field]); sel.disabled = busy;
            sel.addEventListener('change', () => { p[field] = Number(sel.value); });
            wrap.append(sel); panel.append(wrap);
        }
        function vote(slot, answer) {
            const q = slot.question;
            if (fault || !view || view.phase !== 'initial' || !q) { return false; }
            if (busy) {
                if (!voting || activeSlot === slot.slot || queued.has(slot.slot)) { return false; }
                queued.set(slot.slot, {entryid: q.entryid, answer});
                return true;
            }
            voting = true; activeSlot = slot.slot;
            run(async() => {
                try { view = await call('arg_vote', {slot: slot.slot, entryid: q.entryid, answerid: answer.id}); }
                catch (e) {
                    if (!view.flexible) { throw e; }
                    const latest = await call('arg_status');
                    if (latest.phase === 'initial') { throw e; }
                    await refresh();
                }
            })
                .then(() => {
                    voting = false; activeSlot = -1;
                    if (fault || !view || view.phase !== 'initial') { queued.clear(); return; }
                    for (const [index, pending] of queued) {
                        queued.delete(index);
                        const next = view.slots.find(s => s.slot === index);
                        if (next && next.question && next.question.entryid === pending.entryid) { vote(next, pending.answer); break; }
                    }
                });
            return true;
        }
        function discuss(slot, answer) {
            const p = view && view.phase2;
            if (fault || !view || view.phase !== 'collaborative' || !p || !p.question || p.submitted[slot]) { return false; }
            const entryid = p.question.entryid, attempt = p.attempt;
            if (busy) {
                if (!voting || activeSlot === slot || queued.has(slot)) { return false; }
                queued.set(slot, {entryid, attempt, answer});
                return true;
            }
            voting = true; activeSlot = slot;
            run(async() => {
                view = await call('arg_discuss', {slot, entryid, attempt, answerid: answer.id});
                if (view.phase === 'collaborative_complete') { feedback = await call('arg_feedback'); }
            })
                .then(() => {
                    voting = false; activeSlot = -1;
                    if (fault || !view || view.phase !== 'collaborative') { queued.clear(); return; }
                    const next = view.phase2;
                    for (const [index, pending] of queued) {
                        queued.delete(index);
                        if (next && next.question && next.question.entryid === pending.entryid &&
                                next.attempt === pending.attempt && !next.submitted[index]) {
                            discuss(index, pending.answer); break;
                        }
                    }
                });
            return true;
        }
        function drawFeedback() {
            const f = feedback;
            const n = f.questions;
            root.append(question(t('Final results')));
            if (f.withdrawnseat) { root.append(element('p', t('Pair closed after a player withdrew. Final results cover resolved items only.'), 'alert alert-info')); }
            if (f.teacherstopped) { root.append(element('p', t('Session ended early by the teacher.'), 'alert alert-info')); }
            root.append(element('p', t('Both players can see these results on the shared display. Final scores are based on pair answers, not an independent post-test. Unresolved items are excluded from final denominators; change is unavailable when any item is unresolved. No Moodle grades are updated.')));
            if (f.flexible) { root.append(element('p', t('Initial scores use submitted answers. Final scores use only questions answered by both partners.'))); }
            const row = UI.grid(element('div', undefined, '')); root.append(row);
            f.players.forEach((p, i) => {
                const col = element('div', undefined, 'mmogame-collab-cell');
                const panel = element('section', undefined, 'border rounded p-3 mb-3');
                const profile = draft ? draft[i] : blank();
                appearance(panel, profile, i, 'h5');
                panel.append(element('p', t('Initial score: ') + ((p.initialanswered ?? n) === 0 ? t('No initial answers') : p.initialcorrect + '/' + (p.initialanswered ?? n)), 'mmogame-voting-item-score'));
                panel.append(element('p', t('Final score: ') + (p.finalanswered === 0 ? t('N/A (no resolved items)') : p.finalcorrect + '/' + (p.finalanswered ?? n)), 'mmogame-voting-item-score'));
                panel.append(element('p', t('Change: ') + (p.change === null ? (f.flexible ? t('N/A (different denominators or unresolved items)') : t('N/A (unresolved items)')) : (p.change > 0 ? '+' : '') + p.change), 'mmogame-voting-item-score'));
                if (p.unresolved) { panel.append(element('p', t('Unresolved: ') + p.unresolved + '/' + n, 'mmogame-voting-item-score')); }
                col.append(panel); row.append(col);
            });
            root.append(element('p', t('Pair score: ') + (f.groupanswered === 0 ? t('N/A (no resolved items)') : f.groupcorrect + '/' + (f.groupanswered ?? n)), 'mmogame-voting-group-score'));
            if (f.practice) {
                root.append(element('h4', t('Additional questions')));
                root.append(element('p', t('Additional questions are excluded from the initial/final comparison.')));
                root.append(element('p', t('Extra scores use the last completed answer to each question.')));
                root.append(element('p', t('Pair score: ') + f.practice.correct + '/' + f.practice.answered +
                    t(' — Unresolved: ') + f.practice.unresolved));
                f.practice.items.forEach((q, i) => {
                    const panel = element('section', undefined, 'border rounded p-3 mb-3 mmogame-arg-result');
                    panel.append(element('h5', (i + 1) + '. ' + q.text));
                    const scored = q.choice ?? (q.previous ? q.previous[q.previous.length - 1].choice : null);
                    panel.append(element('p', t('Pair final: ') + (scored === null ? t('Unresolved — no final answer') :
                        q.options[scored - 1])));
                    if (q.choice === null && q.previous) {
                        panel.append(element('p', t('Retry unfinished; earlier answer retained for scoring.')));
                    }
                    panel.append(element('p', t('Correct answer: ') + q.options[q.correct_choice - 1]));
                    if (q.previous) {
                        panel.append(element('p', t('Earlier incorrect answers: ') +
                            q.previous.map(a => q.options[a.choice - 1]).join('; ')));
                    }
                    for (const note of q.specificfeedback || []) {
                        panel.append(element('p', q.options[note.choice - 1] + ': ' + note.text, 'alert alert-info text-break'));
                    }
                    root.append(panel);
                });
            }
            f.items.forEach(q => {
                const panel = element('section', undefined, 'border rounded p-3 mb-3 mmogame-arg-result');
                const choice = i => i + '. ' + q.options[i - 1];
                const result = i => i === null ? t('Not answered') : choice(i) + (i === q.correct_choice ? t(' (correct)') : t(' (incorrect)'));
                panel.append(element('h5', q.question + '. ' + q.text));
                const resultClass = i => 'mmogame-arg-result-choice ' + (i === null ? 'mmogame-arg-unresolved' :
                    (i === q.correct_choice ? 'mmogame-arg-correct' : 'mmogame-arg-incorrect'));
                panel.append(element('p', t('Left initial: ') + result(q.initial_choices[0]), resultClass(q.initial_choices[0])));
                panel.append(element('p', t('Right initial: ') + result(q.initial_choices[1]), resultClass(q.initial_choices[1])));
                panel.append(element('p', t('Pair final: ') + (q.final_choice === null ? (q.resolution === 'not_comparable' ? t('Not comparable') : t('Unresolved — no final answer')) : result(q.final_choice)), resultClass(q.final_choice)));
                if (q.resolution === 'stop_current' || q.resolution === 'stop_not_reached') {
                    panel.append(element('p', q.resolution === 'stop_current' ? t('Unresolved at session termination.') : t('Not reached before session termination.')));
                }
                if (q.resolution === 'withdrawal_current' || q.resolution === 'withdrawal_not_reached') {
                    panel.append(element('p', q.resolution === 'withdrawal_current' ? t('Unresolved after a player withdrew.') : t('Not reached before a player withdrew.')));
                }
                panel.append(element('p', t('Correct answer: ') + choice(q.correct_choice), resultClass(q.correct_choice)));
                for (const note of q.specificfeedback || []) {
                    panel.append(element('p', q.options[note.choice - 1] + ': ' + note.text, 'alert alert-info text-break'));
                }
                panel.append(element('p', q.resolution === 'not_comparable' ? t('Not comparable') : (q.skipped ? t('Initially agreed — no discussion required.') : t('Discussion attempts: ') + q.attempts)));
                root.append(panel);
            });
        }
        function drawDiscussion() {
            const p = view.phase2;
            if (p.withdrawnseat) { root.append(element('p', t('Pair closed after a player withdrew. Wait for teacher instructions.'), 'alert alert-info')); }
            const optionText = (options, id) => {
                const index = options.findIndex(a => a.id === id);
                return index < 0 ? '?' : (index + 1) + '. ' + options[index].text;
            };
            root.append(element('p', t('Agreements reached: ') + (p.completed - (p.unresolved || 0)) + '/' + p.required +
                t(' — Initially agreed (skipped): ') + p.skipped + t(' — Unresolved: ') + (p.unresolved || 0), 'mmogame-arg-progress-text'));
            progress(root, p.completed, p.required, t('Disagreements processed (agreed or unresolved)'));
            if (p.practice) {
                root.append(element('p', t('Additional questions: ') + (p.practice.completed - p.practice.unresolved) + '/' +
                    p.practice.required + t(' — Unresolved: ') + p.practice.unresolved, 'mmogame-arg-progress-text'));
            }
            if (p.practicefeedback) {
                const f = p.practicefeedback;
                const panel = element('section', undefined, 'border rounded p-3 mb-3 mmogame-arg-result');
                panel.setAttribute('aria-live', 'polite');
                panel.append(element('h5', t('Additional question feedback')));
                panel.append(element('p', f.text));
                f.correct.forEach((correct, i) => {
                    const label = i === 0 ? t('Left player') : t('Right player');
                    panel.append(element('p', label + (correct ? t(' (correct)') : t(' (incorrect)')),
                        'mmogame-arg-result-choice ' + (correct ? 'mmogame-arg-correct' : 'mmogame-arg-incorrect')));
                    if (!correct && f.specificfeedback?.[i]) {
                        panel.append(element('p', f.specificfeedback[i], 'alert alert-info text-break'));
                    }
                });
                root.append(panel);
            }
            if (p.lastagreement && !p.practicefeedback) {
                const a = p.lastagreement;
                root.append(element('p', (a.choice === null ? t('Closed without agreement: ') + a.text : t('Last agreement: ') + a.text + ' — ' + optionText(a.options, a.choice)) +
                    t(' (discussion attempts: ') + a.attempts + ')', 'alert alert-info'));
            }
            if (!p.question) {
                root.append(element('p', view.phase === 'collaborative_complete' ?
                    (p.teacherstopped ? t('Session ended early by the teacher. Wait for teacher instructions.') :
                        (p.withdrawnseat ? t('All pairs closed. Wait for teacher instructions.') : t('All pairs complete. Wait for teacher instructions.'))) : (p.withdrawnseat ? t('Your pair is closed. Wait for the others.') : t('Your pair is complete. Wait for the others.'))));
                if (view.phase === 'collaborative_complete') {
                    if (feedback) { drawFeedback(); }
                    else { root.append(button(t('View final results'), () => run(async() => {
                        feedback = await call('arg_feedback');
                    }), 'btn btn-primary')); }
                }
                return;
            }
            const q = p.question;
            root.append(question(q.text));
            const discussionAttempt = p.discussionattempt ?? p.attempt;
            root.append(element('p', discussionAttempt === 1 ? (q.practice ?
                (q.retry ? t('Try this question again.') : t('New question: discuss together, then submit independently.')) :
                t('Discuss your different initial choices, then submit independently.')) :
                t('No agreement yet. Discuss the last choices and submit again.')));
            root.append(element('p', t('Discussion attempt: ') + discussionAttempt, 'mmogame-arg-attempt'));
            const row = UI.grid(element('div', undefined, '')); root.append(row);
            [0,1].forEach(i => {
                const col = element('div', undefined, 'mmogame-collab-cell');
                const panel = element('section', undefined, 'border rounded p-3 mb-3');
                row.append(col); col.append(panel);
                const profile = draft ? draft[i] : blank();
                appearance(panel,profile,i);
                panel.dataset.mmogameMultiSeat = String(i);
                if (!q.practice) {
                    panel.append(element('p', t('Initial choice: ') + optionText(q.options, p.initialchoices[i]),
                        'mmogame-voting-item-score'));
                }
                if (p.previouschoices.length === 2) {
                    panel.append(element('p', t('Previous discussion choice: ') + optionText(q.options, p.previouschoices[i]), 'mmogame-voting-item-score'));
                }
                status(panel, p.submitted[i] ? t('Submitted — waiting for partner') : t('Choose your answer'), p.submitted[i] ? 'submitted' : 'waiting');
                const list = answers(panel);
                q.options.forEach((a,j) => {
                    const b = button((j+1) + '. ' + a.text, () => discuss(i,a), 'btn btn-outline-primary d-block w-100 mb-2 text-start');
                    UI.answer(b);
                    b.dataset.mmogameMultiOption = String(j + 1);
                    b.disabled = busy || Boolean(fault) || p.submitted[i]; list.append(b);
                });
            });
        }
        function draw() {
            root.replaceChildren();
            if (fault) { const msg = element('p', fault, 'alert alert-warning'); msg.setAttribute('role','alert'); root.append(msg); }
            root.append(display, button(t('Refresh'), () => run(refresh)), help, devices);
            if (!view) { return; }
            if (view.phase === 'unconfigured') { root.append(element('p', t('Waiting for teacher configuration.'))); return; }
            if (view.phase === 'unregistered') {
                root.append(element('p', view.enrolopen ? t('Register this browser as one station (two players).') : t('Registration closed or full.')));
                if (view.enrolopen) { root.append(button(t('Join station'), () => run(async() => { await call('arg_enrol'); await refresh(); }), 'btn btn-primary')); }
                const panel = element('section', undefined, 'border rounded p-3 mt-3 mmogame-arg-notice');
                panel.append(element('h4', t('Recover an existing station')));
                panel.append(element('p', t('Ask your teacher for a one-use recovery code. Use a persistent browser profile.')));
                const label = element('label', t('Recovery code'), 'd-block mb-2');
                const code = element('input', undefined, 'form-control');
                code.type = 'text'; code.autocomplete = 'off'; code.spellcheck = false; code.maxLength = 32; code.disabled = busy;
                label.append(code); panel.append(label);
                panel.append(button(t('Recover station'), () => {
                    const secret = code.value.trim().toLowerCase();
                    if (!/^[0-9a-f]{32}$/.test(secret)) { fault = t('Enter the 32-character recovery code.'); draw(); return; }
                    run(async() => { await call('arg_recover', {code: secret}); await refresh(); });
                }, 'btn btn-primary'));
                root.append(panel);
                return;
            }
            root.append(element('h3', t('Station ') + view.station + ' — ' + t.enumLabel('phase', view.phase), 'mmogame-arg-station'));
            if (view.phase === 'initial_cancelled') {
                root.append(element('p', t('Session cancelled before collaboration. Submitted initial answers are preserved. No final results are available.'), 'alert alert-info'));
                return;
            }
            if (view.phase === 'matched') {
                const move = element('section', undefined, 'mmogame-arg-notice border rounded p-3 mb-3');
                move.append(element('h4', t('Assigned seating')));
                move.append(element('p', t('Left player stays. Right player destination: station ') + view.destination + '.'));
                const routes = UI.grid(element('div'));
                const outgoing = element('div', undefined, 'mmogame-arg-route');
                outgoing.append(element('h5', t('Right player destination')));
                outgoing.append(element('p', t('Station ') + view.destination, 'mmogame-arg-route-number'));
                outgoing.append(element('p', view.destination === view.station ? t('Original right player stays.') : t('Right player: move to the destination above.')));
                if (draft) {
                    outgoing.append(element('p', t('Original right player: ') + (draft[1].nickname || t('Right player'))));
                }
                const incoming = element('div', undefined, 'mmogame-arg-route');
                incoming.append(element('h5', t('Incoming right player')));
                incoming.append(element('p', t('Station ') + view.incomingfrom, 'mmogame-arg-route-number'));
                incoming.append(element('p', t('Expected right player: from station ') + view.incomingfrom + '.'));
                routes.append(outgoing, incoming); move.append(routes); root.append(move);
                root.append(element('p', t('Confirm only after both assigned players are seated. The teacher must verify seating in person.')));
                root.append(element('p', view.confirmed ? t('Seating confirmed. Waiting for teacher approval.') : t('Seating not confirmed.')));
                root.append(button(view.confirmed ? t('Withdraw seating confirmation') : t('Confirm assigned pair'),
                    () => run(async() => { view = await call(view.confirmed ? 'arg_withdraw_seats' : 'arg_confirm_seats'); }), 'btn btn-primary'));
                return;
            }
            if (view.phase === 'relocated') {
                root.append(element('p', t('Teacher verified seating. These are your current player profiles.')));
                const pair = UI.grid(element('div', undefined, '')); root.append(pair);
                [0,1].forEach(i => {
                    const col = element('div', undefined, 'mmogame-collab-cell');
                    const panel = element('section', undefined, 'border rounded p-3 mb-3');
                    const profile = draft ? draft[i] : blank();
                    appearance(panel,profile,i); col.append(panel); pair.append(col);
                });
                root.append(element('p', t('Wait for the teacher to start collaborative answers.'))); return;
            }
            if (['collaborative', 'collaborative_complete'].includes(view.phase)) { drawDiscussion(); return; }
            const row = UI.grid(element('div', undefined, '')); root.append(row);
            view.slots.forEach(slot => {
                const col = element('div', undefined, 'mmogame-collab-cell'); const panel = element('section', undefined, 'border rounded p-3 mb-3');
                col.append(panel); row.append(col);
                const p = draft ? draft[slot.slot] : blank();
                appearance(panel,p,slot.slot);
                if (view.phase === 'initial') {
                    panel.dataset.mmogameMultiSeat = String(slot.slot);
                }
                if (view.phase === 'enrolling') {
                    const wrap = element('label', t('Nickname (not real name)'), 'd-block mb-2');
                    const input = element('input', undefined, 'form-control'); input.type = 'text'; input.maxLength = 50; input.value = p.nickname; input.disabled = busy;
                    input.addEventListener('input', () => { p.nickname = input.value; }); wrap.append(input); panel.append(wrap);
                    selector(t('Avatar'),config.avatars,'avatar',p,panel); selector(t('Colour palette'),config.palettes,'palette',p,panel);
                    panel.append(element('p',t('Waiting for teacher to start.')));
                } else {
                    panel.append(element('p', slot.answered + (view.flexible ? '' : '/' + view.questions) + t(' answered'), 'mmogame-voting-item-score'));
                    if (!view.flexible) { progress(panel, slot.answered, view.questions, (slot.slot === 0 ? t('Left player answers completed') : t('Right player answers completed'))); }
                    if (slot.question) {
                        panel.append(question(slot.question.text, 'h5'));
                        const list = answers(panel);
                        slot.question.options.forEach((a,i) => {
                            const b = button((i+1) + '. ' + a.text, () => vote(slot,a),
                                'btn btn-outline-primary d-block w-100 mb-2 text-start');
                            UI.answer(b);
                            b.dataset.mmogameMultiOption = String(i + 1);
                            b.disabled = busy || Boolean(fault);
                            list.append(b);
                        });
                    } else { status(panel,view.flexible ? t('No more questions. Wait for the teacher.') : t('Individual answers complete. Wait for the others.'), 'submitted'); }
                }
            });
            if (view.phase === 'enrolling' && saved && draft) {
                root.append(button(t('Save profiles'), () => run(async() => {
                    const result = await call('arg_save_profiles', {token: saved.token, profiles: draft});
                    saved = result; loadDraft();
                    fault = result.status === 'conflict' ? t('Another tab changed profiles. Saved versions reloaded.') : t('Profiles saved.');
                }), 'btn btn-primary'));
                root.append(element('p',t('Save before refreshing or starting. Profiles lock when the teacher starts.')));
            }
        }
        // A single adapter for keyboard/gamepad input; both use the same validated vote path.
        UI.bindControls(root, 2, (index, option) => {
            if (fault || !view) { return false; }
            if (view.phase === 'collaborative') {
                const p = view.phase2;
                const answer = p && p.question && p.question.options[option];
                return Boolean(answer && discuss(index, answer));
            }
            if (view.phase === 'initial') {
                const slot = view.slots.find(s => s.slot === index);
                const answer = slot && slot.question && slot.question.options[option];
                return Boolean(answer && vote(slot, answer));
            }
            return false;
        }, slots => { devices.textContent = UI.gamepadStatus(slots, t); });
        root.tabIndex = 0;
        run(refresh);
        // Observe teacher closure without interrupting an in-flight vote or overwriting local profile edits.
        const timer = window.setInterval(() => {
            if (!root.isConnected) { window.clearInterval(timer); return; }
            if (busy || voting || !view || !(view.phase === 'collaborative' ||
                    (view.flexible && view.phase === 'initial'))) { return; }
            // Avoid rebuilding the answer controls on unchanged status.
            const checked = view;
            call('arg_status').then(latest => {
                if (!busy && !voting && view === checked && (latest.phase !== checked.phase ||
                        (checked.phase === 'collaborative' && JSON.stringify(latest.phase2) !== JSON.stringify(checked.phase2)))) {
                    run(async() => {
                        if (latest.phase === 'collaborative' && checked.phase === 'collaborative') { view = latest; }
                        else { await refresh(); }
                    });
                }
            }).catch(() => {});
        }, 3000);
    }
    return {init, transport};
});
