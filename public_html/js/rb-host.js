/* Road Battle's voice host: reads each question, listens for answers, says who won, reads the
 * fact, and moves on. No DOM: the page draws the host's state (rb-panel.js), and tests/js
 * drives it with a fake speech engine, a fake recognizer and a fake server.
 *
 * Round flow: announce -> read the question -> listen (8, 12 or 16 s, the user's setting) ->
 * judge -> say who won and the score -> read the fact -> a short pause, listening for commands
 * -> the next round.
 *
 * Listening: everything heard is shown (onHeard), so passengers can see why an answer didn't
 * count. When the recognizer isn't sure (low confidence, or it heard speech it couldn't make
 * out) or nobody's name is in what was said, the host says "Didn't catch that, say it again"
 * once a round and listens 5 seconds longer. How each answer window went is counted
 * (onListenOutcome: heard, low_confidence, not_heard); never the words.
 *
 * Navigation always wins:
 *   - a question never starts when a turn prompt is due within 45 seconds at the current
 *     speed (gate), or while guidance is being said or waits to be;
 *   - a turn prompt (or an urgent alert: a road closure) cuts the game off. A round being read
 *     or listened to is then marked interrupted, and the same question is asked again once
 *     the way is clear;
 *   - other Look Ahead alerts wait until the round resolves (NavVoice.holdAlerts).
 * The game speaks only through NavVoice's 'game' channel, the lowest, so nothing overlaps.
 *
 * Voice commands, from anyone: pause game, resume game, repeat, skip, score, end game,
 * dispute; and "what's ahead?", which the host hands to the driving view (onAhead). The driving
 * view also gets first look at everything heard (driveCommand), for "find a place to stop for the
 * night" and "take me to the first one". The microphone is on while answers are taken, for a few seconds between rounds
 * (for commands), and while paused (for "resume game", up to 2 minutes by default); never while Waypoint
 * is speaking.
 */
import { parseCallouts, detectCommand, RoundReferee } from './rb-callouts.js';
import { THRESHOLDS, alertDistance, prepareDistance, nowDistance } from './nav-engine.js';

export const HOST_RULES = {
	/** No question starts when a turn prompt is due within this many seconds. */
	guardS: 45,
	/** How often a waiting host checks again whether it may start. */
	retryMs: 1000,
	/** Between rounds, the microphone listens this long for commands ("dispute"). */
	commandWindowMs: 5000,
	/** After "Didn't catch that, say it again", the window is this much longer. */
	extendMs: 5000,
	/** Answers by typing get longer than answers by voice. */
	typedWindowMs: 30000,
	/** After the window closes, a sentence still being finished is waited for this long. */
	graceMs: 1200,
	/** While paused, the microphone listens for "resume game" this long, then stops (TRIVIA_PAUSED_LISTEN_SECONDS). */
	pausedListenMs: 120 * 1000,
	/** A failing server is asked again after this long, doubling each time up to maxRetryMs. */
	retryServerMs: 5000,
	maxRetryMs: 60000,
};

/**
 * Seconds until the navigation engine's next spoken prompt, at the current speed: the
 * "Continue for..." after a turn, then the next maneuver's alert, prepare and now prompts,
 * whichever is still to come first. Once all of those are said, the next prompt cannot come
 * before the car reaches that maneuver.
 *
 * @param {object} state
 * @param {Array} state.maneuvers the engine's prepared maneuvers (index, at, isDestination, verbal_post)
 * @param {number} state.currentIndex the maneuver being driven
 * @param {number} state.alongM
 * @param {number} state.speedMps
 * @param {(index: number, kind: string) => boolean} state.said whether that prompt has been given
 */
export function secondsToNextPrompt({ maneuvers, currentIndex, alongM, speedMps, said }) {
	// The engine's prompt distances step with speed (an alert is 2 miles out above 55 mph,
	// half a mile below), and a phone's speed wobbles. So this assumes the worst within 10%
	// of the speed read: the earliest any of those speeds would bring a prompt.
	const speed = Math.max(speedMps ?? 0, THRESHOLDS.movingMps);
	const slow = speed * (1 - SPEED_MARGIN);
	const fast = speed * (1 + SPEED_MARGIN);
	const current = maneuvers[currentIndex];
	const next = maneuvers[currentIndex + 1];

	if (!current || !next) {
		return Infinity;
	}

	const legM = next.at - current.at;
	const behind = alongM - current.at;

	if (!said(current.index, 'post') && current.verbal_post && legM >= THRESHOLDS.postMinM
		&& legM >= alertDistance(slow) * 1.5 && behind <= legM / 2) {
		const postAt = Math.max(THRESHOLDS.postAfterMinM, fast * THRESHOLDS.postAfterS);
		return Math.max(0, postAt - behind) / fast;
	}

	const distance = next.at - alongM;
	const ahead = [];

	if (!said(next.index, 'alert') && alertDistance(fast) > prepareDistance(slow) * 1.5 && distance > prepareDistance(slow) * 1.5) {
		ahead.push(distance - alertDistance(fast));
	}

	if (!said(next.index, 'prepare')) {
		ahead.push(distance - prepareDistance(fast));
	}

	if (!said(next.index, 'now') && !next.isDestination) {
		ahead.push(distance - nowDistance(fast));
	}

	if (ahead.length > 0) {
		return Math.max(0, Math.min(...ahead)) / fast;
	}

	return Math.max(0, distance) / fast;
}

/** How far the speed read may be off, either way, when predicting the next prompt. */
const SPEED_MARGIN = 0.1;

/** A recognizer's confidence below this (0 to 1) is "not sure". 0 or none means it didn't say. */
export const LOW_CONFIDENCE = 0.5;

export function lowConfidence(confidence) {
	return typeof confidence === 'number' && confidence > 0 && confidence < LOW_CONFIDENCE;
}

/**
 * The browser's speech recognition, kept running for as long as it is wanted (Chrome stops it
 * after a silence) and handing over final results only, each with the recognizer's confidence.
 * onActive(true/false) is called as the microphone starts and stops: the app ducks music and
 * picks a Bluetooth microphone then.
 */
export class SpeechListener {
	constructor({ Recognition = globalThis.SpeechRecognition ?? globalThis.webkitSpeechRecognition ?? null, lang = 'en-US', onActive = null } = {}) {
		this.Recognition = Recognition;
		this.lang = lang;
		this.recognition = null;
		this.active = false;
		this.restarts = 0;
		this.onActive = onActive;
		this.on = false;
	}

	setActive(on) {
		if (this.on !== on) {
			this.on = on;
			this.onActive?.(on);
		}
	}

	get available() {
		return typeof this.Recognition === 'function';
	}

	/**
	 * onText(text, { confidence }) for each final result; onError(code) for one that stops
	 * listening; onUnclear() when speech was heard but not recognized ('no-match').
	 */
	start(onText, onError, onUnclear = null) {
		this.halt();

		if (!this.available) {
			this.setActive(false);
			onError?.('unsupported');
			return;
		}

		this.active = true;
		this.restarts = 0;
		this.onText = onText;
		this.onError = onError;
		this.onUnclear = onUnclear;
		this.setActive(true);
		this.spawn();
	}

	spawn() {
		const recognition = new this.Recognition();
		recognition.lang = this.lang;
		recognition.continuous = true;
		recognition.interimResults = false;
		recognition.maxAlternatives = 1;

		recognition.onresult = (event) => {
			for (let i = event.resultIndex; i < event.results.length; i++) {
				if (event.results[i].isFinal) {
					const alternative = event.results[i][0];
					this.onText?.(alternative.transcript, { confidence: typeof alternative.confidence === 'number' ? alternative.confidence : null });
				}
			}
		};

		recognition.onerror = (event) => {
			const code = event.error ?? 'error';

			if (code === 'no-speech' || code === 'aborted') {
				return;
			}

			// Speech it couldn't make out: listening goes on, and the host may ask again.
			if (code === 'no-match') {
				this.onUnclear?.();
				return;
			}

			this.active = false;
			this.onError?.(code);
		};

		recognition.onend = () => {
			const done = this.ended;
			this.ended = null;

			if (this.active && this.recognition === recognition && this.restarts < 50) {
				this.restarts++;
				this.spawn();
			} else {
				if (!this.active) {
					this.setActive(false);
				}
				done?.();
			}
		};

		this.recognition = recognition;

		try {
			recognition.start();
		} catch (error) {
			this.active = false;
			this.setActive(false);
			this.onError?.('start-failed');
		}
	}

	/** Stops at once: anything not yet recognized is thrown away. */
	stop() {
		this.halt();
		this.setActive(false);
	}

	halt() {
		this.active = false;
		const recognition = this.recognition;
		this.recognition = null;

		if (recognition) {
			recognition.onresult = recognition.onend = recognition.onerror = null;

			try {
				recognition.abort();
			} catch (error) {
				// Already stopped.
			}
		}
	}

	/** Stops listening but lets a sentence being finished come through, for up to graceMs. */
	finish(graceMs, timers = globalThis) {
		this.active = false;
		const recognition = this.recognition;

		if (!recognition) {
			this.setActive(false);
			return Promise.resolve();
		}

		return new Promise((resolve) => {
			const timer = timers.setTimeout(() => {
				this.stop();
				resolve();
			}, graceMs);

			this.ended = () => {
				timers.clearTimeout(timer);
				this.recognition = null;
				this.setActive(false);
				resolve();
			};

			try {
				recognition.stop();
			} catch (error) {
				this.ended();
			}
		});
	}
}

/** Asks for the microphone once (at setup), so it is never asked for while driving. */
export async function requestMicrophone() {
	if (!navigator.mediaDevices?.getUserMedia) {
		return 'unsupported';
	}

	try {
		const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
		stream.getTracks().forEach((track) => track.stop());
		return 'granted';
	} catch (error) {
		return error?.name === 'NotAllowedError' || error?.name === 'SecurityError' ? 'denied' : 'unavailable';
	}
}

/**
 * The host's server calls for game $gameId, over Waypoint's session JSON. Each answers
 * {ok, status, data} and never throws: a dropped connection is status 0.
 */
export function battleApi(gameId, csrfToken) {
	const call = async (method, path, body = undefined, { signal = null } = {}) => {
		const timer = new AbortController();
		const timeout = setTimeout(() => timer.abort(), 30000);
		// The caller can cancel too: a game ending cancels its next-round prefetch.
		signal?.addEventListener('abort', () => timer.abort(), { once: true });

		try {
			const response = await fetch(`/api/battle/${gameId}${path}`, {
				method,
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
				body: body === undefined ? undefined : JSON.stringify(body),
				credentials: 'same-origin',
				signal: timer.signal,
			});

			return { ok: response.ok, status: response.status, data: await response.json().catch(() => ({})) };
		} catch (error) {
			return { ok: false, status: 0, aborted: !!signal?.aborted, data: { error: 'Waypoint can\'t be reached right now.' } };
		} finally {
			clearTimeout(timeout);
		}
	};

	return {
		state: () => call('GET', ''),
		// A drive's game sends how far along the route it is, and nothing else about where.
		nextRound: (progressM, { signal = null } = {}) => call('POST', '/rounds', progressM === null || progressM === undefined ? {} : { progress_m: Math.max(0, Math.round(progressM)) }, { signal }),
		resolve: (roundId, body) => call('POST', `/rounds/${roundId}/resolve`, body),
		skip: (roundId) => call('POST', `/rounds/${roundId}/skip`, {}),
		interrupt: (roundId) => call('POST', `/rounds/${roundId}/interrupt`, {}),
		pause: () => call('POST', '/pause', {}),
		resume: () => call('POST', '/resume', {}),
		end: () => call('POST', '/end', {}),
		dispute: () => call('POST', '/dispute', {}),
	};
}

/** Said and shown when the microphone stops listening during a pause. */
export const PAUSED_STOPPED_LISTENING = 'Game paused. Tap Resume when you\'re ready.';

const DENIED = new Set(['not-allowed', 'service-not-allowed', 'audio-capture', 'unsupported', 'start-failed']);

export const SPEECH_PROBLEMS = {
	unsupported: 'This browser can\'t recognize speech, so answers are typed instead.',
	denied: 'Microphone access is off for Waypoint, so answers are typed instead. Allow the microphone in your browser\'s settings to answer by voice.',
	network: 'Speech recognition can\'t reach its service right now, so answers are typed instead.',
};

export class RoadBattleHost {
	/**
	 * @param {object} options
	 * @param {object} options.state GameService::state() from the server
	 * @param {object} options.api nextRound(progressM), resolve(roundId, body), skip(roundId),
	 *   interrupt(roundId), pause(), resume(), end(), dispute(): each a Promise of {ok, status, data}
	 * @param {object} options.voice a NavVoice (the 'game' channel is used)
	 * @param {SpeechListener} options.listener
	 * @param {() => {ok: boolean, reason?: string}} [options.gate] whether a question may start now
	 * @param {() => ?number} [options.progress] metres along the drive's route, or null
	 * @param {number} [options.listenMs]
	 * @param {() => boolean} [options.typedAllowed] whether typing answers is possible right now
	 * @param {() => void} [options.onAhead] "what's ahead?" was heard (or typed)
	 * @param {(text: string) => boolean} [options.driveCommand] the driving view's turn first at
	 *        anything heard ("find a place to stop for the night"): true when it took it, and
	 *        the game then ignores it
	 * @param {(text: string, note: ?string) => void} [options.onHeard] something was heard: shown
	 *        on screen, with why it didn't count (note) when it didn't
	 * @param {(outcome: string) => void} [options.onListenOutcome] how an answer window went:
	 *        'heard', 'low_confidence' or 'not_heard' (counted, never the words)
	 * @param {() => void} [options.onFact] the game is reading a fact: Discovery counts it
	 */
	constructor({ state, api, voice, listener, gate = () => ({ ok: true }), progress = () => null, listenMs = 12000, pausedListenMs = HOST_RULES.pausedListenMs, timers = globalThis, now = () => Date.now(), typedAllowed = () => true, onAhead = null, driveCommand = null, onHeard = null, onListenOutcome = null, onFact = null }) {
		this.onAhead = onAhead;
		this.driveCommand = driveCommand;
		this.onHeard = onHeard;
		this.onListenOutcome = onListenOutcome;
		this.onFact = onFact;
		this.api = api;
		this.voice = voice;
		this.listener = listener;
		this.gate = gate;
		this.progress = progress;
		this.listenMs = listenMs;
		this.pausedListenMs = pausedListenMs;
		this.timers = timers;
		this.now = now;
		this.typedAllowed = typedAllowed;

		this.status = state.game.status;
		this.players = state.players;
		this.roundsPlayed = state.game.rounds_played ?? 0;
		this.roundLimit = state.game.round_limit ?? null;
		this.round = state.round ?? null;
		this.phase = { finished: 'finished', paused: 'paused' }[state.game.status] ?? 'idle';
		this.speechMode = listener?.available ? 'voice' : 'typed';
		this.speechProblem = listener?.available ? null : 'unsupported';
		this.message = '';
		this.waitReason = null;
		this.summary = null;
		this.lastResult = null;
		this.roundActive = false;
		this.token = 0;
		this.listenMode = null;
		this.windowEndsAt = null;
		this.timer = null;
		this.retryTimer = null;
		this.judging = false;
		this.finalWaiting = false;
		this.fetching = null;
		this.listeners = new Set();
		/** What happened, in order, with times: for tests and the dev tools. */
		this.log = [];

		voice.holdAlerts = () => this.roundActive;
		voice.onSpeech((event) => {
			// Guidance cut in while a question is read or answered: that round is asked again.
			if (event.type === 'start' && event.kind !== 'game' && (this.phase === 'reading' || this.phase === 'listening')) {
				this.interrupt(event.kind === 'lookahead' ? 'alert' : 'maneuver');
			}
		});
	}

	onChange(listener) {
		this.listeners.add(listener);
	}

	record(type, detail = {}) {
		this.log.push({ t: this.now(), type, ...detail });
	}

	changed() {
		const snapshot = this.snapshot();
		this.listeners.forEach((listener) => listener(snapshot));
	}

	snapshot() {
		return {
			phase: this.phase,
			status: this.status,
			players: this.players,
			round: this.round && ['reading', 'listening', 'judging'].includes(this.phase) ? this.round : null,
			lastResult: this.lastResult,
			listening: this.listenMode ? { mode: this.listenMode, endsAt: this.windowEndsAt } : null,
			locked: this.referee ? [...this.referee.locked] : [],
			speechMode: this.speechMode,
			speechProblem: this.speechProblem,
			waitReason: this.waitReason,
			message: this.message,
			summary: this.summary,
			roundsPlayed: this.roundsPlayed,
			roundLimit: this.roundLimit,
		};
	}

	say(text, token = this.token) {
		return new Promise((resolve) => {
			this.voice.speak(text, 'game', { onDone: (outcome) => resolve(token === this.token ? outcome : 'stale') });
		});
	}

	setMessage(text) {
		this.message = text;
		this.changed();
	}

	/* --- Starting, the scheduler and fetching rounds ------------------------------ */

	/** From a tap (it unlocks speech): starts the game, or carries on after a reload. */
	async start() {
		if (this.phase !== 'idle' && this.phase !== 'paused') {
			return;
		}

		const first = this.status === 'setup';
		this.record('start', { first });

		if (this.status === 'paused') {
			const response = await this.api.resume();
			if (response.ok) {
				this.status = 'active';
			}
		}

		this.phase = 'waiting';
		this.changed();

		if (first) {
			await this.say('Road Battle! Say your name, then your answer. Questions are written by AI and can be wrong: if one is, say dispute.');
		}

		// A round left open by a reload was never heard: it is asked again.
		if (this.round && this.round.outcome === null) {
			const open = this.round;
			this.round = null;
			await this.api.interrupt(open.id);
		}

		this.tick();
	}

	/** Why a question can't start now, or null. */
	blocked() {
		if (this.voice.muted) {
			return 'muted';
		}

		if (this.voice.current !== null || this.voice.guidanceWaiting) {
			return 'guidance';
		}

		const gate = this.gate();

		return gate.ok ? null : (gate.reason ?? 'maneuver');
	}

	schedule(ms = HOST_RULES.retryMs) {
		this.timers.clearTimeout(this.retryTimer);
		this.retryTimer = this.timers.setTimeout(() => this.tick(), ms);
	}

	async tick() {
		if (this.phase !== 'waiting') {
			return;
		}

		if (!this.round) {
			const fetched = await this.fetchRound();

			if (!fetched || this.phase !== 'waiting') {
				return;
			}
		}

		const reason = this.blocked();

		if (reason) {
			if (reason !== this.waitReason) {
				this.waitReason = reason;
				this.record('wait', { reason });
				this.changed();
			}

			this.schedule();
			return;
		}

		this.waitReason = null;
		this.ask();
	}

	/** Gets the next round from the server (once at a time). True when there is one. */
	fetchRound() {
		this.fetching ??= (async () => {
			const abort = new AbortController();
			this.fetchAbort = abort;
			const response = await this.api.nextRound(this.progress(), { signal: abort.signal });
			this.fetching = null;

			// The game ended while this was on its way: whatever came back is not used.
			if (abort.signal.aborted || this.phase === 'finished') {
				this.record('prefetch-discarded', { status: response.status });
				return false;
			}

			if (response.ok && response.data.round) {
				this.failures = 0;
				this.round = response.data.round;
				this.record('round', { id: this.round.id, number: this.round.number, repeat: !!response.data.repeat, target: this.round.target_player_id });
				return true;
			}

			if (response.ok && response.data.finished) {
				this.finished(response.data.summary);
				return false;
			}

			if (response.status === 409 || response.status === 404) {
				this.finished(null);
				return false;
			}

			this.record('round-failed', { status: response.status, reason: response.data?.reason });

			// Out of questions for today: said once, and the game pauses rather than retrying.
			if (response.data?.reason === 'capped') {
				this.setMessage(response.data.error);
				this.say(response.data.error).then(() => this.pause());
				return false;
			}

			// Anything else: tried again, waiting longer each time (5 s, 10 s, 20 s... 1 min).
			this.failures = (this.failures ?? 0) + 1;
			this.setMessage(response.data?.error ?? 'Waypoint can\'t be reached right now. Trying again.');
			this.schedule(Math.min(HOST_RULES.maxRetryMs, HOST_RULES.retryServerMs * 2 ** (this.failures - 1)));
			return false;
		})();

		return this.fetching;
	}

	/* --- A round ------------------------------------------------------------------ */

	async ask() {
		const round = this.round;
		const token = ++this.token;
		this.phase = 'reading';
		this.roundActive = true;
		this.message = '';
		this.retried = false;
		this.windowOutcome = null;
		this.outcomeSent = false;
		this.carry = null;
		this.transcript = [];
		this.referee = new RoundReferee({ answer: round.answer, accepted: round.accepted_answers, targetId: round.target_player_id });
		this.record('ask', { round: round.id, number: round.number });
		this.changed();

		const outcome = await this.say([`Round ${round.number}.`, round.intro, round.question].filter(Boolean).join(' '), token);

		if (token !== this.token || this.phase !== 'reading') {
			return;
		}

		if (outcome === 'interrupted' || outcome === 'dropped' || outcome === 'muted') {
			this.interrupt(outcome === 'muted' ? 'muted' : 'maneuver');
			return;
		}

		this.listen(token, this.speechMode === 'voice' ? this.listenMs : HOST_RULES.typedWindowMs);
	}

	listen(token, ms) {
		this.phase = 'listening';
		this.listenMode = 'answers';
		this.windowEndsAt = this.now() + ms;
		this.record('listen', { round: this.round.id, ms, mode: this.speechMode });
		this.startMicrophone();
		this.timers.clearTimeout(this.timer);
		this.timer = this.timers.setTimeout(() => this.windowClosed(token), ms);
		this.changed();
	}

	startMicrophone() {
		if (this.speechMode !== 'voice') {
			return;
		}

		this.listener.start((text, info) => this.heard(text, 'speech', info), (code) => this.speechFailed(code), () => this.unclear());
	}

	/** Speech the recognizer heard but couldn't make out, while answers are taken. */
	unclear() {
		if (this.phase !== 'listening' || this.listenMode !== 'answers') {
			return;
		}

		this.record('unclear');
		this.windowOutcome ??= 'low_confidence';
		this.onHeard?.('…', 'Couldn\'t make out the words');
		this.askAgain('unclear');
	}

	/**
	 * "Didn't catch that, say it again", once a round: the microphone stops while it is said,
	 * and the window gets back the time that took, plus extendMs.
	 */
	async askAgain(reason) {
		if (this.retried || this.phase !== 'listening' || this.listenMode !== 'answers') {
			return;
		}

		this.retried = true;
		const token = this.token;
		const pausedAt = this.now();
		this.record('ask-again', { reason });
		this.timers.clearTimeout(this.timer);
		this.setMessage(reason === 'no_name' ? 'Say your name first, then the answer.' : 'Didn\'t catch that. Say it again.');

		if (this.speechMode === 'voice') {
			this.listener.stop();
		}

		await this.say('Didn\'t catch that, say it again.', token);

		if (token !== this.token || this.phase !== 'listening') {
			return;
		}

		this.windowEndsAt += (this.now() - pausedAt) + HOST_RULES.extendMs;
		this.record('listen-extended', { ms: this.windowEndsAt - this.now() });
		this.timer = this.timers.setTimeout(() => this.windowClosed(token), Math.max(0, this.windowEndsAt - this.now()));
		this.startMicrophone();
		this.changed();
	}

	/** How the answer window went, once a round: heard, low_confidence or not_heard. */
	reportOutcome() {
		if (this.outcomeSent || this.speechMode !== 'voice') {
			return;
		}

		this.outcomeSent = true;
		this.onListenOutcome?.(this.windowOutcome ?? 'not_heard');
	}

	speechFailed(code) {
		this.record('speech-error', { code });
		this.speechMode = 'typed';
		this.speechProblem = code === 'network' ? 'network' : code === 'unsupported' ? 'unsupported' : DENIED.has(code) ? 'denied' : 'network';
		this.message = SPEECH_PROBLEMS[this.speechProblem] + (this.typedAllowed() ? '' : ' While moving, a passenger can type them in Passenger mode.');

		// The round goes on, typed, with a longer window.
		if (this.phase === 'listening' && this.listenMode === 'answers') {
			this.timers.clearTimeout(this.timer);
			const token = this.token;
			this.windowEndsAt = this.now() + HOST_RULES.typedWindowMs;
			this.timer = this.timers.setTimeout(() => this.windowClosed(token), HOST_RULES.typedWindowMs);
		}

		this.changed();
	}

	async windowClosed(token) {
		if (token !== this.token || this.phase !== 'listening') {
			return;
		}

		this.listenMode = null;
		this.changed();

		if (this.speechMode === 'voice') {
			await this.listener.finish(HOST_RULES.graceMs, this.timers);
		}

		if (token !== this.token) {
			return;
		}

		this.reportOutcome();
		this.judge(true);
	}

	/** Something was heard (or typed): a command, or callouts. info.confidence: the recognizer's. */
	heard(text, source = 'speech', info = {}) {
		if (!String(text ?? '').trim()) {
			return;
		}

		const spoken = source === 'speech';

		// The driving view's own commands (Overnight, fun facts, rest areas) never count as an answer.
		if (this.driveCommand?.(text)) {
			this.record('heard', { source, command: 'drive', words: text.split(/\s+/).length });
			if (spoken) {
				this.onHeard?.(text, null);
			}
			return;
		}

		const command = detectCommand(text);
		this.record('heard', { source, command, words: text.split(/\s+/).length, confidence: info?.confidence ?? null });

		if (command) {
			if (spoken) {
				this.onHeard?.(text, null);
			}
			this.command(command, source);
			return;
		}

		if (this.phase !== 'listening') {
			if (spoken) {
				this.onHeard?.(text, this.phase === 'paused' ? 'The game is paused' : 'Not during a question');
			}
			if (source === 'typed') {
				this.setMessage(this.phase === 'paused' ? 'The game is paused.' : 'Wait for the next question.');
			}
			return;
		}

		// Not sure what was said: asked again once, before it can count.
		if (spoken && lowConfidence(info?.confidence) && !this.retried) {
			this.windowOutcome ??= 'low_confidence';
			this.onHeard?.(text, 'Not sure that was heard right');
			this.askAgain('low_confidence');
			return;
		}

		this.transcript.push(text.trim());
		const parsed = parseCallouts(text, this.players, { carry: this.carry });
		this.carry = parsed.dangling;

		if (parsed.needName) {
			this.windowOutcome ??= 'low_confidence';
			if (spoken) {
				this.onHeard?.(text, 'No player\'s name heard');
			}
			this.askAgain('no_name');
			return;
		}

		if (parsed.callouts.length > 0) {
			this.windowOutcome = 'heard';
		}

		if (spoken) {
			this.onHeard?.(text, parsed.callouts.length > 0 ? null : 'No answer heard');
		}

		const decisions = this.referee.consider(parsed.callouts);
		this.record('callouts', { decisions: decisions.map(({ playerId, decision }) => ({ playerId, decision })) });
		this.changed();

		if (this.referee.needsServer) {
			this.judge(false);
		}
	}


	/** Asks the server to decide. final: the window has closed. */
	async judge(final) {
		if (this.judging) {
			// Asked again when the answer in flight comes back: more callouts came in.
			this.finalWaiting ||= final;
			this.rejudge = true;
			return;
		}

		this.rejudge = false;

		const token = this.token;
		const decided = final || this.referee.winner !== null;
		this.judging = true;

		if (decided) {
			this.timers.clearTimeout(this.timer);
			this.listener?.stop();
			this.phase = 'judging';
			this.listenMode = null;
			this.reportOutcome();
			this.changed();
		}

		const body = { callouts: this.referee.callouts, transcript: this.transcript.join(' | '), final };
		let response = await this.api.resolve(this.round.id, body);

		if (!response.ok && response.status === 0) {
			response = await this.api.resolve(this.round.id, body);
		}

		this.judging = false;

		if (token !== this.token) {
			return;
		}

		if (response.ok && response.data.resolved) {
			this.announce(response.data);
			return;
		}

		if (response.ok) {
			// Nobody right yet: the judge said no to the answers it was asked about.
			this.referee.clearPending();
			response.data.locked?.forEach((id) => this.referee.locked.add(id));
			this.record('judged', { locked: response.data.locked });

			if (this.finalWaiting || this.phase === 'judging') {
				this.finalWaiting = false;
				this.judge(true);
			} else if (this.rejudge) {
				this.judge(false);
			}

			this.changed();
			return;
		}

		// The server can't be reached: the round is asked again later.
		this.record('resolve-failed', { status: response.status });
		this.setMessage('Waypoint couldn\'t check that answer. The question will be asked again.');
		this.interrupt('server');
	}

	async announce(result) {
		const token = this.token;
		const winner = this.players.find((player) => player.id === result.winner_player_id) ?? null;
		this.players = result.players;
		this.roundsPlayed = result.rounds_played;
		this.lastResult = { ...result, winner };
		this.phase = 'announcing';
		this.finalWaiting = false;
		this.record('resolved', { round: result.round.id, outcome: result.outcome, winner: winner?.id ?? null, points: result.points });
		this.round = null;
		this.changed();

		// The next round is fetched while this one is announced.
		if (!result.game_over) {
			this.fetchRound();
		}

		const answer = result.round.answer;
		let line;

		if (winner) {
			const now = this.players.find((player) => player.id === winner.id);
			line = `${winner.name} got it! ${answer}. ${winner.name} has ${now.score} points.`;

			if (now.streak >= 3) {
				line += ` That's ${now.streak} in a row.`;
			}
		} else {
			line = `Time's up! The answer was ${answer}.`;
			const timedOut = this.players.find((player) => player.id === result.timeout_player_id);

			if (timedOut) {
				line += ` I couldn't check ${timedOut.name}'s answer in time, so it counted as wrong. Say dispute if it was right.`;
			}
		}

		await this.say(line, token);

		// The round is over: held alerts may go now, before the fact.
		this.roundActive = false;
		this.voice.release();

		if (token !== this.token) {
			return;
		}

		// The game's own facts count against Discovery's limit.
		this.onFact?.();
		await this.say(result.round.fact, token);

		if (token !== this.token) {
			return;
		}

		if (result.game_over) {
			this.endGame();
			return;
		}

		this.between(token);
	}

	/** A few seconds for commands ("dispute"), then the next round. */
	between(token) {
		this.phase = 'between';
		this.listenMode = this.speechMode === 'voice' ? 'commands' : null;
		this.windowEndsAt = this.now() + HOST_RULES.commandWindowMs;
		this.startMicrophone();
		this.changed();
		this.timers.clearTimeout(this.timer);
		this.timer = this.timers.setTimeout(() => {
			if (token !== this.token || this.phase !== 'between') {
				return;
			}

			this.listener?.stop();
			this.listenMode = null;
			this.phase = 'waiting';
			this.changed();
			this.tick();
		}, HOST_RULES.commandWindowMs);
	}

	/**
	 * A round cut off while read or answered, or whose answers couldn't be checked: marked
	 * interrupted, asked again later. Guidance only ever interrupts reading and listening (the
	 * speech listener checks); 'judging' is for a resolve the server never answered, which
	 * otherwise left the round stuck there.
	 */
	async interrupt(reason) {
		const round = this.round;

		if (!round || !['reading', 'listening', 'judging'].includes(this.phase)) {
			return;
		}

		this.token++;
		this.timers.clearTimeout(this.timer);
		this.listener?.stop();
		this.listenMode = null;
		this.roundActive = false;
		this.round = null;
		this.phase = 'waiting';
		this.record('interrupted', { round: round.id, reason });
		this.voice.cancelGame();
		this.voice.release();
		this.changed();

		await this.api.interrupt(round.id);
		this.schedule();
	}

	/* --- Commands ----------------------------------------------------------------- */

	async command(name, source = 'speech') {
		this.record('command', { name, source, phase: this.phase });

		switch (name) {
			case 'pause':
				return this.pause();
			case 'resume':
				return this.resume();
			case 'repeat':
				return this.repeat();
			case 'skip':
				return this.skip();
			case 'score':
				return this.score();
			case 'end':
				return this.endGame();
			case 'dispute':
				return this.dispute();
			case 'ahead':
				// Not a game command: the driving view answers it ("what's ahead?").
				return this.onAhead?.();
			default:
				return undefined;
		}
	}

	async pause() {
		if (this.phase === 'paused' || this.phase === 'finished' || this.phase === 'idle') {
			return;
		}

		if (this.phase === 'reading' || this.phase === 'listening') {
			await this.interrupt('pause');
		}

		this.token++;
		this.timers.clearTimeout(this.timer);
		this.timers.clearTimeout(this.retryTimer);
		this.listener?.stop();
		this.roundActive = false;
		this.voice.cancelGame();
		this.voice.release();
		this.phase = 'paused';
		this.listenMode = null;
		this.status = 'paused';
		this.changed();

		await this.api.pause();
		const token = this.token;
		await this.say('Game paused. Say resume game when you\'re ready.', token);

		if (token === this.token && this.phase === 'paused' && this.speechMode === 'voice') {
			// Listening for "resume game", for a while only: after that the microphone goes
			// off, the game says so, and Resume is a tap (when stopped, or in Passenger mode).
			this.listenMode = 'commands';
			this.windowEndsAt = this.now() + this.pausedListenMs;
			this.startMicrophone();
			this.timer = this.timers.setTimeout(() => {
				if (token === this.token && this.phase === 'paused') {
					this.listener.stop();
					this.listenMode = null;
					this.record('paused-listening-ended');
					this.setMessage(PAUSED_STOPPED_LISTENING);
					this.say(PAUSED_STOPPED_LISTENING, token);
				}
			}, this.pausedListenMs);
			this.changed();
		}
	}

	async resume() {
		if (this.phase !== 'paused') {
			return;
		}

		this.token++;
		this.timers.clearTimeout(this.timer);
		this.listener?.stop();
		this.listenMode = null;
		const response = await this.api.resume();

		if (!response.ok) {
			this.setMessage(response.data?.error ?? 'Waypoint can\'t be reached right now.');
			return;
		}

		this.status = 'active';
		this.phase = 'waiting';
		this.message = '';
		this.changed();
		await this.say('Resuming Road Battle.');
		this.tick();
	}

	async repeat() {
		if (this.phase !== 'listening') {
			return;
		}

		const token = ++this.token;
		this.timers.clearTimeout(this.timer);
		this.listener?.stop();
		this.listenMode = null;
		this.phase = 'reading';
		this.changed();
		const outcome = await this.say(this.round.question, token);

		if (token !== this.token) {
			return;
		}

		if (outcome === 'interrupted' || outcome === 'dropped') {
			this.interrupt('maneuver');
			return;
		}

		this.listen(token, this.speechMode === 'voice' ? this.listenMs : HOST_RULES.typedWindowMs);
	}

	async skip() {
		if (!this.round || (this.phase !== 'reading' && this.phase !== 'listening')) {
			return;
		}

		const round = this.round;
		const token = ++this.token;
		this.timers.clearTimeout(this.timer);
		this.listener?.stop();
		this.listenMode = null;
		this.roundActive = false;
		this.round = null;
		this.phase = 'between';
		this.voice.cancelGame();
		this.voice.release();
		this.changed();

		await this.api.skip(round.id);
		await this.say(`Skipping that one. The answer was ${round.answer}.`, token);

		if (token === this.token) {
			this.phase = 'waiting';
			this.tick();
		}
	}

	scoreLine() {
		const ranked = [...this.players].sort((a, b) => b.score - a.score);
		return `The score: ${ranked.map((player) => `${player.name} ${player.score}`).join(', ')}.`;
	}

	async score() {
		if (this.phase === 'listening') {
			// Read the scores, then the question's window starts again.
			const token = ++this.token;
			this.timers.clearTimeout(this.timer);
			this.listener?.stop();
			this.listenMode = null;
			this.phase = 'reading';
			this.changed();
			const outcome = await this.say(this.scoreLine(), token);

			if (token !== this.token) {
				return;
			}

			if (outcome === 'interrupted' || outcome === 'dropped') {
				this.interrupt('maneuver');
				return;
			}

			this.listen(token, this.speechMode === 'voice' ? this.listenMs : HOST_RULES.typedWindowMs);
			return;
		}

		await this.say(this.scoreLine());
	}

	async dispute() {
		const response = await this.api.dispute();
		this.record('dispute', { ok: response.ok, kind: response.data?.kind });

		if (response.data?.players) {
			this.players = response.data.players;
		}

		this.setMessage(response.data?.message ?? 'That dispute didn\'t go through.');
		await this.say(response.data?.message ?? 'That dispute didn\'t go through.');
	}

	async endGame() {
		if (this.phase === 'finished') {
			return;
		}

		this.token++;
		// No next round: a prefetch on its way is cancelled (the server also drops its batch).
		this.fetchAbort?.abort();
		this.timers.clearTimeout(this.timer);
		this.timers.clearTimeout(this.retryTimer);
		this.listener?.stop();
		this.listenMode = null;
		this.roundActive = false;
		this.voice.cancelGame();
		this.voice.release();
		const response = await this.api.end();
		this.finished(response.data?.summary ?? null);

		const summary = this.summary;
		const winners = summary?.winners ?? [];
		let line = 'Game over!';

		if (winners.length === 1) {
			line += ` ${winners[0].name} wins with ${winners[0].score} points.`;
		} else if (winners.length > 1) {
			line += ` It's a tie between ${winners.map((player) => player.name).join(' and ')}, with ${winners[0].score} points each.`;
		}

		if (summary?.best_streak && summary.best_streak.streak >= 3) {
			line += ` Best streak: ${summary.best_streak.name}, ${summary.best_streak.streak} in a row.`;
		}

		await this.say(line, this.token);
	}

	finished(summary) {
		this.fetchAbort?.abort();
		this.phase = 'finished';
		this.status = 'finished';
		this.summary = summary;
		this.round = null;
		this.roundActive = false;
		this.timers.clearTimeout(this.timer);
		this.timers.clearTimeout(this.retryTimer);
		this.listener?.stop();
		this.listenMode = null;
		this.record('finished');
		this.changed();
	}

	/** The on-screen Pause control: pauses, or resumes when paused. */
	togglePause() {
		return this.phase === 'paused' ? this.resume() : this.pause();
	}

	/** A callout or command from the typed box: the same path as speech. */
	typed(text) {
		this.heard(text, 'typed');
	}
}
