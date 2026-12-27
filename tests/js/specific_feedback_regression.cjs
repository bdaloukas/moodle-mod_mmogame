// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU GPL v3 or later.
// Exercise answer-specific reviews in both shipped AMD forms, without a Moodle server.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');

function element(tag) {
    return {
        tag, children: [], style: {}, attrs: {}, textContent: '', className: '',
        appendChild(x) { this.children.push(x); x.parent = this; return x; },
        append(...items) { items.forEach(item => this.appendChild(item)); },
        remove() { if (this.parent) { this.parent.children = this.parent.children.filter(x => x !== this); } },
        setAttribute(k, v) { this.attrs[k] = v; },
        addEventListener() {},
        querySelector(selector) { return this.children.find(x => '.' + x.className === selector); },
        set innerHTML(_) { throw Error('Feedback must be text, not HTML'); },
    };
}
function load(type, module, format, context, dependencies) {
    let exported;
    context.define = (...args) => { exported = args.at(-1)(...args.at(-2).map(d => dependencies[d] || {})); };
    vm.runInContext(fs.readFileSync(path.join(root, 'type', type, 'amd', format,
        module + (format === 'build' ? '.min.js' : '.js')), 'utf8'), context);
    return exported;
}
for (const format of ['src', 'build']) {
    let call, done, failed;
    const context = vm.createContext({
        document: {createElement: element},
        M: {util: {get_string: k => k}},
        require: (deps, callback) => callback({
            call(requests) {
                call = requests[0];
                return [{done(fn) {done = fn;return this;}, fail(fn) {failed = fn;return this;}}];
            },
        }),
    });
    class Base {
        constructor() {this.padding = 4;}
        getColorHex() {return '#fff';}
        getContrastingColor() {return '#111';}
    }
    const Quiz = load('quiz', 'mmogametypequiz', format, context, {'mod_mmogame/mmogameui': Base});
    const q = new Quiz('alone');
    q.area = element('div');
    q.areaRect = {width: 500};
    q.stripTop = 300;
    q.answersID = ['1', '2']; q.answerid = '2';
    q.aItemLabel = [{textContent: 'Correct'}, {textContent: 'Wrong'}];
    q.showSpecificFeedback({iscorrect: 1, specificfeedback: 'Should not show'});
    q.showSpecificFeedback({iscorrect: 0});
    assert.equal(q.area.children.length, 0);
    q.showSpecificFeedback({iscorrect: 0, correct: '1', specificfeedback: '<b>literal</b>'});
    const panel = q.area.children[0];
    assert.equal(panel.attrs.role, 'status');
    assert.equal(panel.style.overflow, 'auto');
    assert.equal(panel.children.at(-1).textContent, '<b>literal</b>');
    assert.ok(panel.children.some(x => x.textContent.includes('Correct')));
    assert.ok(panel.children.some(x => x.textContent.includes('Wrong')));
    console.log('PASS ' + format + ' Quiz individual: opt-in effect, correct/wrong options, safe selected feedback');

    const Split = load('quiz', 'mmogametypequizsplit', format, context, {'mmogametype_quiz/mmogametypequiz': Quiz,
        'mod_mmogame/mmogamesplit': Quiz});
    // Test actual prototype methods without constructing the full station.
    const s = Object.create(Split.prototype);
    s.padding=4;s.kinduser='guid';s.sessionkeys=['a'.repeat(64), 'b'.repeat(64)];
    s.getColorHex=()=> '#fff';s.getContrastingColor=()=> '#111';s.getStringT=k=>k;
    s.showNextQuestion=()=>{throw Error('Must wait for server');};
    const seat={position:1, parent:element('div'), definitionTop:10,definitionWidth:150,definitionHeight:90,
        attempts:[{attemptkey:'next'}],server:[
            {attemptkey:'first',answer:'1',tools:0,timestart:1,timeanswer:2},
            {attemptkey:'next',answer:'2',tools:0,timestart:3,timeanswer:4}
        ],isWaitingContinue:true};
    s.splits=[{},seat];
    s.requestSpecificFeedback(seat);
    assert.equal(call.methodname,'mmogametype_quiz_send_answers_split');
    assert.equal(call.args.feedbackonly,true);
    assert.equal(call.args.sessionkeys,[s.sessionkeys[1],s.sessionkeys[1]].join(','));
    assert.equal(call.args.attemptkeys,'first,next');
    assert.equal(seat.feedbackPending,true);
    s.continueAnswer(1);
    assert.equal(seat.attempts.length,1);
    assert.equal(seat.parent.children.length,0);
    done({feedbacksaved:true,specificfeedback:'Selected explanation'});
    assert.equal(seat.server.length,0);
    assert.equal(seat.feedbackPending,false);
    assert.equal(seat.parent.children[0].children.at(-1).textContent,'Selected explanation');
    s.removeCorrectIcons(seat);
    assert.equal(seat.parent.children.length,0);
    seat.server.push({attemptkey:'next',answer:'2',tools:0,timestart:3,timeanswer:4});
    s.requestSpecificFeedback(seat);failed();
    assert.equal(seat.server.length,1);
    assert.equal(seat.feedbackPending,false);
    assert.equal(seat.parent.children[0].children.at(-1).textContent,'js_feedback_unavailable');
    console.log('PASS ' + format + ' Quiz Split: per-seat submit barrier, ordered queue, server feedback, cleanup and retry');

    const Snakes = load('snakes', 'mmogametypesnakessplit', format, context,
        {'mod_mmogame/mmogamesplit':Base,'mmogametype_snakes/board':{create:()=>({})}});
    const snakes=Object.create(Snakes.prototype);snakes.countAll=2;
    const review=element('div');
    const active=[
        {i:0,board:{answer:{correct:false,choice:1,specificfeedback:'<img> literal'}, choices:['Right','Wrong'],solution:'Right'}},
        {i:1,board:{answer:{correct:true,choice:0,specificfeedback:'Never display'},choices:['Right','Wrong'],solution:'Right'}}
    ];
    snakes.review(review,[],active,active[0]);
    const rows=review.children[0].children;
    assert.equal(rows[0].children.find(x=>x.className==='snk-specificfeedback').textContent,'<img> literal');
    assert.equal(rows[1].children.some(x=>x.className==='snk-specificfeedback'),false);
    console.log('PASS ' + format + ' Snakes: wrong seat only, exact text rendered safely');
}
