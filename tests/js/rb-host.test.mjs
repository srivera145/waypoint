/* Road Battle's host on a simulated drive: Salt Lake City to Park City (a real route from the
 * local Valhalla, tests/js/fixtures/slc-park-city.json) with four players, the real engine,
 * voice and simulator, a fake speech engine that takes time to speak, a fake recognizer the
 * "players" talk into, and a fake server with the same round rules as GameService.
 *
 * Everything runs on mocked timers, so a 36-minute drive takes a few seconds.
 */
import { test, describe, beforeEach, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { NavEngine } from '../../public_html/js/nav-engine.js';
import { NavSim } from '../../public_html/js/nav-sim.js';
import { NavVoice } from '../../public_html/js/nav-voice.js';
import { RoadBattleHost, HOST_RULES, secondsToNextPrompt } from '../../public_html/js/rb-host.js';
import { match } from '../../public_html/js/rb-match.js';
import { FakeSynth, FakeUtterance } from './support/fake-speech.mjs';

const ROUTE = JSON.parse(readFileSync(new URL('./fixtures/slc-park-city.json', import.meta.url), 'utf8'));
const PLAYERS = ['Emily', 'Santos', 'Alex', 'Mia'];
const BASE = { easy: 100, medium: 150, hard: 200 };

/** The server, in memory: GameService's round rules, simplified where the host can't tell. */
class FakeServer {
	constructor(names = PLAYERS) {
		this.players = names.map((name, i) => ({ id: i + 1, name, aliases: [], age_group: 'adult', score: 0, streak: 0, best_streak: 0 }));
		this.rounds = [];
		this.calls = [];
		this.status = 'setup';
		this.serial = 0;
		this.hard = new Set();
	}

	state() {
		return { game: { id: 1, status: this.status, round_limit: null, rounds_played: this.played() }, players: this.clonePlayers(), round: null };
	}

	clonePlayers() {
		return this.players.map((player) => ({ ...player }));
	}

	played() {
		return this.rounds.filter((round) => round.outcome === 'correct' || round.outcome === 'no_answer').length;
	}

	question(difficulty) {
		this.serial++;
		const answers = ['Lake Superior', 'Kings Peak', 'Golden Spike', 'Seagull', 'Bonneville', 'Timpanogos'];
		const answer = answers[this.serial % answers.length];
		return { qid: this.serial, question: `Question ${this.serial}: which one is ${answer}, of all the places in Utah?`, answer, accepted_answers: [], fact: `Fact number ${this.serial}.`, difficulty };
	}

	payload(round) {
		return { id: round.id, number: round.number, target_player_id: round.target, intro: round.intro, question: round.q.question, answer: round.q.answer, accepted_answers: [], fact: round.q.fact, difficulty: round.q.difficulty, outcome: round.outcome ?? null };
	}

	async nextRound(progressM) {
		this.calls.push({ call: 'nextRound', progressM });
		this.status = 'active';
		const open = this.rounds.find((round) => !round.outcome);

		if (open) {
			return { ok: true, status: 201, data: { round: this.payload(open) } };
		}

		const last = this.rounds.at(-1);
		let round;

		if (last?.outcome === 'interrupted') {
			round = { ...last, id: this.rounds.length + 1, outcome: null, repeatOf: last.id };
		} else {
			const target = this.players.find((player) => player.streak > 0 && player.streak % 5 === 0) ?? null;
			round = {
				id: this.rounds.length + 1,
				number: this.played() + 1,
				target: target?.id ?? null,
				intro: target ? `${target.name} has five in a row. This one's for ${target.name}, hard question.` : '',
				q: this.question(target ? 'hard' : 'medium'),
			};
		}

		this.rounds.push(round);
		return { ok: true, status: 201, data: { round: this.payload(round), repeat: !!round.repeatOf } };
	}

	async resolve(roundId, { callouts, final }) {
		this.calls.push({ call: 'resolve', roundId, callouts, final });
		const round = this.rounds.find((candidate) => candidate.id === roundId);
		const locked = [];
		let winner = null;

		for (const { player_id: playerId, answer } of callouts) {
			if (locked.includes(playerId) || (round.target && round.target !== playerId)) {
				continue;
			}

			if (match(round.q.answer, [], answer).verdict === 'correct') {
				winner = playerId;
				break;
			}

			locked.push(playerId);
		}

		if (!winner && !final) {
			return { ok: true, status: 200, data: { resolved: false, locked } };
		}

		let points = 0;

		if (winner) {
			const player = this.players.find((candidate) => candidate.id === winner);
			player.streak++;
			player.best_streak = Math.max(player.best_streak, player.streak);
			points = BASE[round.q.difficulty] + Math.min(200, Math.max(0, player.streak - 3) * 50);
			player.score += points;
		}

		this.players.filter((player) => player.id !== winner).forEach((player) => { player.streak = 0; });
		round.outcome = winner ? 'correct' : 'no_answer';
		round.winner = winner;

		return { ok: true, status: 200, data: { resolved: true, outcome: round.outcome, winner_player_id: winner, points, timeout_player_id: null, round: this.payload(round), players: this.clonePlayers(), rounds_played: this.played(), game_over: false } };
	}

	async interrupt(roundId) {
		this.calls.push({ call: 'interrupt', roundId });
		const round = this.rounds.find((candidate) => candidate.id === roundId);
		round.outcome ??= 'interrupted';
		return { ok: true, status: 200, data: this.state() };
	}

	async skip(roundId) {
		this.calls.push({ call: 'skip', roundId });
		this.rounds.find((candidate) => candidate.id === roundId).outcome ??= 'skipped';
		return { ok: true, status: 200, data: this.state() };
	}

	async pause() {
		this.status = 'paused';
		return { ok: true, status: 200, data: this.state() };
	}

	async resume() {
		this.status = 'active';
		return { ok: true, status: 200, data: this.state() };
	}

	async dispute() {
		this.calls.push({ call: 'dispute' });
		const last = [...this.rounds].reverse().find((round) => round.outcome === 'correct');
		const winner = this.players.find((player) => player.id === last.winner);
		winner.score -= 150;
		return { ok: true, status: 200, data: { ok: true, kind: 'flagged', message: `Disputed. ${winner.name}'s 150 points are taken back, and that question is flagged.`, players: this.clonePlayers() } };
	}

	async end() {
		this.status = 'finished';
		const ranked = [...this.players].sort((a, b) => b.score - a.score);
		return { ok: true, status: 200, data: { summary: { winners: [ranked[0]], players: ranked, best_streak: null, facts: [] } } };
	}
}

/** A recognizer the test talks into for the players. */
class FakeListener {
	constructor({ deny = false } = {}) {
		this.available = true;
		this.deny = deny;
		this.on = false;
		this.starts = 0;
	}

	start(onText, onError, onUnclear = null) {
		this.starts++;

		if (this.deny) {
			onError('not-allowed');
			return;
		}

		this.on = true;
		this.onText = onText;
		this.onUnclear = onUnclear;
	}

	/** Speech the recognizer heard but couldn't make out ('no-match'). */
	mumble() {
		if (this.on) {
			this.onUnclear?.();
		}
	}

	stop() {
		this.on = false;
	}

	finish() {
		this.on = false;
		return Promise.resolve();
	}

	say(text, confidence = null) {
		if (this.on) {
			this.onText(text, { confidence });
			return true;
		}

		return false;
	}
}

/** A repeatable random for the simulator's GPS noise. */
function seeded(seed = 7) {
	let state = seed;
	return () => {
		state = (state * 1103515245 + 12345) % 2147483648;
		return state / 2147483648;
	};
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

describe('Road Battle on the drive from Salt Lake City to Park City', () => {
	beforeEach(() => mock.timers.enable({ apis: ['setTimeout', 'setInterval', 'Date'], now: Date.UTC(2026, 10, 20, 17, 0, 0) }));
	afterEach(() => mock.timers.reset());

	for (const mph of [45, 55, 65]) test(`at ${mph} mph: questions wait for turns, give way to guidance and closures, and never overlap it`, async () => {
		const engine = new NavEngine({ route: ROUTE, units: 'imperial', destination: { lat: 40.6461, lng: -111.498, label: 'Park City' } });
		const synth = new FakeSynth();
		const voice = new NavVoice({ storageKey: 'test', synth, Utterance: FakeUtterance, now: () => Date.now() });
		const server = new FakeServer();
		const listener = new FakeListener();
		const prompts = [];
		const injected = [];
		let progress = null;
		let arrived = false;

		engine.on('announce', ({ text, kind }) => {
			prompts.push({ t: Date.now(), text, kind });
			voice.speak(text, kind);
		});
		engine.on('progress', (update) => {
			if (!update.poor) {
				progress = update;
			}
		});
		engine.on('arrived', ({ text }) => {
			arrived = true;
			voice.speak(text, 'now');
		});

		const gate = () => {
			if (!progress) {
				return { ok: false, reason: 'guidance' };
			}

			const seconds = secondsToNextPrompt({
				maneuvers: engine.route.maneuvers,
				currentIndex: engine.maneuverIndex ?? 0,
				alongM: engine.alongM,
				speedMps: engine.speedMps,
				said: (index, kind) => engine.spoken.has(engine.key(index, kind)),
			});

			return seconds >= HOST_RULES.guardS ? { ok: true } : { ok: false, reason: 'maneuver' };
		};

		const host = new RoadBattleHost({ state: server.state(), api: server, voice, listener, gate, progress: () => engine.alongM, listenMs: 12000 });

		// The players: on most rounds Santos is wrong and Emily is right, a few seconds in.
		// Round 3 is cut off by a forced "Rerouting." while it is read. Round 5 by a road
		// closure while it is answered. During round 6 a weather alert comes due and must wait.
		const plan = { forcedRound: 3, closureRound: 5, weatherRound: 6 };
		const done = { forced: false, closure: false, weather: false };
		let weatherHandedAt = null;
		let lastPhase = null;

		host.onChange((snapshot) => {
			if (snapshot.phase === lastPhase) {
				return;
			}

			lastPhase = snapshot.phase;
			const round = host.round;

			if (snapshot.phase === 'reading' && round?.number === plan.forcedRound && !done.forced) {
				done.forced = true;
				setTimeout(() => {
					injected.push({ t: Date.now(), kind: 'forced' });
					voice.speak('Rerouting.', 'now');
				}, 1500);
			}

			if (snapshot.phase === 'listening' && round) {
				if (round.number === plan.closureRound && !done.closure) {
					done.closure = true;
					setTimeout(() => {
						injected.push({ t: Date.now(), kind: 'closure' });
						voice.speak('Road closed ahead in about 8 miles.', 'lookahead', { urgent: true });
					}, 2000);
					return;
				}

				if (round.number === plan.weatherRound && !done.weather) {
					done.weather = true;
					setTimeout(() => {
						// Navigate hands an alert over once no guidance is being said.
						assert.equal(voice.busyWithGuidance, false);
						weatherHandedAt = Date.now();
						voice.speak('Heavy rain in about 40 miles.', 'lookahead');
					}, 1000);
				}

				const answer = round.answer;
				setTimeout(() => listener.say(`Santos lake erie Emily ${answer}`), 3000);
			}
		});

		const sim = new NavSim({ coordinates: engine.route.coordinates, mph, multiplier: 1, onFix: (fix) => engine.update(fix), random: seeded() });
		sim.start();
		host.start();

		for (let elapsed = 0; elapsed < 45 * 60 * 1000 && !arrived; elapsed += 250) {
			mock.timers.tick(250);
			await flush();
		}

		sim.stop();
		host.endGame();

		for (let i = 0; i < 200; i++) {
			mock.timers.tick(250);
			await flush();
		}

		const log = host.log;
		const asks = log.filter((entry) => entry.type === 'ask');
		const resolved = log.filter((entry) => entry.type === 'resolved');
		const interruptions = log.filter((entry) => entry.type === 'interrupted');

		assert.ok(arrived, 'The drive reached Park City.');
		assert.ok(resolved.length >= 8, `Rounds were played (${resolved.length}).`);

		// 1. No question starts with a turn prompt due within 45 seconds.
		const maneuverPrompts = prompts.filter((prompt) => prompt.kind !== 'now' || !/Rerouting/.test(prompt.text));
		for (const ask of asks) {
			const next = maneuverPrompts.find((prompt) => prompt.t >= ask.t);
			if (next) {
				assert.ok(next.t - ask.t >= HOST_RULES.guardS * 1000, `Round asked at ${ask.t} with "${next.text}" ${(next.t - ask.t) / 1000} s later.`);
			}
		}

		// 2. The forced interruption: the round is marked interrupted and asked again, same question.
		const forced = interruptions.find((entry) => entry.reason === 'maneuver' && entry.t >= injected.find((i) => i.kind === 'forced').t);
		assert.ok(forced, 'The forced prompt interrupted round 3.');
		const forcedRound = server.rounds.find((round) => round.id === forced.round);
		assert.equal(forcedRound.outcome, 'interrupted');
		const reasked = server.rounds.find((round) => round.repeatOf === forcedRound.id);
		assert.ok(reasked, 'Asked again.');
		assert.equal(reasked.q.qid, forcedRound.q.qid);
		assert.equal(reasked.number, forcedRound.number);
		assert.equal(reasked.outcome, 'correct', 'And answered the second time.');

		// 3. A road closure within 15 miles interrupts like a turn prompt...
		const closure = interruptions.find((entry) => entry.reason === 'alert');
		assert.ok(closure, 'The closure interrupted round 5.');
		assert.ok(server.rounds.some((round) => round.repeatOf === closure.round), 'Round 5 was asked again.');

		// ...and a weather alert waits for the round to resolve.
		assert.ok(weatherHandedAt !== null, 'The weather alert came due during a round.');
		const weather = synth.spoken.find((entry) => entry.text.startsWith('Heavy rain'));
		const weatherRound = resolved.find((entry) => entry.t >= weatherHandedAt);
		assert.ok(weather.start >= weatherRound.t, 'Not said until the round resolved.');
		assert.ok(!interruptions.some((entry) => entry.t >= weatherHandedAt && entry.t <= weather.start), 'And it interrupted nothing.');
		assert.equal(server.rounds.find((round) => round.id === weatherRound.round).outcome, 'correct');

		// 4. Nothing ever overlapped: one utterance at a time, start to end.
		assert.equal(synth.overlaps, 0);
		const spans = synth.spoken.filter((entry) => entry.end !== null).sort((a, b) => a.start - b.start);
		for (let i = 1; i < spans.length; i++) {
			assert.ok(spans[i].start >= spans[i - 1].end, `"${spans[i].text}" started before "${spans[i - 1].text}" ended.`);
		}

		// 5. The microphone never listened while Waypoint spoke.
		for (const entry of log.filter((item) => item.type === 'listen')) {
			const speaking = synth.spoken.find((span) => span.start < entry.t && (span.end ?? Infinity) > entry.t);
			assert.equal(speaking, undefined, `Listening began at ${entry.t} while "${speaking?.text}" was said.`);
		}

		// 6. A turn prompt is only ever cut off by a more urgent one (a "now"), never by the game.
		const said = [...voice.history].sort((x, y) => x.start - y.start);
		said.forEach((entry, i) => {
			if (entry.outcome === 'interrupted' && entry.kind !== 'game') {
				assert.equal(said[i + 1]?.kind, 'now', `"${entry.text}" was cut off by "${said[i + 1]?.text}".`);
			}
		});

		// The server only ever heard how far along the route the car was.
		for (const call of server.calls.filter((item) => item.call === 'nextRound')) {
			assert.equal(typeof call.progressM, 'number');
		}

		assert.equal(server.status, 'finished');

		const waits = new Set(log.filter((entry) => entry.type === 'wait').map((entry) => entry.reason));
		console.log(`${mph} mph: ${resolved.length} rounds resolved, ${asks.length} asked, ${interruptions.length} interrupted (${interruptions.map((entry) => entry.reason).join(', ')}), ${prompts.length} turn prompts, waited for: ${[...waits].join(', ')}`);
	});
});

describe('the host on its own', () => {
	beforeEach(() => mock.timers.enable({ apis: ['setTimeout', 'setInterval', 'Date'], now: 0 }));
	afterEach(() => mock.timers.reset());

	async function run(ms) {
		for (let elapsed = 0; elapsed < ms; elapsed += 100) {
			mock.timers.tick(100);
			await flush();
		}
	}

	function setup({ deny = false, typedAllowed = () => true, driveCommand = null, listenMs = 12000 } = {}) {
		const synth = new FakeSynth();
		const voice = new NavVoice({ storageKey: 'test', synth, Utterance: FakeUtterance, now: () => Date.now() });
		const server = new FakeServer();
		const listener = new FakeListener({ deny });
		const heard = [];
		const outcomes = [];
		const facts = [];
		const host = new RoadBattleHost({
			state: server.state(), api: server, voice, listener, listenMs, typedAllowed, driveCommand,
			onHeard: (text, note) => heard.push({ text, note }),
			onListenOutcome: (outcome) => outcomes.push(outcome),
			onFact: () => facts.push(Date.now()),
		});

		return { synth, voice, server, listener, host, heard, outcomes, facts };
	}

	const AGAIN = 'Didn\'t catch that, say it again.';

	test('not sure what was heard: "Didn\'t catch that, say it again" once a round, and 5 more seconds', async () => {
		const { host, synth, server, listener, heard, outcomes } = setup();
		host.start();
		await untilListening(host);
		const endsAt = host.windowEndsAt;

		listener.say('Emily something', 0.3);
		await run(100);
		assert.equal(heard.at(-1).note, 'Not sure that was heard right');
		assert.equal(host.message, 'Didn\'t catch that. Say it again.');
		assert.equal(listener.on, false, 'The microphone is off while it speaks.');

		await run(3000);
		assert.equal(synth.spoken.filter((line) => line.text === AGAIN).length, 1);
		assert.equal(host.phase, 'listening');
		assert.equal(listener.on, true);
		const spoken = synth.spoken.find((line) => line.text === AGAIN);
		// The time spent saying it is given back, plus 5 seconds.
		const given = host.windowEndsAt - endsAt - HOST_RULES.extendMs;
		assert.ok(given >= spoken.end - spoken.start && given <= spoken.end - spoken.start + 200, `${given} ms given back for a ${spoken.end - spoken.start} ms line`);

		// Once a round: a second unsure answer counts as heard, with no second "say it again".
		listener.say(`Emily ${host.round.answer}`, 0.4);
		await run(3000);
		assert.equal(synth.spoken.filter((line) => line.text === AGAIN).length, 1);
		assert.equal(server.rounds[0].outcome, 'correct');
		assert.deepEqual(outcomes, ['heard']);
	});

	test('no player\'s name in what was said, or speech it couldn\'t make out, asks again the same way', async () => {
		const { host, synth, listener, heard, outcomes } = setup();
		host.start();
		await untilListening(host);
		const endsAt = host.windowEndsAt;

		listener.say(host.round.answer);
		await run(100);
		assert.equal(heard.at(-1).note, 'No player\'s name heard');
		assert.equal(host.message, 'Say your name first, then the answer.');
		await run(3000);
		assert.equal(synth.spoken.filter((line) => line.text === AGAIN).length, 1);
		assert.ok(host.windowEndsAt >= endsAt + HOST_RULES.extendMs, 'The window is 5 seconds longer.');

		// Mumbling after that is shown, never asked about twice; the window then closes unheard.
		listener.mumble();
		await run(100);
		assert.equal(heard.at(-1).note, 'Couldn\'t make out the words');
		await run(20000);
		assert.equal(synth.spoken.filter((line) => line.text === AGAIN).length, 1);
		assert.deepEqual(outcomes, ['low_confidence']);
	});

	test('everything heard is shown, and a window with nothing heard is counted as not heard', async () => {
		const { host, listener, heard, outcomes, facts } = setup({ listenMs: 8000 });
		host.start();
		await untilListening(host);

		assert.equal(host.windowEndsAt - Date.now(), 8000, 'The listening window is the setting.');
		listener.say('score');
		await run(100);
		assert.deepEqual(heard.at(-1), { text: 'score', note: null });

		await untilListening(host);
		await run(12000);
		assert.deepEqual(outcomes, ['not_heard']);
		// Reading the round's fact counts against the fun facts setting.
		await run(8000);
		assert.ok(facts.length >= 1);
	});

	async function untilListening(host, seconds = 40) {
		for (let i = 0; i < seconds * 10 && host.phase !== 'listening'; i++) {
			await run(100);
		}

		assert.equal(host.phase, 'listening');
	}

	test('the driving view hears its own commands first, and they are never an answer', async () => {
		const heard = [];
		const { host, server, listener } = setup({ driveCommand: (text) => (/for the night/.test(text) ? (heard.push(text), true) : false) });
		host.start();
		await untilListening(host);
		const round = host.round;

		listener.say('find a place to stop for the night');
		await run(500);

		assert.deepEqual(heard, ['find a place to stop for the night']);
		assert.equal(host.phase, 'listening', 'Not taken as an answer.');
		assert.equal(host.round, round);
		assert.ok(host.log.some((entry) => entry.type === 'heard' && entry.command === 'drive'));

		listener.say(`Emily ${round.answer}`);
		await run(2000);
		assert.equal(server.rounds[0].outcome, 'correct');
	});

	test('with speech recognition denied, answers are typed, with a clear message', async () => {
		const { host, server, listener } = setup({ deny: true, typedAllowed: () => false });
		host.start();
		await untilListening(host);

		assert.equal(host.speechMode, 'typed');
		assert.equal(host.speechProblem, 'denied');
		assert.match(host.message, /Microphone access is off for Waypoint, so answers are typed instead/);
		assert.match(host.message, /While moving, a passenger can type them in Passenger mode/);
		assert.equal(host.snapshot().listening.mode, 'answers');
		assert.ok(host.windowEndsAt - Date.now() > 12000, 'Typing gets a longer window.');
		assert.equal(listener.starts, 1);

		host.typed(`Emily ${host.round.answer}`);
		await run(2000);

		assert.equal(server.rounds[0].outcome, 'correct');
		assert.equal(server.players[0].score, 150);
	});

	test('a player with five in a row gets a targeted hard question only they can win', async () => {
		const { host, server, listener } = setup();
		host.start();

		for (let round = 1; round <= 5; round++) {
			await untilListening(host);
			listener.say(`Alex ${host.round.answer}`);
			await run(500);
		}

		await untilListening(host);
		const targeted = host.round;
		assert.equal(targeted.target_player_id, 3);
		assert.equal(targeted.difficulty, 'hard');
		assert.match(host.log.filter((entry) => entry.type === 'ask').at(-1) ? targeted.intro : '', /Alex has five in a row/);

		// Emily shouts first; only Alex counts.
		listener.say(`Emily ${targeted.answer}`);
		await run(500);
		assert.equal(host.phase, 'listening', 'Emily\'s answer didn\'t end the round.');
		listener.say(`Alex ${targeted.answer}`);
		await run(500);

		const round = server.rounds.find((candidate) => candidate.id === targeted.id);
		assert.equal(round.winner, 3);
		assert.equal(server.players.find((player) => player.name === 'Alex').score, 150 * 3 + 200 + 250 + 350, 'The hard question earned 200 + 150.');
		assert.equal(server.players.find((player) => player.name === 'Emily').score, 0);
	});

	test('a failing server is asked again less and less often; out of questions, the game pauses', async () => {
		const { host, server } = setup();
		const asked = [];
		const real = server.nextRound.bind(server);
		let failures = 3;
		server.nextRound = async (progress) => {
			asked.push(Date.now());

			if (failures-- > 0) {
				return { ok: false, status: 503, data: { error: 'Road Battle couldn\'t get a question right now.', reason: 'unavailable' } };
			}

			return real(progress);
		};

		host.start();
		await untilListening(host, 120);
		const gaps = asked.slice(1).map((t, i) => Math.round((t - asked[i]) / 1000));
		assert.deepEqual(gaps.slice(0, 3), [5, 10, 20], 'Backing off: 5 s, 10 s, 20 s.');

		// Next round: today's allowance is spent and nothing is left in the bank.
		server.nextRound = async () => ({ ok: false, status: 503, data: { error: 'Road Battle has written all the questions it can for today. Try again tomorrow.', reason: 'capped' } });
		host.typed(`Emily ${host.round.answer}`);

		for (let i = 0; i < 400 && host.phase !== 'paused'; i++) {
			await run(100);
		}

		assert.equal(host.phase, 'paused');
		assert.match(host.message, /all the questions it can for today/);
	});

	test('ending the game cancels the next-round prefetch, and a late reply is dropped', async () => {
		const { host, server, listener } = setup();
		const real = server.nextRound.bind(server);
		let calls = 0;
		let signal = null;
		let arrive = null;
		server.nextRound = async (progress, options = {}) => {
			calls++;

			if (calls === 1) {
				return real(progress);
			}

			// The prefetch: held until the test lets it arrive.
			signal = options.signal;
			return new Promise((resolve) => {
				arrive = () => resolve(real(progress));
			});
		};

		host.start();
		await untilListening(host);
		listener.say(`Emily ${host.round.answer}`);
		await run(500);
		assert.equal(calls, 2, 'The next round is being fetched while this one is announced.');
		assert.ok(signal && !signal.aborted);

		host.endGame();
		await run(500);
		assert.equal(signal.aborted, true, 'Cancelled.');

		arrive();
		await run(500);
		assert.equal(host.phase, 'finished');
		assert.equal(host.round, null, 'The late round is not used.');
		assert.ok(host.log.some((entry) => entry.type === 'prefetch-discarded'));

		await run(30000);
		assert.equal(calls, 2, 'And nothing is asked for again.');
	});

	test('when the answer can\'t be checked (the server unreachable), the round is asked again, not stuck', async () => {
		const { host, server, listener } = setup();
		const resolve = server.resolve.bind(server);
		let down = true;
		server.resolve = async (...args) => (down ? { ok: false, status: 0, data: { error: 'Waypoint can\'t be reached right now.' } } : resolve(...args));

		host.start();
		await untilListening(host);
		const first = host.round;
		listener.say(`Emily ${first.answer}`);
		await run(2000);

		assert.notEqual(host.phase, 'judging', 'Not stuck waiting for an answer that will never come.');
		assert.equal(server.rounds.find((round) => round.id === first.id).outcome, 'interrupted');

		down = false;
		await untilListening(host);
		assert.equal(host.round.question, first.question, 'The same question, asked again.');
		listener.say(`Emily ${host.round.answer}`);
		await run(1000);
		assert.equal(server.players[0].score, 150);
	});

	test('paused, the microphone listens for 2 minutes, then stops, says so, and Resume is a tap', async () => {
		const { host, server, listener, synth } = setup();
		host.start();
		await untilListening(host);

		listener.say('pause game');
		await run(5000);
		assert.equal(host.phase, 'paused');
		assert.equal(host.snapshot().listening.mode, 'commands');
		assert.ok(listener.on, 'Listening for "resume game".');

		// Still listening just before the 2 minutes are up (counted from the end of "Game paused...").
		await run(110000);
		assert.ok(listener.on);
		assert.equal(host.snapshot().listening.mode, 'commands');

		await run(10000);
		assert.equal(listener.on, false, 'The microphone is off.');
		assert.equal(host.snapshot().listening, null);
		assert.equal(host.phase, 'paused', 'Still paused.');
		assert.equal(server.status, 'paused');
		assert.equal(host.message, "Game paused. Tap Resume when you're ready.");
		await run(4000);
		assert.equal(synth.spoken.at(-1).text, "Game paused. Tap Resume when you're ready.");

		// Nobody is listening for "resume game" any more...
		assert.equal(listener.say('resume game'), false);
		await run(2000);
		assert.equal(host.phase, 'paused');

		// ...but the Resume tap works.
		host.togglePause();
		await untilListening(host);
		assert.equal(server.status, 'active');
	});

	test('the paused listening limit is a setting', async () => {
		const synth = new FakeSynth();
		const voice = new NavVoice({ storageKey: 'test', synth, Utterance: FakeUtterance, now: () => Date.now() });
		const server = new FakeServer();
		const listener = new FakeListener();
		const host = new RoadBattleHost({ state: server.state(), api: server, voice, listener, listenMs: 12000, pausedListenMs: 30000 });
		assert.equal(HOST_RULES.pausedListenMs, 120000, 'Two minutes unless set.');

		host.start();
		await untilListening(host);
		listener.say('pause game');
		await run(5000);
		assert.ok(listener.on);
		await run(31000);
		assert.equal(listener.on, false);
		assert.equal(host.phase, 'paused');
	});

	test('voice commands: score, skip, dispute, pause and resume', async () => {
		const { host, server, listener, synth } = setup();
		host.start();
		await untilListening(host);
		listener.say(`Emily ${host.round.answer}`);
		await untilListening(host);

		listener.say('what is the score');
		await run(4000);
		assert.ok(synth.spoken.some((span) => span.text === 'The score: Emily 150, Santos 0, Alex 0, Mia 0.'));
		assert.equal(host.phase, 'listening', 'Back to listening, with a fresh window.');

		listener.say('skip');
		await run(300);
		assert.equal(server.rounds.at(-1).outcome, 'skipped');

		await untilListening(host);
		listener.say('dispute');
		await run(5000);
		assert.ok(server.calls.some((call) => call.call === 'dispute'));
		assert.match(synth.spoken.at(-1)?.text ?? '', /taken back/);

		listener.say('pause game');
		await run(5000);
		assert.equal(host.phase, 'paused');
		assert.equal(server.status, 'paused');
		assert.equal(host.snapshot().listening.mode, 'commands', 'Still listening, for "resume game".');

		listener.say('resume game');
		await untilListening(host);
		assert.equal(server.status, 'active');
		assert.equal(server.rounds.filter((round) => round.repeatOf).length, 1, 'The round paused mid-answer is asked again.');
	});
});
