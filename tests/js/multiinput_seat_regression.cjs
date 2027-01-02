// GNU GPL v3 or later. Exercise actual game keyboard methods with a forced third seat.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
function load(game, format) {
    const name = game === 'anagram' ? game : 'mmogametype' + game + 'split';
    const file = path.join(root, 'type', game, 'amd', format, name + (format === 'src' ? '.js' : '.min.js'));
    let result;
    vm.runInNewContext(fs.readFileSync(file, 'utf8'), {
        define(...args) {result = args.at(-1)(class {}, {}, {create: () => ({})});},
        document: {activeElement: null},
        KeyboardEvent: {DOM_KEY_LOCATION_NUMPAD: 3},
        console
    }, {filename:file});
    return result.prototype;
}
function event(key, code) {
    return {key, code, location:0, target:{tagName:'SECTION'}, preventDefault() {this.prevented=true;}};
}
for (const format of ['src','build']) {
    const seats = Array.from({length:4}, (_, i) => ({i, board:{words:[{}]}, pool:[0,1]}));
    const hits=[];
    function check(game, method, data, e, expected) {
        hits.length=0;
        load(game, format)[method].call(data,e,2);
        assert.equal(hits.length,1,game);
        assert.equal(hits[0][0],2,game);
        assert.equal(hits[0][1],expected,game);
        assert.ok(e.prevented,game);
        console.log('PASS '+format+' '+game+' third physical keyboard, no legacy seat heuristic');
    }
    const hit = (seat, value) => hits.push([seat.i,value]);
    check('anagram','keydown',{splits:seats,screen:1,state:1,focusSlot:0, pick:hit}, event('1','Digit1'),0);
    check('crossword','keydown',{splits:seats,screen:2,state:1,countAll:4,active:0,typeLetter:hit},event('a','KeyA'),'A');
    check('pwn','keyDown',{players:seats,phase:'playing',mode:'split',help:{open:false},available:()=>true,aim:hit},event('3','Digit3'),3);
    const snakeSeats=seats.map(seat=>({...seat,options:[{click:()=>hit(seat,1)}]}));
    check('snakes','keyDown',{players:snakeSeats,phase:'playing',countAll:4,help:{open:false}},event('1','Digit1'),1);
    // Short-answer fields have independent drafts and no shared DOM focus.
    for (const seat of snakeSeats) {
        seat.input = {value:'',maxLength:250};
        seat.board = {active:true,locked:false};
    }
    const snakeGame = {players:snakeSeats,phase:'playing',countAll:4,help:{open:false},
        transmit(action, seat, payload) {hits.push([seat.i,payload.response]);}};
    const snakeKey = load('snakes',format).keyDown;
    snakeKey.call(snakeGame,event('α','KeyA'),2);
    snakeKey.call(snakeGame,event('β','KeyB'),1);
    snakeKey.call(snakeGame,event('Enter','Enter'),2);
    assert.equal(snakeSeats[2].input.value,'α');
    assert.equal(snakeSeats[1].input.value,'β');
    assert.deepEqual(hits.at(-1),[2,'α']);
    console.log('PASS '+format+' Snakes independent short-answer drafts');
    for(const game of ['syllable','wordsearch']) {
        check(game,'keyDown',{players:seats,phase:'playing',countAll:4,help:{open:false},command:hit},event('ArrowLeft','ArrowLeft'),4);
    }
}
