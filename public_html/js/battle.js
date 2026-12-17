/* The standalone Road Battle screen (/battle/{id}): a game with no navigation. The host
 * (rb-host.js) runs it through the same voice as the driving view, with nothing to give way
 * to but its own lines; the panel (rb-panel.js) draws it.
 *
 * Start (a tap) unlocks speech, which browsers allow only after a touch. Without speech
 * recognition (an unsupported browser, or the microphone refused), answers are typed.
 */
import { NavVoice } from '/js/nav-voice.js';
import { RoadBattleHost, SpeechListener, battleApi } from '/js/rb-host.js';
import { BattlePanel } from '/js/rb-panel.js';
import { NativeSynth, NativeUtterance, nativeListening, nativeMicrophone, nativeRecognition, nativeShell, onDeviceSpeech } from '/js/native-bridge.js';
import { OutcomeCounter, heardCaption, outcomeSender } from '/js/listening.js';

const root = document.querySelector('[data-battle]');

if (root) {
	const data = JSON.parse(root.dataset.battle);
	const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
	const $ = (selector) => root.querySelector(selector);
	// In the Waypoint Android app: Android's voice and recognizer (native-bridge.js).
	const native = nativeShell();
	let onDevice = false;
	const voice = new NavVoice({
		storageKey: `waypoint-nav-muted:${data.user_id}`,
		...(native ? { synth: new NativeSynth(native), Utterance: NativeUtterance } : {}),
	});
	// The microphone the app picked (a Bluetooth headset's, or the phone's); music ducks meanwhile.
	let microphone = 'unknown';
	const onActive = (on) => {
		if (native) {
			nativeListening(native, on).then((result) => {
				if (on) {
					microphone = result.microphone;
				}
			});
		}
	};
	const listener = new SpeechListener({ onActive, ...(native?.recognition ? { Recognition: nativeRecognition(native, { onDevice: () => onDevice }) } : {}) });
	const caption = heardCaption($('[data-heard]'));
	const outcomes = new OutcomeCounter({ send: outcomeSender(csrfToken, { platform: native ? 'app' : 'browser', microphone: () => microphone }) });
	setInterval(() => {
		if (outcomes.due()) {
			outcomes.flush();
		}
	}, 30000);
	window.addEventListener('pagehide', () => outcomes.flush({ keepalive: true }));

	if (native?.recognition) {
		onDeviceSpeech(native, 'en-US').then((installed) => {
			onDevice = installed;
		});
	}
	const typeSwitch = $('[data-rb-type-switch]');
	let typing = false;

	const host = new RoadBattleHost({
		state: data.game,
		api: battleApi(data.game.game.id, csrfToken),
		voice,
		listener,
		listenMs: data.listen_seconds * 1000,
		pausedListenMs: data.paused_listen_seconds * 1000,
		typedAllowed: () => true,
		onHeard: (text, note) => caption.show(text, note),
		onListenOutcome: (outcome) => outcomes.add('game', outcome),
	});

	const panel = new BattlePanel($('[data-rb-panel]'), {
		onPause: () => host.togglePause(),
		onTyped: (text) => host.typed(text),
	});

	function syncTyped(snapshot) {
		// Typed answers: in development, when the passenger asks for it, or when speech can't work.
		const visible = data.typed_box || typing || snapshot.speechMode === 'typed';
		panel.showTyped(visible);
		typeSwitch.checked = visible;
		typeSwitch.disabled = snapshot.speechMode === 'typed';
	}

	host.onChange((snapshot) => {
		panel.render(snapshot);
		syncTyped(snapshot);
		$('[data-rb-pause-label]').textContent = snapshot.phase === 'paused' ? 'Resume' : 'Pause';

		if (snapshot.phase === 'finished') {
			// The summary is drawn by the server, with the game saved.
			setTimeout(() => location.reload(), 4000);
		}
	});

	typeSwitch.addEventListener('change', () => {
		typing = typeSwitch.checked;
		syncTyped(host.snapshot());
	});

	$('[data-rb-start]').addEventListener('click', async () => {
		voice.unlock();
		$('[data-rb-start-area]').hidden = true;
		$('[data-rb-controls]').hidden = false;

		// In the app, Android asks for the microphone now, as the game starts, if it still needs
		// to. Refused, answers are typed.
		if (native?.recognition) {
			await nativeMicrophone(native, { request: true });
		}

		host.start();
	});

	$('[data-rb-pause]').addEventListener('click', () => host.togglePause());
	root.querySelectorAll('[data-rb-command]').forEach((button) => {
		button.addEventListener('click', () => host.command(button.dataset.rbCommand, 'button'));
	});

	panel.render(host.snapshot());
	syncTyped(host.snapshot());

	if (!voice.available) {
		host.setMessage('This browser can\'t speak, so questions only appear here.');
	}

	if (data.debug) {
		window.waypointBattle = { host, voice, listener, panel };
	}
}
