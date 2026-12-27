// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
/**
 * Presentation and local input routing for shared-screen collaborative games.
 * No transport, game rules, storage, answer state or identity management.
 * @module mod_mmogame/collaboration_ui
 */
define([], function() {
    'use strict';

    const validColor = color => typeof color === 'string' && /^#[0-9a-f]{6}$/i.test(color);
    const colors = palette => palette && Array.isArray(palette.colors) ? palette.colors.filter(validColor) : [];

    /**
     * Build a station-local translator for known UI labels.
     * @param {Object} localization Localised messages and enumeration labels.
     * @returns {Function} Translator with enumeration lookup.
     */
    function translator(localization = {}) {
        const messages = localization && localization.messages || {};
        const enums = localization && localization.enums || {};
        const lookup = (table, key, fallback) => Object.prototype.hasOwnProperty.call(table, key) &&
            typeof table[key] === 'string' ? table[key] : fallback;
        const t = english => lookup(messages, english, english);
        t.enumLabel = (type, value) => lookup(enums, type + '_' + value, value);
        return t;
    }

    /**
     * Create a text-safe DOM element.
     * @param {string} tag HTML tag.
     * @param {string|undefined} text Optional text content.
     * @param {string} cls CSS classes.
     * @returns {HTMLElement} New element.
     */
    function element(tag, text, cls = '') {
        const node = document.createElement(tag);
        if (text !== undefined) {
            node.textContent = text;
        }
        if (cls) {
            node.className = cls;
        }
        return node;
    }

    /**
     * Append a bundled avatar image.
     * @param {HTMLElement} parent Image container.
     * @param {Object} item Server avatar descriptor.
     * @param {number} size Image dimensions in pixels.
     * @returns {HTMLElement|null} Appended image, or null if unavailable.
     */
    function avatar(parent, item, size = 56) {
        if (!item || typeof item.url !== 'string' || !item.url) {
            return null;
        }
        // URLs originate from the server's bundled-avatar catalog, not player nicknames.
        const image = element('img', undefined, 'mmogame-collab-avatar');
        image.src = item.url;
        image.alt = typeof item.label === 'string' ? item.label : '';
        image.width = size;
        image.height = size;
        // Preserve image sizing if the theme stylesheet is not yet cached.
        image.style.objectFit = 'contain';
        image.style.flexShrink = '0';
        parent.appendChild(image);
        return image;
    }

    /**
     * Append the validated colours of a palette.
     * @param {HTMLElement} parent Palette container.
     * @param {Object} palette Palette descriptor.
     * @returns {HTMLElement|null} Swatch strip, or null for an empty palette.
     */
    function swatches(parent, palette) {
        const entries = colors(palette);
        if (!entries.length) {
            return null;
        }
        const strip = element('div', undefined, 'mmogame-collab-swatches d-flex rounded overflow-hidden mb-2');
        strip.setAttribute('role', 'img');
        strip.setAttribute('aria-label', typeof palette.label === 'string' && palette.label ? palette.label : entries.join(', '));
        for (const color of entries) {
            const swatch = element('span', undefined);
            swatch.style.backgroundColor = color;
            swatch.style.flex = '1';
            swatch.style.height = '8px';
            strip.appendChild(swatch);
        }
        parent.appendChild(strip);
        return strip;
    }

    /**
     * Apply the player panel accent.
     * @param {HTMLElement} node Player panel.
     * @param {Object} palette Palette descriptor.
     * @returns {HTMLElement} Decorated panel.
     */
    function panel(node, palette) {
        node.classList.add('mmogame-collab-panel');
        const entries = colors(palette);
        if (entries.length) {
            // Same ordered palette as QuizSplit; use first colour as identity accent only.
            node.style.setProperty('--mmogame-collab-accent', entries[0]);
        } else {
            node.style.removeProperty('--mmogame-collab-accent');
        }
        return node;
    }

    /**
     * Apply the QuizSplit background and definition colours with contrasting text.
     * @param {HTMLElement} node Player panel.
     * @param {Object} palette Palette descriptor.
     * @returns {HTMLElement} Decorated game panel.
     */
    function gamePanel(node, palette) {
        panel(node, palette);
        const entries = colors(palette);
        const background = entries[0] || '#e7edf5';
        const secondary = entries[1] || '#ffffff';
        const contrast = hex => {
            const channels = hex.slice(1).match(/../g).map(c => parseInt(c, 16) / 255);
            const linear = channels.map(c => c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
            const luminance = 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
            // Pick the larger WCAG contrast ratio against black or white.
            return luminance > Math.sqrt(0.0525) - 0.05 ? '#000000' : '#ffffff';
        };
        node.classList.add('mmogame-collab-game-panel');
        Object.entries({background, foreground: contrast(background), secondary,
            'secondary-text': contrast(secondary)}).forEach(([key, value]) => {
            node.style.setProperty('--mmogame-game-' + key, value);
        });
        return node;
    }

    /**
     * Mark the shared player grid.
     * @param {HTMLElement} node Grid container.
     * @returns {HTMLElement} Decorated grid.
     */
    function grid(node) {
        node.classList.add('mmogame-collab-grid');
        return node;
    }

    /**
     * Mark an answer control without changing answer state.
     * @param {HTMLElement} node Answer control.
     * @returns {HTMLElement} Decorated answer.
     */
    function answer(node) {
        // Never set correctness, selection or disabled state here; the controller owns them.
        node.classList.add('mmogame-collab-answer');
        return node;
    }

    /**
     * Native fullscreen for the station only. No game state, storage or transport changes.
     * The same toolbar node can be reattached on every controller redraw.
     * @param {HTMLElement} root Station root
     * @param {string} notice Safety/experimental notice shown inside fullscreen
     * @param {Function} t Station translator
     * @returns {HTMLElement} Display toolbar
     */
    function displayToolbar(root, notice = '', t = translator()) {
        const doc = root.ownerDocument;
        const toolbar = element('div', undefined, 'mmogame-collab-display-toolbar');
        const toggle = element('button', t('Full screen'), 'btn btn-outline-secondary mmogame-collab-fullscreen');
        toggle.type = 'button';
        const message = element('span', '', 'mmogame-collab-display-message');
        message.setAttribute('aria-live', 'polite');
        toolbar.append(toggle, message);
        if (notice) {
            toolbar.append(element('p', notice, 'mmogame-collab-fullscreen-notice'));
        }
        let pending = false;
        const available = () => doc.fullscreenEnabled && typeof root.requestFullscreen === 'function' &&
            typeof doc.exitFullscreen === 'function';
        const sync = () => {
            toggle.textContent = doc.fullscreenElement === root ? t('Exit full screen') : t('Full screen');
            toggle.disabled = pending || !available();
        };
        // Fullscreen change events on this element include exit by Escape or the browser UI.
        root.addEventListener('fullscreenchange', () => {
            message.textContent = '';
            sync();
        });
        toggle.addEventListener('click', async() => {
            if (pending || !available() || !root.isConnected) {
                return;
            }
            pending = true;
            message.textContent = '';
            sync();
            try {
                if (doc.fullscreenElement === root) {
                    await doc.exitFullscreen();
                } else if (doc.fullscreenElement) {
                    message.textContent = t('Exit the other full-screen view first.');
                } else {
                    await root.requestFullscreen();
                }
            } catch (e) {
                message.textContent = t('Full screen could not be changed. Continue in the normal view.');
            } finally {
                pending = false;
                sync();
            }
        });
        if (!available()) {
            message.textContent = t('Full screen is unavailable in this browser.');
        }
        sync();
        return toolbar;
    }

    const bindings = new WeakMap();

    /**
     * Local input adapter shared by voting and ArgueGraph. The caller decides whether
     * a slot/option is eligible. Never infer identity from gamepad IDs or transmit them.
     * Browser indices are fixed slots; disconnecting one must not shift the others.
     * The first sample, reconnect, focus change and held buttons never cast a vote.
     * @param {HTMLElement} root Station root
     * @param {number} count Maximum supported local slots
     * @param {function(number, number): boolean} submit Submit if permitted
     * @param {function(number[]): void} report Connected zero-based slots
     * @returns {function(): void} Dispose listeners and polling
     */
    function bindControls(root, count, submit, report) {
        if (bindings.has(root)) {
            bindings.get(root)();
        }
        const doc = root.ownerDocument;
        const win = doc.defaultView;
        const previous = new Map();
        let seen = null;
        let frame = 0;
        let disposed = false;
        const editing = node => Boolean(node && (node.isContentEditable ||
            (node.closest && node.closest('input, select, textarea, [role="textbox"]'))));
        const active = () => !doc.hidden && doc.hasFocus() && !editing(doc.activeElement);
        const reset = () => previous.clear();
        const unplug = event => {
            if (event.gamepad) {
                previous.delete(event.gamepad.index);
            }
        };
        const keydown = event => {
            if (!root.isConnected || event.defaultPrevented || !active() || editing(event.target) ||
                    event.repeat || event.isComposing || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey ||
                    !/^[1-9]$/.test(event.key)) {
                return;
            }
            let slot = -1;
            if (event.location === 0) {
                slot = 0;
            } else if (event.location === 3) {
                slot = 1;
            }
            if (slot >= 0 && slot < count && submit(slot, Number(event.key) - 1)) {
                event.preventDefault();
            }
        };
        const samplePads = (pads, enabled) => {
            const present = new Set();
            for (const pad of pads) {
                if (!pad || pad.connected === false || !Number.isInteger(pad.index) ||
                        pad.index < 0 || pad.index >= count || present.has(pad.index)) {
                    continue;
                }
                present.add(pad.index);
                const buttons = pad.buttons || [];
                const current = [0, 1, 2, 3].map(i => Boolean(buttons[i] && buttons[i].pressed));
                const old = previous.get(pad.index);
                const same = old && old.id === pad.id && old.mapping === pad.mapping;
                // Require a neutral sample before accepting another press. Chords are ambiguous.
                const armed = same && old.armed && enabled;
                const pressed = current.filter(Boolean).length;
                if (armed && pressed === 1) {
                    submit(pad.index, current.indexOf(true));
                }
                previous.set(pad.index, {id: pad.id, mapping: pad.mapping,
                    armed: enabled && pressed === 0});
            }
            for (const index of previous.keys()) {
                if (!present.has(index)) {
                    previous.delete(index);
                }
            }
            return present;
        };
        const poll = () => {
            if (disposed || !root.isConnected) {
                dispose();
                return;
            }
            let pads = [];
            try {
                if (typeof win.navigator.getGamepads === 'function') {
                    pads = Array.from(win.navigator.getGamepads() || []);
                }
            } catch (e) {
                // Permission policy / unsupported hardware must not disable keyboard input.
            }
            const present = samplePads(pads, active());
            const connected = Array.from(present).sort((a, b) => a - b);
            const signature = connected.join(',');
            if (seen !== signature) {
                seen = signature;
                report(connected);
            }
            frame = win.requestAnimationFrame(poll);
        };
        /**
         * Remove listeners and cancel this station's polling.
         */
        function dispose() {
            if (disposed) {
                return;
            }
            disposed = true;
            win.cancelAnimationFrame(frame);
            doc.removeEventListener('keydown', keydown);
            doc.removeEventListener('visibilitychange', reset);
            win.removeEventListener('blur', reset);
            win.removeEventListener('focus', reset);
            win.removeEventListener('gamepaddisconnected', unplug);
            win.removeEventListener('gamepadconnected', unplug);
            previous.clear();
            bindings.delete(root);
        }
        bindings.set(root, dispose);
        doc.addEventListener('keydown', keydown);
        doc.addEventListener('visibilitychange', reset);
        win.addEventListener('blur', reset);
        win.addEventListener('focus', reset);
        win.addEventListener('gamepaddisconnected', unplug);
        win.addEventListener('gamepadconnected', unplug);
        frame = win.requestAnimationFrame(poll);
        return dispose;
    }

    /**
     * Describe the connected local slots.
     * @param {number[]} slots Connected zero-based slots.
     * @param {Function} t Station translator.
     * @returns {string} Display text.
     */
    function gamepadStatus(slots, t = translator()) {
        return slots.length ? t('Connected gamepad slots: ') + slots.map(i => i + 1).join(', ') : t('No gamepads detected.');
    }

    return {translator, element, avatar, swatches, panel, gamePanel, grid, answer, bindControls, gamepadStatus, displayToolbar};
});
