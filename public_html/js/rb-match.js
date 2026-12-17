/* Road Battle's answer matcher, in the browser: the same algorithm as
 * src/App/Services/Trivia/AnswerMatcher.php, line for line, so the instant feedback a player
 * gets agrees with what the server decides. tests/fixtures/answer-matcher.json holds the cases
 * both test suites check. Pure logic: no DOM.
 *
 * Verdicts: 'correct' (certain), 'uncertain' (close: the server asks a judge), 'wrong'.
 */

export const CORRECT = 'correct';
export const UNCERTAIN = 'uncertain';
export const WRONG = 'wrong';

const ARTICLES = new Set(['the', 'a', 'an']);

/** Said before an answer without being part of it: dropped from the front only. */
const FILLER = new Set(['um', 'uh', 'er', 'erm', 'hmm', 'oh', 'maybe', 'i', 'think', 'it', 'is', 'guess', 'answer', 'my', 'say', 'like', 'okay', 'ok', 'so', 'well', 'was', 'were', 'its']);

/** Said around an answer to stand by it ("Silver, yes"): no more than filler. */
const AFFIRM = new Set(['yes', 'yeah', 'yep', 'sure', 'definitely', 'probably']);

/** Words a player may leave off a place name. */
const GENERIC = new Set([
	'lake', 'lakes', 'mount', 'mt', 'mountain', 'mountains', 'river', 'reservoir', 'canyon',
	'peak', 'national', 'park', 'monument', 'state', 'county', 'city', 'island', 'bay',
	'valley', 'desert', 'forest', 'falls', 'arch', 'of', 'and',
]);

/** First words of names whose last word alone is not the name ("York" is not New York). */
const PREFIXES = new Set([
	'new', 'san', 'santa', 'los', 'las', 'el', 'la', 'st', 'fort', 'port', 'north', 'south',
	'east', 'west', 'great', 'salt', 'little', 'big', 'upper', 'lower', 'old', 'mount', 'lake',
]);

const ONES = { zero: 0, oh: 0, one: 1, two: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9 };
const TEENS = { ten: 10, eleven: 11, twelve: 12, thirteen: 13, fourteen: 14, fifteen: 15, sixteen: 16, seventeen: 17, eighteen: 18, nineteen: 19 };
const TENS = { twenty: 20, thirty: 30, forty: 40, fifty: 50, sixty: 60, seventy: 70, eighty: 80, ninety: 90 };
const SCALES = { hundred: 100, thousand: 1000, million: 1000000, billion: 1000000000 };
const ORDINALS = {
	first: 1, second: 2, third: 3, fourth: 4, fifth: 5, sixth: 6, seventh: 7, eighth: 8, ninth: 9,
	tenth: 10, eleventh: 11, twelfth: 12, thirteenth: 13, fourteenth: 14, fifteenth: 15,
	sixteenth: 16, seventeenth: 17, eighteenth: 18, nineteenth: 19, twentieth: 20,
	thirtieth: 30, fortieth: 40, fiftieth: 50,
};

const has = (table, word) => Object.prototype.hasOwnProperty.call(table, word);
const isDigits = (word) => /^\d+$/.test(word);

/**
 * @param {string} answer
 * @param {string[]} accepted
 * @param {string} heard
 * @returns {{verdict: string, matched: ?string, distance: ?number}}
 */
export function match(answer, accepted, heard) {
	const said = dropFiller(tokens(heard));

	if (said.length === 0) {
		return { verdict: WRONG, matched: null, distance: null };
	}

	let best = { verdict: WRONG, matched: null, distance: null };
	const rank = { [WRONG]: 0, [UNCERTAIN]: 1, [CORRECT]: 2 };

	for (const candidate of [answer, ...(accepted ?? [])]) {
		const words = tokens(String(candidate ?? ''));

		if (words.length === 0) {
			continue;
		}

		const [verdict, distance] = compare(words, said);

		if (rank[verdict] > rank[best.verdict]
			|| (verdict === best.verdict && distance !== null && (best.distance === null || distance < best.distance))) {
			best = { verdict, matched: String(candidate), distance };
		}

		if (verdict === CORRECT) {
			break;
		}
	}

	return best;
}

/** Lowercase words, with accents, punctuation and articles gone and numbers as digits. */
export function tokens(text) {
	let value = String(text ?? '').toLowerCase();
	value = value.normalize('NFD').replace(/\p{Mn}+/gu, '');
	value = value.replaceAll('&', ' and ');
	value = value.replace(/(?<=\d),(?=\d{3}\b)/g, '');
	value = value.replace(/['’]/g, '');
	value = value.replace(/(\d+)(st|nd|rd|th)\b/g, '$1');
	value = value.replace(/[^a-z0-9]+/g, ' ');
	const words = value.split(' ').filter((word) => word !== '' && !ARTICLES.has(word));

	return numbers(words);
}

function isNumberWord(word) {
	return has(ONES, word) || has(TEENS, word) || has(TENS, word) || has(SCALES, word) || has(ORDINALS, word);
}

/** Runs of number words as digits: "twenty four" = 24, "nineteen eighty four" = 1984. */
export function numbers(words) {
	const out = [];
	const count = words.length;

	for (let i = 0; i < count; i++) {
		if (!isNumberWord(words[i]) || words[i] === 'oh') {
			out.push(words[i]);
			continue;
		}

		const run = [];

		while (i < count && (isNumberWord(words[i]) || (words[i] === 'and' && run.length > 0 && i + 1 < count && isNumberWord(words[i + 1])))) {
			if (words[i] !== 'and') {
				run.push(words[i]);
			}

			i++;
		}

		i--;
		out.push(...runValue(run));
	}

	return out;
}

function runValue(run) {
	const hasScale = run.some((word) => has(SCALES, word));

	if (!hasScale) {
		const groups = [];
		let i = 0;

		while (i < run.length) {
			const word = run[i];

			if (has(ORDINALS, word)) {
				groups.push(ORDINALS[word]);
				i++;
			} else if (has(TENS, word)) {
				let value = TENS[word];
				const next = run[i + 1];

				if (next !== undefined && has(ONES, next) && next !== 'zero' && next !== 'oh') {
					value += ONES[next];
					i++;
				} else if (next !== undefined && has(ORDINALS, next) && ORDINALS[next] < 10) {
					value += ORDINALS[next];
					i++;
				}

				groups.push(value);
				i++;
			} else if (has(TEENS, word)) {
				groups.push(TEENS[word]);
				i++;
			} else if (word === 'oh' && run[i + 1] !== undefined && has(ONES, run[i + 1])) {
				groups.push(ONES[run[i + 1]]);
				i += 2;
			} else {
				groups.push(has(ONES, word) ? ONES[word] : 0);
				i++;
			}
		}

		// A year: "nineteen eighty four", "twenty twenty four", "eighteen oh five".
		if (groups.length === 2 && groups[0] >= 10 && groups[0] <= 99) {
			return [String(groups[0] * 100 + groups[1])];
		}

		return groups.map(String);
	}

	let total = 0;
	let current = 0;

	for (const word of run) {
		if (has(SCALES, word)) {
			const scale = SCALES[word];

			if (scale === 100) {
				current = Math.max(1, current) * 100;
			} else {
				total += Math.max(1, current) * scale;
				current = 0;
			}
		} else {
			current += ONES[word] ?? TEENS[word] ?? TENS[word] ?? ORDINALS[word] ?? 0;
		}
	}

	return [String(total + current)];
}

function compare(answer, said) {
	const answerCore = core(answer);
	const saidCore = core(said);

	if (same(answer, said)) {
		return [CORRECT, 0];
	}

	// The same once "lake", "city" and the like are dropped. But a place word the answer
	// doesn't have makes it another place: "Salt Lake County" is not Salt Lake City.
	if (same(answerCore, saidCore)) {
		return [said.filter((word) => GENERIC.has(word)).every((word) => answer.includes(word)) ? CORRECT : UNCERTAIN, 0];
	}

	// Numbers are right or wrong, never close.
	if (numerals(answer).length > 0 || numerals(said).length > 0) {
		if (!same(numerals(answer), numerals(said))) {
			return [WRONG, null];
		}

		if (allNumeric(answerCore)) {
			return [CORRECT, 0];
		}
	}

	// A surname: "Lincoln" for Abraham Lincoln (but never "York" for New York).
	if (answer.length >= 2 && said.length === 1 && !PREFIXES.has(answer[0])
		&& said[0].length >= 4 && said[0] === answer[answer.length - 1]) {
		return [CORRECT, 0];
	}

	// Said inside other words: "Lake Superior, I think" is right; "salt lick" (for Salt
	// Lake City) or "Uinta Wasatch" (two answers) is for the judge. Only filler around the
	// answer keeps it certain.
	const at = indexOf(saidCore, answerCore);

	if (at !== null) {
		const extra = [...saidCore.slice(0, at), ...saidCore.slice(at + answerCore.length)];
		return [extra.every((word) => FILLER.has(word) || AFFIRM.has(word)) ? CORRECT : UNCERTAIN, 0];
	}

	const target = answerCore.join(' ');
	const distance = Math.min(levenshtein(target, saidCore.join(' ')), levenshtein(answer.join(' '), said.join(' ')));
	const limit = threshold(target.length);

	if (distance <= limit) {
		return [CORRECT, distance];
	}

	// Part of the name ("Brigham" for Brigham Young, "York" for New York): a judge decides.
	if (saidCore.every((word) => answerCore.includes(word))) {
		return [UNCERTAIN, distance];
	}

	// The same last word of a longer name ("Abe Lincoln" for Abraham Lincoln).
	if (answerCore.length >= 2 && saidCore.length >= 2 && saidCore[saidCore.length - 1] === answerCore[answerCore.length - 1]) {
		return [UNCERTAIN, distance];
	}

	// A little past the threshold: one more edit, or two for a long answer.
	if (target.length > 3 && distance <= limit + Math.max(1, Math.floor(target.length / 8))) {
		return [UNCERTAIN, distance];
	}

	return [WRONG, distance];
}

/** Edits allowed for an answer this many letters long: none up to 3, then about one in four. */
export function threshold(length) {
	if (length <= 3) {
		return 0;
	}

	if (length <= 5) {
		return 1;
	}

	if (length <= 8) {
		return 2;
	}

	return Math.max(3, Math.floor(length / 4));
}

/** Plain edit distance: insert, delete or substitute one character, each costing one. */
export function levenshtein(a, b) {
	if (a === b) {
		return 0;
	}

	let previous = Array.from({ length: b.length + 1 }, (_, j) => j);

	for (let i = 1; i <= a.length; i++) {
		const row = [i];

		for (let j = 1; j <= b.length; j++) {
			row[j] = Math.min(previous[j] + 1, row[j - 1] + 1, previous[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
		}

		previous = row;
	}

	return previous[b.length];
}

function core(words) {
	const kept = words.filter((word) => !GENERIC.has(word));
	return kept.length === 0 ? words : kept;
}

function dropFiller(words) {
	const out = [...words];

	// "i 80" is the interstate, not "I" followed by an answer.
	while (out.length > 1 && FILLER.has(out[0]) && !isDigits(out[1])) {
		out.shift();
	}

	return out;
}

function numerals(words) {
	return words.filter(isDigits);
}

function allNumeric(words) {
	return words.length > 0 && words.every(isDigits);
}

function same(a, b) {
	return a.length === b.length && a.every((word, i) => word === b[i]);
}

function indexOf(haystack, needle) {
	for (let i = 0; i + needle.length <= haystack.length; i++) {
		if (needle.every((word, j) => haystack[i + j] === word)) {
			return i;
		}
	}

	return null;
}
