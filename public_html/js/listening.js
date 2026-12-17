/* Listening, shared by Road Battle and Ask:
 *   - what was heard, shown large on screen for a few seconds, with why it didn't count when it
 *     didn't, so passengers can see what the phone understood;
 *   - how each listen went (heard, low_confidence, not_heard), counted here and sent to the
 *     server every couple of minutes (speech_outcomes). Never the words, never audio.
 */

export const HEARD_SHOW_MS = 3500;
export const OUTCOME_FLUSH_MS = 2 * 60 * 1000;
export const OUTCOMES = ['heard', 'low_confidence', 'not_heard'];

/** Counts of listen outcomes, taken and sent in batches. send(counts, { keepalive }) → Promise<boolean>. */
export class OutcomeCounter {
	constructor({ send = async () => true, now = () => Date.now(), everyMs = OUTCOME_FLUSH_MS } = {}) {
		this.send = send;
		this.now = now;
		this.everyMs = everyMs;
		this.counts = new Map();
		this.lastSentAt = now();
		this.sending = false;
	}

	add(context, outcome) {
		if (!['game', 'ask'].includes(context) || !OUTCOMES.includes(outcome)) {
			return;
		}

		const key = `${context}|${outcome}`;
		this.counts.set(key, (this.counts.get(key) ?? 0) + 1);
	}

	/** [{context, outcome, count}], emptied. */
	take() {
		const counts = [...this.counts.entries()].map(([key, count]) => {
			const [context, outcome] = key.split('|');
			return { context, outcome, count };
		});
		this.counts.clear();
		return counts;
	}

	get pending() {
		return this.counts.size > 0;
	}

	due(at = this.now()) {
		return this.pending && !this.sending && at - this.lastSentAt >= this.everyMs;
	}

	/** Sends what has been counted; put back if it didn't go. */
	async flush({ keepalive = false } = {}) {
		if (!this.pending || this.sending) {
			return false;
		}

		const counts = this.take();
		this.sending = true;
		this.lastSentAt = this.now();
		let sent = false;

		try {
			sent = await this.send(counts, { keepalive });
		} catch (error) {
			sent = false;
		}

		this.sending = false;

		if (!sent) {
			counts.forEach(({ context, outcome, count }) => {
				const key = `${context}|${outcome}`;
				this.counts.set(key, (this.counts.get(key) ?? 0) + count);
			});
		}

		return sent;
	}
}

/** The sender for an OutcomeCounter: POST /api/speech/outcomes with the platform and microphone. */
export function outcomeSender(csrfToken, { platform, microphone }) {
	return async (counts, { keepalive = false } = {}) => {
		try {
			const response = await fetch('/api/speech/outcomes', {
				method: 'POST',
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
				body: JSON.stringify({ platform, microphone: microphone(), counts }),
				credentials: 'same-origin',
				keepalive,
			});

			return response.ok;
		} catch (error) {
			return false;
		}
	};
}

/**
 * The "heard" caption: an element holding [data-heard-text] and [data-heard-note], shown for
 * showMs after each show(text, note).
 */
export function heardCaption(element, { timers = globalThis, showMs = HEARD_SHOW_MS } = {}) {
	if (!element) {
		return { show() {}, hide() {} };
	}

	const text = element.querySelector('[data-heard-text]');
	const note = element.querySelector('[data-heard-note]');
	let timer = null;

	const hide = () => {
		timers.clearTimeout(timer);
		element.hidden = true;
	};

	return {
		show(heard, why = null) {
			text.textContent = heard === '…' ? '…' : `“${String(heard).trim()}”`;
			note.textContent = why ?? '';
			note.hidden = !why;
			element.hidden = false;
			timers.clearTimeout(timer);
			timer = timers.setTimeout(hide, showMs);
		},
		hide,
	};
}
