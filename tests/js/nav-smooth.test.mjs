// Tests for public_html/js/nav-smooth.js: smooth movement between fixes.
//   node --test "tests/js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { destinationPoint, distanceBetween, prepareRoute } from '../../public_html/js/nav-engine.js';
import {
	CameraSmoother, FrameStats, MANEUVER_ZOOM, RoutePath, RouteSmoother, SMOOTH, angleDelta, lookAheadShare, metresPerPixel, speedZoom, targetZoom,
} from '../../public_html/js/nav-smooth.js';

const START = [-95.37, 29.76];

/** A route of straight legs with a point every 5 m: [{ bearing, metres }]. */
function legs(parts, start = START) {
	const coordinates = [start];

	for (const part of parts) {
		const from = coordinates[coordinates.length - 1];
		const steps = Math.max(1, Math.round(part.metres / 5));

		for (let i = 1; i <= steps; i++) {
			coordinates.push(destinationPoint(from, part.bearing, part.metres * (i / steps)));
		}
	}

	return prepareRoute({ coordinates, maneuvers: [] });
}

/** A quarter circle of radius $r metres, turning from north to east, a point every 2 degrees. */
function arc(r = 100) {
	const centre = destinationPoint(START, 90, r);
	const coordinates = [];

	for (let deg = 270; deg <= 360; deg += 2) {
		coordinates.push(destinationPoint(centre, deg % 360, r));
	}

	return prepareRoute({ coordinates, maneuvers: [] });
}

/** Shortest distance from a point to the route's polyline, in metres (sampled finely). */
function offLine(route, point) {
	const path = new RoutePath(route);
	let best = Infinity;

	for (let along = 0; along <= route.total; along += 0.25) {
		best = Math.min(best, distanceBetween(path.pointAt(along), point));
	}

	return best;
}

function fixAt(route, alongM, speedMps, extra = {}) {
	const [lng, lat] = new RoutePath(route).pointAt(alongM);
	return { onRoute: true, alongM, position: { lat, lng }, speedMps, heading: null, ...extra };
}

describe('dead reckoning along the route', () => {
	test('between fixes the vehicle follows the route through a curve, not a straight line', () => {
		const route = arc(100);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 0, 20), 0);

		let previous = null;
		for (let t = 0; t <= 2000; t += 16) {
			const pose = smoother.frame(t);
			assert.ok(offLine(route, pose.point) < 0.5, `frame at ${t} ms is ${offLine(route, pose.point).toFixed(2)} m off the route`);

			if (previous !== null) {
				assert.ok(pose.alongM >= previous, 'progress only moves forward');
			}
			previous = pose.alongM;
		}

		// Two seconds at 20 m/s: 40 m round the bend, where a straight line from the start
		// toward the next fix would have cut the corner.
		assert.ok(Math.abs(smoother.frame(2000).alongM - 40) < 0.01);
		const chordMid = [(route.coordinates[0][0] + new RoutePath(route).pointAt(80)[0]) / 2, (route.coordinates[0][1] + new RoutePath(route).pointAt(80)[1]) / 2];
		assert.ok(offLine(route, chordMid) > 5, 'the chord really is off the curve');
	});

	test('through a right-angle corner the drawn point stays on the route line', () => {
		const route = legs([{ bearing: 0, metres: 15 }, { bearing: 90, metres: 200 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 0, 30), 0);
		const pose = smoother.frame(1000);

		assert.ok(Math.abs(pose.alongM - 30) < 0.01);
		assert.ok(offLine(route, pose.point) < 0.3);
		// 15 m past the corner: on the eastbound leg, north of the start by the first leg's length.
		assert.ok(distanceBetween(pose.point, destinationPoint(destinationPoint(START, 0, 15), 90, 15)) < 0.5);
	});

	test('dead reckoning stops after a few seconds without a fix', () => {
		const route = legs([{ bearing: 45, metres: 2000 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 100, 20), 0);

		const held = 100 + 20 * SMOOTH.maxExtrapolateS;
		assert.ok(Math.abs(smoother.frame(SMOOTH.maxExtrapolateS * 1000).alongM - held) < 0.01);
		assert.ok(Math.abs(smoother.frame(10000).alongM - held) < 0.01, 'holds, rather than driving on alone');
	});

	test('a stopped vehicle is not moved by dead reckoning', () => {
		const route = legs([{ bearing: 0, metres: 500 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 50, 0.4), 0);

		assert.equal(smoother.frame(2000).alongM, 50);
	});

	test('the simulator\'s faster clock speeds dead reckoning up to match', () => {
		const route = legs([{ bearing: 0, metres: 2000 }]);
		const smoother = new RouteSmoother(route, { timeScale: 4 });
		smoother.fix(fixAt(route, 0, 20), 0);

		assert.ok(Math.abs(smoother.frame(250).alongM - 20) < 0.01);
	});
});

describe('new fixes', () => {
	test('a noisy fix behind what is drawn never moves the vehicle backward', () => {
		const route = legs([{ bearing: 90, metres: 2000 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 0, 20), 0);
		assert.ok(Math.abs(smoother.frame(1000).alongM - 20) < 0.01);

		// The next fix says 12 m: 8 m behind what is on screen.
		smoother.fix(fixAt(route, 12, 20), 1000);
		let previous = 20;
		const samples = [];

		for (let t = 1000; t <= 3000; t += 16) {
			const along = smoother.frame(t).alongM;
			assert.ok(along >= previous - 1e-9, `went back from ${previous} to ${along} at ${t} ms`);
			previous = along;
			samples.push(along);
		}

		// It waited, then carried on with the fix's own track once that passed it.
		assert.ok(samples[5] < 20 + 2, 'barely moves while the fix catches up');
		assert.ok(Math.abs(smoother.frame(3000).alongM - (12 + 20 * 2)) < 0.01);
	});

	test('a fix ahead of what is drawn is blended in over about a second, not snapped to', () => {
		const route = legs([{ bearing: 90, metres: 2000 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 0, 20), 0);
		assert.ok(Math.abs(smoother.frame(1000).alongM - 20) < 0.01);

		// The fix says 30 m: 10 m ahead of the screen.
		smoother.fix(fixAt(route, 30, 20), 1000);
		const at = (t) => smoother.frame(t).alongM;
		const right = (t) => 30 + 20 * (t - 1000) / 1000;

		assert.ok(Math.abs(at(1000) - 20) < 0.01, 'no jump at the moment the fix arrives');
		const quarter = at(1250);
		assert.ok(quarter > 20 + 20 * 0.25 && quarter < right(1250) - 1, `part way at 250 ms (${quarter})`);
		const half = at(1500);
		assert.ok(Math.abs(half - (right(1500) - 5)) < 0.01, `half the correction at 500 ms (${half})`);
		assert.ok(Math.abs(at(2000) - right(2000)) < 0.01, 'on the fix\'s track once the blend is done');
	});

	test('a small difference is mostly GPS noise and only half of it is taken; a big one is taken whole', () => {
		const route = legs([{ bearing: 90, metres: 3000 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 0, 20), 0);
		smoother.frame(1000);

		// Dead reckoning says 20 m; the fix says 24 m: 22 m is taken.
		smoother.fix(fixAt(route, 24, 20), 1000);
		assert.ok(Math.abs(smoother.frame(2000).alongM - 42) < 0.01);

		// Dead reckoning says 42 m; the fix says 60 m: that is real, and taken whole.
		smoother.fix(fixAt(route, 60, 20), 2000);
		assert.ok(Math.abs(smoother.frame(3000).alongM - 80) < 0.01);
	});

	test('every frame of a blend moves forward by a sane step at 60 fps', () => {
		const route = legs([{ bearing: 0, metres: 5000 }]);
		const smoother = new RouteSmoother(route);
		const speed = 29; // 65 mph
		let truth = 0;
		let previous = null;
		let largest = 0;

		for (let t = 0; t <= 20000; t += 1000 / 60) {
			if (Math.abs(t % 1000) < 1000 / 60 - 1e-6) {
				// One fix a second, with up to 6 m of along-track noise.
				truth = speed * t / 1000;
				smoother.fix(fixAt(route, truth + Math.sin(t) * 6, speed), t);
			}

			const along = smoother.frame(t).alongM;
			if (previous !== null) {
				largest = Math.max(largest, along - previous);
			}
			previous = along;
		}

		// At 65 mph a frame is 0.48 m; corrections make it at most a little more. A jump to the
		// next fix would be a whole second's 29 m.
		assert.ok(largest < 1.6, `largest step ${largest.toFixed(2)} m`);
	});

	test('after a long gap (a hidden page) the vehicle jumps to the fix', () => {
		const route = legs([{ bearing: 0, metres: 5000 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 0, 20), 0);
		smoother.frame(1000);
		smoother.fix(fixAt(route, 1500, 20), 60000);

		assert.ok(Math.abs(smoother.frame(60000).alongM - 1500) < 0.01);
	});

	test('off the route the vehicle glides to each fix', () => {
		const route = legs([{ bearing: 0, metres: 1000 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 100, 15), 0);
		const onRoute = smoother.frame(500).point;
		const off = destinationPoint(onRoute, 90, 40);
		smoother.fix({ onRoute: false, alongM: null, position: { lat: off[1], lng: off[0] }, speedMps: 15, heading: 90 }, 500);

		assert.ok(distanceBetween(smoother.frame(500).point, onRoute) < 0.01, 'starts where it was drawn');
		const middle = distanceBetween(smoother.frame(1000).point, onRoute);
		assert.ok(middle > 10 && middle < 30, `half way (${middle.toFixed(1)} m)`);
		assert.ok(distanceBetween(smoother.frame(1600).point, off) < 0.01, 'at the fix after the blend');
	});

	test('joining a new route after a reroute glides onto it', () => {
		const first = legs([{ bearing: 0, metres: 1000 }]);
		const smoother = new RouteSmoother(first);
		smoother.fix(fixAt(first, 200, 15), 0);
		const before = smoother.frame(100).point;

		const second = legs([{ bearing: 90, metres: 1000 }], destinationPoint(before, 90, 20));
		smoother.setRoute(second);
		smoother.fix(fixAt(second, 0, 15), 200);

		assert.ok(distanceBetween(smoother.frame(200).point, before) < 0.5, 'no jump to the new route');
		assert.ok(offLine(second, smoother.frame(1300).point) < 0.5, 'on the new route after the blend');
	});
});

describe('heading', () => {
	test('the heading follows the route and turns smoothly through a corner', () => {
		const route = legs([{ bearing: 0, metres: 100 }, { bearing: 90, metres: 100 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 80, 10), 0);
		let previous = smoother.frame(0).heading;
		let biggest = 0;

		for (let t = 16; t <= 4000; t += 16) {
			const { heading } = smoother.frame(t);
			biggest = Math.max(biggest, Math.abs(angleDelta(previous, heading)));
			previous = heading;
		}

		assert.ok(Math.abs(angleDelta(previous, 90)) < 2, `ends facing east (${previous})`);
		assert.ok(biggest < 15, `no snap: largest turn in one frame ${biggest.toFixed(1)} deg`);
	});

	test('a stopped vehicle keeps its heading, whatever the fixes say', () => {
		const route = legs([{ bearing: 30, metres: 500 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix(fixAt(route, 100, 10), 0);
		smoother.frame(0);
		smoother.frame(1000);
		const before = smoother.frame(1000).heading;

		// Stopped, off the route (a car park), headings all over the place.
		const here = new RoutePath(route).pointAt(110);
		for (let i = 0; i < 30; i++) {
			const spot = destinationPoint(here, (i * 137) % 360, 3);
			smoother.fix({ onRoute: false, alongM: null, position: { lat: spot[1], lng: spot[0] }, speedMps: 0.3, heading: (i * 97) % 360 }, 2000 + i * 1000);

			for (let t = 0; t < 1000; t += 100) {
				assert.ok(Math.abs(angleDelta(before, smoother.frame(2000 + i * 1000 + t).heading)) < 1e-9, 'heading held');
			}
		}
	});

	test('small heading noise off the route does not turn the icon', () => {
		const route = legs([{ bearing: 0, metres: 500 }]);
		const smoother = new RouteSmoother(route);
		smoother.fix({ onRoute: false, alongM: null, position: { lat: START[1], lng: START[0] }, speedMps: 10, heading: 180 }, 0);
		smoother.frame(0);
		const settled = smoother.frame(0).heading;

		for (let i = 1; i <= 20; i++) {
			smoother.fix({ onRoute: false, alongM: null, position: { lat: START[1] - i * 0.0001, lng: START[0] }, speedMps: 10, heading: 180 + (i % 2 ? 3 : -3) }, i * 1000);
			smoother.frame(i * 1000 + 500);
		}

		assert.equal(smoother.frame(21000).heading, settled);
	});

	test('heading turns the short way across north', () => {
		const camera = new CameraSmoother();
		camera.step({ bearing: 350, zoom: 15, share: 0.4 }, 0);
		const next = camera.step({ bearing: 10, zoom: 15, share: 0.4 }, 100);

		assert.ok(next.bearing > 350 || next.bearing < 10, `went the long way: ${next.bearing}`);
	});
});

describe('camera', () => {
	test('zoom is closer in town and farther out on the highway', () => {
		assert.ok(speedZoom(0) > speedZoom(25 * 0.44704));
		assert.ok(speedZoom(25 * 0.44704) > speedZoom(65 * 0.44704));
		assert.ok(speedZoom(65 * 0.44704) >= 14.5);
	});

	test('zoom comes in as a turn approaches', () => {
		const highway = 29;
		const far = targetZoom(highway, 5000);
		const near = targetZoom(highway, 150);
		const at = targetZoom(highway, 0);

		assert.equal(far, speedZoom(highway));
		assert.ok(near > far && near < at);
		assert.equal(at, MANEUVER_ZOOM);
	});

	test('more road ahead is shown at speed', () => {
		assert.ok(lookAheadShare(0) < lookAheadShare(30 * 0.44704));
		assert.ok(lookAheadShare(30 * 0.44704) < lookAheadShare(65 * 0.44704));
		assert.ok(lookAheadShare(100) <= 0.58);
	});

	test('the camera eases toward its target instead of jumping', () => {
		const camera = new CameraSmoother();
		camera.step({ bearing: 0, zoom: 15, share: 0.3 }, 0);
		const next = camera.step({ bearing: 90, zoom: 17, share: 0.58 }, 16);

		assert.ok(next.bearing > 0 && next.bearing < 10);
		assert.ok(next.zoom > 15 && next.zoom < 15.1);
	});

	test('metres per pixel halves with each zoom level', () => {
		const a = metresPerPixel(30, 15);
		assert.ok(Math.abs(a / metresPerPixel(30, 16) - 2) < 1e-9);
		assert.ok(a > 2 && a < 3);
	});
});

describe('frame timing', () => {
	test('summarises intervals and counts long frames, ignoring a hidden-page gap', () => {
		const stats = new FrameStats();
		let t = 0;

		for (let i = 0; i < 100; i++) {
			stats.add(t);
			t += i === 50 ? 40 : 16.7;
		}

		stats.add(t + 5000);
		const summary = stats.summary();

		assert.equal(summary.frames, 99);
		assert.equal(summary.over25, 1);
		assert.equal(summary.over50, 0);
		assert.ok(summary.fps > 55 && summary.fps < 61);
		assert.equal(summary.p50, 16.7);
	});
});
