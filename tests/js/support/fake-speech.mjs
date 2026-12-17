/* A fake SpeechSynthesis for tests: each utterance "plays" 300 ms a word on the (mocked) clock,
 * and any utterance started while another plays is counted as an overlap. */

/** A speech engine that "speaks" 300 ms a word on the mocked clock, one utterance at a time. */
export class FakeSynth {
	constructor() {
		this.current = null;
		this.timer = null;
		this.spoken = [];
		this.overlaps = 0;
	}

	getVoices() {
		return [];
	}

	addEventListener() {}

	speak(utterance) {
		if (utterance.text.trim() === '') {
			return;
		}

		if (this.current) {
			this.overlaps++;
		}

		this.current = { text: utterance.text, start: Date.now(), end: null };
		this.spoken.push(this.current);
		const entry = this.current;
		this.timer = setTimeout(() => {
			entry.end = Date.now();
			this.current = null;
			utterance.onend?.();
		}, utterance.text.split(/\s+/).length * 300);
	}

	cancel() {
		clearTimeout(this.timer);

		if (this.current) {
			this.current.end = Date.now();
			this.current.cancelled = true;
			this.current = null;
		}
	}
}

export class FakeUtterance {
	constructor(text) {
		this.text = text;
	}
}
