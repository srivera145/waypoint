/* Listening, shared by Road Battle and Ask (public_html/js/listening.js): outcome counts sent in
 * batches, never words, and the "heard" caption. */
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { OutcomeCounter, heardCaption } from '../../public_html/js/listening.js';

describe('outcome counts', () => {
	test('counted by context and outcome, sent every couple of minutes, kept if sending fails', async () => {
		let now = 0;
		let fail = true;
		const sent = [];
		const counter = new OutcomeCounter({ now: () => now, send: async (counts) => { sent.push(counts); return !fail; } });

		counter.add('game', 'heard');
		counter.add('game', 'heard');
		counter.add('ask', 'not_heard');
		counter.add('game', 'misheard');
		assert.equal(counter.due(), false);
		now = 2 * 60 * 1000;
		assert.equal(counter.due(), true);

		assert.equal(await counter.flush(), false);
		assert.deepEqual(sent[0], [{ context: 'game', outcome: 'heard', count: 2 }, { context: 'ask', outcome: 'not_heard', count: 1 }]);
		fail = false;
		counter.add('game', 'low_confidence');
		assert.equal(await counter.flush(), true);
		assert.deepEqual(sent[1].find((row) => row.outcome === 'heard'), { context: 'game', outcome: 'heard', count: 2 });
		assert.equal(counter.pending, false);
		assert.ok(sent.flat().every((row) => Object.keys(row).join() === 'context,outcome,count'), 'Counts only.');
	});
});

describe('the heard caption', () => {
	test('shows what was heard with why it didn\'t count, then hides', () => {
		const timers = { pending: null, setTimeout(fn) { this.pending = fn; return 1; }, clearTimeout() {} };
		const node = (hidden = true) => ({ hidden, textContent: '' });
		const text = node(false);
		const note = node();
		const element = { hidden: true, querySelector: (selector) => (selector === '[data-heard-text]' ? text : note) };
		const caption = heardCaption(element, { timers });

		caption.show('Emily Rio Grande', null);
		assert.equal(element.hidden, false);
		assert.equal(text.textContent, '“Emily Rio Grande”');
		assert.equal(note.hidden, true);

		caption.show('Rio Grande', 'No player\'s name heard');
		assert.equal(note.textContent, 'No player\'s name heard');
		assert.equal(note.hidden, false);
		timers.pending();
		assert.equal(element.hidden, true);
		assert.doesNotThrow(() => heardCaption(null).show('x'));
	});
});
