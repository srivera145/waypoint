// Tests for public_html/js/lookahead.js and the Look Ahead side of nav-voice.js.
//   node --test "tests/js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { ALERT_RULES, LookAheadAnnouncer, LookAheadSchedule, RefreshPolicy, aboutDistance, chipText, mergeRefresh, nextNotable, nextRestAreasText, upNext, upNextText, whatsAheadText } from '../../public_html/js/lookahead.js';
import { NavVoice } from '../../public_html/js/nav-voice.js';

const MILE = 1609.344;
const MPH = 0.44704;

function item(id, kind, mile, overrides = {}) {
	return { id, kind, title: id, severity: 'info', spoken: null, along_m: mile * MILE, ...overrides };
}

const rain = (mile) => item('rain', 'weather', mile, { title: 'Heavy rain', severity: 'warning', spoken: 'Heavy rain expected' });
const closure = (mile) => item('closure', 'closure', mile, { title: 'Road closed', severity: 'warning', spoken: 'Road closure reported' });
const gap = (mile, miles = 74) => item('gap', 'fuel_gap', mile, { title: `Last fuel for ${miles} mi`, severity: 'notice', spoken: `Last fuel for ${miles} miles` });

/** On a straight highway at 65 mph with the next turn far off. */
const cruising = (alongMiles, extra = {}) => ({ alongM: alongMiles * MILE, distanceToNextM: 40 * MILE, speedMps: 65 * MPH, nextAlertSaid: false, drivenM: alongMiles * MILE, ...extra });

describe('the chip', () => {
	test('shows the nearest warning or notice ahead, never info or the destination', () => {
		const items = [
			item('fuel', 'fuel', 3),
			item('works', 'construction', 30, { title: 'Road work', severity: 'notice' }),
			rain(41),
			item('end', 'destination', 50, { title: 'Moab' }),
		];

		assert.equal(nextNotable(items, 0).id, 'works');
		assert.equal(nextNotable(items, 31 * MILE).id, 'rain');
		assert.equal(chipText(nextNotable(items, 0), 'imperial'), '30 mi · Road work');
		assert.equal(chipText(nextNotable(items, 0), 'metric'), '48 km · Road work');
		assert.equal(nextNotable(items, 42 * MILE), null);
	});
});

describe('refreshing', () => {
	test('every 5 minutes or 10 miles, whichever is first, and at once after a reroute', () => {
		const policy = new RefreshPolicy();
		assert.equal(policy.due(0, 0), true);
		policy.fetched(0, 0);
		assert.equal(policy.due(4 * 60000, 9.9 * MILE), false);
		assert.equal(policy.due(5 * 60000, 1 * MILE), true);
		assert.equal(policy.due(60000, 10 * MILE), true);
		policy.fetched(60000, 10 * MILE);
		policy.reset();
		assert.equal(policy.due(61000, 10 * MILE), true);
	});

	/** A simulated drive at 65 mph, one tick a second, as navigate.js runs it; reroutes at the given minutes. */
	function drive({ minutes, reroutesAt = [], trafficEveryMs } = {}) {
		const schedule = new LookAheadSchedule(trafficEveryMs ? { trafficEveryMs } : {});
		const requests = [];
		const mps = 65 * MPH;

		for (let s = 0; s <= minutes * 60; s++) {
			const now = s * 1000;
			if (reroutesAt.includes(s / 60)) {
				schedule.reset();
			}
			const due = schedule.due(now, s * mps);
			if (due) {
				schedule.fetched(now, s * mps, due);
				requests.push({ minute: s / 60, traffic: due.traffic });
			}
		}

		return requests;
	}

	test('traffic every 10 minutes and after a reroute, while weather keeps its 5', () => {
		const requests = drive({ minutes: 40, reroutesAt: [12] });

		assert.deepEqual(requests.map((r) => r.minute), [0, 5, 10, 12, 17, 22, 27, 32, 37]);
		assert.deepEqual(requests.filter((r) => r.traffic).map((r) => r.minute), [0, 10, 12, 22, 32]);
	});

	test('an hour on the highway asks for traffic 6 times instead of 12', () => {
		const requests = drive({ minutes: 59 });
		assert.equal(requests.length, 12);
		assert.equal(requests.filter((r) => r.traffic).length, 6);
	});

	test('the traffic interval comes from the server', () => {
		const requests = drive({ minutes: 30, trafficEveryMs: 15 * 60000 });
		assert.deepEqual(requests.filter((r) => r.traffic).map((r) => r.minute), [0, 15, 30]);
	});

	test('a refresh without traffic keeps the last traffic items, in route order', () => {
		const before = [item('fuel-old', 'fuel', 2), closure(8), item('end', 'destination', 30, { title: 'Moab' })];
		const weatherOnly = { traffic: { enabled: true, refreshed: false }, items: [rain(4), item('fuel-new', 'fuel', 12), item('end', 'destination', 30, { title: 'Moab' })] };

		assert.deepEqual(mergeRefresh(before, weatherOnly).map((i) => i.id), ['rain', 'closure', 'fuel-new', 'end']);

		// A refresh that had traffic replaces everything, traffic included.
		const withTraffic = { traffic: { enabled: true, refreshed: true }, items: [rain(4), item('end', 'destination', 30)] };
		assert.deepEqual(mergeRefresh(before, withTraffic).map((i) => i.id), ['rain', 'end']);
	});
});

describe('spoken alerts', () => {
	test('a weather warning is said within 50 miles, once, rounded the way drivers hear it', () => {
		const announcer = new LookAheadAnnouncer();
		const items = [rain(45)];

		assert.equal(announcer.due([rain(60)], cruising(0)), null);
		const due = announcer.due(items, cruising(4));
		assert.equal(due.text, 'Heavy rain expected in about 40 miles.');
		announcer.markSpoken(due, 4 * MILE);
		assert.equal(announcer.due(items, cruising(10)), null);
	});

	test('a closure or accident is said within 15 miles, not at 20', () => {
		const announcer = new LookAheadAnnouncer();
		assert.equal(announcer.due([closure(20)], cruising(0)), null);
		assert.equal(announcer.due([closure(20)], cruising(6)).text, 'Road closure reported in about 15 miles.');
	});

	test('items with nothing to say, and info items, are never said', () => {
		const announcer = new LookAheadAnnouncer();
		const items = [item('w', 'lane_restriction', 3, { severity: 'notice' }), item('f', 'fuel', 2), item('n', 'weather', 5, { severity: 'notice', spoken: null })];
		assert.equal(announcer.due(items, cruising(0)), null);
	});

	test('a fuel gap is said three miles before its last fuel stop', () => {
		const announcer = new LookAheadAnnouncer();
		assert.equal(announcer.due([gap(10)], cruising(0)), null);
		assert.equal(announcer.due([gap(10)], cruising(7)).text, 'Last fuel for 74 miles, coming up in 3 miles.');
		const startsHere = item('g2', 'fuel_gap', 0, { title: 'No fuel for 80 mi', spoken: 'No fuel for the next 80 miles' });
		assert.equal(new LookAheadAnnouncer().due([startsHere], cruising(0)).text, 'No fuel for the next 80 miles.');
	});

	test('nothing starts when the next turn\'s prompt would come before the alert ends', () => {
		const announcer = new LookAheadAnnouncer();
		// At 65 mph the "In 2 miles" prompt comes 2 mi out; the alert needs 12 s (~350 m) more.
		assert.equal(announcer.due([rain(30)], cruising(0, { distanceToNextM: 2.1 * MILE })), null);
		assert.ok(announcer.due([rain(30)], cruising(0, { distanceToNextM: 2.3 * MILE })));
		// Once that prompt is said, only the short "prepare" one is left to protect.
		assert.ok(announcer.due([rain(30)], cruising(0, { distanceToNextM: 0.8 * MILE, nextAlertSaid: true })));
	});

	test('the same weather from a refreshed list is not said again for 30 miles', () => {
		const announcer = new LookAheadAnnouncer();
		const first = announcer.due([rain(45)], cruising(0));
		announcer.markSpoken(first, 0);
		const refreshed = [{ ...rain(45), id: 'rain-from-next-gridpoint' }];
		assert.equal(announcer.due(refreshed, cruising(10)), null);
		assert.ok(announcer.due(refreshed, cruising(31, { drivenM: 31 * MILE })));
	});

	test('distances in metric', () => {
		assert.equal(aboutDistance(42 * 1000, 'metric'), 'about 40 kilometres');
		assert.equal(aboutDistance(6.4 * 1000, 'metric'), 'about 6 kilometres');
		assert.equal(aboutDistance(0.5 * MILE, 'imperial'), 'half a mile');
		assert.equal(ALERT_RULES.trafficM, 15 * MILE);
	});
});

describe('the voice', () => {
	function fakeSpeech() {
		const said = [];
		class Utterance {
			constructor(text) {
				this.text = text;
			}
		}
		const synth = { speak: (u) => said.push(u), cancel() {}, getVoices: () => [], addEventListener() {} };
		return { said, synth, Utterance, finish: () => said.at(-1).onend?.() };
	}

	test('an alert waits for maneuver prompts and never interrupts one', () => {
		const speech = fakeSpeech();
		const voice = new NavVoice({ storageKey: 'test', synth: speech.synth, Utterance: speech.Utterance });

		voice.speak('In 2 miles, take exit 290.', 'alert');
		voice.speak('Heavy rain expected in about 40 miles.', 'lookahead');
		voice.speak('Take exit 290.', 'prepare');
		assert.deepEqual(speech.said.map((u) => u.text), ['In 2 miles, take exit 290.']);

		speech.finish();
		speech.finish();
		assert.deepEqual(speech.said.map((u) => u.text), ['In 2 miles, take exit 290.', 'Take exit 290.', 'Heavy rain expected in about 40 miles.']);
		assert.ok(voice.history.every((entry) => entry.outcome !== 'interrupted'));
	});

	test('a turn that is due now cuts an alert off, and the alert is said again once after', () => {
		const speech = fakeSpeech();
		const voice = new NavVoice({ storageKey: 'test', synth: speech.synth, Utterance: speech.Utterance });

		voice.speak('Road closure reported in about 12 miles.', 'lookahead');
		voice.speak('Turn right.', 'now');
		speech.finish();

		assert.deepEqual(speech.said.map((u) => u.text), ['Road closure reported in about 12 miles.', 'Turn right.', 'Road closure reported in about 12 miles.']);
		assert.equal(voice.history[0].outcome, 'interrupted');
		assert.equal(voice.history[0].kind, 'lookahead');
	});

	test('mute silences alerts too', () => {
		const speech = fakeSpeech();
		const voice = new NavVoice({ storageKey: 'test', synth: speech.synth, Utterance: speech.Utterance });
		voice.setMuted(true);
		voice.speak('Heavy rain expected in about 40 miles.', 'lookahead');
		assert.equal(speech.said.length, 0);
	});
});

/* --- Up Next, staged announcements, "what's ahead?" ------------------------------------- */

const loves = (mile, extra = {}) => item(`loves-${mile}`, 'truck_stop', mile, { title: 'Love\'s Travel Stop', label: 'Love\'s · Exit 155', brand: 'Love\'s', exit: '155', spoken: 'Love\'s Travel Stop', ...extra });
const work = (mile, extra = {}) => item(`work-${mile}`, 'construction', mile, { title: 'Road work · I-10', label: 'Road work', severity: 'notice', spoken: 'Road work', ...extra });
const osmWork = (mile, extra = {}) => item(`osm-${mile}`, 'osm_construction', mile, { title: 'Reported construction', label: 'Reported construction', severity: 'notice', spoken: 'Reported construction', ...extra });

describe('Up Next', () => {
	test('the next three items, nearest first, with no food or destination and one plain fuel stop', () => {
		const items = [
			item('food', 'food', 1, { label: 'Food' }),
			item('shell', 'fuel', 2, { label: 'Shell' }),
			item('exxon', 'fuel', 3, { label: 'Exxon' }),
			work(4),
			loves(12),
			item('rest', 'rest_area', 30, { label: 'Rest area' }),
			item('end', 'destination', 40, { title: 'Baton Rouge' }),
		];

		assert.deepEqual(upNext(items, 0).map((i) => i.id), ['shell', 'work-4', 'loves-12']);
		assert.deepEqual(upNext(items, 5 * MILE).map((i) => i.id), ['loves-12', 'rest']);
		assert.equal(upNextText(upNext(items, 0)[2], 'imperial'), '12 mi · Love\'s · Exit 155');
		assert.equal(upNextText(upNext(items, 0)[1], 'imperial'), '4.0 mi · Road work');
	});

	test('OSM\'s reported construction gives way to TomTom\'s road work at the same place', () => {
		const items = [osmWork(10), work(10.4), osmWork(25)];
		assert.deepEqual(upNext(items, 0).map((i) => i.id), ['work-10.4', 'osm-25']);
	});
});

describe('announcements by category', () => {
	test('a truck stop is announced once at about 10 miles, with its exit', () => {
		const announcer = new LookAheadAnnouncer();
		const items = [loves(20)];

		assert.equal(announcer.due(items, cruising(5)), null, 'not at 15 miles');
		const due = announcer.due(items, cruising(10));
		assert.equal(due.text, 'Love\'s Travel Stop in 10 miles, exit 155.');
		announcer.markSpoken(due, 10 * MILE);
		assert.equal(announcer.due(items, cruising(15)), null, 'said once');
	});

	test('construction is announced at about 10 miles and again at 2 miles', () => {
		const announcer = new LookAheadAnnouncer();
		const items = [work(30)];
		const said = [];

		for (let tenth = 100; tenth < 300; tenth++) {
			const mile = tenth / 10;
			const due = announcer.due(items, cruising(mile, { drivenM: mile * MILE }));
			if (due) {
				said.push([mile, due.text]);
				announcer.markSpoken(due, mile * MILE);
			}
		}

		assert.deepEqual(said.map(([, text]) => text), ['Road work in 10 miles.', 'Road work in 2 miles.']);
		assert.equal(said[0][0], 19.5, 'first call as it comes within 10.5 miles');
		assert.ok(said[1][0] >= 28 && said[1][0] <= 28.1, 'second call at 2 miles');
	});

	test('construction first seen inside 2.5 miles gets only the 2-mile call', () => {
		const announcer = new LookAheadAnnouncer();
		assert.equal(announcer.due([work(2.3)], cruising(0)), null);
		assert.equal(announcer.due([work(2.3)], cruising(0.4)).text, 'Road work in 2 miles.');
	});

	test('OSM construction says it may be outdated', () => {
		const announcer = new LookAheadAnnouncer();
		assert.equal(announcer.due([osmWork(10)], cruising(0)).text, 'Reported construction in 10 miles. It may be outdated.');
	});

	test('only the chosen categories are announced; warnings always are', () => {
		const announcer = new LookAheadAnnouncer({ categories: ['rest_areas'] });
		const rest = item('rest', 'rest_area', 9, { label: 'Rest area', spoken: 'Rest area' });

		assert.equal(announcer.due([loves(9), work(9), gap(2)], cruising(0)), null);
		assert.equal(announcer.due([loves(9), rest], cruising(0)).text, 'Rest area in 9 miles.');
		assert.equal(announcer.due([closure(9)], cruising(0)).text, 'Road closure reported in about 9 miles.');
		// By default rest areas are on (only those for the direction of travel are listed) and campgrounds off.
		assert.equal(new LookAheadAnnouncer().due([rest], cruising(0)).text, 'Rest area in 9 miles.');
		assert.equal(new LookAheadAnnouncer().due([item('camp', 'campground', 9, { label: 'Campground', spoken: 'A campground' })], cruising(0)), null);
	});

	test('overnight stops with confirmed hookups are announced only when chosen, with their exit', () => {
		const stop = item('overnight:4', 'overnight', 9, { label: 'Love\'s · RV hookups · Exit 155', spoken: 'Love\'s with RV hookups', exit: '155' });

		assert.equal(new LookAheadAnnouncer().due([stop], cruising(0)), null, 'Off by default.');
		assert.equal(new LookAheadAnnouncer({ categories: ['overnight'] }).due([stop], cruising(0)).text, 'Love\'s with RV hookups in 9 miles, exit 155.');
		assert.equal(upNextText({ ...stop, distanceM: 9 * MILE }), '9.0 mi · Love\'s · RV hookups · Exit 155');
	});

	test('a second Love\'s within 30 miles is not announced again', () => {
		const announcer = new LookAheadAnnouncer();
		const first = announcer.due([loves(10)], cruising(0));
		announcer.markSpoken(first, 0);
		assert.equal(announcer.due([loves(25)], cruising(15, { drivenM: 15 * MILE })), null);
	});
});

describe('what\'s ahead?', () => {
	test('speaks the next three items', () => {
		const items = [loves(12), work(14), item('rest', 'rest_area', 30, { label: 'Rest area', spoken: 'Rest area' }), item('end', 'destination', 80, { title: 'Baton Rouge' })];

		assert.equal(
			whatsAheadText(items, 0),
			'Three things ahead. Love\'s Travel Stop in about 10 miles, exit 155. Road work in about 15 miles. Rest area in about 30 miles.',
		);
	});

	test('a fuel station is named by its brand, with the exit said once', () => {
		const shell = item('shell', 'fuel', 5, { label: 'Valero · Exit 833', exit: '833' });
		assert.equal(whatsAheadText([shell], 0), 'One thing ahead. Valero in about 5 miles, exit 833.');
	});

	test('says when there is nothing, or Look Ahead is out', () => {
		assert.equal(whatsAheadText([], 0), 'Nothing reported ahead in the next 100 miles.');
		assert.equal(whatsAheadText([], 0, { failed: true }), 'Look Ahead isn\'t available right now.');
		assert.equal(whatsAheadText([osmWork(1)], 0), 'One thing ahead. Reported construction in 1 mile, it may be outdated.');
	});
});

describe('rest areas for the direction of travel', () => {
	const rest = (id, mile, nextMiles, overrides = {}) => item(id, 'rest_area', mile, {
		title: 'Eastbound rest area',
		label: nextMiles === null ? 'Rest area' : `Rest area · next ${nextMiles} mi`,
		spoken: 'Eastbound rest area',
		spoken_after: nextMiles === null ? null : nextMiles >= 100 ? `It's the last one for ${nextMiles} miles.` : `The next one is ${nextMiles} miles after that.`,
		next_m: nextMiles === null ? null : nextMiles * MILE,
		direction: 'east',
		...overrides,
	});
	const gapAfter = (mile, miles) => item(`rest_gap:${mile}`, 'rest_gap', mile, { title: `No rest area for ${miles} mi`, label: 'Rest area gap', severity: 'notice', spoken: null });

	test('Up Next shows the next one with how far the one after it is, once; a gap stays in the list', () => {
		const items = [rest('a', 35, 90), gapAfter(35, 120), rest('b', 125, null)];
		const next = upNext(items, 0, 3);

		assert.deepEqual(next.map((entry) => entry.id), ['a']);
		assert.equal(upNextText(next[0]), '35 mi · Rest area · next 90 mi');
	});

	test('announced at about 10 miles with the next one, once, never over a turn', () => {
		const announcer = new LookAheadAnnouncer();
		const items = [rest('a', 10, 80)];

		const due = announcer.due(items, cruising(0));
		assert.equal(due.text, 'Eastbound rest area in 10 miles. The next one is 80 miles after that.');
		announcer.markSpoken(due, 0);
		assert.equal(announcer.due(items, cruising(0.5, { drivenM: 0.5 * MILE })), null, 'Once.');
		assert.equal(new LookAheadAnnouncer().due(items, cruising(0, { distanceToNextM: 1.5 * MILE })), null, 'Never with a turn near.');
		assert.equal(new LookAheadAnnouncer().due([rest('b', 10, 140)], cruising(0)).text, 'Eastbound rest area in 10 miles. It\'s the last one for 140 miles.');
	});

	test('"next rest area?" speaks the next two, the second measured from the first', () => {
		const items = [rest('a', 35, 90), rest('b', 125, 60), rest('c', 185, null)];

		assert.equal(nextRestAreasText(items, 0), 'Next eastbound rest area in about 35 miles. The one after that is about 90 miles further on.');
		assert.equal(nextRestAreasText([rest('c', 1, null, { spoken_after: 'It\'s the last one on your route for 120 miles.' })], 0), 'Next eastbound rest area in 1 mile. It\'s the last one on your route for 120 miles.');
		assert.equal(nextRestAreasText([rest('d', 20, 100)], 0), 'Next eastbound rest area in about 20 miles. The one after that is about 100 miles further on.');
		assert.equal(nextRestAreasText([], 0), 'No rest area for your direction of travel is listed ahead on this route.');
	});
});
