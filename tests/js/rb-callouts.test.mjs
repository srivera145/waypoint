/* Who said what: splitting recognized speech into callouts, fuzzy names, and a round's rules. */
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { parseCallouts, detectCommand, soundKey, RoundReferee } from '../../public_html/js/rb-callouts.js';

const players = [
	{ id: 1, name: 'Emily', aliases: ['Em'] },
	{ id: 2, name: 'Santos', aliases: ['Dad'] },
	{ id: 3, name: 'Alex', aliases: [] },
	{ id: 4, name: 'Mary Ann', aliases: [] },
];

describe('parseCallouts', () => {
	test('"Santos Lake Michigan Emily Lake Superior" is two callouts, in speaking order', () => {
		const { callouts } = parseCallouts('Santos Lake Michigan Emily Lake Superior', players);
		assert.deepEqual(callouts, [
			{ playerId: 2, answer: 'lake michigan' },
			{ playerId: 1, answer: 'lake superior' },
		]);
	});

	test('a misheard name ("Emilee") is matched to Emily by sound', () => {
		assert.deepEqual(parseCallouts('Emilee lake superior', players).callouts, [{ playerId: 1, answer: 'lake superior' }]);
		assert.deepEqual(parseCallouts('emilie, superior!', players).callouts, [{ playerId: 1, answer: 'superior' }]);
		assert.equal(soundKey('Emilee'), soundKey('Emily'));
	});

	test('aliases and two-word names count', () => {
		assert.deepEqual(parseCallouts('dad 16 mary ann sixteen', players).callouts, [
			{ playerId: 2, answer: '16' },
			{ playerId: 4, answer: 'sixteen' },
		]);
	});

	test('short names match exactly only, so answers are not mistaken for names', () => {
		assert.deepEqual(parseCallouts('Alex Ohio', players).callouts, [{ playerId: 3, answer: 'ohio' }]);
		assert.equal(parseCallouts('Elm Street', [{ id: 9, name: 'Em', aliases: [] }, ...players.slice(1)]).needName, true);
	});

	test('no name with one player is credited to them', () => {
		assert.deepEqual(parseCallouts('lake superior', [players[0]]).callouts, [{ playerId: 1, answer: 'lake superior' }]);
	});

	test('no name with two or more players is ignored, with a request for a name', () => {
		const parsed = parseCallouts('lake superior', players);
		assert.deepEqual(parsed.callouts, []);
		assert.equal(parsed.needName, true);
	});

	test('a name said last with nothing after it carries over to the next piece of speech', () => {
		const first = parseCallouts('Emily', players);
		assert.equal(first.dangling, 1);
		assert.deepEqual(parseCallouts('lake superior', players, { carry: first.dangling }).callouts, [{ playerId: 1, answer: 'lake superior' }]);
	});
});

describe('detectCommand', () => {
	test('every command, said alone or after a name', () => {
		assert.equal(detectCommand('pause game'), 'pause');
		assert.equal(detectCommand('resume game'), 'resume');
		assert.equal(detectCommand('repeat'), 'repeat');
		assert.equal(detectCommand('Emily skip'), 'skip');
		assert.equal(detectCommand("what's the score"), 'score');
		assert.equal(detectCommand('end game'), 'end');
		assert.equal(detectCommand('dispute'), 'dispute');
	});

	test('a command word inside a longer answer is not a command', () => {
		assert.equal(detectCommand('Santos the salt flats are a pass through the desert'), null);
		assert.equal(detectCommand('Emily lake superior'), null);
	});
});

describe('RoundReferee', () => {
	const referee = () => new RoundReferee({ answer: 'Lake Superior', accepted: [] });

	test('the first correct callout wins', () => {
		const round = referee();
		const decisions = round.consider([
			{ playerId: 2, answer: 'lake michigan' },
			{ playerId: 1, answer: 'lake superior' },
			{ playerId: 3, answer: 'superior' },
		]);
		assert.deepEqual(decisions.map((d) => d.decision), ['wrong', 'correct', 'late']);
		assert.equal(round.winner, 1);
	});

	test('a wrong callout locks the player out for the round', () => {
		const round = referee();
		round.consider([{ playerId: 2, answer: 'lake erie' }]);
		assert.deepEqual(round.consider([{ playerId: 2, answer: 'lake superior' }]).map((d) => d.decision), ['locked']);
		assert.equal(round.winner, null);
		assert.deepEqual(round.open(players).map((player) => player.id), [1, 3, 4]);
		assert.deepEqual(round.callouts, [{ player_id: 2, answer: 'lake erie' }], 'Only callouts that counted go to the server.');
	});

	test('in a targeted round only the target can answer, and win', () => {
		const round = new RoundReferee({ answer: 'Kings Peak', targetId: 3 });
		const decisions = round.consider([{ playerId: 1, answer: 'kings peak' }, { playerId: 3, answer: 'kings peak' }]);
		assert.deepEqual(decisions.map((d) => d.decision), ['not_target', 'correct']);
		assert.equal(round.winner, 3);
	});

	test('an uncertain answer waits for the server, and a later right answer does not jump it', () => {
		const round = new RoundReferee({ answer: 'Abraham Lincoln' });
		const decisions = round.consider([{ playerId: 2, answer: 'abe lincoln' }, { playerId: 1, answer: 'lincoln' }]);
		assert.deepEqual(decisions.map((d) => d.decision), ['uncertain', 'correct']);
		assert.equal(round.winner, null, 'Santos spoke first: the server decides.');
		assert.equal(round.needsServer, true);
	});
});
