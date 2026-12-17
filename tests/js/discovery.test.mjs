/* Discovery in the browser (public_html/js/discovery.js): which fun fact is due, how often,
 * and the voice commands. Distances are metres along the route; times are milliseconds. */
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { AI_NOTE, DiscoveryScheduler, FACT_INTERVAL_MS, detectDiscoveryCommand, detectRestAreaCommand, factText } from '../../public_html/js/discovery.js';

const MILE = 1609.344;
const MINUTE = 60 * 1000;

const texas = { key: 'state:texas', kind: 'state', name: 'Texas', place_ref: 'state:texas', along_m: 26 * MILE, until_m: 56 * MILE, facts: [{ id: 1, text: 'Texas was its own country for nearly ten years.' }, { id: 2, text: 'Texas has more farms than any other state.' }] };
const elPaso = { key: 'town:texas:el-paso', kind: 'town', name: 'El Paso', place_ref: 'town:texas:el-paso', along_m: 30 * MILE, until_m: 46 * MILE, facts: [{ id: 3, text: 'El Paso sits beside the Rio Grande.' }, { id: 4, text: 'The Franklin Mountains run through the city.' }] };
const cristoRey = { key: 'landmark:node1', kind: 'landmark', name: 'Cristo Rey', place_ref: 'osm:node1', along_m: 39 * MILE, until_m: 41 * MILE, facts: [{ id: 5, text: 'A limestone statue stands on its summit.' }] };

function scheduler(frequency = 'occasional', start = 0) {
	let now = start;
	const discovery = new DiscoveryScheduler({ frequency, now: () => now });
	discovery.update([texas, elPaso, cristoRey]);
	return { discovery, at: (ms) => { now = ms; } };
}

describe('voice commands', () => {
	test('"tell me more" and "that\'s wrong", short phrases only', () => {
		assert.equal(detectDiscoveryCommand('Tell me more'), 'more');
		assert.equal(detectDiscoveryCommand('tell me another fact'), 'more');
		assert.equal(detectDiscoveryCommand('That\'s wrong'), 'wrong');
		assert.equal(detectDiscoveryCommand('that’s not true'), 'wrong');
		assert.equal(detectDiscoveryCommand('that is incorrect'), 'wrong');
		assert.equal(detectDiscoveryCommand('Emily the answer is wrong way'), null);
		assert.equal(detectDiscoveryCommand('Alex I think the wrong one was the Rio Grande in that old story'), null);
		assert.equal(detectDiscoveryCommand(''), null);
	});

	test('"next rest area?"', () => {
		assert.equal(detectRestAreaCommand('next rest area?'), true);
		assert.equal(detectRestAreaCommand('Where is the next rest stop'), true);
		assert.equal(detectRestAreaCommand('what\'s ahead'), false);
	});
});

describe('which fact, when', () => {
	test('a state line says welcome, a town says now entering, a landmark says coming up', () => {
		assert.equal(factText(texas, texas.facts[0]), 'Welcome to Texas. Texas was its own country for nearly ten years.');
		assert.equal(factText(elPaso, elPaso.facts[0]), 'Now entering El Paso. El Paso sits beside the Rio Grande.');
		assert.equal(factText(cristoRey, cristoRey.facts[0]), 'Coming up, Cristo Rey. A limestone statue stands on its summit.');
	});

	test('the first fact of a drive says facts are written by AI and can be wrong', () => {
		const { discovery } = scheduler();
		const due = discovery.due(27 * MILE);
		assert.equal(due.text, `Welcome to Texas. Texas was its own country for nearly ten years. ${AI_NOTE}`);
		discovery.markSpoken(due);
		assert.doesNotMatch(discovery.due(31 * MILE, 21 * MINUTE).text, /written by AI/, 'Once a drive.');
	});

	test('occasional: one every 20 minutes at most; a town can still be said later while the route is in it', () => {
		const { discovery, at } = scheduler('occasional');
		assert.equal(discovery.due(20 * MILE), null, 'Nothing before the state line.');

		const first = discovery.due(27 * MILE);
		assert.equal(first.trigger.key, 'state:texas');
		discovery.markSpoken(first);

		at(6 * MINUTE);
		assert.equal(discovery.due(31 * MILE), null, 'Too soon after Texas.');
		at(20 * MINUTE);
		const town = discovery.due(44 * MILE);
		assert.equal(town.trigger.key, 'town:texas:el-paso', 'Still in El Paso 20 minutes on.');
		discovery.markSpoken(town);

		at(45 * MINUTE);
		assert.equal(discovery.due(50 * MILE), null, 'El Paso left behind, Texas already said.');
	});

	test('regular: every 10 minutes; off: never', () => {
		const regular = scheduler('regular');
		regular.discovery.markSpoken(regular.discovery.due(27 * MILE));
		regular.at(10 * MINUTE);
		assert.equal(regular.discovery.due(31 * MILE).trigger.name, 'El Paso');
		assert.equal(FACT_INTERVAL_MS.regular, 10 * MINUTE);

		const off = scheduler('off');
		assert.equal(off.discovery.due(27 * MILE), null);
	});

	test('Road Battle\'s own facts count toward the limit', () => {
		const { discovery, at } = scheduler('regular');
		discovery.noteFact(0);
		at(5 * MINUTE);
		assert.equal(discovery.due(27 * MILE), null);
		at(10 * MINUTE);
		assert.equal(discovery.due(27 * MILE).trigger.name, 'Texas');
	});

	test('a fact cut off by a turn prompt is tried once more, and the gap counts from before it', () => {
		const { discovery, at } = scheduler('regular');
		const due = discovery.due(27 * MILE);
		discovery.markSpoken(due);
		assert.equal(discovery.interrupted(due), true);
		at(1000);
		assert.equal(discovery.due(27.5 * MILE).fact.id, 1);
		const again = discovery.due(27.5 * MILE);
		discovery.markSpoken(again);
		assert.equal(discovery.interrupted(again), false, 'Only once.');
	});
});

describe('tell me more, that\'s wrong', () => {
	test('"tell me more" gives another fact about the last place, then says when there are none', () => {
		const { discovery, at } = scheduler('regular');
		at(60 * MINUTE);
		const town = discovery.due(31 * MILE);
		assert.equal(town.trigger.name, 'Texas', 'The state line first.');
		discovery.markSpoken(town);

		const more = discovery.more(31 * MILE);
		assert.equal(more.text, 'More about Texas. Texas has more farms than any other state.');
		discovery.markSpoken(more);
		assert.equal(discovery.more(31 * MILE).text, 'That\'s all I have about Texas for now.');
	});

	test('with nothing said lately, it is about where the car is, a town before its state', () => {
		const { discovery } = scheduler();
		assert.equal(discovery.more(33 * MILE).trigger.name, 'El Paso');
		assert.equal(discovery.more(10 * MILE).text, 'I don\'t have anything about where you are right now.');
	});

	test('"that\'s wrong" is about the last fact said, within 5 minutes', () => {
		const { discovery, at } = scheduler();
		assert.equal(discovery.flagTarget(), null);
		discovery.markSpoken(discovery.due(27 * MILE));
		assert.equal(discovery.flagTarget().id, 1);
		at(6 * MINUTE);
		assert.equal(discovery.flagTarget(), null);
	});
});
