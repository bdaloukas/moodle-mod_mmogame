// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
/**
 * Optional independent local input for existing split-screen seats.
 *
 * The Windows companion sends only local, session-scoped device events through
 * the manually activated browser extension. This module never sends device data
 * to Moodle and never changes the authenticated station or scoring protocol.
 *
 * @module mod_mmogame/multiinput
 */
define([], function() {
    'use strict';

    const seatSelector = '[data-mmogame-multi-seat]';
    const palette = ['#1764df', '#c24a06', '#00805a', '#8a36bb', '#ac153e', '#007a8b', '#795000', '#4b536b', '#a63283'];
    const downEvents = ['pointerdown', 'pointerup', 'pointermove', 'mousedown', 'mouseup', 'mousemove',
        'click', 'dblclick', 'auxclick', 'contextmenu', 'wheel'];

    /**
     * Resolve only a complete contiguous set of individually owned seats.
     * Duplicate markers, shared surfaces and missing positions fail closed.
     * @param {Document} doc Page.
     * @returns {HTMLElement[]} Seat panels, in participant order.
     */
    function panels(doc) {
        const nodes = Array.from(doc.querySelectorAll(seatSelector));
        if (nodes.length < 2 || nodes.length > 9) {
            return [];
        }
        const ordered = [];
        for (const node of nodes) {
            const index = Number(node.dataset.mmogameMultiSeat);
            if (!Number.isInteger(index) || index < 0 || index >= nodes.length || ordered[index] ||
                    node.parentElement.closest(seatSelector)) {
                return [];
            }
            ordered[index] = node;
        }
        return ordered;
    }

    /**
     * Visible intersection of one seat with the viewport.
     * @param {HTMLElement} panel Seat.
     * @returns {Object|null} Bounds.
     */
    function bounds(panel) {
        const rect = panel.getBoundingClientRect();
        const left = Math.max(0, rect.left);
        const top = Math.max(0, rect.top);
        const right = Math.min(window.innerWidth, rect.right) - 1;
        const bottom = Math.min(window.innerHeight, rect.bottom) - 1;
        return right - left > 12 && bottom - top > 12 ? {left, top, right, bottom} : null;
    }

    /**
     * Launch the browser-side adapter. The ordinary controls work unchanged
     * until the extension is explicitly activated by the user.
     * @param {string[]|Object} labels Preloaded Moodle string identifiers, or a legacy label map.
     * @param {Object} config Bundled download URL and version.
     */
    function init(labels, config = {}) {
        const doc = document;
        if (Array.isArray(labels)) {
            labels = Object.fromEntries(labels.map(label => [label, M.util.get_string('multiinput_' + label, 'mod_mmogame')]));
        }
        if (doc.documentElement.dataset.mmogameMultiInput) {
            return;
        }
        doc.documentElement.dataset.mmogameMultiInput = '1';
        let phase = 'idle';
        let bridge = false;
        let download;
        try {
            const url = new URL(config.downloadurl, window.location.href);
            if (url.origin === window.location.origin &&
                    /\/mod\/mmogame\/assets\/multiinput\/mmoGame_MultiInput_Windows_[0-9.]+\.zip$/.test(url.pathname)) {
                download = url.href;
            }
        } catch (e) {
            // The previous plugin version did not supply a download URL.
        }
        const validVersion = value => typeof value === 'string' && /^\d{1,5}\.\d{1,5}\.\d{1,5}$/.test(value);
        const recommended = validVersion(config.version) ? config.version : '';
        const versionNumber = value => value.split('.').reduce((result, part) => result * 100000 + Number(part), 0);
        let extensionVersion = '';
        let nativeVersion = '';
        let compatibilityState = 'notactivated';
        let compatibility;
        let buttons;
        let mode = 'both';
        let touchpadChoice;
        let touchpadLabel;
        let touchpadCapture = false;
        let pendingRestore = null;
        const touchpadIndex = 32;
        const touchpadSupported = () => validVersion(extensionVersion) && validVersion(nativeVersion) &&
            versionNumber(extensionVersion) >= versionNumber('1.3.0') &&
            versionNumber(nativeVersion) >= versionNumber('1.3.0');
        const restoreSupported = () => validVersion(extensionVersion) && validVersion(nativeVersion) &&
            versionNumber(extensionVersion) >= versionNumber('1.4.0') &&
            versionNumber(nativeVersion) >= versionNumber('1.4.0');
        const stableToken = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
        let count = 0;
        let nativeReady = false;
        let timer = 0;
        let frame = 0;
        let ui;
        let message;
        let diagnostic;
        let choose;
        let start;
        let loadLast;
        let cursors = [];
        let expected = [];
        let keys = [];
        let focus = [];
        const mice = new Map();
        const keyboards = new Map();
        const mouseTokens = new Map();
        const keyboardTokens = new Map();
        const memoryAssignments = new Map();
        const failedWrites = new Set();
        const basePath = window.location.pathname.slice(0, Math.max(0, window.location.pathname.lastIndexOf('/mod/mmogame/')));
        const assignmentKey = seats => 'mod_mmogame.multiinput.assignment.v1:' + basePath + ':' + seats;
        const text = (name, n) => String(labels[name] || name).replace('{n}', String(n || ''));
        const control = payload => doc.dispatchEvent(new CustomEvent('mmogame-multi-control', {
            detail: JSON.stringify(payload)
        }));
        const enabled = () => phase !== 'idle';
        const assigned = () => phase === 'active' && !doc.hidden && doc.hasFocus() &&
            doc.pointerLockElement === doc.documentElement;

        /**
         * A pointer cannot enter a peer's panel or dispatch into global controls.
         * @param {number} seat Participant.
         * @param {number} x Horizontal position.
         * @param {number} y Vertical position.
         * @returns {HTMLElement|null} Contained hit.
         */
        function hit(seat, x, y) {
            const node = doc.elementFromPoint(x, y);
            const panel = panels(doc)[seat];
            return panel && node && node.closest(seatSelector) === panel ? node : null;
        }

        /** Remove transient visual and device state; no server action. */
        function clear() {
            for (const cursor of cursors) {
                cursor.node.remove();
            }
            for (const node of focus) {
                node?.classList.remove('mmogame-multi-focus');
            }
            cursors = [];
            focus = [];
            mice.clear();
            keyboards.clear();
            mouseTokens.clear();
            keyboardTokens.clear();
            expected = [];
            keys = [];
        }

        /**
         * Release capture on loss of focus, unlock, device removal or user exit.
         * @param {string} reason Localized reason.
         */
        function stop(reason = 'stopped') {
            if (!enabled()) {
                return;
            }
            // Retain the last aggregate report after an incomplete mouse assignment,
            // so the user can read/copy it after Esc has released pointer lock.
            const incompleteMouseAssignment = phase === 'assigning' && expected.length > 0;
            phase = 'idle';
            nativeReady = false;
            touchpadCapture = false;
            pendingRestore = null;
            clearTimeout(timer);
            cancelAnimationFrame(frame);
            control({type: 'stop'});
            if (doc.pointerLockElement === doc.documentElement) {
                doc.exitPointerLock();
            }
            clear();
            if (ui) {
                ui.classList.remove('mmogame-multi-active');
                start.disabled = false;
                loadLast.disabled = false;
                choose.disabled = false;
                updateTouchpad();
                message.textContent = text(reason);
                diagnostic.hidden = !incompleteMouseAssignment;
            }
        }

        /**
         * Display status without covering or intercepting current player controls.
         * @param {string} name Message key.
         * @param {number} n Player number.
         */
        function say(name, n) {
            message.textContent = text(name, n);
        }

        /** Keep an independent colored pointer inside each visible seat. */
        function paint() {
            if (!enabled()) {
                return;
            }
            const list = panels(doc);
            if (list.length !== count) {
                stop('needseats');
                return;
            }
            for (let i = 0; i < count; i++) {
                const b = bounds(list[i]);
                if (!b) {
                    stop('visible');
                    return;
                }
                const c = cursors[i];
                if (c) {
                    if (c.x === null) {
                        c.x = (b.left + b.right) / 2;
                        c.y = (b.top + b.bottom) / 2;
                    }
                    c.x = Math.min(b.right, Math.max(b.left, c.x));
                    c.y = Math.min(b.bottom, Math.max(b.top, c.y));
                    c.node.style.transform = 'translate(' + c.x + 'px, ' + c.y + 'px)';
                }
            }
            frame = requestAnimationFrame(paint);
        }

        /**
         * Validate only complete, unambiguous records with exactly the current seat count.
         * @param {Object} record Saved assignment.
         * @param {number} seats Number of visible seats.
         * @returns {boolean} Whether the record is usable.
         */
        function validAssignment(record, seats) {
            if (!record || record.schema !== 1 || record.count !== seats ||
                    !['both', 'mice', 'keyboards'].includes(record.mode) || typeof record.touchpad !== 'boolean' ||
                    (record.mode === 'keyboards' && record.touchpad)) {
                return false;
            }
            const validList = (values, size) => Array.isArray(values) && values.length === size &&
                values.every(stableToken) && new Set(values).size === size;
            return validList(record.mice, record.mode === 'keyboards' ? 0 : seats) &&
                validList(record.keys, record.mode === 'mice' ? 0 : seats);
        }

        /**
         * Read the last assignment for this Moodle installation and seat count.
         * @param {number} seats Number of seats.
         * @returns {Object|null} Local record, with no user or activity data.
         */
        function readAssignment(seats) {
            const buffered = memoryAssignments.get(seats);
            if (failedWrites.has(seats) && validAssignment(buffered, seats)) {
                return buffered;
            }
            try {
                const record = JSON.parse(window.localStorage.getItem(assignmentKey(seats)));
                if (validAssignment(record, seats)) {
                    return record;
                }
            } catch (e) {
                // Storage may be blocked; the in-page copy still allows reuse after Esc.
            }
            const record = memoryAssignments.get(seats);
            return validAssignment(record, seats) ? record : null;
        }

        /**
         * Save only a completed calibration; an incomplete one never overwrites it.
         * @returns {boolean} Whether the complete mapping can be reused.
         */
        function saveAssignment() {
            if (!restoreSupported()) {
                return false;
            }
            const record = {
                schema: 1,
                count,
                mode,
                touchpad: touchpadCapture,
                mice: mode === 'keyboards' ? [] : Array.from({length: count}, (_, i) => mouseTokens.get(i)),
                keys: mode === 'mice' ? [] : Array.from({length: count}, (_, i) => keyboardTokens.get(i))
            };
            if (!validAssignment(record, count)) {
                return false;
            }
            memoryAssignments.set(count, record);
            try {
                window.localStorage.setItem(assignmentKey(count), JSON.stringify(record));
                failedWrites.delete(count);
            } catch (e) {
                failedWrites.add(count);
                // Keep the in-page record; nothing is sent to Moodle.
            }
            return true;
        }

        /**
         * Resolve saved pseudonyms against the currently connected native inventory.
         * Never reuse ephemeral device numbers from a previous native process.
         * @param {Object} record Validated saved record.
         * @param {Object[]} inventory Current native sources.
         * @returns {boolean} Whether every required source matched uniquely.
         */
        function restoreAssignment(record, inventory) {
            if (!Array.isArray(inventory) || inventory.length > 65) {
                return false;
            }
            const matches = [];
            for (const [kind, tokens] of [['mouse', record.mice], ['keyboard', record.keys]]) {
                for (let seat = 0; seat < tokens.length; seat++) {
                    const token = tokens[seat];
                    const found = inventory.filter(item => item && item.kind === kind && item.token === token);
                    if (found.length !== 1) {
                        return false;
                    }
                    const device = found[0].device;
                    if (!Number.isInteger(device) || device < 0 ||
                            device > (kind === 'mouse' && record.touchpad ? touchpadIndex : 31) ||
                            inventory.filter(item => item && item.kind === kind && item.device === device).length !== 1 ||
                            matches.some(item => item.kind === kind && item.device === device)) {
                        return false;
                    }
                    matches.push({kind, device, seat, token});
                }
            }
            for (const item of matches) {
                if (item.kind === 'mouse') {
                    mice.set(item.device, item.seat);
                    mouseTokens.set(item.seat, item.token);
                    cursors[item.seat].node.hidden = false;
                } else {
                    keyboards.set(item.device, item.seat);
                    keyboardTokens.set(item.seat, item.token);
                }
            }
            expected = [];
            keys = [];
            pendingRestore = null;
            diagnostic.hidden = true;
            phase = 'active';
            say('restored');
            return true;
        }

        /** Advance calibration. Assignment events themselves never activate controls. */
        function nextAssignment() {
            diagnostic.hidden = !expected.length;
            if (expected.length) {
                say('mouseassign', expected[0] + 1);
            } else if (keys.length) {
                say('keyassign', keys[0] + 1);
            } else {
                phase = 'active';
                say('active');
                if (restoreSupported()) {
                    message.textContent += ' ' + text(saveAssignment() ? 'saved' : 'saveunavailable');
                }
            }
        }

        /**
         * Deliver an allowed game key directly to its own panel. Numeric
         * answers and continue buttons reuse the same existing click handlers.
         * @param {number} seat Participant.
         * @param {Object} data Validated native event.
         */
        function keyboard(seat, data) {
            const panel = panels(doc)[seat];
            if (!panel) {
                return;
            }
            const option = /^[1-9]$/.test(data.key) ?
                panel.querySelector('[data-mmogame-multi-option="' + data.key + '"]') : null;
            const enter = data.key === 'Enter' && panel.querySelector('[data-mmogame-multi-enter]');
            if (option || enter) {
                const target = option || enter;
                if (!target.disabled && !target.classList.contains('disabled') && target.getClientRects().length) {
                    target.click();
                }
                return;
            }
            // Existing per-game keyboard commands: the explicit seat bypasses the legacy
            // top-row/numpad/shift heuristic. Never dispatch a document-wide key event.
            const event = new KeyboardEvent('mmogame-multi-key', {
                key: data.key, code: data.code, location: data.code.startsWith('Numpad') ? 3 : 0,
                cancelable: true, bubbles: false
            });
            if (!panel.dispatchEvent(event)) {
                return;
            }
            focusKeyboard(seat, panel, data);
        }

        /**
         * Navigate focus only within the assigned panel.
         * @param {number} seat Participant.
         * @param {HTMLElement} panel Assigned panel.
         * @param {Object} data Validated native event.
         */
        function focusKeyboard(seat, panel, data) {
            // A virtual focus fallback is local to the panel, not the browser's global focus.
            const controls = Array.from(panel.querySelectorAll(
                'button:not([disabled]), [role="button"], [data-mmogame-multi-option]'))
                .filter(node => node.closest(seatSelector) === panel && !node.classList.contains('disabled') &&
                    node.getClientRects().length && getComputedStyle(node).visibility !== 'hidden');
            if (!controls.length) {
                return;
            }
            const pos = controls.indexOf(focus[seat]);
            const forward = ['Tab', 'ArrowRight', 'ArrowDown'].includes(data.key);
            const back = ['ArrowLeft', 'ArrowUp'].includes(data.key);
            if (forward || back) {
                focus[seat]?.classList.remove('mmogame-multi-focus');
                let i;
                if (pos < 0) {
                    i = back ? controls.length - 1 : 0;
                } else {
                    i = (pos + (forward ? 1 : -1) + controls.length) % controls.length;
                }
                focus[seat] = controls[i];
                focus[seat].classList.add('mmogame-multi-focus');
            } else if (pos >= 0 && (data.key === 'Enter' || data.key === ' ')) {
                controls[pos].click();
            }
        }

        /** The anonymous touchpad source is explicit and requires a compatible bridge. */
        function updateTouchpad() {
            if (touchpadChoice && touchpadLabel) {
                touchpadLabel.hidden = !bridge || !touchpadSupported() || choose.value === 'keyboards';
                touchpadChoice.disabled = touchpadLabel.hidden || enabled();
            }
        }

        /** Refresh the informational status without starting input capture. */
        function updateCompatibility() {
            if (compatibility) {
                compatibility.textContent = text(compatibilityState)
                    .replace('{extension}', extensionVersion || '—')
                    .replace('{native}', nativeVersion || '—')
                    .replace('{version}', recommended);
            }
            if (buttons) {
                buttons.hidden = !bridge;
            }
            if (start) {
                start.disabled = !bridge || enabled();
                loadLast.disabled = !bridge || enabled();
            }
            if (message) {
                message.hidden = !bridge;
            }
            updateTouchpad();
        }

        /**
         * Announce the bridge without taking control.
         * @param {Object} data Bridge announcement.
         */
        function receiveBridge(data) {
            bridge = true;
            extensionVersion = validVersion(data.extensionVersion) ? data.extensionVersion : '';
            nativeVersion = '';
            compatibilityState = extensionVersion ? 'checking' : 'unknown';
            showToolbar();
            ui.open = true;
            updateCompatibility();
        }

        /**
         * Update version information without taking control.
         * @param {Object} data Companion status.
         */
        function receiveStatus(data) {
            extensionVersion = validVersion(data.extensionVersion) ? data.extensionVersion : '';
            nativeVersion = validVersion(data.nativeVersion) ? data.nativeVersion : '';
            if (!extensionVersion || !nativeVersion) {
                compatibilityState = 'unknown';
            } else if (recommended && (versionNumber(extensionVersion) < versionNumber(recommended) ||
                    versionNumber(nativeVersion) < versionNumber(recommended))) {
                compatibilityState = 'updateavailable';
            } else {
                compatibilityState = 'verified';
            }
            updateCompatibility();
        }

        /**
         * Complete the current native handshake, either restoring or calibrating.
         * @param {Object} data Native handshake.
         */
        function receiveReady(data) {
            if (touchpadCapture && data.touchpad !== true) {
                stop('touchpadunsupported');
                return;
            }
            nativeReady = true;
            clearTimeout(timer);
            if (pendingRestore) {
                if (!restoreAssignment(pendingRestore, data.inventory)) {
                    stop('restoremissing');
                }
                return;
            }
            phase = 'assigning';
            nextAssignment();
        }

        /**
         * Whether current focus and pointer lock permit native events.
         * @returns {boolean} Whether input is captured.
         */
        function capturing() {
            return nativeReady && !doc.hidden && doc.hasFocus() &&
                doc.pointerLockElement === doc.documentElement;
        }

        /**
         * Display aggregate diagnostics only during mouse calibration.
         * @param {Object} data Mouse diagnostics.
         */
        function receiveMouseInfo(data) {
            const fields = ['packets', 'devices', 'presses', 'unidentified', 'absolute', 'errors'];
            if (fields.every(field => Number.isInteger(data[field]) && data[field] >= 0 && data[field] <= 999999)) {
                diagnostic.textContent = fields.reduce((value, field) =>
                    value.replace('{' + field + '}', String(data[field])), text('mouseinfo'));
                if (touchpadCapture && Number.isInteger(data.touchpad) && data.touchpad >= 0 && data.touchpad <= 999999) {
                    diagnostic.textContent += ' · ' + text('touchpadinfo').replace('{touchpad}', String(data.touchpad));
                }
            }
        }

        /**
         * Validate bounded native mouse deltas and button transitions.
         * @param {Object} data Native mouse event.
         * @returns {boolean} Whether mouse event is valid.
         */
        function validMouse(data) {
            return Number.isFinite(data.dx) && Number.isFinite(data.dy) &&
                Math.abs(data.dx) <= 32767 && Math.abs(data.dy) <= 32767 &&
                [-1, 0, 1, 2].includes(data.button);
        }

        /**
         * Release a virtual click only on the originally pressed panel control.
         * @param {number} seat Participant.
         * @param {Object} c Virtual cursor.
         */
        function releaseMouse(seat, c) {
            const target = hit(seat, c.x, c.y);
            const pressed = c.pressed;
            c.pressed = null;
            if (target && pressed && pressed.isConnected &&
                    (target === pressed || pressed.contains(target)) &&
                    !target.closest('[disabled], .disabled, a[href], input, textarea, select')) {
                // A zero detail also supports WordSearch's accessible click-start/click-end path.
                target.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true,
                    clientX: c.x, clientY: c.y, button: 0, detail: 0}));
            }
        }

        /**
         * Move and click the virtual pointer within its own panel.
         * @param {number} seat Participant.
         * @param {Object} data Validated mouse event.
         */
        function moveMouse(seat, data) {
            const c = cursors[seat];
            const panel = panels(doc)[seat];
            const b = panel && bounds(panel);
            if (!b || !c || c.x === null) {
                return;
            }
            c.x = Math.max(b.left, Math.min(b.right, c.x + data.dx));
            c.y = Math.max(b.top, Math.min(b.bottom, c.y + data.dy));
            if (data.button === 1) {
                c.pressed = hit(seat, c.x, c.y);
            } else if (data.button === -1) {
                releaseMouse(seat, c);
            }
        }

        /**
         * Calibrate or route a native mouse; calibration never clicks gameplay.
         * @param {Object} data Native mouse event.
         */
        function receiveMouse(data) {
            if (data.device === touchpadIndex && !touchpadCapture) {
                return;
            }
            if (!validMouse(data)) {
                return;
            }
            if (phase === 'assigning' && data.button === 1 && expected.length && !mice.has(data.device)) {
                const seat = expected.shift();
                mice.set(data.device, seat);
                if (stableToken(data.token)) {
                    mouseTokens.set(seat, data.token);
                }
                cursors[seat].node.hidden = false;
                nextAssignment();
                return;
            }
            if (!assigned() || !mice.has(data.device)) {
                return;
            }
            const seat = mice.get(data.device);
            if (mouseTokens.has(seat) && mouseTokens.get(seat) !== data.token) {
                return;
            }
            moveMouse(seat, data);
        }

        /**
         * Accept only the supported native keyboard events.
         * @param {Object} data Native keyboard event.
         * @returns {boolean} Whether keyboard event is valid.
         */
        function validKeyboard(data) {
            const validKey = /^(?:[0-9A-Za-zΑ-Ωα-ωΊ-ώ ]|Enter|Tab|Backspace|Delete|Arrow(?:Up|Down|Left|Right))$/u;
            const validCode = /^(?:Digit[0-9]|Numpad[0-9]|Key[A-Z]|Enter|NumpadEnter|Tab|Space|Backspace|Delete)$/;
            const arrowCode = /^Arrow(?:Up|Down|Left|Right)$/;
            return typeof data.key === 'string' && typeof data.code === 'string' &&
                validKey.test(data.key) && (validCode.test(data.code) || arrowCode.test(data.code));
        }

        /**
         * Calibrate or route a native keyboard to its assigned seat.
         * @param {Object} data Native keyboard event.
         */
        function receiveKeyboard(data) {
            if (!validKeyboard(data)) {
                return;
            }
            if (phase === 'assigning' && data.key === 'Enter' && keys.length && !keyboards.has(data.device)) {
                const seat = keys.shift();
                keyboards.set(data.device, seat);
                if (stableToken(data.token)) {
                    keyboardTokens.set(seat, data.token);
                }
                nextAssignment();
                return;
            }
            if (assigned() && keyboards.has(data.device)) {
                const seat = keyboards.get(data.device);
                if (!keyboardTokens.has(seat) || keyboardTokens.get(seat) === data.token) {
                    keyboard(seat, data);
                }
            }
        }

        /**
         * Route only bounded native game events after a valid capture handshake.
         * @param {Object} data Native frame.
         */
        function receiveInput(data) {
            if (!capturing() || !Number.isInteger(data.device) || data.device < 0 || data.device > 255) {
                return;
            }
            if (data.type === 'mouse' && mode !== 'keyboards') {
                receiveMouse(data);
            } else if (data.type === 'key' && mode !== 'mice') {
                receiveKeyboard(data);
            }
        }

        /**
         * Consume only bounded, session-local messages. No raw device path,
         * typed text stream, credentials or raw hardware identifier is retained.
         * @param {CustomEvent} event Bridge message.
         */
        function receive(event) {
            let data;
            try {
                data = JSON.parse(event.detail);
            } catch (e) {
                return;
            }
            if (!data || typeof data !== 'object') {
                return;
            }
            if (data.type === 'bridge') {
                receiveBridge(data);
                return;
            }
            if (data.type === 'status' && bridge) {
                receiveStatus(data);
                return;
            }
            if (!enabled()) {
                return;
            }
            if (data.type === 'error' || data.type === 'disconnect') {
                stop(data.type === 'error' ? 'error' : 'disconnected');
                return;
            }
            if (data.type === 'ready' && !nativeReady && phase === 'connecting') {
                receiveReady(data);
                return;
            }
            if (data.type === 'mouseinfo' && capturing() && phase === 'assigning' &&
                    expected.length && mode !== 'keyboards') {
                receiveMouseInfo(data);
                return;
            }
            receiveInput(data);
        }

        /**
         * The browser's shared OS pointer remains locked; trusted events must not double-submit.
         * @param {Event} event Browser input.
         */
        function suppress(event) {
            if (enabled() && event.isTrusted) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }

        /**
         * Begin on a real click. Pointer lock is explicit and Esc always releases it.
         * @param {boolean} restore True to load the previous complete assignment.
         */
        async function begin(restore = false) {
            if (enabled() || !bridge) {
                return;
            }
            const list = panels(doc);
            if (!list.length) {
                say('needseats');
                return;
            }
            if (list.some(panel => !bounds(panel))) {
                say('visible');
                return;
            }
            count = list.length;
            let record = null;
            if (restore) {
                if (!restoreSupported()) {
                    say('restoreunsupported');
                    return;
                }
                record = readAssignment(count);
                if (!record) {
                    say('restorenone', count);
                    return;
                }
                choose.value = record.mode;
                touchpadChoice.checked = record.touchpad;
            }
            mode = choose.value;
            touchpadCapture = mode !== 'keyboards' && touchpadChoice.checked && touchpadSupported();
            clear();
            pendingRestore = record;
            expected = mode === 'keyboards' ? [] : list.map((panel, i) => i);
            keys = mode === 'mice' ? [] : list.map((panel, i) => i);
            for (let i = 0; i < count; i++) {
                const node = doc.createElement('span');
                node.className = 'mmogame-multi-cursor';
                node.style.setProperty('--mmogame-pointer', palette[i]);
                node.textContent = '➤ ' + (i + 1);
                node.hidden = true;
                node.setAttribute('aria-hidden', 'true');
                doc.body.append(node);
                cursors.push({node, x: null, y: null, pressed: null});
            }
            diagnostic.textContent = text('mousewaiting');
            diagnostic.hidden = !expected.length;
            phase = 'locking';
            start.disabled = true;
            loadLast.disabled = true;
            choose.disabled = true;
            updateTouchpad();
            ui.open = true;
            ui.classList.add('mmogame-multi-active');
            timer = setTimeout(() => stop('error'), 10000);
            try {
                await doc.documentElement.requestPointerLock();
            } catch (e) {
                stop('error');
            }
        }

        /** Offer the download even before the user activates the bridge. */
        function showToolbar() {
            if (ui?.isConnected) {
                return;
            }
            ui = doc.createElement('details');
            ui.className = 'mmogame-multi-toolbar';
            ui.open = bridge;
            const title = doc.createElement('summary');
            title.textContent = text('title');
            const setup = doc.createElement('div');
            setup.className = 'mmogame-multi-setup';
            if (download) {
                const link = doc.createElement('a');
                link.href = download;
                link.download = '';
                link.textContent = text('download') + (recommended ? ' ' + recommended : '');
                setup.append(link);
            }
            compatibility = doc.createElement('p');
            compatibility.setAttribute('role', 'status');
            setup.append(compatibility);
            buttons = doc.createElement('div');
            buttons.className = 'mmogame-multi-buttons';
            choose = doc.createElement('select');
            choose.setAttribute('aria-label', text('title'));
            for (const value of ['both', 'mice', 'keyboards']) {
                choose.add(new Option(text(value), value));
            }
            choose.addEventListener('change', updateTouchpad);
            touchpadLabel = doc.createElement('label');
            touchpadLabel.className = 'mmogame-multi-touchpad';
            touchpadChoice = doc.createElement('input');
            touchpadChoice.type = 'checkbox';
            touchpadLabel.append(touchpadChoice, doc.createTextNode(' ' + text('touchpad')));
            start = doc.createElement('button');
            start.type = 'button';
            start.textContent = text('start');
            start.addEventListener('click', () => begin());
            loadLast = doc.createElement('button');
            loadLast.type = 'button';
            loadLast.className = 'mmogame-multi-restore';
            loadLast.textContent = text('restore');
            loadLast.addEventListener('click', () => begin(true));
            const release = doc.createElement('button');
            release.type = 'button';
            release.textContent = text('stop');
            release.addEventListener('click', () => stop());
            message = doc.createElement('span');
            message.setAttribute('role', 'status');
            message.textContent = text('ready');
            diagnostic = doc.createElement('span');
            diagnostic.className = 'mmogame-multi-diagnostic';
            diagnostic.hidden = true;
            buttons.append(choose, start, loadLast, release);
            setup.append(buttons, touchpadLabel);
            ui.append(title, setup, message, diagnostic);
            updateCompatibility();
            doc.body.append(ui);
        }

        doc.addEventListener('mmogame-multi-event', receive);
        if (download) {
            showToolbar();
        }
        doc.addEventListener('pointerlockchange', () => {
            if (phase === 'locking' && doc.pointerLockElement === doc.documentElement) {
                phase = 'connecting';
                control({type: 'start', mice: mode !== 'keyboards', keyboards: mode !== 'mice',
                    ...(touchpadCapture ? {touchpad: true} : {}),
                    ...(pendingRestore ? {restore: true} : {})});
                paint();
            } else if (enabled() && doc.pointerLockElement !== doc.documentElement) {
                stop();
            }
        });
        doc.addEventListener('pointerlockerror', () => stop('error'));
        doc.addEventListener('visibilitychange', () => {
            if (doc.hidden) {
                stop();
            }
        });
        window.addEventListener('blur', () => stop());
        window.addEventListener('pagehide', () => stop());
        for (const name of downEvents) {
            window.addEventListener(name, suppress, {capture: true, passive: false});
        }
        window.addEventListener('keydown', event => {
            if (enabled() && event.isTrusted && event.key === 'Escape') {
                stop();
                event.preventDefault();
                event.stopImmediatePropagation();
            } else if (mode !== 'mice') {
                suppress(event);
            }
        }, true);
        window.addEventListener('keyup', event => {
            if (mode !== 'mice') {
                suppress(event);
            }
        }, true);
        // Some legacy players rebuild the entire body. Fail closed if our control/cursors
        // were removed, then restore the toolbar rather than silently retaining capture.
        new MutationObserver(() => {
            if ((bridge || download) && !ui?.isConnected) {
                stop();
                showToolbar();
            } else if (enabled() && cursors.some(c => !c.node.isConnected)) {
                stop();
            }
        }).observe(doc.body, {childList: true, subtree: true});
    }

    return {init, panels};
});
