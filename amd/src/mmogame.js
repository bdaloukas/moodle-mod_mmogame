// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 2 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

// mmogame/js/mmogame.js

/**
 * Defines the base MMOGame client-side game class.
 *
 * @package
 */

define([''], function() {
    return class MmoGame {
        // Define default properties with appropriate types.
        state; // State of the game.
        body;
        minFontSize;
        maxFontSize;
        fontSize;
        iconSize;
        padding;
        cIcons;

        // Colors.
        colorBackground;

        // Timer variables.
        timestart = 0;
        timeclose = 0;

        /**
         * Initialize game properties and compute initial sizes.
         *
         * @module mmogame
         * @copyright 2024 Vasilis Daloukas
         * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v2 or later
         */
        constructor() {
            // Initialize default properties.
            this.state = 0;
            this.minFontSize = 1;
            this.maxFontSize = 0;
            this.fontSize = 0;
            this.iconSize = 0;
            this.padding = 0;
            this.body = document.getElementById('mmogame-legacy-root') || document.getElementsByTagName("body")[0];
            this.setColorsString();

            // Compute and set font size properties.
            const size = parseFloat(getComputedStyle(document.documentElement).fontSize);
            this.minFontSize = size;
            this.maxFontSize = 2 * size;
            this.fontSize = size;
        }

        /**
         * Mount a full-window legacy game without removing Moodle-owned page elements.
         */
        static mountGameRoot() {
            const root = document.createElement('div');
            root.id = 'mmogame-legacy-root';
            Object.assign(root.style, {
                position: 'fixed',
                inset: '0',
                overflow: 'auto',
                zIndex: '1040',
            });
            document.body.appendChild(root);
        }

        // UI element creation methods.

        /**
         * Creates a DOM element with specified attributes and styles.
         *
         * @param {string} tag - The HTML tag to create (e.g., 'div', 'img').
         * @param {Object} options - Configuration for the element.
         * @param {HTMLElement} options.parent - Parent element where the new element will be appended.
         * @param {string} [options.classnames] - Space-separated string of CSS class names.
         * @param {Object} [options.styles] - Inline styles for the element.
         * @param {Object} [options.attributes] - Attributes for the element (e.g., src, alt, role).
         * @returns {HTMLElement} - The created DOM element.
         */
        createDOMElement(tag, {parent, classnames = '', styles = {}, attributes = {}} = {}) {
            const element = document.createElement(tag);

            // Apply classes.
            if (classnames) {
                element.classList.add(...classnames.split(/\s+/));
            }

            // Apply styles.
            Object.assign(element.style, styles);

            // Apply attributes.
            Object.entries(attributes).forEach(function(entry) {
                const key = entry[0];
                const value = entry[1];
                if (value !== undefined && value !== null) {
                    element.setAttribute(key, value);
                }
            });

            // Append to parent.
            if (parent) {
                parent.appendChild(element);
            }

            return element;
        }

        /**
         * Creates a <div> element.
         *
         * @param {HTMLElement} parent - The parent element.
         * @param {string} classnames - Horizontal position in pixels.
         * @param {number} left - Horizontal position in pixels.
         * @param {number} top - Vertical position in pixels.
         * @param {number} width - Width of the <div>.
         * @param {number} height - Height of the <div>.
         * @returns {HTMLElement} - The created <div> element.
         */
        createDiv(parent, classnames, left, top, width, height) {
            return this.createDOMElement(
                'div',
                {
                    parent,
                    classnames,
                    styles: {
                        position: 'absolute',
                        left: `${left}px`,
                        top: `${top}px`,
                        width: `${width}px`,
                        height: `${height}px`,
                    },
                }
            );
        }

        /**
         * Creates an <img> element.
         *
         * @param {HTMLElement} parent - The parent element.
         * @param {string} classnames - List of classes separated by space.
         * @param {number} left - Horizontal position in pixels.
         * @param {number} top - Vertical position in pixels.
         * @param {number} width - Width of the <img> element.
         * @param {number} height - Height of the <img> element.
         * @param {string} filename - The source file for the image.
         * @returns {HTMLElement} - The created <img> element.
         */
        createImage(parent, classnames, left, top, width, height, filename) {
            const styles = {
                position: 'absolute',
                left: `${left}px`,
                top: `${top}px`,
            };

            // Only add width to styles if it's not 0.
            if (width !== 0) {
                styles.width = `${width}px`;
            }

            // Only add height to styles if it's not 0.
            if (height !== 0) {
                styles.height = `${height}px`;
            }

            const attributes = {draggable: false};
            if (filename !== '') {
                attributes.src = filename;
            }

            return this.createDOMElement(
                'img',
                {
                    parent,
                    classnames,
                    styles,
                    attributes,
                }
            );
        }

        // Game logic and utility methods.

        /**
         * Compute sizes for icons and padding based on the screen dimensions.
         *
         * @param {number} minIconSize
         * @param {number} maxIconSize
         * @param {number} cIcons
         */
        computeSizes(minIconSize = 0, maxIconSize = 0, cIcons = 0) {
            if (cIcons === 0) {
                cIcons = this.cIcons;
            }
            if (cIcons < 5) {
                cIcons = 5;
            }
            if (maxIconSize === 0) {
                maxIconSize = 6 * parseFloat(getComputedStyle(document.documentElement).fontSize);
            }
            const maxIconWidth = window.innerWidth / cIcons;
            const maxIconHeight = window.innerHeight / 5;
            const bodyFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);
            this.iconSize = Math.min(maxIconSize, Math.max(minIconSize, Math.min(maxIconWidth, maxIconHeight, 4 * bodyFontSize)));

            const adjustment = this.iconSize / 10 / cIcons;
            this.iconSize = Math.round(this.iconSize - adjustment);
            this.padding = Math.round(this.iconSize / 10);
            this.iconSize -= this.padding;
        }


        /**
         * Creates a centered image button with automatic scaling.
         *
         * @param {HTMLElement} parent - The parent element where the button will be appended.
         * @param {number} left - The left position of the container in pixels.
         * @param {number} top - The top position of the container in pixels.
         * @param {number} width - The width of the container in pixels.
         * @param {number} height - The height of the container in pixels.
         * @param {string} classname - Additional CSS classes to apply to the button.
         * @param {string} filename - The source URL of the image.
         * @returns {HTMLElement} - The created image button element.
         */
        createCenterImageButton(parent, left, top, width, height, classname, filename) {
            const button = this.createDOMElement('img', {
                parent,
                classnames: `mmogame_imgbutton ${classname}`,
                styles: {
                    position: 'absolute',
                    draggable: false,
                },
            });

            const img = new Image();
            img.onload = function() {
                if (this.width > 0 && this.height > 0) {
                    const mul = Math.min(width / this.width, height / this.height);
                    const w = Math.round(this.width * mul);
                    const h = Math.round(this.height * mul);

                    Object.assign(button.style, {
                        width: `${w}px`,
                        height: `${h}px`,
                        left: `${left + width / 2 - w / 2}px`,
                        top: `${top + height / 2 - h / 2}px`,
                    });

                    button.src = filename;
                }
            };
            img.src = filename;

            return button;
        }

        /**
         * Clear all children of the current game container.
         */
        clearBodyChildren() {
            this.removeDivMessage();
            let child;
            while ((child = this.body.firstChild)) {
                this.body.removeChild(child);
            }
        }

        /**
         * Opens the game by resetting the body and computing sizes.
         */
        openGame() {
            this.clearBodyChildren();
            this.computeSizes();
        }

        autoResizeText(item, width, height, wrap, minFontSize, maxFontSize) {
            const text = item.innerHTML.toString();
            if (text.length === 0) {
                return;
            }

            const tempDiv = document.createElement("div");
            tempDiv.style.visibility = "hidden";
            tempDiv.style.position = "absolute";
            tempDiv.style.whiteSpace = wrap ? "normal" : "nowrap";

            this.body.appendChild(tempDiv);

            let low = Math.max(1, minFontSize);
            let up = maxFontSize || Math.min(width, height);

            let fitSize = low;
            let fitHeight = 0;
            let newHeight = 0;
            let newWidth = 0;

            let step = 1;
            let fontSize;
            for (; step <= 10; step++) {
                fontSize = (low + up) / 2;
                tempDiv.style.fontSize = `${fontSize}px`;
                tempDiv.style.width = `${width}px`;
                tempDiv.style.height = `0`;
                tempDiv.innerHTML = this.sanitizeFormattingHtml(text);

                newHeight = tempDiv.scrollHeight;
                newWidth = tempDiv.scrollWidth - 1;
                if (newWidth > width || newHeight > height) {
                    up = fontSize;
                } else {
                    low = fontSize;
                    if (Math.abs(fitHeight - newHeight) <= 2) {
                        break;
                    }
                    fitSize = fontSize;
                    fitHeight = newHeight;
                }
            }
            item.style.fontSize = `${fitSize}px`;
            this.body.removeChild(tempDiv);
        }

        /**
         * Returns the hex color string for a given color code.
         *
         * @param {Number} colorCode - The color code.
         * @returns {string} Hexadecimal representation of the color.
         */
        getColorHex(colorCode) {
            return `#${colorCode.toString(16).padStart(6, '0').toUpperCase()}`;
        }

        /**
         * Calculates contrast value for a given color.
         *
         * @param {Number} colorCode - The color code.
         * @returns {Number} Contrast value.
         */
        getContrast(colorCode) {
            // eslint-disable-next-line no-bitwise
            const r = (colorCode >> 16) & 0xff;
            // eslint-disable-next-line no-bitwise
            const g = (colorCode >> 8) & 0xff;
            // eslint-disable-next-line no-bitwise
            const b = colorCode & 0xff;
            return (r * 299 + g * 587 + b * 114) / 1000;
        }

        /**
         * Returns a contrasting color (black or white) based on brightness.
         *
         * @param {Number} colorCode - The color code.
         * @returns {string} "#000000" or "#FFFFFF".
         */
        getContrastingColor(colorCode) {
            // eslint-disable-next-line no-bitwise
            const r = (colorCode >> 16) & 0xff;
            // eslint-disable-next-line no-bitwise
            const g = (colorCode >> 8) & 0xff;
            // eslint-disable-next-line no-bitwise
            const b = colorCode & 0xff;
            const brightness = (r * 299 + g * 587 + b * 114) / 1000;
            return brightness >= 128 ? "#000000" : "#FFFFFF";
        }

        /**
         * Repairs <p> tags in a string by cleaning up unnecessary tags.
         *
         * @param {string} text - The input string with potential <p> tags.
         * @returns {string} The cleaned-up string.
         */
        repairP(text) {
            if (!text) {
                return '';
            }
            return text.replace(/<p[^>]*>/g, '').replace(/<\/p>/g, '<br>').trim();
        }

        /**
         * Finds the best value based on a condition.
         *
         * @param {number} low - The lower bound.
         * @param {number} high - The upper bound.
         * @param {function} condition - A condition to evaluate.
         */
        findbest(low, high, condition) {
            while (high - low > 1) {
                const mid = Math.floor((low + high) / 2);
                if (condition(mid) < 0) {
                    low = mid;
                } else {
                    high = mid;
                }
            }

            return low;
        }

        repairNickname(nickname) {
            if (nickname === undefined) {
                return '';
            }

            let s = nickname;
            if (s !== '') {
                while (s.indexOf('_') !== -1) {
                    s = s.replace('_', ' ');
                }
            }

            return s;
        }

        showColorPalette(canvas, colors) {
            let ctx = canvas.getContext("2d");
            let width = canvas.width;
            let height = canvas.height;
            let strip = width / 5;

            // Sort colors based on their contrast value using an arrow function.
            colors.sort(function(a, b) {
                return this.getContrast(a) - this.getContrast(b);
            }.bind(this));

            for (let i = 0; i < 5; i++) {
                ctx.fillStyle = this.getColorHex(colors[i]);
                ctx.fillRect(i * strip, 0, (i + 1) * strip, height);
            }

            ctx.strokeStyle = "#FFFFFF";
            ctx.lineWidth = 1;
            ctx.strokeRect(0, 0, width, height);
        }

        setColorsString(s) {
            let colors = [0x9B7ED9, 0x79F2F2, 0x67BF5A, 0xD0F252, 0xBF5B21];
            if (s !== undefined && s.length >= 0) {
                let b = s.split(",");
                if (b.length === 5) {
                    colors = [];
                    for (let i = 0; i < 5; i++) {
                        colors[i] = parseInt(b[i]);
                    }
                }
            }

            this.setColors(this.sortColors(colors));
        }

        sortColors(colors) {
            return colors.sort(
                function(a, b) {
                    return this.getContrast(a) - this.getContrast(b);
                }.bind(this)
            );
        }

        computeDifClock(time) {
            if (time !== undefined) {
                this.difClock = ((new Date()).getTime() - time) / 1000;
            }
        }

        computeTimeStartClose(timeStart, timeClose) {
            if (timeStart !== undefined) {
                this.timestart = parseInt(timeStart) !== 0 ? parseInt(timeStart) + this.difClock : 0;
                this.timeclose = parseInt(timeClose) !== 0 ? parseInt(timeClose) + this.difClock : 0;
            } else {
                this.timestart = 0;
                this.timeclose = 0;
            }
        }

        drawRadio(canvas, color1, color2) {
            let ctx = canvas.getContext("2d");

            // Ensure the canvas dimensions match its displayed size.
            canvas.width = canvas.offsetWidth;
            canvas.height = canvas.offsetHeight;

            let size = canvas.width;
            let height = canvas.height;

            // Clear previous drawing.
            ctx.clearRect(0, 0, size, height);

            // Draw outer circle.
            ctx.beginPath();
            ctx.arc(size / 2, height / 2, Math.min(size, height) / 2, 0, 2 * Math.PI, false);

            ctx.fillStyle = this.getColorHex(color1);
            ctx.fill();

            // Draw inner circle if checked.
            let checked = canvas.classList.contains("checked");
            if (checked) {
                ctx.beginPath();
                ctx.arc(size / 2, height / 2, Math.min(size, height) / 4, 0, 2 * Math.PI, false);
                ctx.fillStyle = this.getColorHex(color2);
                ctx.fill();
            }
        }


        createRadiobox(parent, size, color1, color2, checked, disabled) {
            let canvas = document.createElement('canvas');
            canvas.style.position = "absolute";
            canvas.width = size;
            canvas.height = size;

            parent.appendChild(canvas);
            if (checked) {
                canvas.classList.add("checked");
            }
            if (disabled) {
                canvas.classList.add("disabled");
            }

            if (size > 0) {
                this.drawRadio(canvas, disabled ? color1 : 0xFFFFFF, color2);
            }

            return canvas;
        }

        createImageButton(parent, classnames, left, top, width, height, filename) {
            const imgButton = this.createImage(parent, classnames, left, top, width, height, filename);
            imgButton.style.cursor = 'pointer';
            return imgButton;
        }

        createDivColor(parent, classnames, left, top, width, height, color) {
            const colorDiv = this.createDiv(parent, classnames, left, top, width, height);
            colorDiv.style.backgroundColor = color;
            colorDiv.style.border = '1px solid #000';
            return colorDiv;
        }

        /**
         * Retrieves localized strings.
         *
         * @param {string} name - The name of the string.
         * @returns {string} The localized string.
         */
        getStringM(name) {
            return M.util.get_string(name, 'mmogame');
        }

        /**
         * Retrieves user options from IndexedDB.
         *
         * @param {string}name
         * @returns {Promise<Object>} A promise that resolves with the options.
         */
        async getOption(name) {
            if (typeof name !== "string" || !name.trim()) {
                throw new Error("name must be a non-empty string");
            }

            return new Promise(
                function(resolve, reject) {
                    const request = indexedDB.open('mmoGameDB', 1);

                    request.onupgradeneeded = function(event) {
                        const db = event.target.result;
                        // Create the "options" object store if it doesn't exist.
                        if (!db.objectStoreNames.contains('options')) {
                            db.createObjectStore('options', {keyPath: 'name'});
                        }
                    };

                    request.onsuccess = function(event) {
                        const db = event.target.result;
                        const transaction = db.transaction(['options'], 'readonly');
                        const store = transaction.objectStore('options');

                        const getRequest = store.get(name);
                        getRequest.onsuccess = function(event) {
                        resolve(event.target.result || null); // Return the full object or null if not found.
                        };
                        getRequest.onerror = function() {
                            reject(new Error(`Failed to retrieve option: ${name}`));
                        };
                    };

                    request.onerror = function() {
                        reject(new Error('Failed to open database'));
                    };
                }.bind(this)
            );
        }

        /**
         * Saves user options to IndexedDB.
         *
         * @param {string}name
         * @param {object}data
         * @returns {Promise<void>} A promise that resolves when the save is complete.
         */
        async setOption(name, data) {
            if (typeof name !== "string" || !name.trim()) {
                throw new Error("name must be a non-empty string");
            }
            if (typeof data !== "object" || data === null) {
                throw new Error("data must be a non-null object");
            }

            return new Promise(
                function(resolve, reject) {
                    const request = indexedDB.open('mmoGameDB', 1);

                    request.onupgradeneeded = function(event) {
                        const db = event.target.result;
                        // Create the "options" object store if it doesn't exist.
                        if (!db.objectStoreNames.contains('options')) {
                            db.createObjectStore('options', {keyPath: 'name'});
                        }
                    };

                    request.onsuccess = function(event) {
                        const db = event.target.result;
                        const transaction = db.transaction(['options'], 'readwrite');
                        const store = transaction.objectStore('options');

                        // Ensure the object contains the correct key.
                        const record = {name, ...data};

                        const putRequest = store.put(record);
                        putRequest.onsuccess = function() {
                            resolve(true);
                        };
                        putRequest.onerror = function() {
                            reject(new Error(`Failed to save option: ${name}`));
                        };
                    };

                    request.onerror = function() {
                        reject(new Error('Failed to open database'));
                    };
                }.bind(this)
            );
        }

        debounce(func, delay) {
            let timer;
            return function(...args) {
                clearTimeout(timer);
                timer = setTimeout(
                    function() {
                        func.apply(this, args);
                    }.bind(this),
                    delay
                );
            };
        }

        /**
         * Displays an error message on the screen.
         *
         * @param {string} name - The name of the error context.
         * @param {Error} [error] - The error object to display.
         */
        showError(name, error) {
            return name + error;
        }

        setColors(colors) {
            this.colorBackground = colors[0];
            this.colorBackground2 = colors[1];
            this.body.style.backgroundColor = this.getColorHex(this.colorBackground);
        }

        /**
         * Creates the main game area.
         */

        createArea(top, bottomSpace) {
            if (this.area !== undefined) {
                this.body.removeChild(this.area);
            }
            this.area = this.createDOMElement(
                'div',
                {
                    parent: this.body,
                    classnames: 'mmogame-area',
                    styles: {
                        position: 'absolute',
                        left: `${this.padding}px`,
                        top: `${top}px`,
                        right: `${this.padding}px`,
                        bottom: `${this.padding + bottomSpace}px`,
                        overflow: 'hidden',
                    }
                }
            );

            this.areaRect = {
                left: this.padding,
                top: top,
                width: this.area.offsetWidth,
                height: this.area.offsetHeight,
                bottom: bottomSpace,
            };
        }

        formatText(text, prefix = '') {
            if (text === null) {
                return String(prefix);
            }
            text = String(text);
            prefix = String(prefix);

            // Remove data-start and data-end attributes from opening <p ...> tags.
            text = text.replace(
                /<p\b[^>]*>/gi,
                function(tag) {
                    return tag.replace(/\sdata-(start|end)="[^"]*"/gi, '');
                }
            );

            // If the whole string is exactly one <p ...>...</p> block,
            // remove the outer <p> wrapper and prepend the prefix.
            const match = text.match(/^\s*<p\b[^>]*>([\s\S]*?)<\/p>\s*$/i);
            if (match) {
                return prefix + match[1];
            }

            // If at least one <p ...> exists, insert the prefix into the first one.
            if (/<p\b[^>]*>/i.test(text)) {
                return text.replace(
                    /<p\b[^>]*>/i,
                    function(tag) {
                        return `${tag}${prefix}`;
                    }
                );
            }

            // If no <p> exists, simply prepend the prefix.
            return prefix + text;
        }

        sanitizeFormattingHtml(html) {
            const template = document.createElement('template');
            template.innerHTML = String(html || '');

            const allowedTags = new Set(
                [
                    'B', 'STRONG', 'I', 'EM', 'U', 'BR',
                    'P', 'DIV', 'SPAN',
                    'SUB', 'SUP',
                    'UL', 'OL', 'LI',
                    'TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TH', 'TD'
                ]
            );

            /**
             * Clean node.
             *
             * @param {Node} node DOM node to sanitize.
             * @returns {void}
             */
            function cleanNode(node) {
                [...node.childNodes].forEach(
                    function(child) {
                        if (child.nodeType === Node.ELEMENT_NODE) {
                            if (!allowedTags.has(child.tagName)) {
                                child.replaceWith(...child.childNodes);
                                return;
                            }

                            [...child.attributes].forEach(
                                function(attr) {
                                    child.removeAttribute(attr.name);
                                }
                            );

                            cleanNode(child);
                        }
                    }
                );
            }

            cleanNode(template.content);
            return template.innerHTML;
        }

        createUuid() {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }

            const bytes = new Uint8Array(16);

            if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
                window.crypto.getRandomValues(bytes);
            } else {
                throw new Error('Secure random generation unavailable');
            }

            // eslint-disable-next-line no-bitwise
            bytes[6] = bytes[6] & 0x0f | 0x40;
            // eslint-disable-next-line no-bitwise
            bytes[8] = bytes[8] & 0x3f | 0x80;

            const hex = Array.from(
                bytes,
                function(byte) {
                    return byte.toString(16).padStart(2, '0');
                }
            );

            return (
                hex.slice(0, 4).join('') + '-' +
                hex.slice(4, 6).join('') + '-' +
                hex.slice(6, 8).join('') + '-' +
                hex.slice(8, 10).join('') + '-' +
                hex.slice(10, 16).join('')
            );
        }

        /**
         * Generates an SVG for a correct or incorrect icon.
         *
         * @param {number} size - The size of the SVG.
         * @param {boolean} iscorrect - Whether the answer is correct.
         * @param {int} colorCorrect - Color for correct answers.
         * @param {int} colorError - Color for incorrect answers.
         * @returns {string} The SVG markup as a string.
         */
        getSVGcorrect(size, iscorrect, colorCorrect, colorError) {
            if (iscorrect) {
                let c = colorCorrect !== undefined ? this.getColorHex(colorCorrect) : '#398439';
                return "<svg aria-hidden=\"true\" class=\"svg-icon iconCheckmarkLg\" width=\"" + size + "\" height=\"" + size +
                    "\" viewBox=\"0 0 36 36\"><path fill=\"" + c + "\" d=\"m6 14 8 8L30 6v8L14 30l-8-8v-8z\"></path></svg>";
            } else {
                let c = colorError !== undefined ? this.getColorHex(colorError) : '#398439';
                return "<svg width=\"" + size + "\" height=\"" + size +
                    "\" class=\"bi bi-x-lg\" viewBox=\"0 0 18 18\"> <path fill=\"" + c +
                    `" d="M1.293 1.293a1 1 0 0 1 1.414 0L8 6.586l5.293-5.293a1 1 0 1 1 1.414 1.414L9.414 8l5.293 5.293a1 1 0 0
                1-1.414 1.414L8 9.414l-5.293 5.293a1 1 0 0 1-1.414-1.414L6.586 8 1.293 2.707a1 1 0 0 1 0-1.414z"/></svg>`;
            }
        }

    };
});