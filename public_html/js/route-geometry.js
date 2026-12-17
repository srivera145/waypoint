/* Distances along a route line and readings off its elevation profile, for the 3D view
 * (map-3d.js): where a point of the profile sits on the line, which point of the line a tap
 * was nearest, the height and grade there, and the Journey flyover's timing and heading.
 *
 * Pure functions on [lng, lat] arrays and [distance_m, height_m] pairs, so Node's test runner
 * loads this unchanged (tests/js/route-geometry.test.mjs).
 */

const EARTH_RADIUS_M = 6371008.8;
const METRES_PER_FOOT = 0.3048;
const RAD = Math.PI / 180;

/** Great-circle metres between two [lng, lat] points. */
export function haversine(a, b) {
	const dLat = (b[1] - a[1]) * RAD;
	const dLng = (b[0] - a[0]) * RAD;
	const h = Math.sin(dLat / 2) ** 2 + Math.cos(a[1] * RAD) * Math.cos(b[1] * RAD) * Math.sin(dLng / 2) ** 2;

	return 2 * EARTH_RADIUS_M * Math.asin(Math.min(1, Math.sqrt(h)));
}

/** Compass bearing in degrees, 0 = north, clockwise, from a to b. */
export function bearing(a, b) {
	const y = Math.sin((b[0] - a[0]) * RAD) * Math.cos(b[1] * RAD);
	const x = Math.cos(a[1] * RAD) * Math.sin(b[1] * RAD) - Math.sin(a[1] * RAD) * Math.cos(b[1] * RAD) * Math.cos((b[0] - a[0]) * RAD);

	return ((Math.atan2(y, x) / RAD) + 360) % 360;
}

/** A route's [lng, lat] coordinates with the distance to each, for lookups by distance. */
export class RouteLine {
	constructor(coordinates) {
		this.coordinates = coordinates;
		this.cumulative = new Float64Array(coordinates.length);

		for (let i = 1; i < coordinates.length; i++) {
			this.cumulative[i] = this.cumulative[i - 1] + haversine(coordinates[i - 1], coordinates[i]);
		}

		this.total = coordinates.length > 0 ? this.cumulative[coordinates.length - 1] : 0;
	}

	/** The [lng, lat] point alongM metres from the start, clamped to the line. */
	pointAt(alongM) {
		const points = this.coordinates;

		if (points.length === 0) {
			return null;
		}

		const target = Math.min(this.total, Math.max(0, alongM));
		let low = 0;
		let high = points.length - 1;

		while (high - low > 1) {
			const middle = (low + high) >> 1;

			if (this.cumulative[middle] <= target) {
				low = middle;
			} else {
				high = middle;
			}
		}

		const span = this.cumulative[high] - this.cumulative[low];
		const share = span > 0 ? (target - this.cumulative[low]) / span : 0;

		return [
			points[low][0] + (points[high][0] - points[low][0]) * share,
			points[low][1] + (points[high][1] - points[low][1]) * share,
		];
	}

	/** Travel direction at alongM: the bearing to the point aheadM further on (or from aheadM back, at the end). */
	bearingAt(alongM, aheadM = 500) {
		const from = Math.min(alongM, Math.max(0, this.total - aheadM));
		return bearing(this.pointAt(from), this.pointAt(from + aheadM));
	}

	/**
	 * The point of the line nearest a [lng, lat]: how far along it is and how far off. Flat-earth
	 * projection around the point, which is exact enough at the few hundred metres a tap is off.
	 */
	nearest(point) {
		const points = this.coordinates;
		const scaleX = Math.cos(point[1] * RAD) * RAD * EARTH_RADIUS_M;
		const scaleY = RAD * EARTH_RADIUS_M;
		let best = { alongM: 0, offM: Infinity };

		for (let i = 1; i < points.length; i++) {
			const ax = (points[i - 1][0] - point[0]) * scaleX;
			const ay = (points[i - 1][1] - point[1]) * scaleY;
			const bx = (points[i][0] - point[0]) * scaleX;
			const by = (points[i][1] - point[1]) * scaleY;
			const dx = bx - ax;
			const dy = by - ay;
			const lengthSquared = dx * dx + dy * dy;
			const t = lengthSquared === 0 ? 0 : Math.max(0, Math.min(1, -(ax * dx + ay * dy) / lengthSquared));
			const off = Math.hypot(ax + t * dx, ay + t * dy);

			if (off < best.offM) {
				best = { alongM: this.cumulative[i - 1] + t * (this.cumulative[i] - this.cumulative[i - 1]), offM: off };
			}
		}

		if (points.length === 1) {
			best = { alongM: 0, offM: haversine(points[0], point) };
		}

		return best;
	}
}

/* --- The elevation profile ------------------------------------------------------- */

/** Below this, a grade reads as level: the profile's smoothing leaves about that much noise. */
const LEVEL_PCT = 0.5;

/** Grades are rise over run across this window, as the server measures them (ElevationAnalyzer). */
export const GRADE_WINDOW_M = 400;

/** The profile's first and last distance, or null when there is nothing to read. */
export function profileSpan(profile) {
	if (!Array.isArray(profile) || profile.length < 2) {
		return null;
	}

	const first = profile[0][0];
	const last = profile[profile.length - 1][0];

	return last > first ? { first, last } : null;
}

/** The profile's height at distance d (its own distances), interpolated and clamped to its ends. */
export function heightAt(profile, d) {
	const span = profileSpan(profile);

	if (span === null) {
		return null;
	}

	if (d <= span.first) {
		return profile[0][1];
	}

	if (d >= span.last) {
		return profile[profile.length - 1][1];
	}

	let low = 0;
	let high = profile.length - 1;

	while (high - low > 1) {
		const middle = (low + high) >> 1;

		if (profile[middle][0] <= d) {
			low = middle;
		} else {
			high = middle;
		}
	}

	const run = profile[high][0] - profile[low][0];
	const share = run > 0 ? (d - profile[low][0]) / run : 0;

	return profile[low][1] + (profile[high][1] - profile[low][1]) * share;
}

/**
 * Height and grade at a share (0 to 1) of the way along the profile. The grade is signed in
 * the direction of travel, over GRADE_WINDOW_M or two profile steps, whichever is longer (a
 * long route's 120 points can be kilometres apart), kept inside the profile at its ends.
 */
export function readProfile(profile, share) {
	const span = profileSpan(profile);

	if (span === null) {
		return null;
	}

	const length = span.last - span.first;
	const d = span.first + Math.min(1, Math.max(0, share)) * length;
	const step = length / (profile.length - 1);
	const window = Math.min(length, Math.max(GRADE_WINDOW_M, 2 * step));
	const start = Math.min(span.last - window, Math.max(span.first, d - window / 2));
	const gradePct = ((heightAt(profile, start + window) - heightAt(profile, start)) / window) * 100;

	return { distanceM: d - span.first, heightM: heightAt(profile, d), gradePct };
}

/* --- Words ------------------------------------------------------------------------- */

/** "6,120 ft" or "1,865 m", as the server writes elevations (Units::formatElevation). */
export function formatElevation(metres, units = 'imperial') {
	const value = Math.round(units === 'metric' ? metres : metres / METRES_PER_FOOT);
	return `${value.toLocaleString('en-US')} ${units === 'metric' ? 'm' : 'ft'}`;
}

/** "5.8% up", "4% down", "level"; one decimal, trailing zero dropped (RouteExplainer::percent). */
export function formatGrade(gradePct) {
	if (!Number.isFinite(gradePct) || Math.abs(gradePct) < LEVEL_PCT) {
		return 'level';
	}

	const text = String(Number(Math.abs(gradePct).toFixed(1)));
	return `${text}% ${gradePct > 0 ? 'up' : 'down'}`;
}

/* --- Journey ------------------------------------------------------------------------- */

/** The flyover's length in seconds: 30 for a trip up to 20 km, rising to 60 at 300 km and beyond. */
export function journeySeconds(distanceM) {
	const km = Math.max(0, distanceM) / 1000;
	return 30 + 30 * Math.min(1, Math.max(0, (km - 20) / 280));
}

/** How far behind and above the camera rides: further back on longer trips, so it moves smoothly. */
export function journeyRange(distanceM) {
	return Math.min(6000, Math.max(1500, distanceM * 0.03));
}

/** Eases in and out, so the flyover starts and ends gently. */
export function easeInOut(t) {
	const x = Math.min(1, Math.max(0, t));
	return x * x * (3 - 2 * x);
}

/**
 * The camera's heading moved toward a target heading, across north the short way. rate is
 * the share of the gap closed per second, so a hairpin swings the view rather than snapping it.
 */
export function turnToward(current, target, seconds, rate = 1.5) {
	if (current === null || !Number.isFinite(current)) {
		return target;
	}

	const gap = ((target - current + 540) % 360) - 180;
	const share = 1 - Math.exp(-rate * Math.max(0, seconds));

	return (current + gap * share + 360) % 360;
}
