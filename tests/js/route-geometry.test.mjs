// Tests for public_html/js/route-geometry.js and public_html/js/drive-state.js.
//   node --test "tests/js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { RouteLine, bearing, easeInOut, formatElevation, formatGrade, haversine, heightAt, journeyRange, journeySeconds, readProfile, turnToward } from '../../public_html/js/route-geometry.js';
import { FRESH_MS, MOVING_MPS, clearReport, publishReport, readReport, threeDLock } from '../../public_html/js/drive-state.js';

const near = (actual, expected, tolerance, message) => assert.ok(Math.abs(actual - expected) <= tolerance, `${message ?? ''} ${actual} vs ${expected} ±${tolerance}`);

// A line due east along the equator: 0.01° of longitude there is about 1113 m.
const east = new RouteLine([[0, 0], [0.01, 0], [0.02, 0]]);

describe('distances along a line', () => {
	test('haversine and the line total agree with the known length of a degree', () => {
		near(haversine([0, 0], [1, 0]), 111195, 5);
		near(east.total, 2 * 1111.95, 1);
	});

	test('pointAt interpolates and clamps to the ends', () => {
		assert.deepEqual(east.pointAt(-50), [0, 0]);
		assert.deepEqual(east.pointAt(1e9), [0.02, 0]);
		const [lng, lat] = east.pointAt(east.total * 0.75);
		near(lng, 0.015, 1e-9);
		near(lat, 0, 1e-12);
	});

	test('nearest finds how far along a tap off the line is, and how far off', () => {
		const tap = [0.005, 0.001]; // ~111 m north of the first segment's middle
		const hit = east.nearest(tap);
		near(hit.alongM, 556, 2);
		near(hit.offM, 111, 1);
	});

	test('bearings: east is 90, north is 0, and the end of a line looks back along it', () => {
		near(bearing([0, 0], [1, 0]), 90, 1e-9);
		near(bearing([0, 0], [0, 1]), 0, 1e-9);
		near(east.bearingAt(east.total, 500), 90, 1e-6);
	});
});

describe('reading the elevation profile', () => {
	// 2 km, climbing 120 m over the first km (12%), then level.
	const profile = [[0, 1300], [500, 1360], [1000, 1420], [1500, 1420], [2000, 1420]];

	test('heightAt interpolates between samples and clamps past the ends', () => {
		assert.equal(heightAt(profile, 250), 1330);
		assert.equal(heightAt(profile, -10), 1300);
		assert.equal(heightAt(profile, 9999), 1420);
		assert.equal(heightAt([[0, 5]], 0), null);
	});

	test('readProfile gives the height the chart shows and a signed grade over the 400 m window', () => {
		const climbing = readProfile(profile, 0.25); // 500 m in
		assert.equal(climbing.distanceM, 500);
		assert.equal(climbing.heightM, 1360);
		near(climbing.gradePct, 12, 1e-9);

		const level = readProfile(profile, 0.9);
		near(level.gradePct, 0, 1e-9);

		// The window stays inside the profile at its ends.
		near(readProfile(profile, 0).gradePct, 12, 1e-9);
	});

	test('a long route with sparse points widens the grade window to two steps', () => {
		const sparse = [[0, 0], [5000, 100], [10000, 0]];
		// Two steps = the whole 10 km: 0 m net, so level, not the 2% of one step.
		near(readProfile(sparse, 0.5).gradePct, 0, 1e-9);
	});

	test('descending reads down', () => {
		const down = readProfile([[0, 2000], [1000, 1940]], 0.5);
		near(down.gradePct, -6, 1e-9);
		assert.equal(formatGrade(down.gradePct), '6% down');
	});
});

describe('words', () => {
	test('elevations as the server writes them', () => {
		assert.equal(formatElevation(1865.3, 'imperial'), '6,120 ft');
		assert.equal(formatElevation(1865.3, 'metric'), '1,865 m');
	});

	test('grades: one decimal, trailing zero dropped, level under half a percent', () => {
		assert.equal(formatGrade(5.84), '5.8% up');
		assert.equal(formatGrade(7.0), '7% up');
		assert.equal(formatGrade(0.3), 'level');
		assert.equal(formatGrade(NaN), 'level');
	});
});

describe('Journey', () => {
	test('lasts 30 to 60 seconds, scaled to distance', () => {
		assert.equal(journeySeconds(5000), 30);
		assert.equal(journeySeconds(20000), 30);
		near(journeySeconds(48000), 33, 0.01); // Salt Lake City to Park City
		assert.equal(journeySeconds(300000), 60);
		assert.equal(journeySeconds(900000), 60);
	});

	test('rides 1.5 to 6 km behind, eases at both ends', () => {
		assert.equal(journeyRange(10000), 1500);
		assert.equal(journeyRange(1e7), 6000);
		assert.equal(easeInOut(0), 0);
		assert.equal(easeInOut(0.5), 0.5);
		assert.equal(easeInOut(1), 1);
		assert.ok(easeInOut(0.1) < 0.1);
	});

	test('turnToward turns across north the short way, and gradually', () => {
		assert.equal(turnToward(null, 120, 0.1), 120);
		const step = turnToward(350, 10, 0.1);
		assert.ok(step > 350 || step < 10, `went the long way: ${step}`);
		assert.ok(Math.abs(((step - 350 + 540) % 360) - 180) < 20);
		near(turnToward(0, 90, 100), 90, 1e-6);
	});
});

describe('3D while driving (drive-state.js)', () => {
	const now = 1_000_000_000;
	const report = (overrides) => ({ id: 7, moving: true, passenger: false, at: now - 1000, ...overrides });

	test('no active drive: open, whatever an old report says', () => {
		assert.equal(threeDLock({ activeDriveId: null, report: report(), now }).locked, false);
	});

	test('the driving view says moving: shut; stopped: open', () => {
		assert.equal(threeDLock({ activeDriveId: 7, report: report(), now }).locked, true);
		assert.equal(threeDLock({ activeDriveId: 7, report: report({ moving: false }), now }).locked, false);
	});

	test('Passenger mode opens it while moving, even when the report is old', () => {
		assert.equal(threeDLock({ activeDriveId: 7, report: report({ passenger: true }), now }).locked, false);
		assert.equal(threeDLock({ activeDriveId: 7, report: report({ passenger: true, at: now - 10 * FRESH_MS }), now }).locked, false);
	});

	test('a report from another drive or gone stale: the page\'s own speed decides', () => {
		assert.equal(threeDLock({ activeDriveId: 8, report: report(), now }).locked, false);
		assert.equal(threeDLock({ activeDriveId: 7, report: report({ at: now - FRESH_MS - 1 }), now }).locked, false);
		assert.equal(threeDLock({ activeDriveId: 7, report: null, speedMps: MOVING_MPS + 1, now }).locked, true);
		assert.equal(threeDLock({ activeDriveId: 7, report: null, speedMps: 0.5, now }).locked, false);
	});

	test('reports round-trip through storage, and only the same drive clears one', () => {
		const store = new Map();
		const storage = { getItem: (key) => store.get(key) ?? null, setItem: (key, value) => store.set(key, value), removeItem: (key) => store.delete(key) };
		publishReport({ id: 7, moving: true, passenger: false }, storage, now);
		assert.deepEqual(readReport(storage), { id: 7, moving: true, passenger: false, at: now });
		clearReport(8, storage);
		assert.notEqual(readReport(storage), null);
		clearReport(7, storage);
		assert.equal(readReport(storage), null);
		assert.equal(readReport({ getItem: () => '{not json' }), null);
	});
});
