/* public_html/js/native-bridge.js with fake app plugins: the Waypoint Android app's GPS, voice,
 * recognizer, keep-awake and permission steps standing in for the browser's, and a plain browser
 * left exactly as it was. */
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import {
	EXPLAINED_KEY, NativeFixSource, NativeSynth, NativeUtterance, createKeepAwake, detectShell, locationAllowed, locationStep,
	nativeListening, nativeMicrophone, nativePosition, nativeRecognition, nativeShell, prepareNativeDrive, recognitionError, toFix,
} from '../../public_html/js/native-bridge.js';
import { NavEngine, destinationPoint } from '../../public_html/js/nav-engine.js';
import { NavVoice } from '../../public_html/js/nav-voice.js';
import { SpeechListener } from '../../public_html/js/rb-host.js';

/** Lets pending promise callbacks (the fake plugins' answers) run. */
const settle = () => new Promise((resolve) => setImmediate(resolve));

/** BackgroundGeolocation: addWatcher answers with an id, as Capacitor's nativeCallback does. */
class FakeGeo {
	constructor() {
		this.watchers = new Map();
		this.added = [];
		this.removed = [];
		this.serial = 0;
		this.pending = null;
	}

	addWatcher(options, callback) {
		const id = `watcher-${++this.serial}`;
		this.added.push({ id, options });
		this.watchers.set(id, callback);

		if (this.hold) {
			return new Promise((resolve) => {
				this.pending = () => resolve(id);
			});
		}

		return id;
	}

	removeWatcher({ id }) {
		this.removed.push(id);
		this.watchers.delete(id);
		return Promise.resolve();
	}

	/** What the plugin delivers for every watcher still added (a removed one hears nothing). */
	deliver(location, error) {
		for (const callback of this.watchers.values()) {
			callback(location ?? null, error);
		}
	}

	/** Even a callback the plugin calls after removal (a late broadcast) must be ignored. */
	deliverLate(id, location) {
		this.lateCallbacks?.get(id)?.(location, undefined);
	}
}

/** WaypointShell: speech one utterance at a time (a new one cuts the last off, like Android's
 * QUEUE_FLUSH), permission states that tests set, and a record of every call. */
class FakeShell {
	constructor({ location = { location: 'prompt', precise: false, servicesEnabled: true }, notifications = 'prompt' } = {}) {
		this.calls = [];
		this.spoken = [];
		this.current = null;
		this.overlaps = 0;
		this.location = location;
		this.notifications = notifications;
		this.afterLocationRequest = { location: 'granted', precise: true, servicesEnabled: true };
		this.afterNotificationRequest = 'granted';
		this.afterSettings = null;
	}

	record(name, options) {
		this.calls.push([name, options]);
	}

	called(name) {
		return this.calls.filter(([call]) => call === name).map(([, options]) => options);
	}

	setDriving(options) {
		this.record('setDriving', options);
		return Promise.resolve({ driving: options.active });
	}

	speak(options) {
		this.record('speak', options);

		if (this.current) {
			this.overlaps++;
			this.current.resolve({ outcome: 'interrupted' });
		}

		return new Promise((resolve) => {
			this.current = { text: options.text, resolve };
			this.spoken.push(options.text);
		});
	}

	/** The utterance being said ends the way the phone says it did. */
	finish(outcome = 'spoken') {
		const current = this.current;
		this.current = null;
		current?.resolve({ outcome });
	}

	stopSpeaking() {
		this.record('stopSpeaking');
		const current = this.current;
		this.current = null;
		current?.resolve({ outcome: 'interrupted' });
		return Promise.resolve();
	}

	speechStatus() {
		return Promise.resolve({ available: true });
	}

	locationStatus() {
		this.record('locationStatus');
		return Promise.resolve({ ...this.location });
	}

	requestLocation() {
		this.record('requestLocation');
		this.location = { ...this.afterLocationRequest };
		return Promise.resolve({ ...this.location });
	}

	notificationStatus() {
		return Promise.resolve({ notifications: this.notifications });
	}

	requestNotifications() {
		this.record('requestNotifications');
		this.notifications = this.afterNotificationRequest;
		return Promise.resolve({ notifications: this.notifications });
	}

	openSettings(options) {
		this.record('openSettings', options);
		if (this.afterSettings) {
			this.location = { ...this.afterSettings };
		}
		return Promise.resolve();
	}

	onDeviceSpeech(options) {
		this.record('onDeviceSpeech', options);
		return Promise.resolve({ installed: true });
	}
}

/** SpeechRecognition (@capgo/capacitor-speech-recognition): start() settles when the test says. */
class FakeRecognizer {
	constructor({ permission = 'prompt', afterRequest = 'granted' } = {}) {
		this.starts = [];
		this.stops = 0;
		this.forceStops = 0;
		this.permission = permission;
		this.afterRequest = afterRequest;
		this.requests = 0;
	}

	start(options) {
		return new Promise((resolve, reject) => {
			this.starts.push({ options, resolve, reject });
		});
	}

	get last() {
		return this.starts[this.starts.length - 1];
	}

	stop() {
		this.stops++;
		return Promise.resolve();
	}

	forceStop() {
		this.forceStops++;
		return Promise.resolve();
	}

	checkPermissions() {
		return Promise.resolve({ speechRecognition: this.permission });
	}

	requestPermissions() {
		this.requests++;
		this.permission = this.afterRequest;
		return Promise.resolve({ speechRecognition: this.permission });
	}
}

class FakeKeepAwake {
	constructor() {
		this.calls = [];
	}

	keepAwake() {
		this.calls.push('keepAwake');
		return Promise.resolve();
	}

	allowSleep() {
		this.calls.push('allowSleep');
		return Promise.resolve();
	}
}

function fakeApp(options = {}) {
	return {
		platform: 'android',
		shell: new FakeShell(options),
		geo: new FakeGeo(),
		recognition: new FakeRecognizer(options.recognizer),
		keepAwake: new FakeKeepAwake(),
	};
}

/** What Capacitor puts on a page in the app. */
function appWindow(app) {
	return {
		Capacitor: {
			isNativePlatform: () => true,
			getPlatform: () => 'android',
			Plugins: { WaypointShell: app.shell, BackgroundGeolocation: app.geo, SpeechRecognition: app.recognition, KeepAwake: app.keepAwake },
		},
	};
}

/** A straight 2 km road east from Salt Lake City, a point every 50 m, with a turn at its end. */
function straightRoute() {
	const start = [-111.891, 40.7608];
	const coordinates = [start];

	for (let i = 1; i <= 40; i++) {
		coordinates.push(destinationPoint(start, 90, i * 50));
	}

	return {
		coordinates,
		distance_m: 2000,
		duration_s: 120,
		maneuvers: [
			{ type: 'start', instruction: 'Drive east on 400 South.', verbal_alert: null, verbal_pre: 'Drive east on 400 South.', verbal_post: 'Continue for 1 mile.', street_names: ['400 South'], length_m: 2000, time_s: 120, begin_shape_index: 0, end_shape_index: 40 },
			{ type: 'destination', instruction: 'You have arrived at your destination.', verbal_alert: 'You will arrive at your destination.', verbal_pre: 'You have arrived at your destination.', verbal_post: null, street_names: [], length_m: 0, time_s: 0, begin_shape_index: 40, end_shape_index: 40 },
		],
	};
}

/** The plugin's location for the point $metres east of the route's start, at $t seconds. */
function locationAt(route, metres, t) {
	const [lng, lat] = destinationPoint(route.coordinates[0], 90, metres);
	return { latitude: lat, longitude: lng, accuracy: 5, altitude: 1300, altitudeAccuracy: null, simulated: false, speed: 20, bearing: 90, time: 1_700_000_000_000 + t * 1000 };
}

describe('finding the app', () => {
	test('a plain browser has no app: every page keeps its browser code', () => {
		assert.equal(detectShell({}), null);
		assert.equal(detectShell(undefined), null);
		assert.equal(nativeShell(), null, 'Node, like a browser, has no window.Capacitor.');
	});

	test('Capacitor on the web, or an app without Waypoint\'s plugins, is not the app', () => {
		const app = fakeApp();
		const web = appWindow(app);
		web.Capacitor.isNativePlatform = () => false;
		assert.equal(detectShell(web), null);

		const bare = appWindow(app);
		delete bare.Capacitor.Plugins.WaypointShell;
		assert.equal(detectShell(bare), null);
	});

	test('in the app, its plugins are found by name', () => {
		const app = fakeApp();
		const found = detectShell(appWindow(app));

		assert.equal(found.platform, 'android');
		assert.equal(found.shell, app.shell);
		assert.equal(found.geo, app.geo);
		assert.equal(found.recognition, app.recognition);
		assert.equal(found.keepAwake, app.keepAwake);
	});
});

describe('position fixes from the app', () => {
	test('the watcher shows the navigating notification, never asks for permission itself, and tells the app a drive is on', async () => {
		const app = fakeApp();
		const source = new NativeFixSource(app, { title: 'Waypoint is navigating', text: 'To Park City. Tap to return to your directions.' });

		await source.start(() => {});

		assert.deepEqual(app.geo.added[0].options, {
			backgroundTitle: 'Waypoint is navigating',
			backgroundMessage: 'To Park City. Tap to return to your directions.',
			requestPermissions: false,
			stale: false,
			distanceFilter: 0,
		});
		assert.deepEqual(app.shell.called('setDriving'), [{ active: true, watcher: 'watcher-1' }]);
	});

	test('the app\'s fixes drive nav-engine exactly as the browser\'s did', async () => {
		const app = fakeApp();
		const route = straightRoute();
		const engine = new NavEngine({ route, units: 'imperial' });
		const progress = [];
		engine.on('progress', (event) => progress.push(event));
		const source = new NativeFixSource(app);

		await source.start((fix) => engine.update(fix));
		app.geo.deliver(locationAt(route, 100, 0));
		app.geo.deliver(locationAt(route, 300, 10));
		app.geo.deliver(locationAt(route, 500, 20));

		assert.equal(progress.length, 3);
		assert.ok(Math.abs(progress[2].alongM - 500) < 5, `500 m along, got ${progress[2].alongM}`);
		assert.equal(engine.isOffRoute, false);
	});

	test('a location becomes a fix: bearing is the heading, missing values are null', () => {
		assert.deepEqual(
			toFix({ latitude: 40.7, longitude: -111.8, accuracy: 4.5, speed: 26.8, bearing: 92.5, time: 1234 }),
			{ lat: 40.7, lng: -111.8, accuracy: 4.5, heading: 92.5, speed: 26.8, timestamp: 1234 },
		);
		assert.deepEqual(
			toFix({ latitude: 40.7, longitude: -111.8, accuracy: null, speed: null, bearing: null, time: 99 }),
			{ lat: 40.7, lng: -111.8, accuracy: null, heading: null, speed: null, timestamp: 99 },
		);
	});

	test('stop removes the watcher and ends the drive in the app at once; nothing after it counts', async () => {
		const app = fakeApp();
		const fixes = [];
		const source = new NativeFixSource(app);
		await source.start((fix) => fixes.push(fix));
		const callback = app.geo.watchers.get('watcher-1');

		source.stop();
		callback(locationAt(straightRoute(), 100, 0));

		assert.deepEqual(app.geo.removed, ['watcher-1']);
		assert.deepEqual(app.shell.called('setDriving').at(-1), { active: false });
		assert.equal(fixes.length, 0, 'A late location after End is dropped.');
	});

	test('stopped before the watcher was even added: it is removed as soon as it exists', async () => {
		const app = fakeApp();
		app.geo.hold = true;
		const source = new NativeFixSource(app);
		const starting = source.start(() => {});

		source.stop();
		app.geo.pending();
		await starting;

		assert.deepEqual(app.geo.removed, ['watcher-1']);
		assert.equal(app.shell.called('setDriving').some((options) => options.active), false, 'The app never thinks a drive is on.');
	});

	test('refusals reach the page as what is off', async () => {
		const app = fakeApp();
		const problems = [];
		await new NativeFixSource(app).start(() => {}, (reason) => problems.push(reason));

		app.geo.deliver(null, { code: 'NOT_AUTHORIZED', message: 'Permission denied.' });
		app.geo.deliver(null, { code: 'NOT_AUTHORIZED', message: 'Location services disabled.' });
		app.geo.deliver(null, { message: 'Service not running.' });

		assert.deepEqual(problems, ['denied', 'services-off', 'unavailable']);
	});
});

describe('guidance spoken by the app, with nav-voice\'s own queue', () => {
	function appVoice(language = 'en-US') {
		const app = fakeApp();
		const voice = new NavVoice({ storageKey: 'native-test', language, synth: new NativeSynth(app), Utterance: NativeUtterance });
		return { app, voice };
	}

	test('a "now" instruction cuts the game off, and the app never says two things at once', async () => {
		const { app, voice } = appVoice();
		const outcomes = [];
		voice.speak('Round one. Which lake is the largest?', 'game', { onDone: (outcome) => outcomes.push(['game', outcome]) });
		voice.speak('Turn right now onto 400 South.', 'now', { onDone: (outcome) => outcomes.push(['now', outcome]) });
		await settle();

		assert.deepEqual(app.shell.spoken, ['Round one. Which lake is the largest?', 'Turn right now onto 400 South.']);
		assert.equal(app.shell.overlaps, 0, 'Cancelled first, then the next line.');
		assert.deepEqual(outcomes, [['game', 'interrupted']]);

		app.shell.finish('spoken');
		await settle();
		assert.deepEqual(outcomes, [['game', 'interrupted'], ['now', 'spoken']]);
	});

	test('maneuver prompts, then Look Ahead alerts, then the game: the same order as in a browser', async () => {
		const { app, voice } = appVoice();
		voice.speak('Continue for 5 miles.', 'post');
		voice.speak('Heavy rain ahead in 20 miles.', 'lookahead');
		voice.speak('In half a mile, turn left.', 'alert');
		// After the prompt: a game line waiting when a prompt arrives is dropped, by design.
		voice.speak('The game asks: who founded Salt Lake City?', 'game');

		for (let i = 0; i < 4; i++) {
			await settle();
			app.shell.finish('spoken');
		}
		await settle();

		assert.deepEqual(app.shell.spoken, [
			'Continue for 5 miles.',
			'In half a mile, turn left.',
			'Heavy rain ahead in 20 miles.',
			'The game asks: who founded Salt Lake City?',
		]);
		assert.equal(voice.busy, false);
	});

	test('a Look Ahead alert cut off by a "now" is said again afterwards', async () => {
		const { app, voice } = appVoice();
		voice.speak('Road closed ahead on Interstate 80.', 'lookahead', { urgent: true });
		await settle();
		voice.speak('Turn right now.', 'now');
		await settle();
		app.shell.finish('spoken');
		await settle();
		app.shell.finish('spoken');
		await settle();

		assert.deepEqual(app.shell.spoken, ['Road closed ahead on Interstate 80.', 'Turn right now.', 'Road closed ahead on Interstate 80.']);
	});

	test('unlocking at Go needs no speech in the app; each line goes in the route\'s language', async () => {
		const { app, voice } = appVoice('en-GB');
		voice.unlock();
		await settle();
		assert.equal(app.shell.spoken.length, 0, 'The silent unlock utterance never reaches the phone.');

		voice.speak('In 400 metres, turn left.', 'alert');
		await settle();
		assert.equal(app.shell.called('speak')[0].lang, 'en-GB');
	});

	test('the phone\'s outcome is the queue\'s outcome', async () => {
		const { app, voice } = appVoice();
		const outcomes = [];
		voice.speak('One.', 'post', { onDone: (outcome) => outcomes.push(outcome) });
		voice.speak('Two.', 'post', { onDone: (outcome) => outcomes.push(outcome) });
		await settle();
		app.shell.finish('error');
		await settle();
		app.shell.finish('spoken');
		await settle();

		assert.deepEqual(outcomes, ['error', 'spoken']);
	});

	test('muting stops the app speaking at once', async () => {
		const { app, voice } = appVoice();
		voice.speak('Continue for 5 miles.', 'post');
		await settle();
		voice.setMuted(true);
		await settle();

		assert.equal(app.shell.called('stopSpeaking').length, 1);
		assert.equal(app.shell.current, null);
	});
});

describe('Road Battle answers heard by the app', () => {
	test('each answer reaches the game; the listener starts the next session while it listens', async () => {
		const app = fakeApp();
		const heard = [];
		const listener = new SpeechListener({ Recognition: nativeRecognition(app, { onDevice: () => true }), lang: 'en-US' });

		listener.start((text) => heard.push(text), () => assert.fail('No error expected.'));
		assert.deepEqual(app.recognition.last.options, { language: 'en-US', maxResults: 1, partialResults: false, popup: false, useOnDeviceRecognition: true });

		app.recognition.last.resolve({ matches: ['Lake Superior', 'lake superior'] });
		await settle();

		assert.deepEqual(heard, ['Lake Superior']);
		assert.equal(app.recognition.starts.length, 2, 'Listening again for the next answer.');
		listener.stop();
	});

	test('silence just listens again; only a real problem stops listening', async () => {
		const app = fakeApp();
		const errors = [];
		const listener = new SpeechListener({ Recognition: nativeRecognition(app) });
		listener.start(() => {}, (code) => errors.push(code));

		app.recognition.last.reject(new Error('No match'));
		await settle();
		assert.equal(app.recognition.starts.length, 2);
		assert.deepEqual(errors, []);

		app.recognition.last.reject(new Error('Missing permission'));
		await settle();
		assert.deepEqual(errors, ['not-allowed']);
		assert.equal(app.recognition.starts.length, 2, 'Not started again after a refusal.');
	});

	test('without the language installed for on-device recognition, it isn\'t asked for', () => {
		const app = fakeApp();
		const listener = new SpeechListener({ Recognition: nativeRecognition(app, { onDevice: () => false }) });
		listener.start(() => {}, () => {});

		assert.equal('useOnDeviceRecognition' in app.recognition.last.options, false);
		listener.stop();
	});

	test('finishing lets a sentence being said come through; stopping drops it', async () => {
		const app = fakeApp();
		const heard = [];
		const listener = new SpeechListener({ Recognition: nativeRecognition(app) });
		listener.start((text) => heard.push(text), () => {});

		const finishing = listener.finish(2000, { setTimeout, clearTimeout });
		assert.equal(app.recognition.stops, 1);
		app.recognition.last.resolve({ matches: ['Kings Peak'] });
		await finishing;
		assert.deepEqual(heard, ['Kings Peak']);

		listener.start((text) => heard.push(text), () => {});
		listener.stop();
		assert.equal(app.recognition.forceStops, 1);
		app.recognition.last.resolve({ matches: ['Too late'] });
		await settle();
		assert.deepEqual(heard, ['Kings Peak'], 'Nothing after stop.');
	});

	test('the recognizer\'s errors as Web Speech codes', () => {
		// Speech heard but not matched to words: the game may ask again.
		assert.equal(recognitionError(new Error('No match')), 'no-match');
		assert.equal(recognitionError(new Error('No speech input')), 'no-speech');
		assert.equal(recognitionError(new Error('Recognition stopped before final results were produced.')), 'aborted');
		assert.equal(recognitionError(new Error('RecognitionService busy')), 'aborted');
		assert.equal(recognitionError(new Error('Missing permission')), 'not-allowed');
		assert.equal(recognitionError(new Error('Insufficient permissions')), 'not-allowed');
		assert.equal(recognitionError(new Error('Network error')), 'network');
		assert.equal(recognitionError(new Error('Audio recording error')), 'audio-capture');
		assert.equal(recognitionError(new Error('On-device recognition is not available for language: en-US')), 'language-not-supported');
		assert.equal(recognitionError(new Error('Something else')), 'error');
	});

	test('the microphone is asked for only when asked to, and a permanent refusal says so', async () => {
		const app = fakeApp({ recognizer: { permission: 'prompt', afterRequest: 'prompt-with-rationale' } });

		assert.equal(await nativeMicrophone(app), 'prompt');
		assert.equal(app.recognition.requests, 0, 'Checking never shows the prompt.');
		assert.equal(await nativeMicrophone(app, { request: true }), 'denied');

		app.recognition.afterRequest = 'denied';
		assert.equal(await nativeMicrophone(app, { request: true }), 'blocked');
		assert.equal(await nativeMicrophone(app, { request: true }), 'blocked');
		assert.equal(app.recognition.requests, 2, 'Android won\'t ask again, so neither does Waypoint.');

		app.recognition.permission = 'granted';
		assert.equal(await nativeMicrophone(app), 'granted');
	});
});

describe('keeping the screen on', () => {
	test('in the app, the app\'s flag', async () => {
		const app = fakeApp();
		const awake = createKeepAwake(app, { wakeLock: { request: () => assert.fail('No Wake Lock in the app.') } });

		assert.equal(awake.supported, true);
		assert.equal(awake.native, true);
		await awake.acquire();
		await awake.release();
		assert.deepEqual(app.keepAwake.calls, ['keepAwake', 'allowSleep']);
	});

	test('in a browser, the Wake Lock API, as before', async () => {
		const requests = [];
		let released = 0;
		const nav = { wakeLock: { request: async (type) => { requests.push(type); return { release: async () => { released++; } }; } } };
		const awake = createKeepAwake(null, nav);

		assert.equal(awake.supported, true);
		assert.equal(awake.native, false);
		await awake.acquire();
		await awake.release();
		await awake.release();
		assert.deepEqual(requests, ['screen']);
		assert.equal(released, 1);
	});

	test('with neither, the page knows to show its tip', () => {
		assert.equal(createKeepAwake(null, {}).supported, false);
	});
});

describe('a plain browser', () => {
	test('nothing native is plugged in: browser voice, recognition and location stay as they were', () => {
		const native = detectShell({});
		const voice = new NavVoice({ storageKey: 'browser', ...(native ? { synth: new NativeSynth(native), Utterance: NativeUtterance } : {}) });
		const listener = new SpeechListener({ lang: 'en-US', ...(native?.recognition ? { Recognition: nativeRecognition(native) } : {}) });

		assert.equal(native, null);
		assert.equal(voice.synth, null, 'Node has no speechSynthesis: the browser default, not the app\'s.');
		assert.equal(listener.Recognition, null, 'The browser\'s own recognition (none in Node).');
		assert.equal(createKeepAwake(native, { wakeLock: {} }).native, false);
	});
});

describe('permissions before a drive in the app', () => {
	class FakeStorage {
		constructor() {
			this.items = new Map();
		}

		getItem(key) {
			return this.items.get(key) ?? null;
		}

		setItem(key, value) {
			this.items.set(key, String(value));
		}
	}

	function fakeUi({ explain = true, problems = [] } = {}) {
		const ui = {
			steps: [],
			explain: async () => {
				ui.steps.push('explain');
				return explain;
			},
			problem: async (step) => {
				ui.steps.push(step);
				return problems.shift() ?? 'cancel';
			},
			returned: async () => {
				ui.steps.push('returned');
			},
			notificationsOff: () => {
				ui.steps.push('notifications-off');
			},
		};
		return ui;
	}

	test('the next step for each answer Android can give', () => {
		assert.equal(locationStep({ location: 'prompt', servicesEnabled: true }), 'explain');
		assert.equal(locationStep({ location: 'prompt', servicesEnabled: true }, { explained: true }), 'explain');
		assert.equal(locationStep({ location: 'prompt-with-rationale', servicesEnabled: true }), 'explain');
		assert.equal(locationStep({ location: 'prompt-with-rationale', servicesEnabled: true }, { explained: true }), 'ask-again');
		assert.equal(locationStep({ location: 'denied', servicesEnabled: true }, { explained: true }), 'blocked');
		assert.equal(locationStep({ location: 'granted', precise: false, servicesEnabled: true }, { explained: true }), 'approximate');
		assert.equal(locationStep({ location: 'granted', precise: true, servicesEnabled: false }, { explained: true }), 'services-off');
		assert.equal(locationStep({ location: 'granted', precise: true, servicesEnabled: true }), 'explain', 'The first drive explains even when already allowed.');
		assert.equal(locationStep({ location: 'granted', precise: true, servicesEnabled: true }, { explained: true }), 'ready');
	});

	test('first drive: the explanation, then Android\'s location prompt, then notifications', async () => {
		const app = fakeApp();
		const ui = fakeUi();
		const storage = new FakeStorage();

		assert.equal(await prepareNativeDrive(app, ui, storage), true);
		assert.deepEqual(ui.steps, ['explain']);
		assert.equal(app.shell.called('requestLocation').length, 1, 'Asked after the explanation, not before.');
		assert.ok(app.shell.calls.findIndex(([name]) => name === 'requestLocation') < app.shell.calls.findIndex(([name]) => name === 'requestNotifications'));
		assert.equal(storage.getItem(EXPLAINED_KEY), '1');
	});

	test('the next drive, with everything allowed, goes straight on', async () => {
		const app = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: true }, notifications: 'granted' });
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');
		const ui = fakeUi();

		assert.equal(await prepareNativeDrive(app, ui, storage), true);
		assert.deepEqual(ui.steps, []);
		assert.equal(app.shell.called('requestLocation').length, 0);
		assert.equal(app.shell.called('requestNotifications').length, 0);
	});

	test('"Not now" goes back to the pre-drive card without asking Android', async () => {
		const app = fakeApp();
		const ui = fakeUi({ explain: false });

		assert.equal(await prepareNativeDrive(app, ui, new FakeStorage()), false);
		assert.equal(app.shell.called('requestLocation').length, 0);
	});

	test('refused once: "Allow location" asks again', async () => {
		const app = fakeApp({ location: { location: 'prompt-with-rationale', servicesEnabled: true } });
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');
		const ui = fakeUi({ problems: ['retry'] });

		assert.equal(await prepareNativeDrive(app, ui, storage), true);
		assert.deepEqual(ui.steps, ['ask-again']);
		assert.equal(app.shell.called('requestLocation').length, 1);
	});

	test('refused for good: Settings, and back again, carries on by itself', async () => {
		const app = fakeApp({ location: { location: 'denied', servicesEnabled: true }, notifications: 'granted' });
		app.shell.afterSettings = { location: 'granted', precise: true, servicesEnabled: true };
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');
		const ui = fakeUi({ problems: ['settings'] });

		assert.equal(await prepareNativeDrive(app, ui, storage), true);
		assert.deepEqual(ui.steps, ['blocked', 'returned']);
		assert.deepEqual(app.shell.called('openSettings'), [{ kind: 'app' }]);
	});

	test('approximate only: "Allow precise" asks for the switch', async () => {
		const app = fakeApp({ location: { location: 'granted', precise: false, servicesEnabled: true }, notifications: 'granted' });
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');
		const ui = fakeUi({ problems: ['retry'] });

		assert.equal(await prepareNativeDrive(app, ui, storage), true);
		assert.deepEqual(ui.steps, ['approximate']);
	});

	test('the phone\'s location switch off: its settings screen, not the app\'s', async () => {
		const app = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: false }, notifications: 'granted' });
		app.shell.afterSettings = { location: 'granted', precise: true, servicesEnabled: true };
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');

		assert.equal(await prepareNativeDrive(app, fakeUi({ problems: ['settings'] }), storage), true);
		assert.deepEqual(app.shell.called('openSettings'), [{ kind: 'location' }]);
	});

	test('notifications refused: the drive still starts, and the page says how to turn them on', async () => {
		const app = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: true } });
		app.shell.afterNotificationRequest = 'prompt-with-rationale';
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');
		const ui = fakeUi();

		assert.equal(await prepareNativeDrive(app, ui, storage), true);
		assert.deepEqual(ui.steps, ['notifications-off']);

		// The next drive doesn't ask again; it only says so.
		const again = fakeUi();
		assert.equal(await prepareNativeDrive(app, again, storage), true);
		assert.equal(app.shell.called('requestNotifications').length, 1);
		assert.deepEqual(again.steps, ['notifications-off']);
	});

	test('cancelling at a problem leaves the pre-drive card as it was', async () => {
		const app = fakeApp({ location: { location: 'denied', servicesEnabled: true } });
		const storage = new FakeStorage();
		storage.setItem(EXPLAINED_KEY, '1');

		assert.equal(await prepareNativeDrive(app, fakeUi({ problems: ['cancel'] }), storage), false);
		assert.equal(app.shell.called('openSettings').length, 0);
	});
});

describe('whether a page may find the user without asking', () => {
	test('in the app, Android\'s permission decides, not the page\'s Permissions API', async () => {
		const allowed = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: true } });
		const pagePermissions = { query: async () => ({ state: 'prompt' }) };
		assert.equal(await locationAllowed(allowed, pagePermissions), true, 'The page says "prompt" in the app; the app knows better.');

		const notYet = fakeApp({ location: { location: 'prompt', servicesEnabled: true } });
		assert.equal(await locationAllowed(notYet, pagePermissions), false, 'Not allowed yet: nothing is asked for on its own.');

		const switchedOff = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: false } });
		assert.equal(await locationAllowed(switchedOff, pagePermissions), false);
	});

	test('in a browser, the Permissions API, as before', async () => {
		assert.equal(await locationAllowed(null, { query: async () => ({ state: 'granted' }) }), true);
		assert.equal(await locationAllowed(null, { query: async () => ({ state: 'prompt' }) }), false);
		assert.equal(await locationAllowed(null, { query: async () => { throw new Error('unsupported'); } }), false);
		assert.equal(await locationAllowed(null, undefined), false);
	});
});

describe('the position once, for a route saved from "Your location"', () => {
	const geolocation = (coords) => ({ getCurrentPosition: (resolve) => resolve({ coords }) });

	test('allowed: the phone\'s position', async () => {
		const app = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: true } });
		assert.deepEqual(await nativePosition(app, geolocation({ latitude: 40.7, longitude: -111.8 })), { lat: 40.7, lng: -111.8 });
		assert.equal(app.shell.called('requestLocation').length, 0);
	});

	test('not yet allowed: Android asks first', async () => {
		const app = fakeApp();
		assert.deepEqual(await nativePosition(app, geolocation({ latitude: 40.7, longitude: -111.8 })), { lat: 40.7, lng: -111.8 });
		assert.equal(app.shell.called('requestLocation').length, 1);
	});

	test('refused, refused for good, or switched off: each says which', async () => {
		const refused = fakeApp();
		refused.shell.afterLocationRequest = { location: 'prompt-with-rationale', servicesEnabled: true };
		await assert.rejects(nativePosition(refused, geolocation({})), (reason) => reason === 'denied');

		const blocked = fakeApp({ location: { location: 'denied', servicesEnabled: true } });
		await assert.rejects(nativePosition(blocked, geolocation({})), (reason) => reason === 'blocked');

		const off = fakeApp({ location: { location: 'granted', precise: true, servicesEnabled: false } });
		await assert.rejects(nativePosition(off, geolocation({})), (reason) => reason === 'services-off');
	});
});

describe('listening in the app: ducking and a Bluetooth microphone', () => {
	test('the shell is told when the microphone goes on and off, and says which microphone it picked', async () => {
		const calls = [];
		const native = { shell: { listening: async (options) => { calls.push(options); return options.on ? { microphone: 'bluetooth', ducking: true } : { microphone: 'phone', ducking: false }; } } };

		assert.deepEqual(await nativeListening(native, true), { microphone: 'bluetooth', ducking: true });
		assert.deepEqual(await nativeListening(native, false), { microphone: 'phone', ducking: false });
		assert.deepEqual(calls, [{ on: true, preferBluetooth: true }, { on: false, preferBluetooth: true }]);
	});

	test('an older shell without it, or one that fails, says unknown', async () => {
		assert.deepEqual(await nativeListening({ shell: {} }, true), { microphone: 'unknown', ducking: false });
		assert.deepEqual(await nativeListening({ shell: { listening: async () => { throw new Error('no'); } } }, true), { microphone: 'unknown', ducking: false });
	});

	test('SpeechListener turns it on with the microphone and off when it stops', async () => {
		const active = [];
		class Recognition {
			start() {}
			stop() { this.onend?.(); }
			abort() {}
		}
		const listener = new SpeechListener({ Recognition, onActive: (on) => active.push(on) });

		listener.start(() => {}, () => {});
		listener.start(() => {}, () => {});
		listener.stop();
		assert.deepEqual(active, [true, false], 'A restart doesn\'t flicker it off and on.');

		listener.start(() => {}, () => {});
		await listener.finish(50);
		assert.deepEqual(active, [true, false, true, false]);
	});
});
