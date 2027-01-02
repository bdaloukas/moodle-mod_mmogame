// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
/**
 * Collaborative voting station. All decisions and scores come from the server.
 * @module mod_mmogame/collaboration_dev
 */
define(['core/ajax', 'mod_mmogame/collaboration_ui'], function(Ajax, UI) {
    'use strict';

    const terminal = phase => phase === 'agreed' || phase === 'closed';
    const requestKey = () => {
        // Crypto.getRandomValues is available on localhost and does not rely on randomUUID support.
        const bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    };
    const rpc = (name, args) => Promise.resolve(Ajax.call([{
        methodname: 'mod_mmogame_collaboration_' + name, args: args
    }])[0]);

    /**
     * Independent PIN and random station credential. Never put the credential in a URL.
     * @param {Object} config GUID station configuration.
     * @param {number} cmid Course module ID.
     * @param {Storage} storage Browser credential storage.
     * @param {Function} fetcher HTTP transport.
     * @param {Function} random Secure request-key generator.
     * @returns {Function} Asynchronous station transport.
     */
    function guidTransport(config, cmid, storage, fetcher, random = requestKey) {
        const key = 'mmogame-collab-guid-' + config.key;
        let credential = storage.getItem(key);
        if (!credential || !/^[0-9a-f]{64}$/.test(credential)) {
            credential = random() + random();
            if (!/^[0-9a-f]{64}$/.test(credential)) {
                throw Error('Invalid random credential');
            }
            storage.setItem(key, credential);
            if (storage.getItem(key) !== credential) {
                throw Error('Browser storage is required');
            }
        }
        return async(name, args) => {
            const response = await fetcher(config.url, {method: 'POST', credentials: 'same-origin',
                cache: 'no-store', redirect: 'error', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({cmid, pin: config.pin, credential, action: name, args})});
            if (!response.ok) {
                throw Error('GUID request denied or failed');
            }
            const result = await response.json();
            if (!result || result.ok !== true) {
                throw Error('GUID request failed');
            }
            return result.data;
        };
    }

    /**
     * Serialise local votes using the latest server revision.
     * @param {number} cmid Course module ID.
     * @param {Function} call Server transport.
     * @param {Function} render State renderer.
     * @param {Function} key Request-key generator.
     * @returns {Object} Round controller.
     */
    function controller(cmid, call, render, key = requestKey) {
        const state = {roundid: 0, view: null, question: null, mode: '', count: 0,
            busy: false, pending: new Set(), finished: false, message: '', fault: false};
        let chain = Promise.resolve();
        const draw = () => render(state);
        const args = () => ({cmid: cmid, roundid: state.roundid});
        const sync = async() => {
            // Read state after the question too: if another tab changes the phase between requests,
            // fetch again rather than display an inconsistent grade/phase pair.
            for (let i = 0; i < 3; i++) {
                const v = await call('read', args());
                const q = await call('question', args());
                const after = await call('read', args());
                if (v.revision === after.revision && v.phase === after.phase &&
                        Boolean(q.graded) === (after.phase === 'agreed')) {
                    state.view = after;
                    state.question = q;
                    state.fault = false;
                    return;
                }
            }
            throw new Error('Round changed while reading');
        };
        const report = () => {
            state.fault = true;
            state.message = 'Request failed or its outcome is uncertain. Refresh before continuing.';
        };
        const exclusive = async task => {
            if (state.busy || state.pending.size) {
                return false;
            }
            state.busy = true;
            state.message = '';
            draw();
            try {
                await task();
                return true;
            } catch (e) {
                report();
                return false;
            } finally {
                state.busy = false;
                draw();
            }
        };
        const canVote = (slot, index) => {
            const v = state.view;
            return !state.busy && !state.fault && !state.finished && v && state.question &&
                !terminal(v.phase) && Number.isInteger(slot) && Number.isInteger(index) &&
                slot >= 0 && slot < v.slots.length && index >= 0 && index < state.question.options.length &&
                !state.pending.has(slot) && !(v.phase === 'initial' && v.slots[slot].submitted);
        };
        return {
            state,
            start: (mode, count) => exclusive(async() => {
                state.roundid = 0;
                state.view = null;
                state.question = null;
                state.finished = false;
                state.fault = false;
                state.mode = mode;
                state.count = count;
                const response = await call('start', {cmid: cmid, mode: mode, count: count});
                state.roundid = response.roundid;
                if (state.roundid) {
                    await sync();
                    state.count = state.view.slots.length;
                }
            }),
            refresh: () => exclusive(async() => {
                if (state.roundid) {
                    await sync();
                } else {
                    state.fault = false;
                }
            }),
            vote: (slot, index) => {
                if (!canVote(slot, index)) {
                    return Promise.resolve(false);
                }
                const roundid = state.roundid;
                const answerid = state.question.options[index].id;
                state.pending.add(slot);
                draw();
                const task = async() => {
                    try {
                        if (state.fault || state.roundid !== roundid || terminal(state.view.phase) ||
                                (state.view.phase === 'initial' && state.view.slots[slot].submitted)) {
                            return false;
                        }
                        const v = await call('vote', {...args(), slot, answerid,
                            expectedrevision: state.view.revision, requestkey: key()});
                        state.view = v;
                        if (v.status === 'stale') {
                            // Do not silently replay a choice after a change from another tab.
                            state.message = 'The round changed. Check the current choices and submit again if needed.';
                        } else {
                            state.message = '';
                        }
                        if (terminal(v.phase) || v.status === 'stale') {
                            await sync();
                        }
                        return v.status !== 'stale';
                    } catch (e) {
                        report();
                        return false;
                    } finally {
                        state.pending.delete(slot);
                        draw();
                    }
                };
                chain = chain.then(task);
                return chain;
            },
            advance: () => exclusive(async() => {
                if (state.fault || !state.view || !terminal(state.view.phase) || state.finished) {
                    return;
                }
                const response = await call('advance', args());
                if (response.finished) {
                    state.finished = true;
                    state.message = 'All eligible questions completed.';
                } else {
                    state.roundid = response.roundid;
                    state.view = null;
                    state.question = null;
                    await sync();
                }
            }),
            canVote
        };
    }

    /**
     * Manage cosmetic slot preferences without modifying identifiers or scores.
     * @param {Object} catalog Server appearance catalog.
     * @param {Storage|null} storage Optional preference storage.
     * @returns {Object} Appearance model.
     */
    function appearanceModel(catalog, storage) {
        const avatars = Array.isArray(catalog.avatars) ? catalog.avatars : [];
        const palettes = Array.isArray(catalog.palettes) ? catalog.palettes : [];
        if (typeof catalog.scope !== 'string' || !catalog.scope) {
            storage = null;
        }
        let profiles = [];
        let storageKey = '';
        const nickname = value => Array.from(typeof value === 'string' ? value : '')
            .slice(0, 50).join('');
        const valid = (list, id) => id === 0 || list.some(x => x.id === id);
        const defaults = count => Array.from({length: count}, (_, i) => ({nickname: '',
            avatar: avatars[i] ? avatars[i].id : 0, palette: palettes[i] ? palettes[i].id : 0}));
        const normalize = (saved, count) => {
            const base = defaults(count);
            const used = new Set();
            return base.map((p, i) => {
                const old = Array.isArray(saved) && saved[i] && typeof saved[i] === 'object' ? saved[i] : p;
                let avatar = valid(avatars, old.avatar) ? old.avatar : p.avatar;
                if (avatar && used.has(avatar)) {
                    avatar = (avatars.find(a => !used.has(a.id)) || {id: 0}).id;
                }
                if (avatar) {
                    used.add(avatar);
                }
                return {nickname: nickname(old.nickname), avatar,
                    palette: valid(palettes, old.palette) ? old.palette : p.palette};
            });
        };
        const save = () => {
            try {
                if (storage && storageKey) {
                    storage.setItem(storageKey, JSON.stringify(profiles));
                }
            } catch (e) {
                // Storage can be disabled. Appearance still works in memory.
            }
        };
        return {
            get profiles() {
                return profiles;
            },
            load(mode, count) {
                if (!['majority', 'unanimity'].includes(mode) || ![2, 3, 4].includes(count)) {
                    return false;
                }
                const key = 'mmogame.collaboration.appearance.v1:' + catalog.scope + ':' + mode + ':' + count;
                if (key === storageKey) {
                    return false;
                }
                storageKey = key;
                let saved = null;
                try {
                    saved = storage ? JSON.parse(storage.getItem(key)) : null;
                } catch (e) {
                    // Invalid or unavailable storage must not block gameplay.
                }
                profiles = normalize(saved, count);
                return true;
            },
            replace(saved) {
                if (!Array.isArray(saved) || saved.length !== profiles.length) {
                    return false;
                }
                profiles = normalize(saved, profiles.length);
                save();
                return true;
            },
            update(slot, field, value) {
                if (!Number.isInteger(slot) || !profiles[slot]) {
                    return false;
                }
                if (field === 'nickname') {
                    value = nickname(value);
                } else if (field === 'avatar') {
                    if (!valid(avatars, value) || (value && profiles.some((p, i) => i !== slot && p.avatar === value))) {
                        return false;
                    }
                } else if (field === 'palette') {
                    if (!valid(palettes, value)) {
                        return false;
                    }
                } else {
                    return false;
                }
                profiles[slot][field] = value;
                save();
                return true;
            },
            reset() {
                profiles = defaults(profiles.length);
                save();
            }
        };
    }

    /**
     * Persist profiles explicitly; server snapshots win on resume.
     * @param {number} cmid Course module ID.
     * @param {Function} call Server transport.
     * @param {Object} model Appearance model.
     * @param {Function} changed Render callback.
     * @param {Object} labels Localised profile messages.
     * @returns {Object} Profile session.
     */
    function profileSession(cmid, call, model, changed, labels) {
        const state = {busy: false, token: null, message: '', loaded: false};
        const valid = response => response && ['ok', 'conflict'].includes(response.status) &&
            typeof response.token === 'string' && /^[a-f0-9]{64}$/.test(response.token) &&
            Array.isArray(response.profiles) &&
            (response.profiles.length === 0 || response.profiles.length === model.profiles.length);
        const run = async(roundid, save) => {
            if (!roundid || state.busy || (save && !state.token)) {
                return false;
            }
            state.busy = true;
            state.message = '';
            changed(false);
            try {
                const args = {cmid, roundid};
                if (save) {
                    args.token = state.token;
                    args.profiles = model.profiles.map(p => ({nickname: p.nickname, avatar: p.avatar, palette: p.palette}));
                }
                const response = await call(save ? 'save_profiles' : 'profiles', args);
                if (!valid(response)) {
                    throw new Error('Invalid profile response');
                }
                if (response.status === 'conflict') {
                    state.token = null;
                    state.message = labels.conflict;
                    return false;
                }
                if (response.profiles.length) {
                    model.replace(response.profiles);
                }
                state.token = response.token;
                state.message = response.profiles.length ? labels.saved : labels.unsaved;
                changed(true);
                return true;
            } catch (e) {
                state.token = null;
                state.message = labels.failed;
                return false;
            } finally {
                state.busy = false;
                state.loaded = true;
                changed(false);
            }
        };
        return {state, load: roundid => run(roundid, false), save: roundid => run(roundid, true),
            dirty: () => {
                if (state.token) {
                    state.message = labels.unsaved;
                }
            }
        };
    }

    /**
     * Read large presentation data from the DOM instead of AMD arguments.
     * @param {HTMLElement} root Station root.
     * @param {Object|null} catalog Optional supplied catalog.
     * @returns {Object} Appearance catalog.
     */
    function readCatalog(root, catalog) {
        if (catalog !== null) {
            return catalog;
        }
        const raw = root.getAttribute('data-appearance');
        const parsed = raw === null ? {} : JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
            throw new Error('Invalid appearance catalog');
        }
        return parsed;
    }

    /**
     * Select the configured station transport without changing its credentials.
     * @param {Object} catalog Appearance catalog.
     * @param {number} cmid Course module ID.
     * @returns {Function} Server transport.
     */
    function selectTransport(catalog, cmid) {
        return catalog.guid ? guidTransport(catalog.guid, cmid, window.localStorage, window.fetch.bind(window)) : rpc;
    }

    /**
     * Initialise the collaborative station.
     * @param {number} cmid Course module ID.
     * @param {string} rootid Station root element ID.
     * @param {string} configuredMode Fixed decision rule if configured.
     * @param {Object|null} catalog Optional server appearance catalog.
     */
    function init(cmid, rootid, configuredMode = '', catalog = null) {
        const root = document.getElementById(rootid);
        if (!root) {
            return;
        }
        try {
            catalog = readCatalog(root, catalog);
        } catch (e) {
            root.textContent = 'Unable to load player appearance settings.';
            return;
        }
        const t = UI.translator(catalog.localization);
        let transport;
        try {
            transport = selectTransport(catalog, cmid);
        } catch (e) {
            root.textContent = t('GUID mode requires browser local storage. Enable it and reload.');
            return;
        }
        root.replaceChildren();
        root.classList.add('mmogame-collab-ui', 'mmogame-collab-voting');
        const el = (tag, text, parent, cls = '') => {
            const node = UI.element(tag, text, cls);
            parent.appendChild(node);
            return node;
        };
        const guidNotice = 'GUID mode: PIN-protected browser identity, no Moodle login. ' +
            'Keep browser storage; clearing it loses access to this station. Scores are not sent to Moodle grades.';
        const accountNotice = 'Shared-screen mode: local slots share one Moodle account. ' +
            'Scores are not sent to the Moodle gradebook.';
        root.append(UI.displayToolbar(root, t(catalog.guid ? guidNotice : accountNotice), t));
        const setup = el('div', '', root, 'mb-3 d-flex flex-wrap align-items-center gap-2');
        const mode = el('select', '', setup, 'form-select w-auto');
        mode.setAttribute('aria-label', t('Decision rule'));
        ['unanimity', 'majority'].forEach(value => {
            const option = el('option', value === 'unanimity' ? t('Unanimity') : t('Majority'), mode);
            option.value = value;
        });
        if (configuredMode) {
            mode.value = configuredMode;
        }
        const size = el('select', '', setup, 'form-select w-auto');
        size.setAttribute('aria-label', t('Number of players'));
        [2, 3, 4].forEach(value => {
            const option = el('option', value + t(' players'), size);
            option.value = value;
        });
        const button = (text, parent, action, cls = 'btn btn-secondary') => {
            const b = el('button', text, parent, cls);
            b.type = 'button';
            b.addEventListener('click', action);
            return b;
        };
        const start = button(t('Start / resume'), setup, () => c.start(mode.value, Number(size.value)), 'btn btn-primary');
        const refresh = button(t('Refresh round'), setup, () => c.refresh());
        const help = el('details', '', root, 'mmogame-voting-help mb-3');
        el('summary', t('Controls and privacy'), help);
        el('p', t('Player 1: number row 1–9. Player 2: NumPad 1–9 (Num Lock on). Players 1–4: click their own panel ' +
            'or use gamepads with browser indices 0–3 (first four face buttons). Gamepad buttons select options 1–4 only; ' +
            'release all face buttons before another answer. For more choices use the panel. Keep the game tab active. ' +
            'A single shared display hides submitted choices, not physical hand movements.'), help);
        const labels = Object.assign({customize: 'Customize players', nickname: 'Nickname', avatar: t('Avatar'),
            palette: t('Colour palette'), none: t('None'), localnotice: 'Appearance only; use nicknames, not real names.',
            reset: 'Reset appearance', player: 'Player', save: t('Save profiles'), reload: 'Reload saved profiles',
            servernotice: 'Save profiles to retain them across browser sessions. Use nicknames, not real names.',
            saved: t('Profiles saved.'), conflict: 'Another tab changed profiles. Reload first.',
            failed: 'Profile request failed. Reload to retry.', unsaved: 'Unsaved profile changes.'}, catalog.labels || {});
        let storage;
        try {
            storage = window.sessionStorage;
        } catch (e) {
            // Some browser privacy settings prohibit storage.
        }
        const appearances = appearanceModel(catalog, storage);
        const avatarList = catalog.avatars || [];
        const paletteList = catalog.palettes || [];
        const editor = el('details', '', root, 'border rounded p-3 mb-3 mmogame-voting-profiles');
        el('summary', labels.customize, editor, 'fw-semibold');
        const persistent = Boolean(configuredMode && catalog.persistent);
        el('p', persistent ? labels.servernotice : labels.localnotice, editor, 'small text-muted mt-2');
        const profileGrid = el('fieldset', '', editor, 'd-flex flex-wrap gap-3');
        const profileSessionState = persistent ? profileSession(cmid, transport, appearances, rebuild => {
            if (rebuild) {
                buildProfiles();
            }
            paint(c.state);
        }, labels) : null;
        let requestedProfiles = false;
        const resetAppearance = button(labels.reset, editor, () => {
            appearances.reset();
            if (profileSessionState) {
                profileSessionState.dirty();
            }
            buildProfiles();
            paint(c.state);
        }, 'btn btn-outline-secondary btn-sm mt-2');
        const saveProfiles = persistent ? button(labels.save, editor,
            () => profileSessionState.save(c.state.roundid), 'btn btn-primary btn-sm mt-2 ms-2') : null;
        const reloadProfiles = persistent ? button(labels.reload, editor,
            () => profileSessionState.load(c.state.roundid), 'btn btn-outline-secondary btn-sm mt-2 ms-2') : null;
        const profileStatus = persistent ? el('p', '', editor, 'small mt-2') : null;
        if (profileStatus) {
            profileStatus.setAttribute('role', 'status');
        }
        const swatches = UI.swatches;
        const addAvatar = UI.avatar;
        const buildProfiles = () => {
            profileGrid.replaceChildren();
            const selects = [];
            const updateAvatarOptions = () => {
                selects.forEach((select, i) => {
                    for (const option of select.options) {
                        const id = Number(option.value);
                        option.disabled = Boolean(id && appearances.profiles.some((p, j) => j !== i && p.avatar === id));
                    }
                });
            };
            appearances.profiles.forEach((profile, slot) => {
                const panel = el('section', '', profileGrid, 'border rounded p-3 flex-fill');
                panel.style.minWidth = '200px';
                el('h5', labels.player + ' ' + (slot + 1), panel);
                const field = (tag, label, name) => {
                    const l = el('label', label, panel, 'form-label mt-2');
                    const control = el(tag, '', panel, tag === 'select' ? 'form-select' : 'form-control');
                    control.id = rootid + '-profile-' + slot + '-' + name;
                    l.htmlFor = control.id;
                    return control;
                };
                const nick = field('input', labels.nickname, 'nickname');
                nick.type = 'text';
                nick.maxLength = 50;
                nick.autocomplete = 'off';
                nick.value = profile.nickname;
                nick.addEventListener('input', () => {
                    appearances.update(slot, 'nickname', nick.value);
                    if (profileSessionState) {
                        profileSessionState.dirty();
                    }
                    paint(c.state);
                });
                const makeSelect = (label, name, items, current) => {
                    const select = field('select', label, name);
                    el('option', labels.none, select).value = '0';
                    items.forEach(item => {
                        el('option', item.label, select).value = String(item.id);
                    });
                    select.value = String(current);
                    return select;
                };
                const av = makeSelect(labels.avatar, 'avatar', avatarList, profile.avatar);
                selects.push(av);
                const avPreview = el('div', '', panel, 'mt-2');
                const showAvatar = () => {
                    avPreview.replaceChildren();
                    addAvatar(avPreview, avatarList.find(a => a.id === profile.avatar), 56);
                };
                av.addEventListener('change', () => {
                    appearances.update(slot, 'avatar', Number(av.value));
                    if (profileSessionState) {
                        profileSessionState.dirty();
                    }
                    av.value = String(profile.avatar);
                    showAvatar();
                    updateAvatarOptions();
                    paint(c.state);
                });
                showAvatar();
                const pal = makeSelect(labels.palette, 'palette', paletteList, profile.palette);
                const palPreview = el('div', '', panel, 'mt-2');
                const showPalette = () => {
                    palPreview.replaceChildren();
                    swatches(palPreview, paletteList.find(p => p.id === profile.palette));
                };
                pal.addEventListener('change', () => {
                    appearances.update(slot, 'palette', Number(pal.value));
                    if (profileSessionState) {
                        profileSessionState.dirty();
                    }
                    showPalette();
                    paint(c.state);
                });
                showPalette();
            });
            updateAvatarOptions();
        };
        const loadProfiles = (modeValue, count) => {
            if (appearances.load(modeValue, count)) {
                buildProfiles();
            }
        };
        mode.addEventListener('change', () => {
            if (!c.state.roundid) {
                loadProfiles(mode.value, Number(size.value));
            }
        });
        size.addEventListener('change', () => {
            if (!c.state.roundid) {
                loadProfiles(mode.value, Number(size.value));
            }
        });
        const devices = el('p', '', root, 'small text-muted');
        const notice = el('p', '', root, 'alert alert-info');
        notice.setAttribute('role', 'status');
        const question = el('h3', '', root, 'mmogame-voting-question');
        question.style.whiteSpace = 'pre-wrap';
        const panels = el('div', '', root);
        UI.grid(panels);
        const summary = el('p', '', root, 'mt-3 mmogame-voting-group-score');
        const next = button(t('Next question'), root, () => c.advance(), 'btn btn-primary mmogame-voting-next');
        const paintSetup = s => {
            start.disabled = s.busy || s.pending.size > 0;
            mode.disabled = Boolean(configuredMode) || start.disabled;
            size.disabled = start.disabled || Boolean(configuredMode && s.roundid);
            if (configuredMode && s.roundid && s.count) {
                size.value = String(s.count);
            }
            if (configuredMode && s.roundid) {
                start.hidden = true;
            } else {
                start.hidden = false;
            }
            refresh.disabled = start.disabled || !s.roundid;
            const profileCount = s.roundid && s.count ? s.count : Number(size.value);
            const profileMode = s.roundid ? s.mode : mode.value;
            loadProfiles(profileMode, profileCount);
            editor.hidden = (persistent || s.busy) && !s.roundid;
            resetAppearance.disabled = s.busy || s.pending.size > 0;
            return profileCount;
        };
        const paintProfiles = s => {
            if (profileSessionState) {
                const ps = profileSessionState.state;
                const blocked = s.busy || s.pending.size > 0 || ps.busy || !s.roundid || !s.view;
                profileGrid.disabled = blocked || !ps.token;
                resetAppearance.disabled = profileGrid.disabled;
                saveProfiles.disabled = blocked || !ps.token;
                reloadProfiles.disabled = blocked;
                profileStatus.textContent = ps.message;
                if (s.roundid && s.view && !s.busy && !requestedProfiles) {
                    requestedProfiles = true;
                    // Do not recurse into paint before the first render completes.
                    Promise.resolve().then(() => profileSessionState.load(s.roundid)).catch(() => {
                        profileSessionState.state.message = labels.failed;
                        profileStatus.textContent = labels.failed;
                    });
                }
            }
        };
        const phaseNotice = s => {
            const message = t(s.message);
            if (message) {
                return message;
            }
            if (s.busy) {
                return t('Loading…');
            }
            if (!s.view) {
                return configuredMode ? t('Select group size and start.') : t('Select rule and group size.');
            }
            const phases = {initial: t('Submit initial answers independently.'), discussion: t('Discuss and revise your answers.'),
                agreed: t('Collective answer accepted.'), closed: t('Round ended without agreement.')};
            return t.enumLabel('mode', s.mode) + ' / ' + s.count + t(' players / round ') + s.roundid + ': ' +
                (phases[s.view.phase] || s.view.phase);
        };
        const paintScores = (s, slot, box) => {
            if (s.question.graded) {
                const score = s.question.slotscores.find(x => x.slot === slot.slot);
                if (score) {
                    el('p', t('Initial: ') + score.initialcorrect + t(' / Final: ') + score.finalcorrect,
                        box, 'mmogame-voting-item-score');
                    if (score.initialfeedback) {
                        el('p', t('Initial: ') + score.initialfeedback, box, 'alert alert-info text-break');
                    }
                    if (score.currentfeedback && score.currentfeedback !== score.initialfeedback) {
                        el('p', t('Final: ') + score.currentfeedback, box, 'alert alert-info text-break');
                    }
                }
            }
            if (s.question.progress) {
                const total = s.question.progress.slots.find(x => x.slot === slot.slot);
                if (total) {
                    el('p', t('Total initial: ') + total.initialcorrect + ' / ' + s.question.progress.agreed +
                        t(' — Total final: ') + total.finalcorrect + ' / ' + s.question.progress.agreed,
                        box, 'mmogame-voting-total-score');
                }
            }
        };
        const paintSlot = (s, slot) => {
            const box = el('section', '', panels, 'border rounded p-3');
            box.dataset.mmogameMultiSeat = String(slot.slot);
            const profile = appearances.profiles[slot.slot] || {nickname: '', avatar: 0, palette: 0};
            const head = el('div', '', box, 'd-flex align-items-center gap-2 mb-2 mmogame-voting-player-head');
            addAvatar(head, avatarList.find(a => a.id === profile.avatar), 88);
            const heading = el('h4', labels.player + ' ' + (slot.slot + 1), head, 'mb-0 text-break');
            if (profile.nickname.trim()) {
                el('span', ' — ' + profile.nickname.trim(), heading);
            }
            const palette = paletteList.find(p => p.id === profile.palette);
            UI.gamePanel(box, palette);
            swatches(box, palette);
            const visible = s.view.choicesvisible;
            const submitted = slot.submitted ? 'submitted' : 'waiting';
            const status = s.pending.has(slot.slot) ? 'pending' : submitted;
            const statusLabels = {pending: 'Submitting…', submitted: 'Submitted', waiting: 'Waiting'};
            const indicator = el('p', t(statusLabels[status]), box, 'mmogame-voting-status');
            indicator.dataset.status = status;
            const answers = el('div', '', box, 'mmogame-voting-answers');
            s.question.options.forEach((opt, index) => {
                const selected = visible && slot.answerid === opt.id;
                const correct = s.question.graded && s.question.correctanswerid === opt.id;
                const b = button((index + 1) + '. ' + opt.text + (selected ? t(' [selected]') : '') +
                    (correct ? t(' [correct]') : ''), answers, () => c.vote(slot.slot, index),
                    'btn w-100 text-start mb-2 ' + (selected ? 'btn-primary' : 'btn-outline-secondary'));
                UI.answer(b);
                b.dataset.mmogameMultiOption = String(index + 1);
                // Visual state uses only the same server-authorised flags as the text label.
                b.classList.toggle('mmogame-voting-selected', selected);
                b.classList.toggle('mmogame-voting-correct', correct);
                b.disabled = !c.canVote(slot.slot, index);
                // Only expose selection after the server's all-initial-votes barrier.
                if (visible) {
                    b.setAttribute('aria-pressed', String(selected));
                }
            });
            paintScores(s, slot, box);
        };
        const paint = s => {
            const profileCount = paintSetup(s);
            paintProfiles(s);
            notice.textContent = phaseNotice(s);
            question.textContent = s.question ? s.question.text : '';
            question.hidden = !s.question;
            summary.hidden = !s.question;
            panels.replaceChildren();
            panels.dataset.players = String(s.count || profileCount);
            summary.textContent = '';
            next.hidden = !s.view || !terminal(s.view.phase) || s.finished;
            next.disabled = start.disabled || s.fault;
            if (!s.view || !s.question) {
                return;
            }
            s.view.slots.forEach(slot => paintSlot(s, slot));
            if (s.question.graded) {
                const choice = s.question.options.find(x => x.id === s.view.resultanswerid);
                summary.textContent = t('Collective answer: ') + (choice ? choice.text : '') +
                    t(' — Group score: ') + s.question.groupscore + ' / 1';
            }
            if (s.question.progress) {
                const p = s.question.progress;
                el('span', t(' — Total group: ') + p.groupcorrect + ' / ' + p.agreed +
                    t(' — Unresolved: ') + p.unresolved, summary);
            }
        };
        const c = controller(cmid, transport, paint);
        paint(c.state);
        if (configuredMode) {
            // Server looks up the current station; no local storage and no creation on page load.
            c.start(configuredMode, 0);
        }
        UI.bindControls(root, 4, (slot, index) => {
            if (!c.canVote(slot, index)) {
                return false;
            }
            c.vote(slot, index);
            return true;
        }, slots => {
            devices.textContent = UI.gamepadStatus(slots, t);
        });
    }
    return {init, controller, appearanceModel, profileSession, guidTransport};
});
