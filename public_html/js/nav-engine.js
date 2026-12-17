/* Waypoint's navigation engine: turns a stream of position fixes into progress along a route
 * and the things a driver should hear. Pure logic: no DOM, no map, no timers, no network. The
 * driving view (navigate.js) feeds it fixes and draws what it emits; tests/js drive it directly.
 *
 *   const engine = new NavEngine({ route, units: 'imperial' });
 *   engine.on('announce', ({ text, kind }) => ...);
 *   engine.update({ lat, lng, accuracy, heading, speed, timestamp });   // each fix
 *   engine.tick(now);                                                    // every second or so
 *
 * A route is what /api/navigation/* returns: { polyline, polyline_precision, maneuvers,
 * distance_m, duration_s, speed_limits }, or { coordinates: [[lng, lat], ...], maneuvers, ... }
 * in tests. speed_limits, when the server could say, are [from point, to point, km/h] spans.
 *
 * Events: progress, maneuverchange, announce, offroute, rerouted, arrived, gpslost, gpsrestored.
 */

const EARTH_RADIUS_M = 6371008.8;
const RAD = Math.PI / 180;
const METRES_PER_MILE = 1609.344;
const METRES_PER_FOOT = 0.3048;
const MPS_PER_MPH = 0.44704;

/** Every threshold the engine works to, in metres, seconds and metres per second. */
export const THRESHOLDS = {
	/** A fix less accurate than this is drawn but never decides anything. */
	poorAccuracyM: 50,
	/** Accuracy worse than this counts as "poor" for the off-route distance. */
	roughAccuracyM: 25,
	offRouteM: 40,
	offRouteRoughM: 50,
	offRouteFixes: 3,
	/** 5 mph: slower than this, a car is parking or crawling, not driving off its route. */
	movingMps: 5 * MPS_PER_MPH,
	offRouteRepeatS: 15,
	/** After a reroute, how long the car may take to reach the new route before it counts as off it. */
	joinS: 60,
	/** Far from the route on the very first fix: the drive starts somewhere else. */
	startOffRouteM: 150,
	arrivalRadiusM: 30,
	/** Stopped this close to the end of the route also counts as arriving. */
	arrivalStoppedM: 50,
	arrivalNearEndM: 300,
	stoppedMps: 1,
	gpsLostS: 10,
	/** How far back along the route a fix may snap: GPS jitter, never a jump backwards. */
	snapBackM: 30,
	prepareS: 10,
	prepareMinM: 150 * METRES_PER_FOOT,
	/** "now" is said within this many seconds of the turn, or this many metres. */
	nowS: 1.5,
	nowMinM: 20,
	/** "Then:" shows the maneuver after next when it follows this closely (0.3 mi). */
	thenM: 0.3 * METRES_PER_MILE,
	/** A leg this long, and at least 1.5 alert distances, earns a "Continue for..." after its turn. */
	postMinM: 1000,
	postAfterS: 3,
	postAfterMinM: 30,
};

/**
 * The "alert" distance for a speed: about 2 mi above 55 mph, half a mile from 35 to 55 mph,
 * a quarter mile below that.
 */
export function alertDistance(speedMps) {
	const mph = speedMps / MPS_PER_MPH;

	if (mph > 55) {
		return 2 * METRES_PER_MILE;
	}

	return mph >= 35 ? 0.5 * METRES_PER_MILE : 0.25 * METRES_PER_MILE;
}

export function prepareDistance(speedMps) {
	return Math.max(THRESHOLDS.prepareMinM, speedMps * THRESHOLDS.prepareS);
}

export function nowDistance(speedMps) {
	return Math.max(THRESHOLDS.nowMinM, speedMps * THRESHOLDS.nowS);
}

/* --- Formatting ---------------------------------------------------------------- */

/**
 * A distance the way a driver reads it on the banner: "800 ft", "0.3 mi", "12 mi";
 * "950 m", "1.4 km". Feet and metres go in steps of 50 (10 under 100).
 */
export function formatDistance(metres, units = 'imperial') {
	const m = Math.max(0, metres);
	const step = (value) => (value < 100 ? Math.round(value / 10) * 10 : Math.round(value / 50) * 50);

	if (units === 'metric') {
		if (m < 975) {
			return `${step(m)} m`;
		}

		const km = m / 1000;
		return km < 9.95 ? `${km.toFixed(1)} km` : `${Math.round(km)} km`;
	}

	const feet = m / METRES_PER_FOOT;

	if (feet < 975) {
		return `${step(feet)} ft`;
	}

	const miles = m / METRES_PER_MILE;
	return miles < 9.95 ? `${miles.toFixed(1)} mi` : `${Math.round(miles)} mi`;
}

/** A distance the way a driver hears it: "500 feet", "a quarter mile", "1 and a half miles". */
export function spokenDistance(metres, units = 'imperial') {
	const m = Math.max(0, metres);

	if (units === 'metric') {
		if (m < 950) {
			return `${Math.max(100, Math.round(m / 100) * 100)} metres`;
		}

		const half = Math.round(m / 500) / 2;
		if (half < 1.25) {
			return '1 kilometre';
		}

		return m < 9750 ? `${halves(half)} kilometres` : `${Math.round(m / 1000)} kilometres`;
	}

	const feet = m / METRES_PER_FOOT;

	if (feet < 950) {
		return `${Math.max(100, Math.round(feet / 100) * 100)} feet`;
	}

	const miles = m / METRES_PER_MILE;

	if (miles < 0.375) {
		return 'a quarter mile';
	}

	if (miles < 0.625) {
		return 'half a mile';
	}

	if (miles < 0.875) {
		return 'three quarters of a mile';
	}

	if (miles < 1.25) {
		return '1 mile';
	}

	return miles < 2.75 ? `${halves(Math.round(miles * 2) / 2)} miles` : `${Math.round(miles)} miles`;
}

function halves(value) {
	const whole = Math.floor(value);

	return value - whole >= 0.5 ? `${whole} and a half` : `${whole}`;
}

/** "under 1 min", "36 min", "1 h 5 min" (the same wording as the server's Units::formatDuration). */
export function formatDuration(seconds) {
	const minutes = Math.round(Math.max(0, seconds) / 60);

	if (minutes === 0) {
		return 'under 1 min';
	}

	if (minutes < 60) {
		return `${minutes} min`;
	}

	const rest = minutes % 60;
	return `${Math.floor(minutes / 60)} h${rest > 0 ? ` ${rest} min` : ''}`;
}

/* --- Geometry ------------------------------------------------------------------ */

/** Encoded polyline to [lng, lat] pairs (the same decoder as map-core, kept here so this file stands alone). */
export function decodePolyline(encoded, precision = 6) {
	const factor = 10 ** precision;
	const points = [];
	let index = 0;
	let lat = 0;
	let lng = 0;

	const next = () => {
		let result = 0;
		let scale = 1;
		let byte;

		do {
			if (index >= encoded.length) {
				throw new Error('The route line was cut short.');
			}

			byte = encoded.charCodeAt(index++) - 63;
			result += (byte & 0x1f) * scale;
			scale *= 32;
		} while (byte >= 0x20);

		return result % 2 === 1 ? -(result + 1) / 2 : result / 2;
	};

	while (index < encoded.length) {
		lat += next();
		lng += next();
		points.push([lng / factor, lat / factor]);
	}

	return points;
}

/** Great-circle distance in metres between two [lng, lat] points. */
export function distanceBetween(a, b) {
	const dLat = (b[1] - a[1]) * RAD;
	const dLng = (b[0] - a[0]) * RAD;
	const h = Math.sin(dLat / 2) ** 2 + Math.cos(a[1] * RAD) * Math.cos(b[1] * RAD) * Math.sin(dLng / 2) ** 2;

	return 2 * EARTH_RADIUS_M * Math.asin(Math.min(1, Math.sqrt(h)));
}

/** Initial bearing from a to b, degrees clockwise from north. */
export function bearingBetween(a, b) {
	const y = Math.sin((b[0] - a[0]) * RAD) * Math.cos(b[1] * RAD);
	const x = Math.cos(a[1] * RAD) * Math.sin(b[1] * RAD) - Math.sin(a[1] * RAD) * Math.cos(b[1] * RAD) * Math.cos((b[0] - a[0]) * RAD);

	return (Math.atan2(y, x) / RAD + 360) % 360;
}

/** The point $metres from $from along $bearing degrees. */
export function destinationPoint(from, bearing, metres) {
	const angular = metres / EARTH_RADIUS_M;
	const theta = bearing * RAD;
	const lat1 = from[1] * RAD;
	const lng1 = from[0] * RAD;
	const lat2 = Math.asin(Math.sin(lat1) * Math.cos(angular) + Math.cos(lat1) * Math.sin(angular) * Math.cos(theta));
	const lng2 = lng1 + Math.atan2(Math.sin(theta) * Math.sin(angular) * Math.cos(lat1), Math.cos(angular) - Math.sin(lat1) * Math.sin(lat2));

	return [lng2 / RAD, lat2 / RAD];
}

function angleBetween(a, b) {
	const diff = Math.abs(a - b) % 360;
	return diff > 180 ? 360 - diff : diff;
}

/**
 * A route ready to navigate: its points, the distance along it to each point, and each
 * maneuver's position along it.
 */
export function prepareRoute(route) {
	const coordinates = route.coordinates ?? decodePolyline(route.polyline ?? '', route.polyline_precision ?? 6);

	if (coordinates.length < 2) {
		throw new Error('A route needs at least two points.');
	}

	const along = [0];
	for (let i = 1; i < coordinates.length; i++) {
		along.push(along[i - 1] + distanceBetween(coordinates[i - 1], coordinates[i]));
	}

	const total = along[along.length - 1];
	const last = coordinates.length - 1;
	const maneuvers = (route.maneuvers ?? []).map((maneuver, index) => ({
		...maneuver,
		index,
		at: along[Math.min(last, Math.max(0, maneuver.begin_shape_index ?? 0))],
		end: along[Math.min(last, Math.max(0, maneuver.end_shape_index ?? 0))],
		isDestination: String(maneuver.type ?? '').startsWith('destination'),
	}));

	// A route with no steps still navigates: a start and an arrival.
	if (maneuvers.length === 0) {
		maneuvers.push({ index: 0, type: 'start', instruction: 'Head to your destination.', at: 0, end: total, time_s: route.duration_s ?? 0, isDestination: false });
		maneuvers.push({ index: 1, type: 'destination', instruction: 'You have arrived at your destination.', at: total, end: total, time_s: 0, isDestination: true });
	}

	// Posted limits: the server's [from point, to point, km/h] spans, as distances along the route.
	const speedLimits = (Array.isArray(route.speed_limits) ? route.speed_limits : [])
		.filter((span) => Array.isArray(span) && span.length === 3 && Number.isFinite(span[2]) && span[2] > 0)
		.map(([from, to, kph]) => ({ from: along[Math.min(last, Math.max(0, from))], to: along[Math.min(last, Math.max(0, to))], kph }))
		.filter((span) => span.to > span.from)
		.sort((a, b) => a.from - b.from);

	return { coordinates, along, total, maneuvers, speedLimits, durationS: route.duration_s ?? maneuvers.reduce((sum, m) => sum + (m.time_s ?? 0), 0) };
}

/** The posted limit, in km/h, at a distance along a prepared route; null where it isn't known. */
export function speedLimitAt(prepared, alongM) {
	const spans = prepared.speedLimits ?? [];
	let low = 0;
	let high = spans.length - 1;

	while (low <= high) {
		const mid = (low + high) >> 1;

		if (spans[mid].to <= alongM) {
			low = mid + 1;
		} else if (spans[mid].from > alongM) {
			high = mid - 1;
		} else {
			return spans[mid].kph;
		}
	}

	return null;
}

/** A speed as the speed display shows it: whole mph, or whole km/h. */
export function speedNumber(mps, units = 'imperial') {
	return Math.max(0, Math.round(units === 'metric' ? mps * 3.6 : mps / MPS_PER_MPH));
}

/** A posted limit (km/h, as OpenStreetMap keeps it) as its sign shows it: whole mph, or km/h. */
export function limitNumber(kph, units = 'imperial') {
	return Math.round(units === 'metric' ? kph : kph / (METRES_PER_MILE / 1000));
}

/**
 * Over the limit, for the speed display: by 3 mph or 5 km/h or more, so a speed right at the
 * limit doesn't flicker between the two.
 */
export function overLimit(speed, limit, units = 'imperial') {
	return limit !== null && speed >= limit + (units === 'metric' ? 5 : 3);
}

/** The route's points before and after a distance along it, for drawing behind and ahead. */
export function splitRoute(prepared, alongM) {
	const { coordinates, along } = prepared;
	const at = Math.min(prepared.total, Math.max(0, alongM));
	let i = 0;

	while (i < along.length - 2 && along[i + 1] < at) {
		i++;
	}

	const segment = along[i + 1] - along[i];
	const t = segment > 0 ? (at - along[i]) / segment : 0;
	const point = [
		coordinates[i][0] + (coordinates[i + 1][0] - coordinates[i][0]) * t,
		coordinates[i][1] + (coordinates[i + 1][1] - coordinates[i][1]) * t,
	];

	return { behind: [...coordinates.slice(0, i + 1), point], ahead: [point, ...coordinates.slice(i + 1)], point };
}

/* --- The engine ---------------------------------------------------------------- */

export class NavEngine {
	/**
	 * @param {object} options
	 * @param {object} options.route see the file comment
	 * @param {'imperial'|'metric'} [options.units]
	 * @param {{lat: number, lng: number}} [options.destination] the place itself, when it is
	 *        off the road the route ends on
	 */
	constructor({ route, units = 'imperial', destination = null }) {
		this.units = units === 'metric' ? 'metric' : 'imperial';
		this.destination = destination ? [destination.lng, destination.lat] : null;
		this.listeners = new Map();
		this.routeVersion = 0;
		this.distanceDrivenM = 0;
		this.lastFix = null; // the last fix of any accuracy
		this.lastGoodFix = null;
		this.gpsLost = false;
		this.arrived = false;
		this.speedMps = 0;
		this.heading = null;
		this.useRoute(route);
	}

	on(type, listener) {
		if (!this.listeners.has(type)) {
			this.listeners.set(type, new Set());
		}

		this.listeners.get(type).add(listener);
		return () => this.listeners.get(type)?.delete(listener);
	}

	emit(type, detail = {}) {
		for (const listener of this.listeners.get(type) ?? []) {
			listener(detail);
		}
	}

	/** Swaps in a new route (a reroute) and emits 'rerouted'. Guidance continues from it. */
	setRoute(route) {
		this.useRoute(route);
		// A reroute starts on the nearest road, which may be a little way from the car (it was
		// off its route, after all): driving toward it is joining, not leaving.
		this.joining = { distance: Infinity, since: this.lastFix?.timestamp ?? 0 };
		this.emit('rerouted', { route: this.route });
	}

	useRoute(route) {
		this.route = prepareRoute(route);
		this.routeVersion++;
		this.alongM = 0;
		this.started = false;
		this.maneuverIndex = 0;
		this.spoken = new Set();
		this.offRouteCount = 0;
		this.offRoute = false;
		this.offRouteAt = null;
		this.lastProgress = null;
		this.joining = null;
	}

	/** True between an off-route and the reroute (or rejoining the route) that resolves it. */
	get isOffRoute() {
		return this.offRoute;
	}

	/** Calls 'gpslost' once no fix has come for THRESHOLDS.gpsLostS. Call it about once a second. */
	tick(now) {
		if (this.arrived || this.lastFix === null || this.gpsLost) {
			return;
		}

		if (now - this.lastFix.timestamp >= THRESHOLDS.gpsLostS * 1000) {
			this.gpsLost = true;
			this.emit('gpslost', { since: this.lastFix.timestamp });
		}
	}

	/** One position fix: {lat, lng, accuracy (m), heading (deg or null), speed (m/s or null), timestamp (ms)}. */
	update(fix) {
		if (this.arrived || !Number.isFinite(fix?.lat) || !Number.isFinite(fix?.lng)) {
			return;
		}

		const timestamp = Number.isFinite(fix.timestamp) ? fix.timestamp : (this.lastFix?.timestamp ?? 0) + 1000;

		if (this.gpsLost) {
			this.gpsLost = false;
			this.emit('gpsrestored', { timestamp });
		}

		const point = [fix.lng, fix.lat];
		const accuracy = Number.isFinite(fix.accuracy) ? fix.accuracy : null;
		const good = accuracy === null || accuracy <= THRESHOLDS.poorAccuracyM;
		this.lastFix = { point, timestamp, accuracy };

		if (!good) {
			// Shown where it says, but nothing is decided on it.
			this.emit('progress', { ...this.lastProgress, raw: { lat: fix.lat, lng: fix.lng }, position: this.lastProgress?.position ?? { lat: fix.lat, lng: fix.lng }, accuracy, poor: true });
			return;
		}

		this.measure(point, timestamp, fix);
		const snap = this.snap(point, timestamp);
		this.lastGoodFix = { point, timestamp };
		const threshold = accuracy !== null && accuracy > THRESHOLDS.roughAccuracyM ? THRESHOLDS.offRouteRoughM : THRESHOLDS.offRouteM;
		const isOff = snap.distance > threshold;
		const firstFix = !this.started;
		this.started = true;

		if (this.joining !== null && (!isOff || snap.distance > this.joining.distance + 5 || timestamp - this.joining.since > THRESHOLDS.joinS * 1000)) {
			// On the new route, heading away from it, or taking too long: joining is over.
			this.joining = null;
		}

		if (firstFix && snap.distance > THRESHOLDS.startOffRouteM && this.routeVersion === 1) {
			this.raiseOffRoute(fix, timestamp, 'start');
		} else if (this.joining !== null) {
			// Still making for a new route's first road: not a deviation.
			this.joining.distance = Math.min(this.joining.distance, snap.distance);
		} else if (isOff && this.speedMps > THRESHOLDS.movingMps) {
			this.offRouteCount++;

			const repeatDue = this.offRoute && timestamp - this.offRouteAt >= THRESHOLDS.offRouteRepeatS * 1000;
			if (this.offRouteCount >= THRESHOLDS.offRouteFixes && (!this.offRoute || repeatDue)) {
				this.raiseOffRoute(fix, timestamp, 'deviation');
			}
		} else if (!isOff) {
			this.offRouteCount = 0;
			this.offRoute = false;
		}

		if (!isOff) {
			this.alongM = Math.max(this.alongM - THRESHOLDS.snapBackM, snap.along);
		}

		const progress = this.progress(point, snap, isOff, accuracy, fix);
		this.lastProgress = progress;

		// Progress first, so whatever an announcement prompts is drawn from this fix.
		this.emit('progress', progress);

		if (!isOff) {
			this.followManeuvers(firstFix);
		}

		if (this.hasArrived(point, progress)) {
			this.arrived = true;
			const destination = this.route.maneuvers[this.route.maneuvers.length - 1];
			this.emit('arrived', { text: destination?.isDestination && destination.verbal_pre ? destination.verbal_pre : 'You have arrived.', distanceDrivenM: this.distanceDrivenM });
		}
	}

	raiseOffRoute(fix, timestamp, reason) {
		this.offRoute = true;
		this.offRouteAt = timestamp;
		this.emit('offroute', {
			reason,
			lat: fix.lat,
			lng: fix.lng,
			heading: Number.isFinite(fix.heading) ? fix.heading : this.heading,
			speed: this.speedMps,
		});
	}

	/** Speed (smoothed), heading and distance driven, from this fix and the last good one. */
	measure(point, timestamp, fix) {
		const previous = this.lastGoodFix;
		const step = previous ? distanceBetween(previous.point, point) : 0;
		const dt = previous ? (timestamp - previous.timestamp) / 1000 : 0;
		const reported = Number.isFinite(fix.speed) && fix.speed >= 0;
		const measured = reported ? fix.speed : (dt > 0 ? step / dt : 0);

		// A device's own speed is already filtered (Doppler); one worked out from two noisy
		// positions is smoothed.
		this.speedMps = reported || !previous ? measured : this.speedMps * 0.4 + measured * 0.6;

		// Less than 70 m/s (157 mph) between fixes: a real movement, not a jump in the signal.
		if (dt > 0 && step / dt < 70) {
			this.distanceDrivenM += step;
		}

		if (Number.isFinite(fix.heading) && measured > THRESHOLDS.stoppedMps) {
			this.heading = fix.heading;
		} else if (step > 5 && measured > THRESHOLDS.stoppedMps) {
			this.heading = bearingBetween(previous.point, point);
		}
	}

	/**
	 * The nearest point of the route to $point, searching from a little behind the last
	 * progress to as far ahead as the vehicle could have got. A segment pointing against the
	 * direction of travel is only chosen when clearly nearer, so the far side of a hairpin
	 * or a road that doubles back never wins.
	 */
	snap(point, timestamp) {
		const { coordinates, along } = this.route;
		const elapsed = this.lastGoodFix ? Math.max(1, (timestamp - this.lastGoodFix.timestamp) / 1000) : 0;
		const reach = this.started ? Math.max(500, this.speedMps * elapsed * 2 + 300, elapsed * 45) : Infinity;
		const from = this.alongM - THRESHOLDS.snapBackM;
		const to = this.alongM + reach;
		const cosLat = Math.cos(point[1] * RAD);
		const toMetres = (coordinate) => [(coordinate[0] - point[0]) * RAD * EARTH_RADIUS_M * cosLat, (coordinate[1] - point[1]) * RAD * EARTH_RADIUS_M];
		const heading = this.speedMps > 3 ? this.heading : null;
		let best = null;

		for (let i = 0; i < coordinates.length - 1; i++) {
			if (along[i + 1] < from) {
				continue;
			}

			if (along[i] > to) {
				break;
			}

			const [ax, ay] = toMetres(coordinates[i]);
			const [bx, by] = toMetres(coordinates[i + 1]);
			const dx = bx - ax;
			const dy = by - ay;
			const lengthSquared = dx * dx + dy * dy;
			let t = lengthSquared === 0 ? 0 : Math.max(0, Math.min(1, -(ax * dx + ay * dy) / lengthSquared));
			const segmentAlong = along[i] + t * (along[i + 1] - along[i]);

			if (segmentAlong < from) {
				t = along[i + 1] - along[i] > 0 ? (from - along[i]) / (along[i + 1] - along[i]) : 0;
			}

			const distance = Math.hypot(ax + t * dx, ay + t * dy);
			const segmentBearing = (Math.atan2(dx, dy) / RAD + 360) % 360;
			const score = distance + (heading !== null && lengthSquared > 0 && angleBetween(segmentBearing, heading) > 100 ? 40 : 0);

			if (best === null || score < best.score) {
				best = { score, distance, segment: i, along: along[i] + t * (along[i + 1] - along[i]), bearing: segmentBearing };
			}
		}

		return best ?? { score: Infinity, distance: Infinity, segment: 0, along: this.alongM, bearing: this.heading ?? 0 };
	}

	progress(point, snap, isOff, accuracy, fix) {
		const { maneuvers, total } = this.route;
		const alongM = this.alongM;
		const current = this.currentManeuver(alongM);
		const next = maneuvers[current + 1] ?? null;
		const then = next && maneuvers[current + 2] && maneuvers[current + 2].at - next.at < THRESHOLDS.thenM ? maneuvers[current + 2] : null;
		const position = isOff ? { lat: point[1], lng: point[0] } : this.pointAt(alongM);

		return {
			position,
			raw: { lat: point[1], lng: point[0] },
			accuracy,
			poor: false,
			onRoute: !isOff,
			offRouteM: snap.distance,
			heading: !isOff && this.speedMps > THRESHOLDS.stoppedMps ? snap.bearing : (this.heading ?? snap.bearing),
			speed: this.speedMps,
			// Off the route, where the car is isn't on any road the route knows.
			speedLimitKph: isOff ? null : speedLimitAt(this.route, alongM),
			alongM,
			remainingM: Math.max(0, total - alongM),
			remainingS: this.remainingSeconds(alongM, current),
			maneuverIndex: current,
			nextIndex: next ? next.index : null,
			distanceToNextM: next ? Math.max(0, next.at - alongM) : 0,
			thenIndex: then ? then.index : null,
			timestamp: this.lastFix.timestamp,
			fixHeading: Number.isFinite(fix.heading) ? fix.heading : null,
		};
	}

	pointAt(alongM) {
		const { point } = splitRoute(this.route, alongM);
		return { lat: point[1], lng: point[0] };
	}

	/** The maneuver whose stretch of road the vehicle is on. */
	currentManeuver(alongM) {
		const { maneuvers } = this.route;
		let current = 0;

		for (let i = 1; i < maneuvers.length; i++) {
			if (maneuvers[i].isDestination || maneuvers[i].at > alongM + 0.5) {
				break;
			}

			current = i;
		}

		return current;
	}

	/** The time left, from the route's own maneuver times rather than the current speed. */
	remainingSeconds(alongM, current) {
		const { maneuvers } = this.route;
		const maneuver = maneuvers[current];
		const nextAt = maneuvers[current + 1]?.at ?? this.route.total;
		const stretch = nextAt - maneuver.at;
		const done = stretch > 0 ? Math.min(1, Math.max(0, (alongM - maneuver.at) / stretch)) : 1;
		let seconds = (maneuver.time_s ?? 0) * (1 - done);

		for (let i = current + 1; i < maneuvers.length; i++) {
			seconds += maneuvers[i].time_s ?? 0;
		}

		return seconds;
	}

	/** Emits maneuverchange and the announcements that are due, each once per maneuver. */
	followManeuvers(firstFix) {
		const { maneuvers } = this.route;
		const current = this.currentManeuver(this.alongM);

		if (current !== this.maneuverIndex || firstFix) {
			const previous = this.maneuverIndex;
			this.maneuverIndex = current;
			this.emit('maneuverchange', { index: current, previous });

			// Passing several at once (a gap in the signal): the skipped ones go unsaid.
			for (let i = 0; i < current; i++) {
				for (const kind of ['alert', 'prepare', 'now']) {
					this.markSpoken(i, kind);
				}
			}
		}

		const start = maneuvers[0];
		if (current === 0 && !this.spoken.has(this.key(0, 'now'))) {
			this.say(0, 'now', start.verbal_pre ?? start.instruction);
		}

		this.maybePost(current);

		const next = maneuvers[current + 1];
		if (!next) {
			return;
		}

		const distance = next.at - this.alongM;
		const speed = Math.max(this.speedMps, THRESHOLDS.movingMps);
		const alertM = alertDistance(speed);
		const prepareM = prepareDistance(speed);
		const nowM = nowDistance(speed);

		if (distance <= nowM) {
			// At the destination, arriving is the announcement.
			if (!next.isDestination) {
				this.say(next.index, 'now', next.verbal_alert ?? next.instruction, ['alert', 'prepare']);
			}
		} else if (distance <= prepareM) {
			const text = next.isDestination ? (next.verbal_alert ?? next.instruction) : (next.verbal_pre ?? next.instruction);
			this.say(next.index, 'prepare', text, ['alert']);
		} else if (distance <= alertM && distance > prepareM * 1.5 && this.spoken.has(this.key(current, 'post'))) {
			// Only once the "Continue for..." of the road we are on has been said or ruled out.
			const text = next.verbal_alert ?? next.verbal_pre ?? next.instruction;
			this.say(next.index, 'alert', `In ${spokenDistance(distance, this.units)}, ${lowerFirst(text)}`);
		}
	}

	/** "Continue for 5 miles." once the turn is behind, when the road ahead is long. */
	maybePost(current) {
		if (this.spoken.has(this.key(current, 'post'))) {
			return;
		}

		const { maneuvers } = this.route;
		const maneuver = maneuvers[current];
		const next = maneuvers[current + 1];
		const speed = Math.max(this.speedMps, THRESHOLDS.movingMps);
		const legM = next ? next.at - maneuver.at : 0;
		const behind = this.alongM - maneuver.at;
		const long = legM >= THRESHOLDS.postMinM && legM >= alertDistance(speed) * 1.5;

		// Nothing to say, a short road, or most of it already driven (after a gap in the signal).
		if (!maneuver.verbal_post || !next || !long || behind > legM / 2) {
			this.markSpoken(current, 'post');
			return;
		}

		// Said once the turn is a few seconds behind, so it never talks over the turn itself.
		// Until then the next alert waits, so the two come in order.
		if (behind >= Math.max(THRESHOLDS.postAfterMinM, speed * THRESHOLDS.postAfterS)) {
			this.say(current, 'post', maneuver.verbal_post);
		}
	}

	key(index, kind) {
		return `${this.routeVersion}:${index}:${kind}`;
	}

	markSpoken(index, kind) {
		this.spoken.add(this.key(index, kind));
	}

	say(index, kind, text, supersedes = []) {
		if (this.spoken.has(this.key(index, kind)) || !text) {
			return;
		}

		this.markSpoken(index, kind);
		for (const earlier of supersedes) {
			this.markSpoken(index, earlier);
		}

		this.emit('announce', { text, kind, maneuverIndex: index });
	}

	hasArrived(point, progress) {
		const { coordinates, total } = this.route;
		const end = coordinates[coordinates.length - 1];
		const near = (target) => target !== null && distanceBetween(point, target) <= THRESHOLDS.arrivalRadiusM;

		// Near the destination counts only near the end of the drive: a round trip starts there too.
		if ((near(end) || near(this.destination)) && this.alongM >= total - THRESHOLDS.arrivalNearEndM) {
			return true;
		}

		return progress.onRoute && progress.remainingM <= THRESHOLDS.arrivalStoppedM && this.speedMps < THRESHOLDS.stoppedMps;
	}
}

function lowerFirst(text) {
	// "I 80" and other names that begin with a capital letter stay as they are.
	return /^[A-Z][a-z]/.test(text) ? text[0].toLowerCase() + text.slice(1) : text;
}
