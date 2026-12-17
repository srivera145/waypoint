/* Road Battle setup (/battle/new and the driving view's Road Battle sheet): more player rows on
 * demand, and the microphone check. Asking for the microphone here means the browser never
 * asks for it in the middle of a drive.
 *
 * In the Waypoint Android app (native-bridge.js) the microphone is Android's to allow, answers
 * are heard by Android's recognizer, and the speech notice says where that happens on this
 * phone: on the phone itself when it has English installed for on-device recognition.
 */
import { requestMicrophone, SpeechListener } from '/js/rb-host.js';
import { nativeMicrophone, nativeShell, onDeviceSpeech, openAppSettings } from '/js/native-bridge.js';

const MIC_MESSAGES = {
	granted: 'Microphone allowed. Answers are heard by voice.',
	denied: 'Microphone access is off for Waypoint. Answers can still be typed (by a passenger, while moving). To answer by voice, allow the microphone in your browser\'s settings.',
	unavailable: 'No microphone was found. Answers can still be typed (by a passenger, while moving).',
	unsupported: 'This browser can\'t use the microphone here. Answers can still be typed (by a passenger, while moving).',
	noRecognition: 'This browser can\'t recognize speech, so answers will be typed (by a passenger, while moving). Chrome on Android or a desktop recognizes speech.',
};

const APP_MIC_MESSAGES = {
	granted: 'Microphone allowed. Answers are heard by voice.',
	denied: 'The microphone wasn\'t allowed. Answers can still be typed (by a passenger, while moving), or tap Allow the microphone to be asked again.',
	blocked: 'The microphone is off for Waypoint. Answers can still be typed (by a passenger, while moving). To answer by voice, open Waypoint\'s settings and turn on Permissions, Microphone.',
	unsupported: 'This phone can\'t recognize speech, so answers will be typed (by a passenger, while moving).',
};

const APP_NOTICE = {
	onDevice: 'In the Waypoint app on this phone, speech is turned into text on the phone itself: the audio doesn\'t leave it.',
	online: 'In the Waypoint app, Android\'s speech service turns what the microphone picks up into text. This phone doesn\'t have English set up for on-device recognition, so the audio may be sent to Google to do it.',
};

/** The app's microphone button and notice, in place of the browser's. */
function wireAppSetup(root, native, test, status) {
	const where = root.querySelector('[data-speech-notice-where]');

	if (where) {
		onDeviceSpeech(native, 'en-US').then((installed) => {
			where.textContent = installed ? APP_NOTICE.onDevice : APP_NOTICE.online;
		});
	}

	const show = (result) => {
		status.textContent = APP_MIC_MESSAGES[result] ?? APP_MIC_MESSAGES.unsupported;
		status.dataset.result = result;
		test.disabled = result === 'granted';
		test.dataset.action = result === 'blocked' ? 'settings' : 'ask';
		test.lastChild.textContent = result === 'blocked' ? ' Open settings' : ' Allow the microphone';
	};

	// Already decided: say so, without asking.
	nativeMicrophone(native).then((result) => {
		if (result === 'granted' || result === 'blocked') {
			show(result);
		}
	});

	test?.addEventListener('click', async () => {
		if (test.dataset.action === 'settings') {
			openAppSettings(native, 'app');
			// Back from Settings: check again.
			const back = async () => {
				if (document.visibilityState === 'visible') {
					document.removeEventListener('visibilitychange', back);
					show(await nativeMicrophone(native));
				}
			};
			document.addEventListener('visibilitychange', back);
			return;
		}

		test.disabled = true;
		show(await nativeMicrophone(native, { request: true }));
	});
}

/** Wires one setup form (or the fields inside one). */
export function wireSetup(root) {
	const add = root.querySelector('[data-add-player]');

	add?.addEventListener('click', () => {
		const next = root.querySelector('[data-player-slot][hidden]');

		if (next) {
			next.hidden = false;
			next.querySelector('input[type="text"]')?.focus();
		}

		add.hidden = root.querySelector('[data-player-slot][hidden]') === null;
	});

	const test = root.querySelector('[data-mic-test]');
	const status = root.querySelector('[data-mic-status]');
	const native = nativeShell();

	if (native?.recognition) {
		wireAppSetup(root, native, test, status);
		return;
	}

	if (!new SpeechListener().available) {
		status.textContent = MIC_MESSAGES.noRecognition;
		test.hidden = true;
		return;
	}

	test?.addEventListener('click', async () => {
		test.disabled = true;
		const result = await requestMicrophone();
		status.textContent = MIC_MESSAGES[result] ?? MIC_MESSAGES.unavailable;
		status.dataset.result = result;
		test.disabled = result === 'granted';
	});
}

const form = document.querySelector('[data-battle-setup]');

if (form) {
	wireSetup(form);
}
