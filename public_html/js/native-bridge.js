/* The Waypoint Android app (mobile/android-shell) and the pages that run inside it.
 *
 * In the app, Capacitor puts window.Capacitor, with Capacitor.Plugins, on every Waypoint page
 * before the page's own scripts run. detectShell() finds the app's plugins; everything else here
 * is a drop-in for a browser API the driving pages already use, so each page keeps one code path
 * with a different source plugged in:
 *
 *   NativeFixSource     position fixes from the app's foreground service (GPS that keeps going
 *                       with the screen off, under a "Waypoint is navigating" notification),
 *                       for nav-engine, instead of navigator.geolocation.watchPosition
 *   NativeSynth         a SpeechSynthesis with NativeUtterance, so nav-voice.js keeps its own
 *                       queue and priorities and only the voice is Android's (which ducks music)
 *   nativeRecognition() a SpeechRecognition class for rb-host's SpeechListener, on-device when
 *                       the phone has the language installed
 *   createKeepAwake()   the app's keep-screen-on flag instead of the Wake Lock API
 *   prepareNativeDrive  the app's permission steps before a drive: location (with an
 *                       explanation first), then notifications; every refusal has a way on
 *
 * In a plain browser detectShell() returns null, and every page runs exactly as it did before.
 *
 * Privacy is the same in the app: fixes stay in the page (only a reroute request carries one),
 * native location runs only between a drive's start and its end, arrival or abandonment, and
 * nothing here puts a position in a URL or stores one.
 */

/** The app's plugins, or null in a plain browser (or an app build without them). */
export function detectShell(win = globalThis) {
	const cap = win?.Capacitor;

	if (!cap || typeof cap.isNativePlatform !== 'function' || !cap.isNativePlatform()) {
		return null;
	}

	const plugins = cap.Plugins ?? {};

	if (!plugins.WaypointShell || !plugins.BackgroundGeolocation) {
		return null;
	}

	return {
		platform: typeof cap.getPlatform === 'function' ? cap.getPlatform() : 'android',
		shell: plugins.WaypointShell,
		geo: plugins.BackgroundGeolocation,
		recognition: plugins.SpeechRecognition ?? null,
		keepAwake: plugins.KeepAwake ?? null,
	};
}

let detected;

/** detectShell() for this page, worked out once. */
export function nativeShell() {
	if (detected === undefined) {
		detected = detectShell();
	}

	return detected;
}

/** A plugin call's result as a promise, whatever the plugin returned, never rejecting. */
function settle(value) {
	return Promise.resolve(value).catch(() => undefined);
}

/* --- Position fixes ---------------------------------------------------------------------- */

const finite = (value) => (typeof value === 'number' && Number.isFinite(value) ? value : null);

/** A BackgroundGeolocation location as nav-engine's fix. */
export function toFix(location) {
	return {
		lat: location.latitude,
		lng: location.longitude,
		accuracy: finite(location.accuracy),
		heading: finite(location.bearing),
		speed: finite(location.speed),
		timestamp: finite(location.time) ?? Date.now(),
	};
}

/**
 * GPS for one drive through the app's foreground service. start() adds the watcher (which shows
 * the notification and keeps fixes coming with the screen off) and tells the app a drive is on;
 * stop() removes it at once. Permissions are asked for before start (prepareNativeDrive), never
 * by the watcher itself.
 */
export class NativeFixSource {
	constructor(native, { title = 'Waypoint is navigating', text = 'Tap to return to your directions.' } = {}) {
		this.native = native;
		this.title = title;
		this.text = text;
		this.id = null;
		this.running = false;
	}

	/** onFix(fix) for each fix; onProblem('denied' | 'services-off' | 'unavailable') if it can't run. */
	async start(onFix, onProblem = () => {}) {
		if (this.running) {
			return;
		}

		this.running = true;
		const id = await this.native.geo.addWatcher(
			{ backgroundTitle: this.title, backgroundMessage: this.text, requestPermissions: false, stale: false, distanceFilter: 0 },
			(location, error) => {
				if (!this.running) {
					return;
				}

				if (error) {
					const disabled = /disabled/i.test(error.message ?? '');
					onProblem(error.code === 'NOT_AUTHORIZED' ? (disabled ? 'services-off' : 'denied') : 'unavailable');
					return;
				}

				if (location && Number.isFinite(location.latitude) && Number.isFinite(location.longitude)) {
					onFix(toFix(location));
				}
			},
		);

		if (!this.running) {
			// Stopped while the watcher was being added: remove it straight away.
			settle(this.native.geo.removeWatcher({ id }));
			return;
		}

		this.id = id;
		// The app holds the CPU awake for the drive and removes this watcher itself if the page
		// goes away without stopping it.
		await settle(this.native.shell.setDriving({ active: true, watcher: id }));
	}

	stop() {
		const id = this.id;
		const wasRunning = this.running;
		this.running = false;
		this.id = null;

		if (id !== null) {
			settle(this.native.geo.removeWatcher({ id }));
		}

		if (wasRunning || id !== null) {
			settle(this.native.shell.setDriving({ active: false }));
		}
	}
}

/* --- Speech ------------------------------------------------------------------------------ */

/** The SpeechSynthesisUtterance fields nav-voice.js sets and the events it listens for. */
export class NativeUtterance {
	constructor(text = '') {
		this.text = text;
		this.lang = '';
		this.voice = null;
		this.rate = 1;
		this.pitch = 1;
		this.volume = 1;
		this.onstart = null;
		this.onend = null;
		this.onerror = null;
	}
}

/**
 * A SpeechSynthesis that speaks with Android's text-to-speech. nav-voice.js gives it one
 * utterance at a time and cancels before cutting in, so the app only ever says one thing; each
 * utterance ends with onend (spoken) or onerror ({error: 'interrupted' | 'error' | ...}).
 * A blank or silent utterance (nav-voice's unlock) ends at once without reaching the app.
 */
export class NativeSynth {
	constructor(native) {
		this.native = native;
		this.speaking = false;
	}

	getVoices() {
		// The app picks the voice for each utterance's language.
		return [];
	}

	addEventListener() {}

	removeEventListener() {}

	speak(utterance) {
		if (!utterance.text?.trim() || utterance.volume === 0) {
			queueMicrotask(() => utterance.onend?.({ type: 'end' }));
			return;
		}

		this.speaking = true;
		const request = { text: utterance.text, lang: utterance.lang || utterance.voice?.lang || 'en-US', rate: utterance.rate || 1 };

		Promise.resolve(this.native.shell.speak(request)).then(
			(result) => {
				this.speaking = false;
				const outcome = result?.outcome ?? 'error';

				if (outcome === 'spoken') {
					utterance.onend?.({ type: 'end' });
				} else {
					utterance.onerror?.({ type: 'error', error: outcome });
				}
			},
			() => {
				this.speaking = false;
				utterance.onerror?.({ type: 'error', error: 'error' });
			},
		);
	}

	cancel() {
		settle(this.native.shell.stopSpeaking());
	}

	pause() {}

	resume() {}
}

/** Whether the phone has a text-to-speech engine at all. */
export async function nativeSpeechAvailable(native) {
	const status = await Promise.resolve(native.shell.speechStatus()).catch(() => null);
	return status?.available !== false;
}

/* --- Speech recognition ------------------------------------------------------------------- */

/** A recognition plugin's rejection as a Web Speech API error code. */
export function recognitionError(error) {
	const message = String(error?.message ?? error ?? '').toLowerCase();

	// Speech it heard but couldn't match to words: the host may ask again.
	if (/no match|didn't understand/.test(message)) {
		return 'no-match';
	}

	if (/no speech|speech timeout/.test(message)) {
		return 'no-speech';
	}

	if (/stopped before|force stopped|client side|already running|busy/.test(message)) {
		return 'aborted';
	}

	if (/permission/.test(message)) {
		return 'not-allowed';
	}

	if (/network|server/.test(message)) {
		return 'network';
	}

	if (/audio/.test(message)) {
		return 'audio-capture';
	}

	if (/not available for language|language/.test(message)) {
		return 'language-not-supported';
	}

	return 'error';
}

/**
 * A SpeechRecognition class (lang, onresult, onerror, onend, start, stop, abort) over the app's
 * recognizer, for rb-host's SpeechListener. Each start() hears one utterance and ends, as a
 * browser's recognition ends on silence; SpeechListener starts the next one while it listens.
 * options.onDevice() true asks for recognition on the phone itself (prefer it where installed).
 */
export function nativeRecognition(native, { onDevice = () => false } = {}) {
	const plugin = native.recognition;

	return class NativeRecognition {
		constructor() {
			this.lang = 'en-US';
			this.continuous = false;
			this.interimResults = false;
			this.maxAlternatives = 1;
			this.onresult = null;
			this.onerror = null;
			this.onend = null;
			this.done = false;
		}

		start() {
			const options = {
				language: this.lang || 'en-US',
				maxResults: Math.max(1, this.maxAlternatives || 1),
				partialResults: false,
				popup: false,
			};

			if (onDevice()) {
				options.useOnDeviceRecognition = true;
			}

			Promise.resolve(plugin.start(options)).then(
				(result) => {
					if (this.done) {
						return;
					}

					const text = (result?.matches ?? []).find((match) => typeof match === 'string' && match.trim() !== '');

					if (text) {
						// The plugin gives no confidence score: null, "not said", never "sure".
						const alternative = { transcript: text, confidence: null };
						const recognized = Object.assign([alternative], { isFinal: true });
						this.onresult?.({ resultIndex: 0, results: [recognized] });
					} else {
						this.onerror?.({ error: 'no-speech' });
					}

					this.end();
				},
				(error) => {
					if (this.done) {
						return;
					}

					this.onerror?.({ error: recognitionError(error) });
					this.end();
				},
			);
		}

		end() {
			if (!this.done) {
				this.done = true;
				this.onend?.();
			}
		}

		/** Stops listening; a sentence being finished still comes through. */
		stop() {
			settle(plugin.stop());
		}

		/** Stops at once, with nothing more reported. */
		abort() {
			this.done = true;
			settle(typeof plugin.forceStop === 'function' ? plugin.forceStop() : plugin.stop());
		}
	};
}

/**
 * The app's side of listening, while the microphone is on: music is lowered (audio focus,
 * "may duck") and a connected Bluetooth microphone (a headset or the car's hands-free) is used
 * for recognition when there is one, else the phone's. Resolves { microphone: 'bluetooth' |
 * 'phone' | 'unknown', ducking }; 'unknown' when the shell is too old to say.
 */
export async function nativeListening(native, on) {
	const shell = native?.shell;

	if (typeof shell?.listening !== 'function') {
		return { microphone: 'unknown', ducking: false };
	}

	const result = await Promise.resolve(shell.listening({ on: !!on, preferBluetooth: true })).catch(() => null);

	return { microphone: ['bluetooth', 'phone'].includes(result?.microphone) ? result.microphone : 'unknown', ducking: result?.ducking === true };
}

/** Whether the phone recognizes $language on the phone itself (its model installed). */
export async function onDeviceSpeech(native, language = 'en-US') {
	const result = await Promise.resolve(native.shell.onDeviceSpeech({ language })).catch(() => null);
	return result?.installed === true;
}

/**
 * The microphone for Road Battle: 'granted', 'denied' (can be asked again), or 'blocked'
 * (Android won't ask again: only the app's settings can turn it on). request: show the prompt
 * if Android still will.
 */
export async function nativeMicrophone(native, { request = false } = {}) {
	const plugin = native.recognition;

	if (!plugin) {
		return 'unsupported';
	}

	let status = await Promise.resolve(plugin.checkPermissions()).catch(() => null);

	if (request && status?.speechRecognition !== 'granted' && status?.speechRecognition !== 'denied') {
		status = await Promise.resolve(plugin.requestPermissions()).catch(() => null);
	}

	const state = status?.speechRecognition;

	if (state === 'granted') {
		return 'granted';
	}

	return state === 'denied' ? 'blocked' : (request ? 'denied' : 'prompt');
}

/* --- Keeping the screen on ----------------------------------------------------------------- */

/**
 * acquire() keeps the screen on, release() lets it sleep. In the app that is the window's
 * keep-screen-on flag; in a browser the Wake Lock API (dropped whenever the page is hidden,
 * so the driving view asks again when it comes back). supported is false where neither exists.
 */
export function createKeepAwake(native, nav = globalThis.navigator) {
	if (native?.keepAwake) {
		return {
			native: true,
			supported: true,
			acquire: async () => {
				await native.keepAwake.keepAwake();
			},
			release: async () => {
				await settle(native.keepAwake.allowSleep());
			},
		};
	}

	let lock = null;

	return {
		native: false,
		supported: !!nav && 'wakeLock' in nav,
		acquire: async () => {
			lock = await nav.wakeLock.request('screen');
		},
		release: async () => {
			const held = lock;
			lock = null;
			await settle(held?.release());
		},
	};
}

/* --- Permissions before a drive ------------------------------------------------------------ */

export const EXPLAINED_KEY = 'waypoint-app-location-explained';

/**
 * The next step before native GPS can start, from the app's locationStatus():
 *   'ready'         go
 *   'explain'       show what location is used for (screen off, notification), then ask
 *   'ask-again'     refused once: Android will still ask
 *   'blocked'       refused for good: only the app's settings can allow it
 *   'approximate'   only approximate location is allowed, too coarse to follow turns
 *   'services-off'  the phone's own location switch is off
 * The explanation comes first on a phone's first drive, even when location was already allowed
 * (from the map), because it is also what tells the driver about the screen-off notification.
 */
export function locationStep(status, { explained = false } = {}) {
	if (!status || status.servicesEnabled === false) {
		return 'services-off';
	}

	if (status.location === 'granted') {
		if (!status.precise) {
			return 'approximate';
		}

		return explained ? 'ready' : 'explain';
	}

	if (status.location === 'denied') {
		return 'blocked';
	}

	if (status.location === 'prompt-with-rationale' && explained) {
		return 'ask-again';
	}

	return 'explain';
}

function readFlag(storage, key) {
	try {
		return storage?.getItem(key) === '1';
	} catch (error) {
		return false;
	}
}

function writeFlag(storage, key) {
	try {
		storage?.setItem(key, '1');
	} catch (error) {
		// No storage: the explanation shows again next drive, which is harmless.
	}
}

/**
 * Walks the app's permission steps before a drive, through ui:
 *   ui.explain()             resolves true (Continue) or false (Not now)
 *   ui.problem(step)         resolves 'retry', 'settings' or 'cancel' for a step above
 *   ui.returned()            resolves when the page is visible again (back from Settings)
 *   ui.notificationsOff()    says, without stopping the drive, that the notification is off
 * Resolves true when GPS may start, false when the driver stepped back (the pre-drive card
 * stays, with Go and Cancel). Notifications are asked for once, on Android 13+, and never stop
 * a drive: guidance works without the notification.
 */
export async function prepareNativeDrive(native, ui, storage = globalThis.localStorage) {
	for (let round = 0; round < 20; round++) {
		const status = await native.shell.locationStatus();
		const step = locationStep(status, { explained: readFlag(storage, EXPLAINED_KEY) });

		if (step === 'ready') {
			break;
		}

		if (step === 'explain') {
			if (!(await ui.explain())) {
				return false;
			}

			writeFlag(storage, EXPLAINED_KEY);

			if (status.location !== 'granted') {
				await native.shell.requestLocation();
			}

			continue;
		}

		const choice = await ui.problem(step);

		if (choice === 'cancel') {
			return false;
		}

		if (choice === 'settings') {
			await native.shell.openSettings({ kind: step === 'services-off' ? 'location' : 'app' });
			await ui.returned();
		} else if (step !== 'services-off') {
			// Try again: Android shows its prompt if it still will (for approximate, the switch
			// to precise). "Blocked" is only remembered from the last answer, and the driver may
			// have changed it in Settings since, so it is asked too.
			await native.shell.requestLocation();
		}
	}

	let notifications = await Promise.resolve(native.shell.notificationStatus()).catch(() => null);

	if (notifications?.notifications === 'prompt') {
		notifications = await Promise.resolve(native.shell.requestNotifications()).catch(() => null);
	}

	if (notifications && notifications.notifications !== 'granted') {
		ui.notificationsOff();
	}

	return true;
}

/**
 * Whether location is already allowed, so a page may find the user without asking. In a browser
 * that is the Permissions API. In the app it is Android's permission: there the page's
 * Permissions API always answers "prompt", because the app holds the permission, not the page.
 */
export async function locationAllowed(native = nativeShell(), permissions = globalThis.navigator?.permissions) {
	if (native) {
		const status = await Promise.resolve(native.shell.locationStatus()).catch(() => null);
		return status?.location === 'granted' && status.servicesEnabled !== false;
	}

	const status = await Promise.resolve(permissions?.query({ name: 'geolocation' })).catch(() => null);
	return status?.state === 'granted';
}

/**
 * The device's position once, for planning from where the phone is (a saved route that started
 * from "Your location"). Resolves {lat, lng}; rejects with 'denied', 'blocked', 'services-off',
 * 'unavailable' or 'timeout'. The app asks for location first if it hasn't been allowed; the
 * position itself comes from the page's geolocation, which the app backs with the phone's GPS.
 */
export async function nativePosition(native, geolocation = globalThis.navigator?.geolocation) {
	let status = await native.shell.locationStatus();

	if (status.servicesEnabled === false) {
		throw 'services-off';
	}

	if (status.location !== 'granted') {
		if (status.location === 'denied') {
			throw 'blocked';
		}

		status = await native.shell.requestLocation();

		if (status.location !== 'granted') {
			throw status.location === 'denied' ? 'blocked' : 'denied';
		}
	}

	return new Promise((resolve, reject) => {
		geolocation.getCurrentPosition(
			(position) => resolve({ lat: position.coords.latitude, lng: position.coords.longitude }),
			(error) => reject({ 1: 'denied', 2: 'unavailable', 3: 'timeout' }[error.code] ?? 'unavailable'),
			{ enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 },
		);
	});
}

/** Opens one of the app's settings screens: 'app', 'notifications' or 'location'. */
export function openAppSettings(native, kind = 'app') {
	return settle(native.shell.openSettings({ kind }));
}
