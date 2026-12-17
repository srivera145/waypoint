// Tests for public_html/js/overnight.js: the Overnight voice commands and what is said and shown.
//   node --test "tests/js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { CHOOSE_WITHIN_MS, DEFAULT_RANGE_H, chosenText, detectOvernight, hookupStatus, notInListText, overnightSummary, rangeFrom, resultFacts, spokenName, spokenPicks, spokenTime } from '../../public_html/js/overnight.js';
import { detectCommand } from '../../public_html/js/rb-callouts.js';

const MILE = 1609.344;

function result(name, miles, minutes, overrides = {}) {
	return {
		ref: `stop:${name.length}`,
		kind: 'stop',
		name,
		brand: null,
		short_name: name,
		distance_m: miles * MILE,
		time_s: minutes * 60,
		offset_m: 0,
		rv_hookups: 'unknown',
		hookup_types: [],
		sites: null,
		reservable: 'unknown',
		reservation_url: null,
		confirmed_by: null,
		last_verified: null,
		...overrides,
	};
}

const LOVES = result('Love\'s Travel Stop #512', 48, 45, { rank: 0, brand: 'Love\'s', short_name: 'Love\'s', rv_hookups: 'yes', hookup_types: ['30A', '50A', 'water'], sites: 6, reservable: 'yes', confirmed_by: 'admin', last_verified: '2026-12-10' });
const CAMP = result('Sam Houston Jones State Park', 61, 58, { rank: 2, kind: 'campground', reservable: 'unknown' });
const LOT = result('Sulphur RV Lot', 70, 66, { rank: 1, rv_hookups: 'no' });
const UNNAMED = result('Unnamed campground', 16, 16, { rank: 3, kind: 'campground', short_name: 'Campground' });

describe('voice commands', () => {
	test('finding a place for the night, said many ways', () => {
		for (const said of [
			'Find a place to stop for the night',
			'find a place to stop for the night',
			'Hey, where can we stop for the night?',
			'somewhere to stay tonight',
			'find an overnight stop',
			'find RV hookups',
			'any campgrounds nearby',
			'where can I park overnight',
		]) {
			assert.deepEqual(detectOvernight(said), { command: 'overnight', hours: null }, said);
		}
	});

	test('a range can be said too', () => {
		assert.deepEqual(detectOvernight('find a place to stop for the night in the next three hours'), { command: 'overnight', hours: 3 });
		assert.deepEqual(detectOvernight('place to stop for the night within 1 hour'), { command: 'overnight', hours: 1 });
		assert.deepEqual(detectOvernight('somewhere to stop tonight in the next hour'), { command: 'overnight', hours: null }, '"the next hour" has no number: the range picked stands.');
	});

	test('choosing from the list just spoken', () => {
		assert.deepEqual(detectOvernight('take me to the first one'), { command: 'choose', index: 0 });
		assert.deepEqual(detectOvernight('Take me to the second one.'), { command: 'choose', index: 1 });
		assert.deepEqual(detectOvernight('go to number three'), { command: 'choose', index: 2 });
		assert.deepEqual(detectOvernight('the first one'), { command: 'choose', index: 0 });
		assert.deepEqual(detectOvernight('cancel the stop'), { command: 'cancel_stop' });
	});

	test('other things are not overnight commands, and stay what they were', () => {
		for (const said of ['what\'s ahead', 'Emily the first president was Washington', 'pause game', 'skip', 'the night watch']) {
			assert.equal(detectOvernight(said), null, said);
		}

		assert.equal(detectCommand('what\'s ahead'), 'ahead');
	});
});

describe('what the voice says', () => {
	test('the summary: soonest first, hookups as they stand, then how to pick one', () => {
		const text = overnightSummary([LOVES, CAMP, LOT, result('Fourth', 90, 85)]);

		assert.equal(text, 'Three options ahead. '
			+ 'Love\'s with RV hookups in 48 miles, about 45 minutes. '
			+ 'Sam Houston Jones State Park, RV hookups unknown, in 61 miles, about 1 hour. '
			+ 'Sulphur RV Lot, no RV hookups, in 70 miles, about 1 hour 5 minutes. '
			+ 'To go to one, tap Ask and say which, like: take me to the first one.');
	});

	test('the voice reads the best three, soonest first: never just the nearest unnamed campgrounds', () => {
		const results = [UNNAMED, { ...UNNAMED, ref: 'osm:2', time_s: 17 * 60 }, { ...UNNAMED, ref: 'osm:3', time_s: 18 * 60 }, LOVES, CAMP];
		const picks = spokenPicks(results);

		assert.deepEqual(picks.map((r) => r.name), ['Unnamed campground', 'Love\'s Travel Stop #512', 'Sam Houston Jones State Park']);
		assert.match(overnightSummary(results), /^Three options ahead\. Unnamed campground, RV hookups unknown, in 16 miles, about 16 minutes\. Love's with RV hookups in 48 miles/);
	});

	test('unknown hookups are never said as anything else', () => {
		const text = overnightSummary([CAMP]);
		assert.match(text, /RV hookups unknown/);
		assert.doesNotMatch(text, /with RV hookups|likely|probably/);
		assert.match(text, /^One option ahead\./);
	});

	test('nothing found, or the search failed', () => {
		assert.equal(overnightSummary([], { rangeH: 2 }), 'No places to stop for the night in the next 2 hours of driving.');
		assert.equal(overnightSummary([], { rangeH: 1 }), 'No places to stop for the night in the next 1 hour of driving.');
		assert.equal(overnightSummary([], { failed: true }), 'The overnight search isn\'t available right now.');
	});

	test('times and names', () => {
		assert.equal(spokenTime(7 * 60), 'about 7 minutes');
		assert.equal(spokenTime(44 * 60), 'about 45 minutes');
		assert.equal(spokenTime(61 * 60), 'about 1 hour');
		assert.equal(spokenTime(128 * 60), 'about 2 hours 10 minutes');
		assert.equal(spokenName(LOVES), 'Love\'s');
		assert.equal(spokenName(CAMP), 'Sam Houston Jones State Park');
		assert.equal(chosenText(LOVES), 'Going to Love\'s, 48 miles ahead. It\'s added as a stop.');
		assert.equal(chosenText(LOVES, 'metric'), 'Going to Love\'s, 77 kilometres ahead. It\'s added as a stop.');
	});

	test('asking for one that wasn\'t in the list', () => {
		assert.equal(notInListText(0), 'There\'s no list to choose from. Ask for a place to stop for the night first.');
		assert.equal(notInListText(1), 'There was only one option.');
		assert.equal(notInListText(2), 'There were only two options.');
		assert.ok(CHOOSE_WITHIN_MS >= 60000);
	});
});

describe('what the sheet shows', () => {
	test('hookups: confirmed (and by whom), none, or unknown', () => {
		assert.deepEqual(hookupStatus(LOVES), { text: 'RV hookups confirmed · checked 2026-12-10', tone: 'good' });
		assert.deepEqual(hookupStatus({ ...LOVES, confirmed_by: 'reports', last_verified: null }), { text: 'RV hookups confirmed by drivers', tone: 'good' });
		assert.deepEqual(hookupStatus(LOT), { text: 'No RV hookups', tone: 'bad' });
		assert.deepEqual(hookupStatus(CAMP), { text: 'RV hookups unknown', tone: 'unknown' });
	});

	test('the facts under a name', () => {
		assert.deepEqual(resultFacts(LOVES), ['48 mi · about 45 min', '30A electric, 50A electric, water', '6 RV sites', 'Reservable']);
		assert.deepEqual(resultFacts({ ...CAMP, offset_m: 1.2 * MILE }), ['61 mi · about 58 min', '1.2 mi off route', 'Reservations unknown', 'From OpenStreetMap']);
		// Types never show beside unconfirmed hookups, even if a result carried them.
		assert.ok(!resultFacts({ ...CAMP, hookup_types: ['50A'] }).some((fact) => fact.includes('50A')));
	});

	test('the range picked is kept, within the choices', () => {
		assert.equal(rangeFrom('3'), 3);
		assert.equal(rangeFrom(null), DEFAULT_RANGE_H);
		assert.equal(rangeFrom('12'), DEFAULT_RANGE_H);
	});
});
