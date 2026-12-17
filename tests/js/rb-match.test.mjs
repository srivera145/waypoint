/* The browser's answer matcher against tests/fixtures/answer-matcher.json, the same cases
 * tests/Unit/AnswerMatcherTest.php runs the PHP matcher against: both must agree on each. */
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { match, tokens, threshold } from '../../public_html/js/rb-match.js';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/answer-matcher.json', import.meta.url), 'utf8'));

describe('the shared fixture', () => {
	for (const { answer, accepted, heard, verdict } of fixture.cases) {
		test(`${answer} / "${heard}" is ${verdict}`, () => {
			assert.equal(match(answer, accepted, heard).verdict, verdict);
		});
	}
});

describe('the required cases', () => {
	test('"superior" = "Lake Superior"', () => assert.equal(match('Lake Superior', [], 'superior').verdict, 'correct'));
	test('"16" = "sixteen"', () => assert.equal(match('16', [], 'sixteen').verdict, 'correct'));
	test('"Lincoln" = "Abraham Lincoln"', () => assert.equal(match('Abraham Lincoln', [], 'Lincoln').verdict, 'correct'));
	test('"Lake Erie" is not "Lake Superior"', () => assert.equal(match('Lake Superior', [], 'Lake Erie').verdict, 'wrong'));
});

test('normalizing matches the PHP side', () => {
	assert.deepEqual(tokens('The Great Salt Lake!'), ['great', 'salt', 'lake']);
	assert.deepEqual(tokens('nineteen eighty-four'), ['1984']);
	assert.deepEqual(tokens('two thousand and twenty four'), ['2024']);
	assert.deepEqual(tokens('eighteen oh five'), ['1805']);
	assert.deepEqual(tokens('16th'), ['16']);
	assert.deepEqual(tokens('1,000'), ['1000']);
	assert.deepEqual(tokens('Crème Brûlée'), ['creme', 'brulee']);
	assert.deepEqual([3, 5, 8, 12, 20].map(threshold), [0, 1, 2, 3, 5]);
});
