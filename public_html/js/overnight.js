/* Overnight in the browser (docs/overnight.md): what "find a place to stop for the night"
 * and "take me to the first one" mean, what the voice says about the places found, and how a
 * place's facts are worded on screen. Pure logic: no DOM, no network, no timers, so tests/js
 * drives it directly (node --test).
 *
 * Results come from GET /api/navigation/{id}/overnight (OvernightSearch): ref, kind, name,
 * short_name, distance_m and time_s from where the car was, rv_hookups (yes, no, unknown),
 * hookup_types, sites, reservable, reservation_url, confirmed_by, last_verified.
 *
 * Wording rule: hookups are "confirmed" only when the server says yes; unknown is said and
 * shown as unknown, never softened into "likely".
 */
import { formatDistance, formatDuration, spokenDistance } from './nav-engine.js';

const METRES_PER_MILE = 1609.344;

/** The ranges a driver can pick, in hours of driving; two by default. */
export const RANGE_HOURS = [1, 2, 3, 4];
export const DEFAULT_RANGE_H = 2;

/** How many places the voice reads out, and how long "the first one" refers to that list. */
export const SPOKEN_COUNT = 3;
export const CHOOSE_WITHIN_MS = 5 * 60 * 1000;

const NUMBER_WORDS = { one: 1, an: 1, a: 1, two: 2, three: 3, four: 4, '1': 1, '2': 2, '3': 3, '4': 4 };
const ORDINALS = [
	[/\b(first|1st|number one|option one|number 1|option 1)\b/, 0],
	[/\b(second|2nd|number two|option two|number 2|option 2)\b/, 1],
	[/\b(third|3rd|number three|option three|number 3|option 3)\b/, 2],
];

/** Lower case, apostrophes dropped ("what's" → "whats"), other punctuation as spaces. */
function normalize(text) {
	return ` ${String(text ?? '').toLowerCase().replace(/[’'`]/g, '').replace(/[^a-z0-9]+/g, ' ').trim()} `;
}

/**
 * The overnight command in something heard, or null:
 *   {command: 'overnight', hours: 3 | null}  "find a place to stop for the night (in the next 3 hours)"
 *   {command: 'choose', index: 0..2}         "take me to the first one"
 *   {command: 'cancel_stop'}                 "cancel the stop"
 * Choosing only means something right after a list was spoken; the caller decides that.
 */
export function detectOvernight(text) {
	const said = normalize(text);

	if (/ (cancel|remove|drop|skip|clear) (the |my |this )?(stop|overnight stop) /.test(said)) {
		return { command: 'cancel_stop' };
	}

	const night = / (for the night|tonight|overnight|night stop|to sleep|to camp) /.test(said);
	const place = / (place|places|somewhere|spot|spots|where|stop|stops|parking|campground|campgrounds|rv park|rv parks) /.test(said);
	const find = / (find|search|look for|looking for|need|where|show|any|nearest|closest|get) /.test(said);
	const hookups = / (rv )?hook ?ups? /.test(said) && find;
	const camp = / (campground|campgrounds|rv park|rv parks) /.test(said) && find;

	if ((night && (place || find)) || hookups || camp) {
		const hours = said.match(/ (?:next|within|in the next|in) (one|two|three|four|an|a|1|2|3|4) hours? /);
		return { command: 'overnight', hours: hours ? NUMBER_WORDS[hours[1]] : null };
	}

	const verb = / (take me|take us|go|navigate|drive|pick|choose|select|use|lets go|do|stop at) /.test(said);
	const words = said.trim().split(' ').length;

	for (const [pattern, index] of ORDINALS) {
		if (pattern.test(said) && (verb || words <= 4)) {
			return { command: 'choose', index };
		}
	}

	return null;
}

/** "about 16 minutes", "about 45 minutes", "about 2 hours 10 minutes": to the nearest 5 minutes from 30 up. */
export function spokenTime(seconds) {
	const raw = Math.max(0, seconds) / 60;
	const minutes = raw < 30 ? Math.max(1, Math.round(raw)) : Math.round(raw / 5) * 5;

	if (minutes < 60) {
		return `about ${minutes} ${minutes === 1 ? 'minute' : 'minutes'}`;
	}

	const hours = Math.floor(minutes / 60);
	const rest = minutes % 60;
	return `about ${hours} ${hours === 1 ? 'hour' : 'hours'}${rest > 0 ? ` ${rest} minutes` : ''}`;
}

/** "48 miles", "1.5 miles", "800 feet": whole units from 2 up. */
export function spokenAway(metres, units = 'imperial') {
	const unit = units === 'metric' ? 1000 : METRES_PER_MILE;
	const whole = Math.round(metres / unit);

	return whole >= 2 ? `${whole} ${units === 'metric' ? 'kilometres' : 'miles'}` : spokenDistance(metres, units);
}

/** How a place is said: a brand's short name ("Love's"), else its name when short enough to say. */
export function spokenName(result) {
	const name = String(result.name ?? '');

	if (result.brand && result.short_name && result.short_name !== name) {
		return result.short_name;
	}

	return name !== '' && name.length <= 40 ? name : (result.short_name || name || 'A place');
}

/** What the voice says about a place's hookups, after its name. */
function spokenHookups(result) {
	if (result.rv_hookups === 'yes') {
		return ' with RV hookups';
	}

	return result.rv_hookups === 'no' ? ', no RV hookups,' : ', RV hookups unknown,';
}

const COUNT_WORDS = ['No options', 'One option', 'Two options', 'Three options'];

/**
 * The places the voice reads out, and what "the first one" then means: the best SPOKEN_COUNT
 * (by the server's rank: confirmed hookups, another listed stop, a named campground, an unnamed
 * one; soonest first within each), said soonest first.
 */
export function spokenPicks(results, count = SPOKEN_COUNT) {
	return [...(results ?? [])]
		.sort((a, b) => (a.rank ?? 9) - (b.rank ?? 9) || a.time_s - b.time_s)
		.slice(0, count)
		.sort((a, b) => a.time_s - b.time_s);
}

/**
 * The spoken summary: "Three options ahead. Love's with RV hookups in 48 miles, about 45
 * minutes. ..." The three picks (spokenPicks), soonest first, then how to pick one.
 */
export function overnightSummary(results, { units = 'imperial', rangeH = DEFAULT_RANGE_H, failed = false } = {}) {
	if (failed) {
		return 'The overnight search isn\'t available right now.';
	}

	const list = spokenPicks(results);

	if (list.length === 0) {
		return `No places to stop for the night in the next ${rangeH} ${rangeH === 1 ? 'hour' : 'hours'} of driving.`;
	}

	const lines = list.map((result) => `${spokenName(result)}${spokenHookups(result)} in ${spokenAway(result.distance_m, units)}, ${spokenTime(result.time_s)}.`);
	const pick = list.length === 1 ? 'To go there, tap Ask and say: take me to the first one.' : 'To go to one, tap Ask and say which, like: take me to the first one.';

	return [`${COUNT_WORDS[list.length]} ahead.`, ...lines, pick].join(' ');
}

/** What the voice says once a place is the drive's stop. */
export function chosenText(result, units = 'imperial') {
	return `Going to ${spokenName(result)}, ${spokenAway(result.distance_m, units)} ahead. It's added as a stop.`;
}

/** "Take me to the third one" when only two were found. */
export function notInListText(count) {
	if (count === 0) {
		return 'There\'s no list to choose from. Ask for a place to stop for the night first.';
	}

	return `There ${count === 1 ? 'was only one option' : `were only ${COUNT_WORDS[count].toLowerCase()}`}.`;
}

/** On screen: { text, tone } for the hookups line. Unknown is said plainly. */
export function hookupStatus(result) {
	if (result.rv_hookups === 'yes') {
		const who = result.confirmed_by === 'reports' ? 'confirmed by drivers' : 'confirmed';
		return { text: `RV hookups ${who}${result.last_verified ? ` · checked ${result.last_verified}` : ''}`, tone: 'good' };
	}

	if (result.rv_hookups === 'no') {
		return { text: 'No RV hookups', tone: 'bad' };
	}

	return { text: 'RV hookups unknown', tone: 'unknown' };
}

/** On screen: the facts under a place's name, each a short line. */
export function resultFacts(result, units = 'imperial') {
	const facts = [`${formatDistance(result.distance_m, units)} · about ${formatDuration(result.time_s)}`];

	if (result.offset_m >= 0.1 * METRES_PER_MILE) {
		facts.push(`${formatDistance(result.offset_m, units)} off route`);
	}

	if (result.rv_hookups === 'yes' && (result.hookup_types ?? []).length > 0) {
		facts.push(result.hookup_types.map((type) => (type === '30A' || type === '50A' ? `${type} electric` : type)).join(', '));
	}

	if (Number.isInteger(result.sites)) {
		facts.push(`${result.sites} RV ${result.sites === 1 ? 'site' : 'sites'}`);
	}

	facts.push({ yes: 'Reservable', no: 'No reservations' }[result.reservable] ?? 'Reservations unknown');

	if (result.kind === 'campground') {
		facts.push('From OpenStreetMap');
	}

	return facts;
}

/** The range a driver last picked (stored as a string), or the default. */
export function rangeFrom(stored) {
	const hours = Number(stored);
	return RANGE_HOURS.includes(hours) ? hours : DEFAULT_RANGE_H;
}
