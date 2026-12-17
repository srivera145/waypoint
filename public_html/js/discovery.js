/* Discovery in the browser: which fun fact is due, how often one may be said, and the voice
 * commands "tell me more", "that's wrong" and "next rest area?". Pure logic: no DOM, no network,
 * no timers, so tests/js drives it directly (node --test).
 *
 * The server works out where along the route each trigger is (a state line, a town, a landmark:
 * DiscoveryPlanner) and sends the triggers near the car with their facts; this only compares
 * them with how far along the route the car is. A trigger can be said anywhere between its
 * along_m and until_m (a town while the route is in it), so one that comes up while something
 * else is being said, or too soon after the last fact, can still be said a little later.
 *
 * Limits: off, occasional (at most one fact every 20 minutes) or regular (every 10). Road
 * Battle's own facts count (noteFact), and the driving view never asks while a round is in
 * play, guidance is being said, or a turn is near.
 */

export const FACT_INTERVAL_MS = { occasional: 20 * 60 * 1000, regular: 10 * 60 * 1000 };

export const FACT_RULES = {
	/** How long a fact takes to say, at most: it must finish before the next turn's prompt. */
	speakingS: 20,
	/** "That's wrong" flags the last fact said within this long. */
	flagWithinMs: 5 * 60 * 1000,
	/** "Tell me more" is about the last fact's place within this long, else where the car is. */
	moreWithinMs: 15 * 60 * 1000,
	/** A fact cut off by a turn prompt is tried once more. */
	retries: 1,
};

/** Said after the first fact of a drive. */
export const AI_NOTE = 'Fun facts are written by AI and can be wrong. Say "that\'s wrong" after one to flag it.';

function normalize(text) {
	return String(text ?? '').toLowerCase().replace(/[’]/g, '\'').replace(/[^a-z' ]+/g, ' ').replace(/\s+/g, ' ').trim();
}

/**
 * "tell me more" → 'more', "that's wrong" → 'wrong', or null. Short phrases only: an answer
 * in a game that happens to contain "wrong" is never taken for one.
 */
export function detectDiscoveryCommand(text) {
	const said = normalize(text);

	if (said === '' || said.split(' ').length > 8) {
		return null;
	}

	if (/\btell me more\b|\banother (fun )?fact\b|\btell me another\b|\bmore about (this|that|here)\b/.test(said)) {
		return 'more';
	}

	if (/\b(that's|that is|thats) (wrong|not right|not true|not correct|incorrect)\b|\bwrong fact\b|\bflag (that|it)\b/.test(said)) {
		return 'wrong';
	}

	return null;
}

/** "next rest area?", "where's the next rest stop": true. */
export function detectRestAreaCommand(text) {
	const said = normalize(text);

	return said !== '' && said.split(' ').length <= 8 && /\brest (area|stop)s?\b/.test(said);
}

/** What the voice says for a trigger's fact: "Welcome to Texas. ..." */
export function factText(trigger, fact) {
	switch (trigger.kind) {
		case 'state':
			return `Welcome to ${trigger.name}. ${fact.text}`;
		case 'town':
			return `Now entering ${trigger.name}. ${fact.text}`;
		default:
			return `Coming up, ${trigger.name}. ${fact.text}`;
	}
}

export class DiscoveryScheduler {
	constructor({ frequency = 'occasional', now = () => Date.now() } = {}) {
		this.frequency = frequency;
		this.now = now;
		/** key => trigger, as the server last sent it. */
		this.triggers = new Map();
		this.spokenKeys = new Set();
		/** Fact ids said this drive (the server also leaves out what the user heard before). */
		this.heard = new Set();
		this.retried = new Map();
		this.lastFactAt = null;
		this.lastFact = null;
		this.saidFirst = false;
	}

	get interval() {
		return FACT_INTERVAL_MS[this.frequency] ?? Infinity;
	}

	get off() {
		return !(this.frequency in FACT_INTERVAL_MS);
	}

	/** The server's triggers near the car: replaces those with the same key. */
	update(triggers = []) {
		for (const trigger of triggers) {
			this.triggers.set(trigger.key, { ...trigger, facts: (trigger.facts ?? []).filter((fact) => !this.heard.has(fact.id)) });
		}
	}

	/** Forgets everything about the old route (after a reroute the server sends new triggers). */
	reset() {
		this.triggers.clear();
		this.spokenKeys.clear();
	}

	/** A fact was said, by Discovery or by the game (Road Battle's facts count too). */
	noteFact(at = this.now()) {
		this.lastFactAt = at;
	}

	/** Whether the gap since the last fact allows one now. */
	allowed(at = this.now()) {
		return !this.off && (this.lastFactAt === null || at - this.lastFactAt >= this.interval);
	}

	nextFact(trigger) {
		return (trigger.facts ?? []).find((fact) => !this.heard.has(fact.id)) ?? null;
	}

	/** Triggers the car is within, not yet said, with a fact to say: a state first, else the latest entered. */
	active(alongM) {
		return [...this.triggers.values()]
			.filter((trigger) => trigger.along_m <= alongM && alongM <= trigger.until_m && !this.spokenKeys.has(trigger.key) && this.nextFact(trigger))
			.sort((a, b) => (a.kind === 'state' ? 0 : 1) - (b.kind === 'state' ? 0 : 1) || b.along_m - a.along_m);
	}

	/**
	 * The fact to say now, as { trigger, fact, text }, or null: nothing in range, off, or too soon
	 * after the last one. Call markSpoken(due) once it is handed to the voice.
	 */
	due(alongM, at = this.now()) {
		if (!this.allowed(at)) {
			return null;
		}

		const trigger = this.active(alongM)[0];

		if (!trigger) {
			return null;
		}

		const fact = this.nextFact(trigger);
		const text = factText(trigger, fact) + (this.saidFirst ? '' : ` ${AI_NOTE}`);

		return { trigger, fact, text };
	}

	markSpoken(due, at = this.now()) {
		due.previousAt = this.lastFactAt;
		this.spokenKeys.add(due.trigger.key);
		this.heard.add(due.fact.id);
		this.lastFactAt = at;
		this.lastFact = { id: due.fact.id, key: due.trigger.key, name: due.trigger.name, at };
		this.saidFirst = true;
	}

	/**
	 * A fact cut off before it was heard (a turn prompt, an alert): it may be said again, once,
	 * and the gap counts from the fact before it.
	 */
	interrupted(due) {
		const tries = this.retried.get(due.trigger.key) ?? 0;

		if (tries >= FACT_RULES.retries) {
			return false;
		}

		this.retried.set(due.trigger.key, tries + 1);
		this.spokenKeys.delete(due.trigger.key);
		this.heard.delete(due.fact.id);
		this.lastFactAt = due.previousAt ?? null;

		if (this.lastFact?.id === due.fact.id) {
			this.lastFact = null;
		}

		return true;
	}

	/** The fact "that's wrong" is about: the last one said, if recent. */
	flagTarget(at = this.now()) {
		return this.lastFact && at - this.lastFact.at <= FACT_RULES.flagWithinMs ? this.lastFact : null;
	}

	/**
	 * "Tell me more": another fact about the last fact's place (if recent), else about where the
	 * car is (a town before its state). { trigger, fact, text } to say and markSpoken(), or
	 * { text } alone when there is nothing more.
	 */
	more(alongM, at = this.now()) {
		const recent = this.lastFact && at - this.lastFact.at <= FACT_RULES.moreWithinMs ? this.triggers.get(this.lastFact.key) : null;
		const here = [...this.triggers.values()]
			.filter((trigger) => trigger.along_m <= alongM && alongM <= trigger.until_m)
			.sort((a, b) => (a.kind === 'town' ? 0 : a.kind === 'state' ? 1 : 2) - (b.kind === 'town' ? 0 : b.kind === 'state' ? 1 : 2) || b.along_m - a.along_m)[0];
		const trigger = recent ?? here ?? null;

		if (!trigger) {
			return { text: 'I don\'t have anything about where you are right now.' };
		}

		const fact = this.nextFact(trigger);

		if (!fact) {
			return { text: `That's all I have about ${trigger.name} for now.` };
		}

		return { trigger, fact, text: `More about ${trigger.name}. ${fact.text}` };
	}
}
