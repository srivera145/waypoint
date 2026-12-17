/* Road Battle on screen, shared by the standalone game (/battle/{id}) and the driving view:
 * the scoreboard, the listening indicator, the question in small text, and messages. What
 * happens is decided by rb-host.js; this file only draws its snapshot.
 */

const WAITING = {
	maneuver: 'Next question after the turn',
	alert: 'Next question after the alert',
	guidance: 'Waiting for directions to finish',
	muted: 'Unmute to keep playing',
};

export class BattlePanel {
	/**
	 * @param {object} [options]
	 * @param {() => boolean} [options.canResume] whether Resume may be tapped now: the driving
	 *   view allows it only when stopped or in Passenger mode (saying "resume game" always works)
	 */
	constructor(root, { onPause = null, onTyped = null, canResume = () => true } = {}) {
		this.canResume = canResume;
		this.root = root;
		const $ = (selector) => root.querySelector(selector);
		this.el = {
			round: $('[data-rb-round]'),
			listening: $('[data-rb-listening]'),
			listeningText: $('[data-rb-listening-text]'),
			timer: $('[data-rb-timer]'),
			scores: $('[data-rb-scores]'),
			question: $('[data-rb-question]'),
			message: $('[data-rb-message]'),
			typed: $('[data-rb-typed]'),
			typedInput: $('[data-rb-typed-input]'),
			pause: $('[data-rb-pause]'),
			pauseLabel: $('[data-rb-pause-label]'),
			pauseIcon: $('[data-rb-pause-icon]'),
		};
		this.snapshot = null;
		this.clock = setInterval(() => this.renderTimer(), 250);

		this.el.pause?.addEventListener('click', () => {
			if (this.snapshot?.phase === 'paused' && !this.canResume()) {
				return;
			}

			onPause?.();
		});
		this.el.typed?.addEventListener('submit', (event) => {
			event.preventDefault();
			const text = this.el.typedInput.value.trim();

			if (text) {
				onTyped?.(text);
				this.el.typedInput.value = '';
			}
		});
	}

	render(snapshot) {
		this.snapshot = snapshot;
		const { phase, round, players, listening } = snapshot;
		this.root.dataset.phase = phase;
		this.el.round.textContent = this.roundText(snapshot);

		this.el.listening.hidden = !listening;
		this.el.listening.dataset.mode = listening?.mode ?? '';
		this.el.listeningText.textContent = listening?.mode === 'commands' ? 'Listening for commands' : 'Listening';
		this.renderTimer();

		this.renderScores(snapshot);

		this.el.question.hidden = !round;
		this.el.question.textContent = round ? round.question : '';

		const message = snapshot.message || (snapshot.waitReason && phase === 'waiting' ? WAITING[snapshot.waitReason] ?? '' : '');
		this.el.message.hidden = message === '';
		this.el.message.textContent = message;

		if (this.el.pause) {
			const paused = phase === 'paused';
			this.el.pause.setAttribute('aria-pressed', paused ? 'true' : 'false');
			this.el.pauseLabel.textContent = paused ? 'Resume' : 'Pause';
			this.el.pauseIcon?.setAttribute('href', paused ? '#rb-play' : '#rb-pause');
			this.el.pause.disabled = phase === 'finished' || phase === 'idle' || (paused && !this.canResume());
		}
	}

	roundText({ phase, round, roundsPlayed, roundLimit, lastResult }) {
		if (phase === 'finished') {
			return 'Game over';
		}

		if (phase === 'paused') {
			return 'Paused';
		}

		const number = round?.number ?? (phase === 'announcing' ? lastResult?.round?.number : roundsPlayed + 1);
		return roundLimit ? `Round ${number} of ${roundLimit}` : `Round ${number}`;
	}

	renderScores({ players, round, locked, lastResult, phase }) {
		const lockedSet = new Set(locked);
		const winnerId = phase === 'announcing' || phase === 'between' ? lastResult?.winner_player_id : null;
		const leader = Math.max(...players.map((player) => player.score));

		this.el.scores.replaceChildren(...players.map((player) => {
			const row = document.createElement('li');
			row.className = 'rb-score';
			row.dataset.playerId = player.id;

			if (player.id === winnerId) {
				row.dataset.state = 'winner';
			} else if (round?.target_player_id === player.id) {
				row.dataset.state = 'target';
			} else if (round && (lockedSet.has(player.id) || (round.target_player_id && round.target_player_id !== player.id))) {
				row.dataset.state = 'out';
			}

			if (player.score === leader && leader > 0) {
				row.dataset.leader = '';
			}

			const name = Object.assign(document.createElement('span'), { className: 'rb-score-name truncate', textContent: player.name });
			const points = Object.assign(document.createElement('span'), { className: 'rb-score-points nums', textContent: player.score.toLocaleString() });
			row.append(name, points);

			if (player.streak >= 2) {
				row.append(Object.assign(document.createElement('span'), { className: 'badge badge-warn rb-streak nums', textContent: `🔥 ${player.streak}` }));
			}

			return row;
		}));
	}

	renderTimer() {
		const listening = this.snapshot?.listening;

		if (!listening?.endsAt || listening.mode !== 'answers') {
			this.el.timer.textContent = '';
			return;
		}

		this.el.timer.textContent = `${Math.max(0, Math.ceil((listening.endsAt - Date.now()) / 1000))} s`;
	}

	showTyped(visible, help = null) {
		this.el.typed.hidden = !visible;

		if (help) {
			this.root.querySelector('[data-rb-typed-help]').textContent = help;
		}
	}
}

/** The end of the game, in $container: winner, scores, best streak, facts. */
export function renderSummary(container, summary) {
	const make = (tag, className, text) => Object.assign(document.createElement(tag), { className, textContent: text ?? '' });
	const winners = summary?.winners ?? [];
	const title = winners.length === 0 ? 'No winner this time' : `${winners.map((player) => player.name).join(' and ')} ${winners.length > 1 ? 'tie!' : 'wins!'}`;
	const parts = [make('h2', 'h4', `🏆 ${title}`)];

	const list = make('ol', 'list');
	(summary?.players ?? []).forEach((player, index) => {
		const row = make('li', 'list-row');
		const main = make('div', 'list-main');
		main.append(make('span', 'list-title', `${index + 1}. ${player.name}`));

		if (player.best_streak > 1) {
			main.append(make('span', 'list-sub', `Best streak: ${player.best_streak} in a row`));
		}

		row.append(main, make('span', 'list-trail fw-semi nums', player.score.toLocaleString()));
		list.append(row);
	});
	parts.push(list);

	if ((summary?.facts ?? []).length > 0) {
		parts.push(make('h3', 'h6', 'Things you learned'));
		const facts = make('ul', 'list');

		for (const fact of summary.facts) {
			const row = make('li', 'list-row');
			const main = make('div', 'list-main');
			main.append(make('span', 'list-title', fact.answer), make('span', 'list-sub', fact.fact));
			row.append(main);
			facts.append(row);
		}

		parts.push(facts, make('p', 'text-sm text-muted', 'Written by AI, so worth double-checking.'));
	}

	container.replaceChildren(...parts);
}
