/* Smooth movement for the driving view: where to draw the vehicle and point the camera on
 * every animation frame, between position fixes that come about once a second. Pure logic:
 * no DOM, no map, no timers. navigate.js calls fix() on each fix and frame() on each frame;
 * tests/js/nav-smooth.test.mjs drives it with a fake clock.
 *
 *   const smoother = new RouteSmoother(engine.route);
 *   smoother.fix({ onRoute, alongM, position, speedMps, heading }, now);   // each fix
 *   const pose = smoother.frame(now);                                       // each frame
 *
 * On the route, the vehicle moves ALONG the route line, never in a straight line across a
 * curve: between fixes it carries on from the last fix's snapped progress at the last fix's
 * speed (dead reckoning), for at most a few seconds. A new fix is blended in over about a
 * second instead of snapped to; a difference under 6 m is mostly GPS noise and only half of it
 * is taken, so the vehicle doesn't surge once a second. The shown progress never goes backward: if the vehicle was
 * drawn ahead of the new fix, it waits for the fix to catch up.
 *
 * Off the route (a wrong turn), there is no line to follow: the vehicle glides to each fix.
 *
 * Headings are filtered: small wobbles don't turn the icon, and a stopped vehicle keeps the
 * heading it had.
 */

const EARTH_RADIUS_M = 6371008.8;
const RAD = Math.PI / 180;
const MPS_PER_MPH = 0.44704;

/** Every number the smoothing works to, in metres, seconds and metres per second. */
export const SMOOTH = {
	/** How long a correction toward a new fix takes. */
	blendMs: 1000,
	/** Dead reckoning carries on this long past the last fix, then holds (a late or lost fix). */
	maxExtrapolateS: 2.5,
	/** A new fix this far ahead of what is drawn is jumped to, not blended (after a gap). */
	jumpM: 400,
	/**
	 * A fix within this distance of where dead reckoning put the vehicle is mostly GPS noise:
	 * only noiseWeight of the difference is taken (the rest, if real, comes with the next fix),
	 * so the vehicle doesn't surge and slow once a second. Bigger differences are taken whole.
	 */
	noiseM: 6,
	noiseWeight: 0.5,
	/** Slower than this counts as stopped: no dead reckoning, heading held. */
	stoppedMps: 1,
	/** The route's heading is read over this stretch ahead of the vehicle, at least. */
	headingWindowM: 12,
	/** Seconds for the drawn heading to make up about 63% of a change. */
	headingTauS: 0.25,
	/** Off the route, heading changes smaller than this are noise. */
	headingDeadbandDeg: 4,
};

/* --- Geometry ------------------------------------------------------------------------- */

/** Initial bearing from a to b ([lng, lat]), degrees clockwise from north. */
export function bearing(a, b) {
	const y = Math.sin((b[0] - a[0]) * RAD) * Math.cos(b[1] * RAD);
	const x = Math.cos(a[1] * RAD) * Math.sin(b[1] * RAD) - Math.sin(a[1] * RAD) * Math.cos(b[1] * RAD) * Math.cos((b[0] - a[0]) * RAD);

	return (Math.atan2(y, x) / RAD + 360) % 360;
}

/** The signed shortest turn from a to b, in degrees (-180, 180]. */
export function angleDelta(a, b) {
	const d = ((b - a) % 360 + 540) % 360 - 180;
	return d === -180 ? 180 : d;
}

export function normalizeAngle(angle) {
	return ((angle % 360) + 360) % 360;
}

/** Moves $from toward $to by a share of the shortest turn. */
export function turnBy(from, to, share) {
	return normalizeAngle(from + angleDelta(from, to) * share);
}

/** The share of a change an exponential filter makes up in dt seconds. */
export function filterShare(dtS, tauS) {
	return tauS <= 0 ? 1 : 1 - Math.exp(-Math.max(0, dtS) / tauS);
}

/** Smoothstep-like ease for blends: 0 -> 0, 1 -> 1, gentle at both ends. */
export function easeBlend(t) {
	const x = Math.min(1, Math.max(0, t));
	return x * x * (3 - 2 * x);
}

function lerpPoint(a, b, t) {
	return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t];
}

/** Metres per screen pixel at a latitude and MapLibre zoom (512-pixel tiles). */
export function metresPerPixel(lat, zoom) {
	return (2 * Math.PI * EARTH_RADIUS_M * Math.cos(lat * RAD)) / (512 * 2 ** zoom);
}

/**
 * Points along a prepared route (nav-engine prepareRoute: coordinates and the distance along
 * to each), looked up from where the last lookup ended so a frame costs almost nothing.
 */
export class RoutePath {
	constructor(prepared) {
		this.coordinates = prepared.coordinates;
		this.along = prepared.along;
		this.total = prepared.total ?? prepared.along[prepared.along.length - 1];
		this.hint = 0;
	}

	segment(alongM) {
		const { along } = this;
		const at = Math.min(this.total, Math.max(0, alongM));
		let i = Math.min(this.hint, along.length - 2);

		while (i > 0 && along[i] > at) {
			i--;
		}

		while (i < along.length - 2 && along[i + 1] < at) {
			i++;
		}

		this.hint = i;
		return { i, at };
	}

	/** [lng, lat] at a distance along the route. */
	pointAt(alongM) {
		const { i, at } = this.segment(alongM);
		const { coordinates, along } = this;
		const length = along[i + 1] - along[i];
		const t = length > 0 ? (at - along[i]) / length : 0;

		return lerpPoint(coordinates[i], coordinates[i + 1], t);
	}

	/** The route's direction at a distance along it, read over a stretch ahead (a curve turns smoothly). */
	bearingAt(alongM, windowM = SMOOTH.headingWindowM) {
		const from = Math.min(alongM, Math.max(0, this.total - windowM));
		const a = this.pointAt(from);
		const b = this.pointAt(Math.min(this.total, from + windowM));

		return a[0] === b[0] && a[1] === b[1] ? null : bearing(a, b);
	}
}

/* --- The vehicle ---------------------------------------------------------------------- */

export class RouteSmoother {
	/**
	 * @param {object} prepared a route from nav-engine prepareRoute()
	 * @param {object} [options]
	 * @param {number} [options.timeScale] simulated seconds per real second (the simulator's 4x)
	 */
	constructor(prepared, { timeScale = 1 } = {}) {
		this.timeScale = timeScale;
		this.heading = null;
		this.setRoute(prepared);
	}

	/** A new route (a reroute): drawing carries on from where the vehicle is drawn now. */
	setRoute(prepared) {
		this.path = new RoutePath(prepared);
		this.point = this.point ?? null;
		this.anchor = null;
		this.blend = null;
		this.shownAlong = null;
		// The next on-route fix glides from this.point to the new route (fix()).
		this.onRoute = false;
		this.offRoute = null;
		this.transition = null;
	}

	/**
	 * One fix, already snapped by the engine:
	 *   onRoute   whether it is on the route
	 *   alongM    the engine's progress along the route (on the route)
	 *   position  {lat, lng}: the snapped point on the route, or the fix itself off it
	 *   speedMps  the engine's speed
	 *   heading   the fix's own heading, or null (used off the route)
	 */
	fix({ onRoute, alongM, position, speedMps = 0, heading = null }, nowMs) {
		const speed = speedMps > SMOOTH.stoppedMps ? speedMps : 0;
		const point = [position.lng, position.lat];

		if (onRoute && Number.isFinite(alongM)) {
			if (!this.onRoute) {
				// Joining the route (the first fix, or back from off it): glide from where the
				// vehicle is drawn to the route over the blend time.
				this.transition = this.point ? { from: this.point, start: nowMs } : null;
				this.shownAlong = alongM;
				this.blend = null;
			} else {
				const shown = this.alongAt(nowMs);
				const predicted = this.predictedAt(nowMs);
				const innovation = alongM - predicted;

				// Small differences are mostly noise: take part of them (SMOOTH.noiseM).
				if (Math.abs(innovation) < SMOOTH.noiseM) {
					alongM = predicted + innovation * SMOOTH.noiseWeight;
				}

				const error = shown - alongM;

				if (-error > SMOOTH.jumpM) {
					// Far ahead of what is drawn (a gap in fixes, a hidden page): go there.
					this.shownAlong = alongM;
					this.blend = null;
				} else {
					this.shownAlong = shown;
					this.blend = { error, start: nowMs };
				}
			}

			this.onRoute = true;
			this.offRoute = null;
			this.anchor = { along: alongM, speed, at: nowMs };
		} else {
			if (this.onRoute || this.offRoute === null) {
				this.offRoute = { from: this.point ?? point, to: point, start: nowMs };
			} else {
				this.offRoute = { from: this.pointOffRoute(nowMs), to: point, start: nowMs };
			}

			this.onRoute = false;
			this.anchor = null;
			this.transition = null;

			if (speed > 0 && Number.isFinite(heading)) {
				this.fixHeading = heading;
			}
		}

		this.speed = speed;
	}

	/** Where the vehicle is drawn now: {point: [lng, lat], alongM, heading, onRoute}. null before any fix. */
	frame(nowMs) {
		if (this.onRoute && this.anchor) {
			const along = this.alongAt(nowMs);
			this.shownAlong = along;
			let point = this.path.pointAt(along);

			if (this.transition) {
				const t = this.transition.start === null ? 1 : (nowMs - this.transition.start) / SMOOTH.blendMs;

				if (t >= 1) {
					this.transition = null;
				} else {
					point = lerpPoint(this.transition.from, point, easeBlend(t));
				}
			}

			this.point = point;
			this.updateHeading(this.path.bearingAt(along, Math.max(SMOOTH.headingWindowM, this.speed * 0.5)), nowMs, 0);

			return { point, alongM: along, heading: this.heading, onRoute: true, speedMps: this.speed };
		}

		if (this.offRoute) {
			this.point = this.pointOffRoute(nowMs);
			this.updateHeading(this.speed > 0 ? this.fixHeading ?? null : null, nowMs, SMOOTH.headingDeadbandDeg);

			return { point: this.point, alongM: null, heading: this.heading, onRoute: false, speedMps: this.speed };
		}

		return this.point ? { point: this.point, alongM: this.shownAlong, heading: this.heading, onRoute: false, speedMps: 0 } : null;
	}

	/**
	 * The progress to draw at a time: the last fix carried on at its speed (for at most
	 * maxExtrapolateS), plus what is left of the correction toward it, never less than what was
	 * drawn before.
	 */
	alongAt(nowMs) {
		const { anchor } = this;

		if (!anchor) {
			return this.shownAlong ?? 0;
		}

		const elapsedS = Math.min(SMOOTH.maxExtrapolateS, Math.max(0, (nowMs - anchor.at) / 1000) * this.timeScale);
		let along = anchor.along + anchor.speed * elapsedS;

		if (this.blend) {
			const t = (nowMs - this.blend.start) / SMOOTH.blendMs;

			if (t >= 1) {
				this.blend = null;
			} else {
				along += this.blend.error * (1 - easeBlend(t));
			}
		}

		along = Math.min(this.path.total, along);
		return this.shownAlong === null ? along : Math.max(this.shownAlong, along);
	}

	/** Where dead reckoning alone puts the vehicle now: the last fix carried on at its speed. */
	predictedAt(nowMs) {
		const { anchor } = this;
		const elapsedS = Math.min(SMOOTH.maxExtrapolateS, Math.max(0, (nowMs - anchor.at) / 1000) * this.timeScale);

		return Math.min(this.path.total, anchor.along + anchor.speed * elapsedS);
	}

	pointOffRoute(nowMs) {
		const { from, to, start } = this.offRoute;
		return lerpPoint(from, to, easeBlend((nowMs - start) / SMOOTH.blendMs));
	}

	/** Filters toward $target; null (stopped, or no direction known) holds the heading. */
	updateHeading(target, nowMs, deadband) {
		const dtS = this.lastFrameAt === undefined ? 0 : Math.max(0, (nowMs - this.lastFrameAt) / 1000);
		this.lastFrameAt = nowMs;

		if (target === null || !Number.isFinite(target)) {
			return;
		}

		if (this.heading === null) {
			this.heading = normalizeAngle(target);
			return;
		}

		if (Math.abs(angleDelta(this.heading, target)) < deadband) {
			return;
		}

		this.heading = turnBy(this.heading, target, filterShare(dtS, SMOOTH.headingTauS));
	}

	/** After the page was hidden: draw the latest fix straight away, no catching up on screen. */
	settle(nowMs) {
		this.blend = null;
		this.transition = null;

		if (this.anchor) {
			this.shownAlong = null;
			this.shownAlong = this.alongAt(nowMs);
		}

		if (this.offRoute) {
			this.offRoute.start = nowMs - SMOOTH.blendMs;
		}

		this.lastFrameAt = undefined;
	}
}

/* --- The camera ----------------------------------------------------------------------- */

const ZOOM_BY_MPH = [[0, 17], [15, 16.8], [30, 16.2], [45, 15.6], [60, 15.1], [75, 14.8]];

function interpolate(stops, x) {
	if (x <= stops[0][0]) {
		return stops[0][1];
	}

	for (let i = 1; i < stops.length; i++) {
		if (x <= stops[i][0]) {
			const [x0, y0] = stops[i - 1];
			const [x1, y1] = stops[i];
			return y0 + (y1 - y0) * (x - x0) / (x1 - x0);
		}
	}

	return stops[stops.length - 1][1];
}

/** The zoom for a speed alone: close in town, farther out on a highway. */
export function speedZoom(speedMps) {
	return interpolate(ZOOM_BY_MPH, Math.max(0, speedMps) / MPS_PER_MPH);
}

/** The zoom a turn is shown at, close up. */
export const MANEUVER_ZOOM = 17;

/**
 * The camera's zoom: by speed, and closer as a turn approaches (from about 12 seconds out,
 * at least 300 m), reaching MANEUVER_ZOOM at the turn.
 */
export function targetZoom(speedMps, distanceToManeuverM = Infinity) {
	const base = speedZoom(speedMps);

	if (!Number.isFinite(distanceToManeuverM)) {
		return base;
	}

	const approach = Math.max(300, Math.max(0, speedMps) * 12);
	const closeness = Math.min(1, Math.max(0, 1 - distanceToManeuverM / approach));

	return base + (Math.max(base, MANEUVER_ZOOM) - base) * easeBlend(closeness);
}

/**
 * How far down the visible map the vehicle sits, as the share of its height kept above it
 * for the road ahead: 0.3 when stopped, up to 0.58 at highway speed.
 */
export function lookAheadShare(speedMps) {
	const mph = Math.max(0, speedMps) / MPS_PER_MPH;
	return Math.round((0.3 + 0.28 * Math.min(1, mph / 60)) * 1000) / 1000;
}

/** Eases the camera's bearing, zoom and look-ahead toward their targets, frame by frame. */
export class CameraSmoother {
	constructor({ bearingTauS = 0.6, zoomTauS = 1.2, shareTauS = 1.5 } = {}) {
		this.tau = { bearing: bearingTauS, zoom: zoomTauS, share: shareTauS };
		this.state = null;
		this.lastAt = null;
	}

	/** target {bearing (null = keep), zoom, share} => the camera for this frame. */
	step(target, nowMs) {
		const dtS = this.lastAt === null ? 0 : Math.min(0.5, Math.max(0, (nowMs - this.lastAt) / 1000));
		this.lastAt = nowMs;

		if (this.state === null) {
			this.state = { bearing: target.bearing ?? 0, zoom: target.zoom, share: target.share };
			return { ...this.state };
		}

		if (target.bearing !== null && Number.isFinite(target.bearing)) {
			this.state.bearing = turnBy(this.state.bearing, target.bearing, filterShare(dtS, this.tau.bearing));
		}

		this.state.zoom += (target.zoom - this.state.zoom) * filterShare(dtS, this.tau.zoom);
		this.state.share += (target.share - this.state.share) * filterShare(dtS, this.tau.share);

		return { ...this.state };
	}

	/** Jump straight to the target next step (recenter, page shown again). */
	reset() {
		this.state = null;
		this.lastAt = null;
	}
}

/* --- Frame timing ---------------------------------------------------------------------- */

/** The last few thousand frame intervals, for the smoothness checks (window.waypointNav.frames). */
export class FrameStats {
	constructor(size = 3600) {
		this.size = size;
		this.intervals = [];
		this.last = null;
	}

	/** Call once per animation frame with its timestamp. A gap over 1 s (hidden page) restarts. */
	add(nowMs) {
		if (this.last !== null) {
			const dt = nowMs - this.last;

			if (dt > 0 && dt < 1000) {
				this.intervals.push(dt);

				if (this.intervals.length > this.size) {
					this.intervals.shift();
				}
			}
		}

		this.last = nowMs;
	}

	pause() {
		this.last = null;
	}

	reset() {
		this.intervals = [];
		this.last = null;
	}

	/** Frames counted, mean fps, and interval percentiles in ms; 'long' frames over 25 ms and 50 ms. */
	summary() {
		const sorted = [...this.intervals].sort((a, b) => a - b);
		const n = sorted.length;

		if (n === 0) {
			return { frames: 0, fps: 0, p50: 0, p95: 0, p99: 0, max: 0, over25: 0, over50: 0 };
		}

		const at = (q) => sorted[Math.min(n - 1, Math.floor(q * n))];
		const mean = sorted.reduce((sum, value) => sum + value, 0) / n;
		const round = (value) => Math.round(value * 10) / 10;

		return {
			frames: n,
			fps: round(1000 / mean),
			p50: round(at(0.5)),
			p95: round(at(0.95)),
			p99: round(at(0.99)),
			max: round(sorted[n - 1]),
			over25: sorted.filter((value) => value > 25).length,
			over50: sorted.filter((value) => value > 50).length,
		};
	}
}
