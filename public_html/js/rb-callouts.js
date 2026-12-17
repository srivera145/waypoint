/* Road Battle callouts: who said what, from recognized speech. Pure logic, no DOM, no timers,
 * so tests/js drives it directly (node --test).
 *
 * Players answer by calling their name, then the answer: "Emily, Lake Superior!" Speech
 * recognition hands over plain text with no punctuation and often misspells names, so the
 * text is split wherever a player's name (or one of their aliases) appears, matched loosely
 * by sound. Speaking order is the order in the text.
 *
 *   parseCallouts('Santos Lake Michigan Emily Lake Superior', players)
 *     -> callouts [{ playerId: santos, answer: 'lake michigan' }, { playerId: emily, answer: 'lake superior' }]
 *
 * RoundReferee applies a round's rules to callouts as they come: the first correct one wins,
 * a wrong one locks that player out for the round, and in a targeted round only the target
 * can answer. The server applies the same rules again (GameService::referee) and decides.
 */
import { match, levenshtein, CORRECT, WRONG, UNCERTAIN } from './rb-match.js';

/** Plain lowercase words from recognized text. */
export function words(text) {
	return String(text ?? '')
		.toLowerCase()
		.normalize('NFD').replace(/\p{Mn}+/gu, '')
		.replace(/['’]/g, '')
		.replace(/[^a-z0-9]+/g, ' ')
		.split(' ')
		.filter(Boolean);
}

/**
 * A name as it sounds, roughly: "Emilee", "Emily" and "Emilie" all become "emili"; "Sophia"
 * and "Sofia" become "sofia"; "Jaxon" and "Jackson" become "jakson".
 */
export function soundKey(name) {
	let key = words(name).join('');
	key = key.replace(/ph/g, 'f').replace(/ck/g, 'k').replace(/x/g, 'ks').replace(/q/g, 'k').replace(/z/g, 's');
	key = key.replace(/ee|ea|ie|ey|y/g, 'i');
	key = key.replace(/(.)\1+/g, '$1');

	return key.length > 3 ? key.replace(/h$/, '') : key;
}

/** How far apart two keys may be and still be the same name: exact up to 4 letters. */
function nameTolerance(length) {
	if (length <= 4) {
		return 0;
	}

	return length <= 7 ? 1 : 2;
}

/** Each player's names (name and aliases) as word lists with their sound keys. */
export function nameVariants(players) {
	const variants = [];

	for (const player of players) {
		for (const name of [player.name, ...(player.aliases ?? [])]) {
			const parts = words(name);

			if (parts.length > 0 && parts.length <= 3) {
				variants.push({ playerId: player.id, size: parts.length, key: soundKey(parts.join(' ')) });
			}
		}
	}

	return variants;
}

/** The player whose name starts at words[i], and how many words it takes, or null. */
function nameAt(list, i, variants) {
	let best = null;

	for (const variant of variants) {
		if (i + variant.size > list.length) {
			continue;
		}

		const key = soundKey(list.slice(i, i + variant.size).join(' '));
		const distance = key === variant.key ? 0 : levenshtein(key, variant.key);

		if (distance > nameTolerance(variant.key.length)) {
			continue;
		}

		// Longer names first ("Mary Ann" over "Mary"), then the closer match.
		if (best === null || variant.size > best.size || (variant.size === best.size && distance < best.distance)) {
			best = { playerId: variant.playerId, size: variant.size, distance };
		}
	}

	return best;
}

/**
 * Splits recognized text into callouts.
 *
 * @param {string} text
 * @param {Array<{id: number, name: string, aliases?: string[]}>} players
 * @param {object} [options]
 * @param {?number} [options.carry] a player who said their name at the very end of the last
 *   piece of text, with no answer yet: text here before any name is theirs
 * @returns {{callouts: Array<{playerId: number, answer: string}>, dangling: ?number, needName: boolean}}
 *   dangling: a name said last with nothing after it (pass it back as carry);
 *   needName: text with no name in a game of two or more, which counts for nobody
 */
export function parseCallouts(text, players, { carry = null } = {}) {
	const list = words(text);
	const variants = nameVariants(players);
	const marks = [];

	for (let i = 0; i < list.length;) {
		const found = nameAt(list, i, variants);

		if (found) {
			marks.push({ playerId: found.playerId, start: i, end: i + found.size });
			i += found.size;
		} else {
			i++;
		}
	}

	const callouts = [];
	const leading = list.slice(0, marks.length > 0 ? marks[0].start : list.length).join(' ');

	if (marks.length === 0) {
		if (leading === '') {
			return { callouts, dangling: carry, needName: false };
		}

		if (carry !== null) {
			return { callouts: [{ playerId: carry, answer: leading }], dangling: null, needName: false };
		}

		if (players.length === 1) {
			return { callouts: [{ playerId: players[0].id, answer: leading }], dangling: null, needName: false };
		}

		return { callouts, dangling: null, needName: true };
	}

	if (leading !== '' && carry !== null) {
		callouts.push({ playerId: carry, answer: leading });
	}

	let dangling = null;

	marks.forEach((mark, index) => {
		const next = marks[index + 1];
		const answer = list.slice(mark.end, next ? next.start : list.length).join(' ');

		if (answer !== '') {
			callouts.push({ playerId: mark.playerId, answer });
		} else if (!next) {
			dangling = mark.playerId;
		}
	});

	return { callouts, dangling, needName: false };
}

/** Voice commands any player can say. Each phrase is matched as whole words. */
export const COMMANDS = {
	pause: ['pause game', 'pause the game', 'pause road battle'],
	resume: ['resume game', 'resume the game', 'resume', 'unpause', 'continue game', 'keep playing'],
	repeat: ['repeat', 'repeat that', 'repeat the question', 'say that again', 'say it again'],
	skip: ['skip', 'skip it', 'skip question', 'skip this one', 'next question', 'pass'],
	score: ['score', 'scores', 'whats the score', 'what is the score', 'the score'],
	end: ['end game', 'end the game', 'stop game', 'stop the game', 'quit game', 'game over'],
	dispute: ['dispute', 'dispute that', 'i dispute', 'challenge', 'thats wrong waypoint'],
	// Not the game's: the driving view speaks the next three Look Ahead items (navigate.js).
	ahead: ['whats ahead', 'what is ahead', 'whats up ahead', 'what is up ahead', 'whats coming up', 'what is coming up', 'whats coming', 'look ahead'],
};

/**
 * The command in an utterance, or null. The command must be most of what was said (at most
 * two other words, such as a name), so "Emily, skip" is a command but an answer that happens
 * to contain "pass" among other words is not.
 */
export function detectCommand(text) {
	const list = words(text);
	let best = null;

	for (const [command, phrases] of Object.entries(COMMANDS)) {
		for (const phrase of phrases) {
			const parts = phrase.split(' ');

			for (let i = 0; i + parts.length <= list.length; i++) {
				if (parts.every((part, j) => list[i + j] === part) && list.length - parts.length <= 2) {
					if (best === null || parts.length > best.size) {
						best = { command, size: parts.length };
					}
				}
			}
		}
	}

	return best?.command ?? null;
}

/**
 * One round's rules, applied to callouts in the order they were spoken.
 *
 * Decisions: 'correct' (the winner, or a likely one when an earlier answer awaits the server),
 * 'wrong' (locked out), 'uncertain' (the server asks a judge; the player is held until then),
 * 'locked' (already answered this round), 'not_target' (a targeted round: only the target
 * counts), 'late' (after the round was won).
 */
export class RoundReferee {
	constructor({ answer, accepted = [], targetId = null, matcher = match }) {
		this.answer = answer;
		this.accepted = accepted;
		this.targetId = targetId;
		this.matcher = matcher;
		this.locked = new Set();
		this.winner = null;
		this.pending = [];
		/** Every callout that counted, in order, with its decision: what the server is sent. */
		this.callouts = [];
	}

	consider(callouts) {
		return callouts.map((callout) => this.decide(callout));
	}

	decide({ playerId, answer }) {
		if (this.winner !== null) {
			return { playerId, answer, decision: 'late' };
		}

		if (this.targetId !== null && playerId !== this.targetId) {
			return { playerId, answer, decision: 'not_target' };
		}

		if (this.locked.has(playerId)) {
			return { playerId, answer, decision: 'locked' };
		}

		const { verdict } = this.matcher(this.answer, this.accepted, answer);
		this.callouts.push({ player_id: playerId, answer });
		this.locked.add(playerId);

		if (verdict === CORRECT) {
			// An earlier answer still with the judge would win over this one if it is right.
			if (this.pending.length === 0) {
				this.winner = playerId;
			}

			return { playerId, answer, decision: 'correct' };
		}

		if (verdict === UNCERTAIN) {
			this.pending.push(playerId);
			return { playerId, answer, decision: 'uncertain' };
		}

		return { playerId, answer, decision: WRONG };
	}

	/** True when the server should decide now: a winner, or an answer for the judge. */
	get needsServer() {
		return this.winner !== null || this.pending.length > 0;
	}

	/** After the server judged the pending answers wrong, the round goes on without them. */
	clearPending() {
		this.pending = [];
	}

	/** Players still able to answer. */
	open(players) {
		return players.filter((player) => !this.locked.has(player.id) && (this.targetId === null || player.id === this.targetId));
	}
}
