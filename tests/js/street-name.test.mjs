import { test } from 'node:test';
import assert from 'node:assert/strict';
import { shortStreetName } from '../../public_html/js/street-name.js';

test('street types and directions are shortened the way signs write them', () => {
	assert.equal(shortStreetName('South Broadway Street'), 'S Broadway St');
	assert.equal(shortStreetName('Mountain Road Northwest'), 'Mountain Rd NW');
	assert.equal(shortStreetName('Rio Grande Boulevard Northwest'), 'Rio Grande Blvd NW');
	assert.equal(shortStreetName('East Central Avenue'), 'E Central Ave');
	assert.equal(shortStreetName('Main Street North'), 'Main St N');
});

test('route numbers read like their shields', () => {
	assert.equal(shortStreetName('I 25 North'), 'I-25 N');
	assert.equal(shortStreetName('I 40 East'), 'I-40 E');
	assert.equal(shortStreetName('US 287'), 'US-287');
	assert.equal(shortStreetName('Interstate 10'), 'I-10');
});

test('a word that is the name itself is kept', () => {
	assert.equal(shortStreetName('North Street'), 'North St');
	assert.equal(shortStreetName('West End'), 'West End');
	assert.equal(shortStreetName('Avenue of the Stars'), 'Avenue of the Stars');
	assert.equal(shortStreetName('Broadway'), 'Broadway');
	assert.equal(shortStreetName('North'), 'North');
	assert.equal(shortStreetName('Highway 64'), 'Highway 64');
});

test('anything that is not a name passes through', () => {
	assert.equal(shortStreetName(''), '');
	assert.equal(shortStreetName(undefined), undefined);
	assert.equal(shortStreetName('  Old Town Road  '), 'Old Town Rd');
});
