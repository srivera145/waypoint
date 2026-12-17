/* Look Ahead in the browser: which items the driving view's Up Next strip shows, when to ask
 * the server again, which spoken alerts are due, and what "what's ahead?" answers. Pure logic: no DOM, no network, no timers, so
 * tests/js drives it directly (node --test).
 *
 * Items come from the server (LookAheadService): id, kind, icon, title, detail, along_m (from
 * the start of the route the server measured them on), severity, spoken, and so on. Distances
 * here are always item.along_m minus where the car is now on that same route.
 */
import { alertDistance, formatDistance, prepareDistance, spokenDistance, THRESHOLDS } from './nav-engine.js';

const METRES_PER_MILE = 1609.344;
const MPS_PER_MPH = 0.44704;

/** The rules for spoken alerts, in metres and seconds. */
export const ALERT_RULES = {
	/** Weather warnings are said within 50 miles. */
	weatherM: 50 * METRES_PER_MILE,
	/** Road closures and accidents within 15 miles. */
	trafficM: 15 * METRES_PER_MILE,
	/** A fuel gap is said this far before its last fuel stop ("coming up in 3 miles"). */
	fuelGapM: 3 * METRES_PER_MILE,
	/** Never said once the item is this close: too late to be of use, and a turn may be near. */
	minAheadM: 0.2 * METRES_PER_MILE,
	/** The same thing (kind and title) is not said again within this much driving. */
	repeatAfterM: 30 * METRES_PER_MILE,
	/** How long an alert takes to say, at most: it must finish before the next turn's prompt. */
	speakingS: 12,
};

/** The refresh rule: every 5 minutes or 10 miles driven, whichever comes first. */
export const REFRESH = { everyMs: 5 * 60 * 1000, everyM: 10 * METRES_PER_MILE };

/** Traffic is asked for less often than weather (TRAFFIC_DRIVE_REFRESH_MINUTES, 10 by default). */
export const TRAFFIC_REFRESH_MS = 10 * 60 * 1000;

/** The item kinds that come from the traffic provider. */
export const TRAFFIC_KINDS = new Set(['closure', 'accident', 'construction', 'lane_restriction']);

const TRAFFIC_SPOKEN = new Set(['closure', 'accident']);

/** Items still ahead of $alongM, each with distanceM from here. */
export function ahead(items, alongM) {
	return items
		.map((item) => ({ ...item, distanceM: item.along_m - alongM }))
		.filter((item) => item.distanceM >= 0 || item.kind === 'destination');
}

/** The chip's item: the nearest warning or notice ahead, never the destination. */
export function nextNotable(items, alongM) {
	return ahead(items, alongM)
		.filter((item) => item.kind !== 'destination' && (item.severity === 'warning' || item.severity === 'notice'))
		.sort((a, b) => a.distanceM - b.distanceM)[0] ?? null;
}

/** "41 mi · Heavy rain" */
export function chipText(item, units = 'imperial') {
	return `${formatDistance(Math.max(0, item.distanceM), units)} · ${item.title}`;
}

/**
 * A distance the way a driver hears it in an alert: "about 40 miles" from 10 miles up (to
 * the nearest 5), "about 7 miles" under that, and the engine's "half a mile" style below 2.
 */
export function aboutDistance(metres, units = 'imperial') {
	const unit = units === 'metric' ? 1000 : METRES_PER_MILE;
	const value = metres / unit;
	const word = units === 'metric' ? 'kilometres' : 'miles';

	if (value >= 10) {
		return `about ${Math.round(value / 5) * 5} ${word}`;
	}

	if (value >= 2) {
		return `about ${Math.round(value)} ${word}`;
	}

	return spokenDistance(metres, units);
}

/** Decides when to ask the server for Look Ahead again. everyM null: time alone. */
export class RefreshPolicy {
	constructor({ everyMs = REFRESH.everyMs, everyM = REFRESH.everyM } = {}) {
		this.everyMs = everyMs;
		this.everyM = everyM;
		this.lastAtMs = null;
		this.lastDrivenM = 0;
	}

	/** True before the first fetch, and once 5 minutes or 10 miles have passed since the last. */
	due(nowMs, drivenM) {
		return this.lastAtMs === null
			|| nowMs - this.lastAtMs >= this.everyMs
			|| (this.everyM !== null && drivenM - this.lastDrivenM >= this.everyM);
	}

	fetched(nowMs, drivenM) {
		this.lastAtMs = nowMs;
		this.lastDrivenM = drivenM;
	}

	/** After a reroute: the next check asks again at once. */
	reset() {
		this.lastAtMs = null;
	}
}

/**
 * Two cadences in one request: places and weather every 5 minutes or 10 miles, traffic every
 * trafficEveryMs; both at the start and straight after a reroute. due() says whether to ask
 * now and whether that request includes traffic.
 */
export class LookAheadSchedule {
	constructor({ trafficEveryMs = TRAFFIC_REFRESH_MS } = {}) {
		this.weather = new RefreshPolicy();
		this.traffic = new RefreshPolicy({ everyMs: trafficEveryMs, everyM: null });
	}

	/** null when nothing is due, else { traffic } for the request to make now. */
	due(nowMs, drivenM) {
		const traffic = this.traffic.due(nowMs, drivenM);
		return traffic || this.weather.due(nowMs, drivenM) ? { traffic } : null;
	}

	fetched(nowMs, drivenM, { traffic }) {
		this.weather.fetched(nowMs, drivenM);
		if (traffic) {
			this.traffic.fetched(nowMs, drivenM);
		}
	}

	reset() {
		this.weather.reset();
		this.traffic.reset();
	}
}

/**
 * The list after a refresh. One that left traffic out (traffic.refreshed false) keeps the
 * traffic items of the last one that had it: they were measured along the same route, since a
 * reroute always asks for traffic again.
 */
export function mergeRefresh(previousItems, payload) {
	const items = Array.isArray(payload.items) ? payload.items : [];

	if (payload.traffic?.refreshed !== false) {
		return items;
	}

	return [...items.filter((item) => !TRAFFIC_KINDS.has(item.kind)), ...previousItems.filter((item) => TRAFFIC_KINDS.has(item.kind))]
		.sort((a, b) => a.along_m - b.along_m || (a.kind === 'destination') - (b.kind === 'destination'));
}

/* --- Up Next: the strip under the maneuver banner -------------------------------------- */

/** What the Up Next strip never shows: there is food at every exit, and the end is on the trip card. */
const NOT_UP_NEXT = new Set(['food', 'destination', 'dump_station', 'rest_gap']);

/** Construction kinds, from TomTom (road work) and from OpenStreetMap (reported). */
export const CONSTRUCTION_KINDS = new Set(['construction', 'osm_construction']);

/** An OSM construction item this close to a TomTom one is the same work, said by the better source. */
const SAME_WORK_M = METRES_PER_MILE;

/**
 * The next $count items for the Up Next strip, nearest first: no food, dump stations or the
 * destination, at most one plain fuel station (fuel is everywhere; a fuel gap still shows),
 * one rest area (its label already says how far the one after it is: "Rest area · next 90
 * mi"; a rest area gap is in the list, not the strip), and OSM's reported construction left out
 * where TomTom reports work at the same place.
 */
export function upNext(items, alongM, count = 3) {
	const list = ahead(items, alongM).filter((item) => item.distanceM >= 0 && !NOT_UP_NEXT.has(item.kind)).sort((a, b) => a.distanceM - b.distanceM);
	const tomtom = list.filter((item) => item.kind === 'construction' || item.kind === 'lane_restriction');
	const chosen = [];
	let fuel = false;
	let restArea = false;

	for (const item of list) {
		if (item.kind === 'rest_area') {
			if (restArea) {
				continue;
			}
			restArea = true;
		}

		if (item.kind === 'osm_construction' && tomtom.some((work) => Math.abs(work.along_m - item.along_m) <= SAME_WORK_M)) {
			continue;
		}

		if (item.kind === 'fuel') {
			if (fuel) {
				continue;
			}
			fuel = true;
		}

		chosen.push(item);

		if (chosen.length === count) {
			break;
		}
	}

	return chosen;
}

/** "12 mi · Love's · Exit 155" */
export function upNextText(item, units = 'imperial') {
	return `${formatDistance(Math.max(0, item.distanceM), units)} · ${item.label ?? item.title}`;
}

/* --- Spoken alerts ----------------------------------------------------------------------- */

/** The optional spoken categories (users.spoken_categories) and the item kinds in each. */
export const SPOKEN_CATEGORY_KINDS = {
	construction: ['construction', 'osm_construction'],
	truck_stops: ['truck_stop'],
	fuel_gaps: ['fuel_gap'],
	rest_areas: ['rest_area'],
	campgrounds: ['campground'],
	// Overnight stops whose RV hookups are confirmed (overnight_stops).
	overnight: ['overnight'],
};

export const DEFAULT_SPOKEN_CATEGORIES = ['construction', 'truck_stops', 'fuel_gaps', 'rest_areas'];

/** When places and construction are announced. */
export const ANNOUNCE_RULES = {
	/** Truck stops, rest areas, campgrounds, overnight stops and construction: about 10 miles ahead. */
	firstM: 10 * METRES_PER_MILE,
	/** An item first seen a little past that is still said at once. */
	slackM: 0.5 * METRES_PER_MILE,
	/** Construction is said again at 2 miles... */
	secondM: 2 * METRES_PER_MILE,
	/** ...so the first call is skipped when the second is about to come anyway. */
	firstMinM: 2.5 * METRES_PER_MILE,
};

/**
 * Which spoken alert, if any, is due now. One at a time, each once (construction twice: at
 * about 10 miles and at 2), and only in a quiet stretch: never when the next turn's prompt
 * would come before the alert could finish.
 *
 * Closures, accidents and weather warnings are always said; the rest only in the categories
 * chosen (construction, truck stops, fuel gaps, rest areas, campgrounds, overnight stops).
 */
export class LookAheadAnnouncer {
	constructor({ units = 'imperial', categories = DEFAULT_SPOKEN_CATEGORIES } = {}) {
		this.units = units;
		this.kinds = new Set(Object.entries(SPOKEN_CATEGORY_KINDS).filter(([category]) => categories.includes(category)).flatMap(([, kinds]) => kinds));
		this.optional = new Set(Object.values(SPOKEN_CATEGORY_KINDS).flat());
		/** id:stage keys already said. */
		this.spokenIds = new Set();
		/** kind:title => distance driven when it was said */
		this.spokenTopics = new Map();
	}

	/**
	 * What would be said about an item at its distance now, as { stage, text }, or null when
	 * nothing is due for it there. Stages: 'main' (said once), or 'far' and 'near' (construction).
	 */
	stageFor(item) {
		if (!item.spoken || (this.optional.has(item.kind) && !this.kinds.has(item.kind))) {
			return null;
		}

		const d = item.distanceM;

		if (item.kind === 'fuel_gap') {
			if (d > ALERT_RULES.fuelGapM + 1) {
				return null;
			}

			// With no stop behind it, the gap starts here: just say how long it is.
			if (item.title.startsWith('No fuel')) {
				return { stage: 'main', text: `${item.spoken}.` };
			}

			return d < ALERT_RULES.minAheadM ? null : { stage: 'main', text: `${item.spoken}, coming up in ${this.roundDistance(d)}.` };
		}

		if (d < ALERT_RULES.minAheadM) {
			return null;
		}

		if (TRAFFIC_SPOKEN.has(item.kind)) {
			return d <= ALERT_RULES.trafficM ? { stage: 'main', text: `${item.spoken} in ${aboutDistance(d, this.units)}.` } : null;
		}

		if (item.kind.startsWith('weather')) {
			return item.severity === 'warning' && d <= ALERT_RULES.weatherM ? { stage: 'main', text: `${item.spoken} in ${aboutDistance(d, this.units)}.` } : null;
		}

		if (CONSTRUCTION_KINDS.has(item.kind)) {
			if (d <= ANNOUNCE_RULES.secondM) {
				return { stage: 'near', text: `${item.spoken} in ${this.roundDistance(d)}.` };
			}

			if (d <= ANNOUNCE_RULES.firstM + ANNOUNCE_RULES.slackM && d > ANNOUNCE_RULES.firstMinM) {
				const caveat = item.kind === 'osm_construction' ? ' It may be outdated.' : '';
				return { stage: 'far', text: `${item.spoken} in ${this.roundDistance(d)}.${caveat}` };
			}

			return null;
		}

		if (['truck_stop', 'rest_area', 'campground', 'overnight'].includes(item.kind)) {
			if (d > ANNOUNCE_RULES.firstM + ANNOUNCE_RULES.slackM) {
				return null;
			}

			const exit = item.exit ? `, exit ${item.exit}` : '';
			// A rest area says how far the next one for the same direction is.
			const after = item.kind === 'rest_area' && item.spoken_after ? ` ${item.spoken_after}` : '';
			return { stage: 'main', text: `${item.spoken} in ${this.roundDistance(d)}${exit}.${after}` };
		}

		return null;
	}

	/** The text for an item at its distance now, or null (stageFor without the stage). */
	textFor(item) {
		return this.stageFor(item)?.text ?? null;
	}

	/** "10 miles", "3 miles", "1 mile", "half a mile": whole units from 2 up. */
	roundDistance(metres) {
		const unit = this.units === 'metric' ? 1000 : METRES_PER_MILE;
		const whole = Math.round(metres / unit);

		if (whole >= 2) {
			return `${whole} ${this.units === 'metric' ? 'kilometres' : 'miles'}`;
		}

		return spokenDistance(metres, this.units);
	}

	/**
	 * Whether there is time to speak before the next maneuver's prompt. nextAlertSaid: the
	 * engine has already given the "In 2 miles, ..." for the next turn, so only its later
	 * "prepare" prompt is left to protect.
	 */
	quiet({ distanceToNextM, speedMps, nextAlertSaid }) {
		if (!Number.isFinite(distanceToNextM)) {
			return true;
		}

		const speed = Math.max(speedMps ?? 0, THRESHOLDS.movingMps, 30 * MPS_PER_MPH);
		const prompt = nextAlertSaid ? prepareDistance(speed) : alertDistance(speed);

		return distanceToNextM - prompt >= speed * ALERT_RULES.speakingS;
	}

	/**
	 * The alert to say now, as { id, key, stage, kind, text, topic }, or null. Call
	 * markSpoken(due) once it is handed to the voice (or skipped while muted).
	 */
	due(items, { alongM, distanceToNextM, speedMps, nextAlertSaid, drivenM }) {
		if (!this.quiet({ distanceToNextM, speedMps, nextAlertSaid })) {
			return null;
		}

		const candidates = ahead(items, alongM).sort((a, b) => a.distanceM - b.distanceM);

		for (const item of candidates) {
			const due = this.stageFor(item);

			if (!due) {
				continue;
			}

			const key = `${item.id}:${due.stage}`;

			if (this.spokenIds.has(key) || (due.stage === 'far' && this.spokenIds.has(`${item.id}:near`))) {
				continue;
			}

			// The same thing from a refreshed list (a new id) isn't said again for a while, nor
			// another stop of the same chain (or another unbranded truck stop) soon after. The
			// second call about construction is part of the first, not a repeat.
			const topic = item.kind === 'truck_stop' ? `truck_stop:${item.brand ?? 'unbranded'}` : `${item.kind}:${item.label ?? item.title}`;
			const saidAt = this.spokenTopics.get(topic);

			if (due.stage !== 'near' && saidAt !== undefined && drivenM - saidAt < ALERT_RULES.repeatAfterM) {
				continue;
			}

			return { id: item.id, key, stage: due.stage, kind: item.kind, text: due.text, topic };
		}

		return null;
	}

	markSpoken(due, drivenM) {
		this.spokenIds.add(due.key ?? `${due.id}:main`);

		if (due.stage === 'near') {
			this.spokenIds.add(`${due.id}:far`);
		} else {
			this.spokenTopics.set(due.topic, drivenM);
		}
	}
}

/* --- "Next rest area?" ------------------------------------------------------------------- */

/**
 * What the voice says when asked for the next rest area: the next two serving the direction of
 * travel (Look Ahead lists only those), the second measured from the first.
 * "Next eastbound rest area in about 35 miles. The one after that is 90 miles further on."
 */
export function nextRestAreasText(items, alongM, { units = 'imperial', failed = false } = {}) {
	const rest = ahead(items, alongM).filter((item) => item.kind === 'rest_area' && item.distanceM >= 0).sort((a, b) => a.distanceM - b.distanceM);
	const unit = units === 'metric' ? 1000 : METRES_PER_MILE;
	const say = (metres) => (metres < 2 * unit ? spokenDistance(metres, units) : aboutDistance(metres, units));

	if (rest.length === 0) {
		return failed ? 'Look Ahead isn\'t available right now.' : 'No rest area for your direction of travel is listed ahead on this route.';
	}

	const [first, second] = rest;
	const exit = first.exit ? `, exit ${first.exit}` : '';
	const lines = [`Next ${String(first.spoken ?? 'rest area').toLowerCase()} in ${say(first.distanceM)}${exit}.`];

	if (second) {
		lines.push(`The one after that is ${say(second.distanceM - first.distanceM)} further on.`);
	} else if (Number.isFinite(first.next_m)) {
		lines.push(`The one after that is ${say(first.next_m)} further on.`);
	} else if (first.spoken_after) {
		lines.push(first.spoken_after);
	}

	return lines.join(' ');
}

/* --- "What's ahead?" --------------------------------------------------------------------- */

const COUNT_WORDS = ['Nothing', 'One thing', 'Two things', 'Three things'];

/**
 * What the voice says when asked "what's ahead?": the Up Next items, nearest first.
 * "Three things ahead. Love's Travel Stop in 12 miles, exit 155. Road work in about 14 miles.
 * Rest area in about 30 miles."
 */
export function whatsAheadText(items, alongM, { units = 'imperial', failed = false } = {}) {
	const next = upNext(items, alongM, 3);

	if (next.length === 0) {
		return failed ? 'Look Ahead isn\'t available right now.' : 'Nothing reported ahead in the next 100 miles.';
	}

	const lines = next.map((item) => {
		// The label's " · Exit 155" is said as ", exit 155" below.
		const name = item.spoken ?? String(item.label ?? item.title).replace(/ · Exit .*$/, '');
		const distance = item.distanceM < 2 * (units === 'metric' ? 1000 : METRES_PER_MILE)
			? spokenDistance(item.distanceM, units)
			: aboutDistance(item.distanceM, units);

		if (item.kind === 'fuel_gap') {
			return item.title.startsWith('No fuel') ? `${name}.` : `${name}, coming up in ${distance}.`;
		}

		const exit = item.exit ? `, exit ${item.exit}` : '';
		const caveat = item.kind === 'osm_construction' ? ', it may be outdated' : '';
		return `${name} in ${distance}${exit}${caveat}.`;
	});

	return [`${COUNT_WORDS[next.length]} ahead.`, ...lines].join(' ');
}
