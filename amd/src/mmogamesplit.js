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

/**
 * Defines split-screen multiplayer game behavior.
 *
 * @package
 */

define(['mod_mmogame/mmogame', ''], function(MmoGame) {
    return class MmoGameTypeSplit extends MmoGame {
        updateDelay = 200;
        countX;
        countY;
        countAll;
        screen;

        /**
         * Capacity for the responsive card-based gates (the Quiz keeps its own layout).
         * @param {boolean} perSeatPalettes Whether palettes are displayed in every player card.
         * @returns {{avatars: number, palettes: number}} Bounded start_sessions request sizes.
         */
        gateChoiceCapacity(perSeatPalettes = false) {
            const count = Math.max(1, Math.min(9, this.countAll || 1));
            const avatars = [48, 32, 24, 20, 16, 14, 12, 12, 12][count - 1];
            let palettes = 24;
            if (perSeatPalettes && count > 2) {
                palettes = count > 4 ? 12 : 16;
            }
            return {avatars, palettes};
        }

        gateShowColorPalettes(parent, countY, colorpaletteids, colorpalettes) {
            const left = this.padding;
            const topButton = this.iconSize + 2 * this.padding + Math.round(this.fontSize);
            const restHeight = window.innerHeight - topButton - countY * (this.iconSize + this.padding);
            const top = topButton + Math.round(restHeight / 2);
            const countX = 1;
            let i = 0; // Counter for color palettes.
            const count = colorpalettes.length;
            this.canvasColor = undefined;
            const canvasSize = this.iconSize - this.padding * 3 / 2;
            const parsedPalettes = colorpalettes.map(function(palette) {
                return palette.split(",").map(function(value) {
                    return parseInt(value, 10) || 0;
                });
            });
            let acanvas = [];
            const fragment = document.createDocumentFragment();
            for (let iy = 0; iy < countY; iy++) {
                for (let ix = 0; ix < countX; ix++) {
                    // Check if we exceed available palettes or encounter invalid data.
                    if (i >= count || !parsedPalettes[i] || !colorpaletteids[i]) {
                        i++; // Increment and continue if invalid.
                        continue;
                    }

                    // Create a new canvas element.
                    let canvas = document.createElement('canvas');
                    canvas.style.position = "absolute";
                    canvas.style.left = `${left + ix * (this.iconSize + this.padding)}px`;
                    canvas.style.top = `${top + iy * (this.iconSize + this.padding)}px`;
                    canvas.width = canvasSize;
                    canvas.height = canvasSize;
                    canvas.style.cursor = 'pointer';
                    canvas.classList.add("mmogame_color");

                    acanvas.push(canvas);

                    // Append canvas to the area.
                    fragment.appendChild(canvas);

                    // Render the color palette on the canvas.
                    const palette = parsedPalettes[i];
                    this.showColorPalette(canvas, palette);
                    // Get the palette ID and attach a click event listener.
                    let id = colorpaletteids[i];
                    canvas.addEventListener("click", function() {
                        this.gateUpdateColorPalette(canvas, id, palette);
                    }.bind(this));

                    i++;
                }
            }
            parent.appendChild(fragment);

            return acanvas;
        }

        gateUpdateColorPalette(canvas, id, palette) {
            if (this.canvasColor !== undefined) {
                this.canvasColor.style.borderStyle = "none";
            }
            this.canvasColor = canvas;
            let w = Math.round(this.padding) + "px";

            Object.assign(canvas.style, {
                borderStyle: "outset",
                borderLeftWidth: w,
                borderTopWidth: w,
                borderRightWidth: w,
                borderBottomWidth: w,
            });
            this.paletteid = id;
            this.palette = palette;
        }

        gateUpdateAvatar(split, avatar, id) {
            const sp = this.splits[split];
            if (sp.avatar !== undefined) {
                sp.avatar.style.borderStyle = "none";
            }
            sp.avatar = avatar;
            avatar.style.borderStyle = "outset";

            const w = Math.round(this.padding) + "px";

            avatar.style.borderLeftWidth = w;
            avatar.style.borderTopWidth = w;
            avatar.style.borderRightWidth = w;
            avatar.style.borderBottomWidth = w;

            sp.avatarid = id;
        }

        updateGamepads(timestamp) {
            const gamepads = navigator.getGamepads();

            if (this.gateInfo !== undefined) {
                this.gateInfo.textContent = Array.from(navigator.getGamepads()).filter(function(gp) {
                    return gp !== null;
                }).length;
            }

            const n = this.splits !== undefined ? this.splits.length : 0;
            const ng = gamepads.length;
            for (let i = 0; i < ng; i++) {
                if (!gamepads[i]) {
                    continue;
                }
                if (i < n) {
                    this.updateGamepad(timestamp, i, gamepads[i]);
                }
            }
            this.updateScreen();
        }

        computeSizes(offsetY, minIconSize = 0) {
            const cIcons = 3;

            const maxIconWidth = Math.floor(window.innerWidth / (this.countX * cIcons + 1.2 + this.countX / 10.0));
            const maxIconHeight = Math.floor(window.innerHeight / (this.countY + 0.5));
            const bodyFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);

            this.iconSize = Math.max(minIconSize, Math.min(maxIconWidth, maxIconHeight, 4 * bodyFontSize));
            this.padding = Math.round(this.iconSize / 10);
            this.iconSize -= this.padding;
            this.split = {
                offsetY: offsetY * this.iconSize,
                width: Math.round((window.innerWidth - this.iconSize - 3 * this.padding) / this.countX),
                height: Math.round((window.innerHeight - offsetY * this.iconSize) / this.countY - this.padding)
            };
            this.createArea(0, 0);

            this.countXavatars = Math.floor((this.split.width - this.padding) / (this.iconSize + this.padding));
            this.countYavatars = Math.floor((this.split.height - 2 * this.padding) / (this.iconSize + this.padding));
            this.countPalettes = Math.floor((window.innerHeight - 3 * this.padding) / (this.iconSize + this.padding)) - 1;
            const widthSplits = this.countX * (this.split.width + this.padding) + this.padding;
            const space = window.innerWidth - widthSplits - this.iconSize - 2 * this.padding;
            this.split.offsetX = Math.round(this.iconSize + this.padding + space / 2);

            const max = 66;
            if (this.countXavatars * this.countYavatars > max) {
                if (this.countXavatars < this.countYavatars) {
                    this.countYavatars = Math.floor(max / this.countXavatars);
                } else {
                    this.countXavatars = Math.floor(max / this.countYavatars);
                }
            }
        }

        gateCreateScreen() {
            this.body.textContent = '';
            this.area = undefined;
            this.createArea(0, 0);

            this.cIcons = 5;
            this.gateCreateSidebar();
            this.gateShowColorPalettes(this.body, this.countPalettes, this.info.colorpaletteids, this.info.colorpalettes);
            this.splits = [];
            let split = 0;
            for (let iY = 0; iY < this.countY; iY++) {
                for (let iX = 0; iX < this.countX; iX++) {
                    if (this.splits.length >= this.countAll) {
                        break;
                    }
                    this.gateCreateScreenSplit(split++, iX, iY);
                    this.gateCreateScreenSplitSelect();
                }
            }
        }

        gateCreateScreenSplit(split, iX, iY) {
            let parent = this.createDOMElement('div', {
                parent: this.area,
                classnames: 'mmogame-split',
                styles: {
                    position: 'absolute',
                    left: `${this.split.offsetX + iX * (this.split.width + this.padding)}px`,
                    top: `${iY * (this.split.height + this.padding) + this.padding}px`,
                    width: `${this.split.width}px`,
                    height: `${this.split.height}px`,
                    overflow: 'hidden',
                }
            });

            const labelHeight = this.countX * this.countY > 1 ? Math.round(this.iconSize / 3) : 0;
            const sizeAvatars = this.countYavatars * (this.iconSize + this.padding);
            const restHeight = this.split.height - labelHeight - 2 * this.padding - sizeAvatars;
            let top = labelHeight + this.padding + Math.round(restHeight / 2);
            const topLabel = Math.round((top - labelHeight) / 2);
            let avatarbuttons = [];

            let pos = this.gategetavatar(split, 0);
            let maxpos = pos + this.info.numavatars[split];
            for (let i = 0; i < this.countYavatars; i++) {
                for (let j = 0; j < this.countXavatars; j++) {
                    if (pos >= maxpos) {
                        break;
                    }
                    const filepath = this.info.avatars[pos];
                    const filenameWithExt = filepath.split('/').pop();
                    const filename = filenameWithExt.split('.').slice(0, -1).join('.');

                    const btn = this.createDOMElement('img', {
                        parent: parent,
                        classnames: 'mmogame-button-avatar',
                        styles: {
                            position: 'absolute',
                            left: `${this.padding + j * (this.iconSize + this.padding)}px`,
                            top: `${top}px`,
                            width: `${this.iconSize}px`,
                            height: `${this.iconSize}px`,
                        },
                        attributes: {
                            src: 'assets/avatars/' + filepath,
                            alt: filename,
                            role: 'button',
                        },
                    });
                    const avatarid = this.info.avatarids[pos];
                    const posAvatar = pos;
                    const split = this.splits.length;
                    btn.addEventListener("click", function() {
                        this.splits[split].avatarpos = posAvatar;
                        this.gateUpdateAvatar(split, btn, avatarid);
                    }.bind(this));
                    avatarbuttons.push(btn);
                    pos++;
                }
                top += this.iconSize + this.padding;
            }

            let labelAvatar = this.createDOMElement('label', {
                parent: parent,
                classnames: 'mmogame-gate-avatar-label',
                styles: {
                    position: 'absolute',
                    font: 'FontAwesome',
                    fontSize: `${labelHeight}px`,
                    lineHeight: `${labelHeight}px`,
                    width: '0px',
                    height: `${labelHeight}px`,
                    whiteSpace: 'nowrap',
                    color: this.getContrastingColor(this.colorBackground),
                    top: `${topLabel}px`,
                    left: `${this.padding}px`,
                },
            });
            if (this.countX * this.countY > 1) {
                labelAvatar.textContent = (iX + this.countX * iY + 1);
            }

            this.splits.push(
                {
                    div: parent,
                    avatarpos: -1,
                    avatarid: null,
                    avatarbuttons: avatarbuttons,
                    labelAvatar: labelAvatar,
                    lastUpdateTime: 0,
                }
            );
        }
        gategetavatar(split, i) {
            let num = 0;
            for (let j = 0; j < split; j++) {
                num += this.info.numavatars[j];
            }
            return num + i;
        }

        gateCreateScreenSplitSelect() {
            const split = this.splits.length - 1;
            const sp = this.splits[split];

            // Selects a unique avatar for each player.
            let id;
            let selected = 0;

            for (;;) {
                id = this.info.avatarids[this.gategetavatar(split, selected)];
                let found = false;
                for (let i = 0; i < split - 1; i++) {
                    const avatarpos = this.splits[i].avatarpos;
                    if (this.info.avatarids[this.gategetavatar(i, avatarpos)] === id) {
                        found = true;
                        break;
                    }
                }
                if (!found) {
                    break;
                }
                selected++;
            }
            sp.avatarpos = selected;
            this.gateUpdateAvatar(split, sp.avatarbuttons[sp.avatarpos], id);
        }

        updateScreen() {
            requestAnimationFrame(function(t) {
                this.updateGamepads(t);
            }.bind(this));
        }

        /**
         * Creates a percentage-based grade display using createDOMElement.
         *
         * @param {any} parent
         * @param {number} left - The left position in pixels.
         * @param {boolean} showRank - .
         * */
        createDivGradePercent(parent, left, showRank) {
            const colorText = this.getContrastingColor(this.colorBackground);
            // Create the main button container.
            const divMain = this.createDOMElement('div', {
                parent: parent,
                classnames: 'mmogame-quiz-main',
                styles: {
                    position: 'absolute',
                    left: `${left}px`,
                    top: `${this.padding}px`,
                    width: `${this.iconSize}px`,
                    height: `${this.iconSize}px`,
                    border: "0px solid " + this.getColorHex(this.colorBackground),
                    boxShadow: "inset 0 0 0.125em rgba(255, 255, 255, 0.75)",
                    background: this.getColorHex(this.colorBackground),
                    color: colorText,
                    borderRadius: `${this.iconSize}px`,
                },
                attributes: {
                    disabled: true,
                    textContent: '',
                },
            });

            const cellSize = showRank ? Math.round(this.iconSize / 2) : this.iconSize;

            // Create the ranking grade label (line1).
            let lblRank;
            if (showRank) {
                lblRank = this.createDOMElement('div', {
                    parent: parent,
                    classnames: `mmogame-pwn-rank`,
                    styles: {
                        position: 'absolute',
                        left: `${left}px`,
                        width: `${this.iconSize}px`,
                        top: `${this.padding}px`,
                        height: `${cellSize}px`,
                        lineHeight: `${cellSize}px`,
                        textAlign: 'center',
                        color: colorText,
                    },
                    attributes: {
                        title: this.getStringM('js_ranking_order'),
                    },
                });
            }

            // Create the main grade label (line2).
            const lblGrade = this.createDOMElement('div', {
                parent: parent,
                classnames: `mmogame-grade`,
                styles: {
                    position: 'absolute',
                    left: `${left}px`,
                    width: `${this.iconSize}px`,
                    top: `${showRank ? this.padding + cellSize : this.padding}px`,
                    height: `${cellSize}px`,
                    lineHeight: `${cellSize}px`,
                    textAlign: 'center',
                    color: colorText,
                },
                attributes: {
                    title: this.getStringM('js_grade'),
                },
            });

            return {divMain: divMain, lblRank: lblRank, lblGrade: lblGrade, cellSize: cellSize};
        }

        moveX(timestamp, split, num, direction, steps) {
            if (split >= this.splits.length) {
                return;
            }
            let sp = this.splits[split];
            if (sp.lastUpdateTime > 0 && timestamp - sp.lastUpdateTime < this.updateDelay) {
                return;
            }
            sp.lastUpdateTime = timestamp;

            if (split >= this.splits.length) {
                return;
            }
            this.usersecondjoystick = false;
            split = (this.usersecondjoystick ? 2 : 1) * split + (num - 1);

            const avatarCount = this.countXavatars * this.countYavatars;

            let pos = this.splits[split].avatarpos;
            let id;
            for (; ;) {
                pos = (pos + direction * steps + avatarCount) % avatarCount;
                id = this.info.avatarids[this.gategetavatar(split, pos)];
                let found = false;
                const playerCount = this.splits.length;
                for (let i = 0; i < playerCount; i++) {
                    if (i === split) {
                        continue;
                    }
                    const newid = this.splits[i].avatarid;
                    if (newid === id) {
                        found = true;
                    }
                }
                if (found === false) {
                    this.splits[split].avatarpos = pos;
                    this.splits[split].avatarid = id;
                    break;
                }
            }
            this.gateUpdateAvatar(split, this.splits[split].avatarbuttons[pos], id);
        }

        moveY(timestamp, split, num, direction, steps) {
            this.moveX(timestamp, split, num, direction, steps * this.countXavatars);
        }

        updateGamepad(timestamp, split, gamepad) {
            const axes = gamepad.axes;
            // Using https://luser.github.io/gamepadtest/.
            // Left stick X.
            const axisX1 = axes && axes[0] !== undefined ? axes[0] : 0;
            // Left stick Y.
            const axisY1 = axes && axes[1] !== undefined ? axes[1] : 0;

            if (axisX1 < -0.5) {
                this.moveX(timestamp, split, 1, -1, 1);
            }
            if (axisX1 > 0.5) {
                this.moveX(timestamp, split, 1, 1, 1);
            }
            if (axisY1 < -0.5) {
                this.moveY(timestamp, split, 1, -1, 1);
            }
            if (axisY1 > 0.5) {
                this.moveY(timestamp, split, 1, 1, 1);
            }
        }

        gateCreateSidebar() {
            const btn = this.createDOMElement('img', {
                parent: this.body,
                classnames: 'mmogame-button-run',
                styles: {
                    position: 'absolute',
                    left: `${this.padding}px`,
                    top: `${this.padding}px`,
                    width: `${this.iconSize}px`,
                    height: `${this.iconSize}px`,
                },
                attributes: {
                    src: 'assets/start.svg',
                    alt: 'start',
                    role: 'button',
                },
            });
            btn.addEventListener(
                "click",
                function() {
                    this.play();
                }.bind(this)
            );

            this.gateInfo = this.createDOMElement('div', {
                parent: this.body,
                classnames: 'mmogame-split-info',
                styles: {
                    position: 'absolute',
                    left: `0`,
                    top: `${this.iconSize + 2 * this.padding}px`,
                    width: `${this.iconSize}px`,
                    height: `${this.iconSize}px`,
                    textAlign: 'right',
                    color: this.getContrastingColor(this.colorBackground),
                },
            });

            const sel = this.createDOMElement('select', {
                parent: this.body,
                classnames: 'mmogame-select-split',
                styles: {
                    position: 'absolute',
                    left: `${this.padding}px`,
                    top: `${this.iconSize + 2 * this.padding}px`,
                    textAlign: 'left',
                }
            });
            for (let i = 1; i <= (this.maxSeats ?? 9); i++) {
                const option = document.createElement("option");
                option.value = i;
                option.text = i;
                if (i - this.countAll === 0) {
                    option.selected = true;
                }
                sel.appendChild(option);
            }
            sel.addEventListener(
                "change",
                function() {
                    this.countAll = sel.value;
                    this.countY = Math.round(Math.sqrt(this.countAll));
                    this.countX = Math.ceil(this.countAll / this.countY);

                    this.body.textContent = '';
                    this.area = undefined;

                    this.computeSizes(0);
                    this.gateSendStartSessions();
                }.bind(this)
            );
        }

        gateSendStartSessions() {
            require(['core/ajax'], function(Ajax) {
                // Defining the parameters to be passed to the service.
                let params = {
                    mmogameid: this.mmogameid,
                    kinduser: this.kinduser,
                    user: this.user,
                    pin: this.pin,
                    countsplit: this.countAll,
                    countpalettes: this.countPalettes,
                    countavatars: this.countXavatars * this.countYavatars,
                };
                // Calling the service through the Moodle AJAX API.
                let startSessions = Ajax.call([{
                    methodname: 'mod_mmogame_start_sessions',
                    args: params
                }], true, this.kinduser !== 'guid');
                // Handling the response.
                startSessions[0].done(
                    function(response) {
                        const avatarids = response.avatarids;
                        const avatars = response.avatars;
                        const colorpaletteids = response.colorpaletteids;
                        const colorpalettes = response.colorpalettes;
                        const numavatars = response.numavatars;
                        const sessionkeys = response.sessionkeys;

                        this.info = {
                            avatarids: avatarids,
                            avatars: avatars,
                            colorpaletteids: colorpaletteids,
                            colorpalettes: colorpalettes,
                            numavatars: numavatars,
                        };
                        this.sessionkeys = sessionkeys;
                        this.gateCreateScreen();
                    }.bind(this)
                ).fail(function(error) {
                    this.showError('gateSendStartSessions', error);
                    return error;
                }.bind(this));
            }.bind(this));
        }

        async gateOpen(mmogameid, pin, kinduser, user) {
            this.mmogameid = mmogameid;
            this.pin = pin;
            this.kinduser = kinduser;
            this.screen = 0;

            if (this.kinduser === 'guid') {
                let option = await this.getOption('guid' + mmogameid);

                if (option === null) {
                    this.user = this.createUuid();
                    this.setOption('guid' + mmogameid, {value: this.user});
                } else {
                    this.user = option.value;
                }
            } else {
                this.user = user;
            }
            this.gateSendStartSessions();
        }

        createDivMessageStart(message) {
            if (this.divMessageHelp !== undefined) {
                return;
            }
            if (this.area !== undefined) {
                this.area.remove();
                this.area = undefined;
            }

            let left = this.padding;
            let top = this.areaRect.top;
            let width = window.innerWidth - 2 * this.padding;
            let height = window.innerHeight - this.padding - top;

            let height1 = height / 8;

            this.createDivMessageDo('mmogame-message-start', left, top, width, height, message, height1);

            top += (height1 - this.divMessage.scrollHeight) / 2;
            this.divMessage.style.top = top + "px";

            let div = document.createElement("div");
            div.style.position = "absolute";
            div.style.left = left + "px";
            div.style.textAlign = "left";
            div.style.width = (width - 2 * this.padding) + "px";
            div.style.paddingLeft = this.padding + "px";
            div.style.paddingRight = this.padding + "px";

            div.style.color = this.getContrastingColor(this.colorBackground2);
            top = this.iconSize + 3 * this.padding + height1;
            div.style.top = (top + this.padding) + "px";
            div.style.height = (height - height1) + "px";
            this.divMessageHelp = div;
            this.body.appendChild(this.divMessageHelp);

            this.showHelpScreen(div, (width - 2 * this.padding), (height - height1));
        }

        createDivMessageDo(classnames, left, top, width, height, message, heightmessage) {
            if (this.divMessageBackground === undefined) {
                let div = this.createDiv(this.body, classnames, left, top, width, height);
                div.style.background = this.getColorHex(this.colorBackground2);
                this.divMessageBackground = div;
            }

            if (this.divMessage === undefined) {
                let div = document.createElement("div");
                div.style.position = "absolute";
                div.style.left = left + "px";
                div.style.textAlign = "center";
                div.style.width = (width - 2 * this.padding) + "px";
                div.style.paddingLeft = this.padding + "px";
                div.style.paddingRight = this.padding + "px";

                div.style.background = this.getColorHex(this.colorBackground2);
                div.style.color = this.getContrastingColor(this.colorBackground2);
                this.divMessage = div;
            }
            this.divMessage.innerHTML = this.sanitizeFormattingHtml(message);
            this.body.appendChild(this.divMessage);
            this.autoResizeText(this.divMessage, width, heightmessage, false, this.minFontSize, this.maxFontSize, 0.5);
        }
    };
});
