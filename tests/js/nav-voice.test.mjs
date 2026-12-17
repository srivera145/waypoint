/* NavVoice's channels: maneuver prompts, then Look Ahead alerts, then Road Battle. */
import { test, describe, beforeEach, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { NavVoice } from '../../public_html/js/nav-voice.js';
import { FakeSynth, FakeUtterance } from './support/fake-speech.mjs';

describe('the game channel', () => {
	let synth;
	let voice;

	beforeEach(() => {
		mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
		synth = new FakeSynth();
		voice = new NavVoice({ storageKey: 'test', synth, Utterance: FakeUtterance, now: () => Date.now() });
	});

	afterEach(() => mock.timers.reset());

	/** The mocked clock forward in small steps, so timers set along the way run too. */
	const advance = (ms) => {
		for (let t = 0; t < ms; t += 100) {
			mock.timers.tick(100);
		}
	};

	test('a maneuver prompt cuts the game off and drops what it had waiting', () => {
		const outcomes = [];
		voice.speak('Round one. Which lake is the largest?', 'game', { onDone: (outcome) => outcomes.push(['question', outcome]) });
		voice.speak('The answer was Superior.', 'game', { onDone: (outcome) => outcomes.push(['answer', outcome]) });
		mock.timers.tick(600);

		voice.speak('In half a mile, turn right.', 'alert');

		assert.deepEqual(outcomes, [['answer', 'dropped'], ['question', 'interrupted']]);
		assert.equal(voice.current.kind, 'alert');
		assert.equal(synth.overlaps, 0);
	});

	test('the game never jumps a maneuver prompt, and gives up its waiting lines to one', () => {
		const outcomes = [];
		voice.speak('Continue for 5 miles.', 'post');
		voice.speak('Round two.', 'game', { onDone: (outcome) => outcomes.push(outcome) });
		voice.speak('Turn left now.', 'prepare');
		advance(10000);

		assert.deepEqual(synth.spoken.map((entry) => entry.text), ['Continue for 5 miles.', 'Turn left now.']);
		assert.deepEqual(outcomes, ['dropped'], 'The game hears its line was dropped, and asks again.');
	});

	test('alerts wait while a round is in play; an urgent closure does not', () => {
		let roundActive = true;
		voice.holdAlerts = () => roundActive;
		voice.speak('Heavy rain in about 40 miles.', 'lookahead');

		assert.equal(voice.current, null, 'Held.');
		assert.equal(voice.busyWithGuidance, false, 'A held alert is not guidance being said.');
		assert.equal(voice.guidanceWaiting, true);

		voice.speak('Which state?', 'game');
		assert.equal(voice.current.kind, 'game');

		voice.speak('Road closed in about 10 miles.', 'lookahead', { urgent: true });
		assert.equal(voice.current.text, 'Road closed in about 10 miles.', 'The closure cut in.');

		advance(5000);
		assert.equal(voice.current, null, 'The rain alert is still held.');

		roundActive = false;
		voice.release();
		assert.equal(voice.current.text, 'Heavy rain in about 40 miles.');
	});

	test('alerts and maneuvers go before game lines waiting in the queue', () => {
		voice.speak('Emily got it!', 'game');
		voice.speak('Lake Superior is the largest.', 'game');
		voice.speak('Fuel gap ahead.', 'lookahead');
		advance(30000);

		assert.deepEqual(synth.spoken.map((entry) => entry.text), ['Emily got it!', 'Fuel gap ahead.', 'Lake Superior is the largest.']);
	});

	test('speech events tell the game what started', () => {
		const events = [];
		voice.onSpeech((event) => events.push(`${event.type}:${event.kind}`));
		voice.speak('Round three.', 'game');
		voice.speak('Rerouting.', 'now');
		advance(5000);

		assert.deepEqual(events, ['start:game', 'end:game', 'start:now', 'end:now']);
	});
});

describe('the discovery channel (fun facts)', () => {
	let synth;
	let voice;

	beforeEach(() => {
		mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
		synth = new FakeSynth();
		voice = new NavVoice({ storageKey: 'test', synth, Utterance: FakeUtterance, now: () => Date.now() });
	});

	afterEach(() => mock.timers.reset());

	const advance = (ms) => {
		for (let t = 0; t < ms; t += 100) {
			mock.timers.tick(100);
		}
	};

	test('any turn prompt or Look Ahead alert, urgent or not, cuts a fact off', () => {
		const outcomes = [];
		voice.speak('Now entering El Paso. El Paso sits beside the Rio Grande.', 'discovery', { onDone: (outcome) => outcomes.push(outcome) });
		advance(300);
		voice.speak('Eastbound rest area in 10 miles.', 'lookahead');
		advance(5000);

		assert.deepEqual(outcomes, ['interrupted']);
		assert.equal(synth.spoken.at(-1).text, 'Eastbound rest area in 10 miles.');

		voice.speak('A fact.', 'discovery', { onDone: (outcome) => outcomes.push(outcome) });
		advance(100);
		voice.speak('In half a mile, turn right.', 'prepare');
		advance(5000);
		assert.deepEqual(outcomes, ['interrupted', 'interrupted']);
		assert.equal(synth.overlaps, 0);
	});

	test('a fact never counts as guidance, so an alert never waits for one', () => {
		voice.speak('Welcome to Texas. A fact.', 'discovery');
		assert.equal(voice.busy, true);
		assert.equal(voice.busyWithGuidance, false);
		assert.equal(voice.guidanceWaiting, false);
	});
});
