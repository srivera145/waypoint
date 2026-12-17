// Tests for public_html/js/nav-engine.js. Node's built-in runner, no packages:
//   node --test tests/js/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import {
	NavEngine, THRESHOLDS, alertDistance, destinationPoint, distanceBetween, formatDistance, formatDuration, limitNumber, overLimit,
	prepareRoute, speedLimitAt, speedNumber, spokenDistance,
} from '../../public_html/js/nav-engine.js';

const MPS_PER_MPH = 0.44704;
const MILE = 1609.344;
const SLC = [-111.891, 40.7608];

/**
 * A route of straight legs, a point every 25 m: legs = [{ bearing, metres, type, ... }]. Each
 * leg gets a maneuver at its start, worded like Valhalla's; a destination ends it.
 */
function buildRoute(legs, start = SLC) {
	const coordinates = [start];
	const maneuvers = [];

	legs.forEach((leg, index) => {
		const begin = coordinates.length - 1;
		const steps = Math.round(leg.metres / 25);

		for (let i = 1; i <= steps; i++) {
			coordinates.push(destinationPoint(coordinates[begin], leg.bearing, leg.metres * (i / steps)));
		}

		const name = leg.name ?? `Road ${index + 1}`;
		maneuvers.push({
			type: leg.type ?? (index === 0 ? 'start' : 'right'),
			instruction: index === 0 ? `Drive on ${name}.` : `Turn right onto ${name}.`,
			verbal_alert: index === 0 ? null : `Turn right onto ${name}.`,
			verbal_pre: index === 0 ? `Drive on ${name}.` : `Turn right onto ${name}.`,
			verbal_post: `Continue for ${Math.round(leg.metres / MILE)} miles.`,
			street_names: [name],
			length_m: leg.metres,
			time_s: leg.time ?? leg.metres / 20,
			begin_shape_index: begin,
			end_shape_index: coordinates.length - 1,
		});
	});

	const last = coordinates.length - 1;
	maneuvers.push({ type: 'destination', instruction: 'You have arrived at your destination.', verbal_alert: 'You will arrive at your destination.', verbal_pre: 'You have arrived at your destination.', verbal_post: null, street_names: [], length_m: 0, time_s: 0, begin_shape_index: last, end_shape_index: last });

	return { coordinates, maneuvers, distance_m: legs.reduce((sum, leg) => sum + leg.metres, 0), duration_s: maneuvers.reduce((sum, m) => sum + m.time_s, 0) };
}

/** The point $alongM metres along a buildRoute() route, and the bearing there. */
function pointAlong(route, alongM) {
	let rest = alongM;

	for (let i = 0; i < route.coordinates.length - 1; i++) {
		const a = route.coordinates[i];
		const b = route.coordinates[i + 1];
		const segment = distanceBetween(a, b);

		if (rest <= segment || i === route.coordinates.length - 2) {
			const t = segment > 0 ? Math.min(1, rest / segment) : 0;
			const bearing = (Math.atan2((b[0] - a[0]) * Math.cos(a[1] * Math.PI / 180), b[1] - a[1]) * 180 / Math.PI + 360) % 360;
			return { point: [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t], bearing };
		}

		rest -= segment;
	}

	throw new Error('unreachable');
}

function fixAt(route, alongM, { speed, time, offset = 0, accuracy = 5 }) {
	const { point, bearing } = pointAlong(route, alongM);
	const moved = offset === 0 ? point : destinationPoint(point, bearing + 90, offset);

	return { lng: moved[0], lat: moved[1], accuracy, heading: bearing, speed, timestamp: time };
}

/** Records every event an engine emits. */
function record(engine) {
	const events = [];

	for (const type of ['progress', 'maneuverchange', 'announce', 'offroute', 'rerouted', 'arrived', 'gpslost', 'gpsrestored']) {
		engine.on(type, (detail) => events.push({ type, ...detail }));
	}

	return events;
}

/** Drives the whole route at a steady speed, one fix a second, then sits at the end. */
function drive(engine, route, mph, { from = 0 } = {}) {
	const speed = mph * MPS_PER_MPH;
	let time = 0;

	for (let along = from; along < route.distance_m; along += speed) {
		engine.update(fixAt(route, along, { speed, time }));
		time += 1000;
	}

	for (let i = 0; i < 3; i++) {
		engine.update(fixAt(route, route.distance_m, { speed: 0, time }));
		time += 1000;
	}
}

describe('snapping', () => {
	const route = buildRoute([{ bearing: 0, metres: 3000 }]);

	test('a fix beside the road lands on it, at the right distance along', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);

		engine.update(fixAt(route, 1000, { speed: 20, time: 0, offset: 12 }));

		const progress = events.find((event) => event.type === 'progress');
		assert.equal(progress.onRoute, true);
		assert.ok(Math.abs(progress.alongM - 1000) < 2, `along ${progress.alongM}`);
		assert.ok(Math.abs(progress.offRouteM - 12) < 1, `off by ${progress.offRouteM}`);
		const snapped = [progress.position.lng, progress.position.lat];
		assert.ok(distanceBetween(snapped, pointAlong(route, 1000).point) < 2);
	});

	test('a jittery fix never moves progress back more than a short distance', () => {
		const engine = new NavEngine({ route });
		engine.update(fixAt(route, 1500, { speed: 20, time: 0 }));
		engine.update(fixAt(route, 1200, { speed: 20, time: 1000 }));

		assert.ok(engine.alongM >= 1500 - THRESHOLDS.snapBackM, `along ${engine.alongM}`);
	});

	test('on a road that doubles back, the fix stays on the stretch being driven', () => {
		// North 1 km, U-turn, south 1 km on a line 15 m away.
		const outAndBack = buildRoute([
			{ bearing: 0, metres: 1000 },
			{ bearing: 90, metres: 15, type: 'right' },
			{ bearing: 180, metres: 1000, type: 'right' },
		]);
		const engine = new NavEngine({ route: outAndBack });

		for (let along = 0, time = 0; along <= 900; along += 20, time += 1000) {
			engine.update(fixAt(outAndBack, along, { speed: 20, time, offset: 7 }));
		}

		// 7 m east of the northbound stretch is 8 m from the southbound one, also in reach.
		assert.ok(Math.abs(engine.alongM - 900) < 5, `along ${engine.alongM}`);
	});
});

describe('progress', () => {
	const route = buildRoute([
		{ bearing: 0, metres: 2000, time: 100 },
		{ bearing: 90, metres: 1000, time: 60 },
	]);

	test('reports distance and time remaining, and the next maneuver', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);

		engine.update(fixAt(route, 500, { speed: 20, time: 0 }));
		const progress = events.filter((event) => event.type === 'progress').at(-1);

		assert.ok(Math.abs(progress.remainingM - 2500) < 3);
		// A quarter of the first leg's 100 s is done: 75 + 60 left.
		assert.ok(Math.abs(progress.remainingS - 135) < 1, `remaining ${progress.remainingS}`);
		assert.equal(progress.maneuverIndex, 0);
		assert.equal(progress.nextIndex, 1);
		assert.ok(Math.abs(progress.distanceToNextM - 1500) < 3);
	});

	test('passing a maneuver moves to the next one, once', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);

		for (let along = 1900, time = 0; along < 2200; along += 20, time += 1000) {
			engine.update(fixAt(route, along, { speed: 20, time }));
		}

		const changes = events.filter((event) => event.type === 'maneuverchange').map((event) => event.index);
		assert.deepEqual(changes, [0, 1]);
		const last = events.filter((event) => event.type === 'progress').at(-1);
		assert.equal(last.nextIndex, 2);
	});

	test('"Then:" names the maneuver after next only when it follows within 0.3 mi', () => {
		const close = buildRoute([{ bearing: 0, metres: 2000 }, { bearing: 90, metres: 300 }, { bearing: 180, metres: 2000 }]);
		const engine = new NavEngine({ route: close });
		const events = record(engine);
		engine.update(fixAt(close, 1000, { speed: 20, time: 0 }));

		assert.equal(events.find((event) => event.type === 'progress').thenIndex, 2);

		const far = buildRoute([{ bearing: 0, metres: 2000 }, { bearing: 90, metres: 1000 }, { bearing: 180, metres: 2000 }]);
		const other = new NavEngine({ route: far });
		const farEvents = record(other);
		other.update(fixAt(far, 1000, { speed: 20, time: 0 }));

		assert.equal(farEvents.find((event) => event.type === 'progress').thenIndex, null);
	});
});

describe('speed limits', () => {
	// 2000 m north then 1000 m east, a point every 25 m: point 40 is 1000 m along, 80 the corner,
	// 100 is 2500 m. Limits in km/h, as the server sends them; nothing known from 80 to 100.
	const base = buildRoute([{ bearing: 0, metres: 2000, time: 100 }, { bearing: 90, metres: 1000, time: 60 }]);
	const route = { ...base, speed_limits: [[0, 40, 56], [40, 80, 89], [100, 120, 105]] };

	test('each span is placed along the route, and the limit is found wherever the car is', () => {
		const prepared = prepareRoute(route);

		assert.equal(prepared.speedLimits.length, 3);
		assert.equal(speedLimitAt(prepared, 0), 56);
		assert.equal(speedLimitAt(prepared, 990), 56);
		assert.equal(speedLimitAt(prepared, 1010), 89, 'The next limit from the point its stretch starts.');
		assert.equal(speedLimitAt(prepared, 1990), 89);
		assert.equal(speedLimitAt(prepared, 2200), null, 'A stretch with no known limit has none.');
		assert.equal(speedLimitAt(prepared, 2600), 105);
	});

	test('progress carries the limit, and none off the route', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);

		engine.update(fixAt(route, 500, { speed: 20, time: 0 }));
		assert.equal(events.filter((event) => event.type === 'progress').at(-1).speedLimitKph, 56);

		engine.update(fixAt(route, 520, { speed: 20, time: 1000, offset: 120 }));
		const off = events.filter((event) => event.type === 'progress').at(-1);
		assert.equal(off.onRoute, false);
		assert.equal(off.speedLimitKph, null, 'Off the route, the car is on a road the route doesn\'t know.');
	});

	test('a route without limits, or with spans that make no sense, has none', () => {
		assert.deepEqual(prepareRoute(base).speedLimits, []);
		assert.deepEqual(prepareRoute({ ...base, speed_limits: [[5, 5, 56], [0, 10, 0], 'x', [0, 10], [10, 0, 56]] }).speedLimits, []);
		assert.equal(speedLimitAt(prepareRoute(base), 100), null);
	});

	test('speeds and limits as the display shows them', () => {
		assert.equal(speedNumber(65 * MPS_PER_MPH), 65);
		assert.equal(speedNumber(25, 'metric'), 90);
		assert.equal(speedNumber(-1), 0);

		// OpenStreetMap keeps US limits in whole km/h; each reads back as its sign.
		for (const [kph, mph] of [[129, 80], [128, 80], [121, 75], [113, 70], [105, 65], [97, 60], [89, 55], [72, 45], [56, 35], [40, 25], [24, 15]]) {
			assert.equal(limitNumber(kph), mph, `${kph} km/h`);
		}
		assert.equal(limitNumber(100, 'metric'), 100);

		assert.equal(overLimit(82, 80), false, 'Right at the limit is not over it.');
		assert.equal(overLimit(83, 80), true);
		assert.equal(overLimit(104, 100, 'metric'), false);
		assert.equal(overLimit(105, 100, 'metric'), true);
		assert.equal(overLimit(90, null), false, 'No limit, never over.');
	});
});

describe('announcements', () => {
	// 6 km straight, a right turn, 3 km to the destination.
	const route = buildRoute([{ bearing: 0, metres: 6000 }, { bearing: 90, metres: 3000 }]);

	for (const [mph, alertM] of [[25, 0.25 * MILE], [45, 0.5 * MILE], [65, 2 * MILE]]) {
		test(`at ${mph} mph: alert near ${formatDistance(alertM)}, prepare about 10 s out, now at the turn, each once`, () => {
			const engine = new NavEngine({ route });
			const events = record(engine);
			const speed = mph * MPS_PER_MPH;
			let distanceToTurn = null;

			engine.on('progress', (progress) => {
				distanceToTurn = progress.nextIndex === 1 ? progress.distanceToNextM : distanceToTurn;
			});

			const heard = [];
			engine.on('announce', (event) => heard.push({ ...event, at: distanceToTurn }));

			drive(engine, route, mph);

			const turn = heard.filter((event) => event.maneuverIndex === 1 && event.kind !== 'post');
			assert.deepEqual(turn.map((event) => event.kind), ['alert', 'prepare', 'now'], JSON.stringify(heard.map((e) => [e.maneuverIndex, e.kind, e.text])));

			// "Continue for 2 miles." follows the turn on a 3 km road, unless 3 km is too short
			// to be worth it at that speed (65 mph: under 1.5 alert distances).
			const post = heard.findIndex((event) => event.maneuverIndex === 1 && event.kind === 'post');
			assert.equal(post !== -1, mph < 55);
			assert.ok(post === -1 || post > heard.indexOf(turn[2]));

			const [alert, prepare, now] = turn;
			assert.ok(alert.at <= alertM && alert.at > alertM - speed - 1, `alert at ${alert.at} m`);
			assert.match(alert.text, /^In (a quarter mile|half a mile|2 miles), turn right onto Road 2\.$/);
			assert.ok(prepare.at <= speed * 10 && prepare.at > speed * 9 - 1, `prepare at ${prepare.at} m`);
			assert.ok(now.at <= Math.max(20, speed * 1.5), `now at ${now.at} m`);

			// Nothing is said twice, and the drive ends in an arrival.
			const keys = heard.map((event) => `${event.maneuverIndex}:${event.kind}`);
			assert.equal(new Set(keys).size, keys.length);
			assert.equal(events.filter((event) => event.type === 'arrived').length, 1);
		});
	}

	test('the start is announced first, then "Continue for..." before the next alert', () => {
		const engine = new NavEngine({ route });
		const heard = [];
		engine.on('announce', (event) => heard.push(`${event.maneuverIndex}:${event.kind}`));

		drive(engine, route, 45);

		assert.deepEqual(heard.slice(0, 3), ['0:now', '0:post', '1:alert']);
	});

	test('a turn soon after another skips straight to prepare', () => {
		const short = buildRoute([{ bearing: 0, metres: 3000 }, { bearing: 90, metres: 120 }, { bearing: 180, metres: 2000 }]);
		const engine = new NavEngine({ route: short });
		const heard = [];
		engine.on('announce', (event) => heard.push(`${event.maneuverIndex}:${event.kind}`));

		drive(engine, short, 25);

		assert.ok(!heard.includes('2:alert'));
		assert.ok(heard.includes('2:prepare') && heard.includes('2:now'));
	});

	test('metric users hear metres and kilometres', () => {
		const engine = new NavEngine({ route, units: 'metric' });
		const heard = [];
		engine.on('announce', (event) => heard.push(event));

		drive(engine, route, 45);

		assert.match(heard.find((event) => event.kind === 'alert').text, /^In \d+ metres, turn right/);
	});
});

describe('off-route detection', () => {
	const route = buildRoute([{ bearing: 0, metres: 5000 }]);
	const speed = 45 * MPS_PER_MPH;

	function driveWith(offsets, { accuracy = 5, fixSpeed = speed } = {}) {
		const engine = new NavEngine({ route });
		const events = record(engine);

		offsets.forEach((offset, second) => {
			engine.update(fixAt(route, 200 + second * speed, { speed: fixSpeed, time: second * 1000, offset, accuracy: Array.isArray(accuracy) ? accuracy[second] : accuracy }));
		});

		return events.filter((event) => event.type === 'offroute');
	}

	test('noise of a few metres never triggers it', () => {
		const noise = Array.from({ length: 60 }, (_, i) => Math.sin(i * 1.7) * 15);
		assert.equal(driveWith(noise).length, 0);
	});

	test('one or two bad fixes in a row do not trigger it', () => {
		assert.equal(driveWith([0, 0, 80, 0, 0, 90, 95, 0, 0, 0]).length, 0);
	});

	test('fixes worse than 50 m accuracy are ignored, however far off', () => {
		const offsets = [0, 0, 120, 130, 140, 150, 160, 0];
		const accuracy = [5, 5, 80, 80, 80, 80, 80, 5];
		assert.equal(driveWith(offsets, { accuracy }).length, 0);
	});

	test('three good fixes more than 40 m off, moving, trigger it exactly once', () => {
		const events = driveWith([0, 0, 0, 45, 60, 80, 100, 120, 140, 160, 180]);
		assert.equal(events.length, 1);
		assert.ok(Number.isFinite(events[0].heading));
		assert.ok(events[0].speed > THRESHOLDS.movingMps);
	});

	test('with poor accuracy, 45 m off is not yet off the route', () => {
		assert.equal(driveWith([0, 45, 45, 45, 45, 45], { accuracy: 30 }).length, 0);
		assert.equal(driveWith([0, 55, 55, 55, 55], { accuracy: 30 }).length, 1);
	});

	test('it is not raised while crawling under 5 mph', () => {
		assert.equal(driveWith([0, 60, 60, 60, 60, 60], { fixSpeed: 1 }).length, 0);
	});

	test('still off route 15 s later, it is raised again; a reroute resets it', () => {
		const offsets = [0, 0, ...Array.from({ length: 20 }, (_, i) => 50 + i * 10)];
		assert.equal(driveWith(offsets).length, 2);
	});

	test('rerouting resolves it: a new route, a rerouted event and the new start announced', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);
		engine.update(fixAt(route, 200, { speed, time: 0 }));
		engine.update(fixAt(route, 220, { speed, time: 1000, offset: 60 }));
		engine.update(fixAt(route, 240, { speed, time: 2000, offset: 80 }));
		engine.update(fixAt(route, 260, { speed, time: 3000, offset: 100 }));

		const off = pointAlong(route, 260).point;
		const detour = buildRoute([{ bearing: 90, metres: 100, name: 'Side Street' }, { bearing: 0, metres: 3000, name: 'Main' }], destinationPoint(off, 90, 100));
		engine.setRoute(detour);
		engine.update({ ...fixAt(detour, 10, { speed, time: 4000 }) });

		assert.equal(events.filter((event) => event.type === 'offroute').length, 1);
		assert.equal(events.filter((event) => event.type === 'rerouted').length, 1);
		const afterReroute = events.slice(events.findIndex((event) => event.type === 'rerouted')).filter((event) => event.type === 'announce');
		assert.deepEqual(afterReroute.map((event) => event.text), ['Drive on Side Street.', 'Turn right onto Main.']);
	});
});

describe('after a reroute', () => {
	test('driving toward the new route\'s first road is joining it, not leaving it', () => {
		const route = buildRoute([{ bearing: 0, metres: 3000 }]);
		const engine = new NavEngine({ route });
		const events = record(engine);
		const speed = 15;
		const here = pointAlong(route, 500).point;
		engine.update(fixAt(route, 500, { speed, time: 0 }));

		// The new route starts on a road 200 m east; the car gets there across a car park.
		const roadStart = destinationPoint(here, 90, 200);
		engine.setRoute(buildRoute([{ bearing: 0, metres: 2000, name: 'Frontage Road' }], roadStart));

		for (let second = 1; second <= 14; second++) {
			const point = destinationPoint(here, 90, Math.min(200, second * speed));
			engine.update({ lng: point[0], lat: point[1], accuracy: 5, heading: 90, speed, timestamp: second * 1000 });
		}

		assert.equal(events.filter((event) => event.type === 'offroute').length, 0);
		assert.equal(engine.lastProgress.onRoute, true);
	});

	test('heading away from the new route still counts as off it', () => {
		const route = buildRoute([{ bearing: 0, metres: 3000 }]);
		const engine = new NavEngine({ route });
		const events = record(engine);
		const here = pointAlong(route, 500).point;
		engine.update(fixAt(route, 500, { speed: 15, time: 0 }));
		engine.setRoute(buildRoute([{ bearing: 0, metres: 2000 }], destinationPoint(here, 90, 200)));

		for (let second = 1; second <= 8; second++) {
			const point = destinationPoint(here, 270, second * 15);
			engine.update({ lng: point[0], lat: point[1], accuracy: 5, heading: 270, speed: 15, timestamp: second * 1000 });
		}

		assert.equal(events.filter((event) => event.type === 'offroute').length, 1);
	});
});

describe('arrival and GPS', () => {
	const route = buildRoute([{ bearing: 0, metres: 1500 }]);

	test('within 30 m of the destination is arrival, emitted once', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);
		drive(engine, route, 30);

		const arrived = events.filter((event) => event.type === 'arrived');
		assert.equal(arrived.length, 1);
		assert.equal(arrived[0].text, 'You have arrived at your destination.');
		assert.ok(Math.abs(arrived[0].distanceDrivenM - 1500) < 40, `drove ${arrived[0].distanceDrivenM}`);
	});

	test('stopped just past the last turn, short of the end, also arrives', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);
		engine.update(fixAt(route, 1400, { speed: 10, time: 0 }));
		engine.update(fixAt(route, 1460, { speed: 0, time: 1000 }));
		engine.update(fixAt(route, 1460, { speed: 0, time: 2000 }));

		assert.equal(events.filter((event) => event.type === 'arrived').length, 1);
	});

	test('passing nearby at speed, 60 m short, is not arrival', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);
		engine.update(fixAt(route, 1400, { speed: 20, time: 0 }));
		engine.update(fixAt(route, 1440, { speed: 20, time: 1000 }));

		assert.equal(events.filter((event) => event.type === 'arrived').length, 0);
	});

	test('no fix for 10 s is GPS lost; the next fix restores it', () => {
		const engine = new NavEngine({ route });
		const events = record(engine);
		engine.update(fixAt(route, 100, { speed: 20, time: 0 }));
		engine.tick(9000);
		assert.equal(events.filter((event) => event.type === 'gpslost').length, 0);

		engine.tick(10000);
		engine.tick(12000);
		assert.equal(events.filter((event) => event.type === 'gpslost').length, 1);

		engine.update(fixAt(route, 400, { speed: 20, time: 15000 }));
		assert.equal(events.filter((event) => event.type === 'gpsrestored').length, 1);
		assert.ok(engine.alongM > 390, 'picks up from the new position');
	});
});

describe('formatting', () => {
	test('banner distances round the way a driver reads them', () => {
		assert.equal(formatDistance(0.27 * MILE), '0.3 mi');
		assert.equal(formatDistance(800 * 0.3048), '800 ft');
		assert.equal(formatDistance(510 * 0.3048), '500 ft');
		assert.equal(formatDistance(47 * 0.3048), '50 ft');
		assert.equal(formatDistance(12.4 * MILE), '12 mi');
		assert.equal(formatDistance(437, 'metric'), '450 m');
		assert.equal(formatDistance(1430, 'metric'), '1.4 km');
	});

	test('spoken distances are the round figures people say', () => {
		assert.equal(spokenDistance(2 * MILE), '2 miles');
		assert.equal(spokenDistance(0.27 * MILE), 'a quarter mile');
		assert.equal(spokenDistance(0.5 * MILE), 'half a mile');
		assert.equal(spokenDistance(1.5 * MILE), '1 and a half miles');
		assert.equal(spokenDistance(480 * 0.3048), '500 feet');
		assert.equal(spokenDistance(780, 'metric'), '800 metres');
	});

	test('alert distance steps with speed', () => {
		assert.equal(alertDistance(65 * MPS_PER_MPH), 2 * MILE);
		assert.equal(alertDistance(45 * MPS_PER_MPH), 0.5 * MILE);
		assert.equal(alertDistance(25 * MPS_PER_MPH), 0.25 * MILE);
		assert.equal(formatDuration(36 * 60), '36 min');
		assert.equal(formatDuration(65 * 60), '1 h 5 min');
	});
});
