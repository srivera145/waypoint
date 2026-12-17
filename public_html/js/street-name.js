/* Street names shortened for the driving banner the way US signs and maps write them:
 * "South Broadway Street" -> "S Broadway St", "Mountain Road Northwest" -> "Mountain Rd NW",
 * "I 25 North" -> "I-25 N". Only for what's shown: the voice still reads the full instruction.
 *
 * A word is shortened only where something else is left to name the street: "North Street"
 * keeps "North", and a street type is shortened only at the end (before a closing direction),
 * so "Avenue of the Stars" stays as it is. */

const DIRECTIONS = {
	North: 'N', South: 'S', East: 'E', West: 'W',
	Northeast: 'NE', Northwest: 'NW', Southeast: 'SE', Southwest: 'SW',
};

const STREET_TYPES = {
	Street: 'St', Avenue: 'Ave', Boulevard: 'Blvd', Road: 'Rd', Drive: 'Dr', Lane: 'Ln',
	Court: 'Ct', Place: 'Pl', Parkway: 'Pkwy', Highway: 'Hwy', Freeway: 'Fwy',
	Expressway: 'Expy', Circle: 'Cir', Terrace: 'Ter', Trail: 'Trl', Square: 'Sq',
	Turnpike: 'Tpke', Center: 'Ctr', Crossing: 'Xing',
};

const SHORT_DIRECTIONS = new Set(Object.values(DIRECTIONS));

export function shortStreetName(name) {
	if (typeof name !== 'string' || name.trim() === '') {
		return name;
	}

	const words = name.trim().split(/\s+/);
	const last = words.length - 1;

	if (words.length > 1 && DIRECTIONS[words[last]]) {
		words[last] = DIRECTIONS[words[last]];
	}

	if (words.length > 2 && DIRECTIONS[words[0]]) {
		words[0] = DIRECTIONS[words[0]];
	}

	const typeAt = words.length > 2 && SHORT_DIRECTIONS.has(words[last]) ? last - 1 : last;

	if (typeAt > 0 && STREET_TYPES[words[typeAt]]) {
		words[typeAt] = STREET_TYPES[words[typeAt]];
	}

	return words.join(' ')
		.replace(/^Interstate (\d+)\b/, 'I-$1')
		.replace(/^(I|US|SR) (\d+)\b/, '$1-$2');
}
