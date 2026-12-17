/* Spoken guidance for the driving view, through the browser's SpeechSynthesis.
 *
 * One message at a time, in order: Waypoint keeps its own queue instead of the browser's, so
 * nothing ever overlaps and a "now" instruction can jump it. A "now" clears whatever is
 * waiting and cuts off anything less urgent being said.
 *
 * Three channels, highest first:
 *   maneuver prompts  every kind the engine announces ('now', 'prepare', 'alert', 'post', ...)
 *   'lookahead'       Look Ahead alerts. An urgent one (a road closure) is said before other
 *                     alerts and cuts off a game; the rest can be held while a game round is
 *                     in play (holdAlerts) and are said once it resolves
 *   'game'            Road Battle. Any maneuver prompt, or an urgent alert, cuts off what the
 *                     game is saying and drops what it has waiting, so the game never delays or
 *                     overlaps one. The game hears about it through onDone and onSpeech.
 *   'discovery'       a fun fact. The lowest of all: any maneuver prompt or Look Ahead alert
 *                     (urgent or not) cuts it off and drops a waiting one, and it never counts
 *                     as guidance, so an alert never waits for it. The driving view only queues
 *                     one when nothing else is being said.
 *
 * Browsers refuse to speak before the user has touched the page, so unlock() must be called
 * from the tap that starts the drive.
 */

/** The voice to read in: the route's own language, else US English, else any English. */
export function pickVoice(voices, language = 'en-US') {
	const exact = (lang) => voices.find((voice) => voice.lang?.replace('_', '-').toLowerCase() === lang.toLowerCase());

	return exact(language)
		?? exact('en-US')
		?? voices.find((voice) => voice.lang?.toLowerCase().startsWith('en'))
		?? null;
}

const LOOKAHEAD = 'lookahead';
const GAME = 'game';
const DISCOVERY = 'discovery';

/** A maneuver prompt, or an urgent alert: what the game must give way to. */
function interrupting(message) {
	return (message.kind !== LOOKAHEAD && message.kind !== GAME && message.kind !== DISCOVERY) || (message.kind === LOOKAHEAD && message.urgent);
}

export class NavVoice {
	/**
	 * @param {object} options
	 * @param {string} options.storageKey where the mute setting is kept (per user)
	 * @param {string} [options.language] BCP 47 of the route's instructions
	 * @param {SpeechSynthesis} [options.synth] for tests
	 * @param {() => number} [options.now] the clock history is kept in (tests use a fake one)
	 */
	constructor({ storageKey, language = 'en-US', synth = globalThis.speechSynthesis, Utterance = globalThis.SpeechSynthesisUtterance, now = () => performance.now() } = {}) {
		this.storageKey = storageKey;
		this.language = language;
		this.synth = synth ?? null;
		this.Utterance = Utterance ?? null;
		this.now = now;
		this.queue = [];
		this.current = null;
		this.voice = null;
		/** Every message with when it started and ended, for the simulator's checks. */
		this.history = [];
		this.muted = this.readMuted();
		this.listeners = new Set();
		this.speechListeners = new Set();
		/** While this returns true, non-urgent Look Ahead alerts wait in the queue. */
		this.holdAlerts = () => false;

		if (this.available) {
			const choose = () => {
				this.voice = pickVoice(this.synth.getVoices(), this.language);
			};
			choose();
			this.synth.addEventListener?.('voiceschanged', choose);
		}
	}

	get available() {
		return this.synth !== null && this.Utterance !== null;
	}

	onChange(listener) {
		this.listeners.add(listener);
	}

	/** listener({ type: 'start' | 'end', kind, text, outcome }) for every message said. */
	onSpeech(listener) {
		this.speechListeners.add(listener);
	}

	/** Call inside the tap that starts the drive: a silent utterance lets later ones play. */
	unlock() {
		if (!this.available) {
			return;
		}

		try {
			this.synth.cancel();
			const silent = new this.Utterance(' ');
			silent.volume = 0;
			this.synth.speak(silent);
			this.synth.resume?.();
		} catch (error) {
			// Nothing to unlock: speak() will report its own failure.
		}
	}

	setMuted(muted) {
		this.muted = muted;

		try {
			localStorage.setItem(this.storageKey, muted ? '1' : '0');
		} catch (error) {
			// Private mode or storage off: the setting lasts for this page only.
		}

		if (muted) {
			this.drop(this.queue);
			this.queue = [];
			this.stopCurrent();
		}

		this.listeners.forEach((listener) => listener(this));
	}

	readMuted() {
		try {
			return localStorage.getItem(this.storageKey) === '1';
		} catch (error) {
			return false;
		}
	}

	/**
	 * Queues $text. kind 'now' goes first and interrupts anything that is not itself 'now'.
	 *
	 * kind 'lookahead' (a Look Ahead alert: weather, a closure, a fuel gap) waits behind every
	 * maneuver prompt, never interrupts one, and is never dropped for one. If a 'now' cuts it
	 * off mid-sentence it is said again, once, afterwards. options.urgent: a road closure.
	 *
	 * kind 'game' is Road Battle's, below everything (see the top of this file).
	 *
	 * options.onDone(outcome) is called once: 'spoken', 'interrupted', 'dropped', 'muted',
	 * 'unavailable', 'timeout' or an error.
	 */
	speak(text, kind = 'info', { urgent = false, onDone = null } = {}) {
		if (!text || this.muted || !this.available) {
			onDone?.(!text ? 'spoken' : this.muted ? 'muted' : 'unavailable');
			return;
		}

		const message = { text, kind, urgent, onDone };

		// A fun fact gives way to all guidance: what it is saying stops, a waiting one goes.
		if (kind !== GAME && kind !== DISCOVERY) {
			this.cancelDiscovery(false);
		}

		if (interrupting(message)) {
			// The game gives way: what it is saying stops, and what it has waiting goes.
			const games = this.queue.filter((queued) => queued.kind === GAME);
			this.queue = this.queue.filter((queued) => queued.kind !== GAME);
			this.drop(games);

			if (this.current?.kind === GAME) {
				this.stopCurrent();
			}
		}

		if (kind === 'now') {
			const waitingAlerts = this.queue.filter((queued) => queued.kind === LOOKAHEAD);
			this.drop(this.queue.filter((queued) => queued.kind !== LOOKAHEAD));
			this.queue = [message, ...waitingAlerts];

			if (this.current && this.current.kind !== 'now') {
				if (this.current.kind === LOOKAHEAD && !this.current.retried) {
					this.queue.push({ text: this.current.text, kind: LOOKAHEAD, urgent: this.current.urgent, retried: true, onDone: this.current.onDone });
					this.current.onDone = null;
				}

				this.stopCurrent();
			}
		} else if (kind === GAME || kind === DISCOVERY) {
			this.queue.push(message);
		} else if (kind === LOOKAHEAD) {
			// Urgent alerts go before the other alerts; every alert goes before the game.
			const at = this.queue.findIndex((queued) => queued.kind === GAME || (urgent && queued.kind === LOOKAHEAD && !queued.urgent));
			this.queue.splice(at === -1 ? this.queue.length : at, 0, message);
		} else {
			// Maneuver prompts go ahead of any waiting alert or game line.
			const at = this.queue.findIndex((queued) => queued.kind === LOOKAHEAD || queued.kind === GAME);
			this.queue.splice(at === -1 ? this.queue.length : at, 0, message);
		}

		this.next();
	}

	/** True while something is being said or waits to be. */
	get busy() {
		return this.current !== null || this.queue.length > 0;
	}

	/** True while guidance (anything but the game) is being said or waits, held alerts aside. */
	get busyWithGuidance() {
		return (this.current !== null && this.current.kind !== GAME && this.current.kind !== DISCOVERY)
			|| this.queue.some((queued) => queued.kind !== GAME && queued.kind !== DISCOVERY && !this.held(queued));
	}

	/** Something other than the game (or a fun fact) waiting, held alerts included. */
	get guidanceWaiting() {
		return this.queue.some((queued) => queued.kind !== GAME && queued.kind !== DISCOVERY);
	}

	/** Stops a fun fact being said and drops a waiting one. next: start what is queued. */
	cancelDiscovery(next = true) {
		const facts = this.queue.filter((queued) => queued.kind === DISCOVERY);
		this.queue = this.queue.filter((queued) => queued.kind !== DISCOVERY);
		this.drop(facts);

		if (this.current?.kind === DISCOVERY) {
			this.stopCurrent();

			if (next) {
				this.next();
			}
		}
	}

	/** Lets held alerts go: call when a game round resolves. */
	release() {
		this.next();
	}

	/** Stops the game's line in progress and drops its waiting ones. */
	cancelGame() {
		const games = this.queue.filter((queued) => queued.kind === GAME);
		this.queue = this.queue.filter((queued) => queued.kind !== GAME);
		this.drop(games);

		if (this.current?.kind === GAME) {
			this.stopCurrent();
			this.next();
		}
	}

	held(message) {
		return message.kind === LOOKAHEAD && !message.urgent && this.holdAlerts();
	}

	next() {
		if (this.current) {
			return;
		}

		const index = this.queue.findIndex((queued) => !this.held(queued));

		if (index === -1) {
			return;
		}

		const [message] = this.queue.splice(index, 1);
		const utterance = new this.Utterance(message.text);
		const entry = { text: message.text, kind: message.kind, start: this.now(), end: null, outcome: null };
		utterance.lang = this.voice?.lang ?? this.language;

		if (this.voice) {
			utterance.voice = this.voice;
		}

		this.current = { ...message, utterance, entry };
		this.history.push(entry);
		this.emit({ type: 'start', kind: message.kind, text: message.text, urgent: !!message.urgent });

		const finish = (outcome) => {
			if (this.current?.utterance !== utterance) {
				return;
			}

			clearTimeout(this.current.watchdog);
			const { onDone } = this.current;
			entry.end = this.now();
			entry.outcome = outcome;
			this.current = null;
			this.emit({ type: 'end', kind: message.kind, text: message.text, outcome });
			onDone?.(outcome);
			this.next();
		};

		utterance.onend = () => finish('spoken');
		utterance.onerror = (event) => finish(event?.error ?? 'error');
		// Some browsers drop an utterance without ever firing end or error. About 150 ms a
		// word is slow speech; past that, the queue moves on.
		this.current.watchdog = setTimeout(() => {
			// Silence it first: finish() starts the next message.
			utterance.onend = utterance.onerror = null;
			this.synth.cancel();
			finish('timeout');
		}, 2500 + message.text.split(/\s+/).length * 450);

		try {
			this.synth.speak(utterance);
		} catch (error) {
			finish('error');
		}
	}

	stopCurrent() {
		if (!this.current) {
			return;
		}

		const { utterance, entry, watchdog, onDone, kind, text } = this.current;
		clearTimeout(watchdog);
		entry.end = this.now();
		entry.outcome = 'interrupted';
		this.current = null;
		utterance.onend = utterance.onerror = null;

		try {
			this.synth.cancel();
		} catch (error) {
			// Already silent.
		}

		this.emit({ type: 'end', kind, text, outcome: 'interrupted' });
		onDone?.('interrupted');
	}

	drop(messages) {
		for (const message of messages) {
			message.onDone?.('dropped');
		}
	}

	emit(event) {
		this.speechListeners.forEach((listener) => listener(event));
	}
}
