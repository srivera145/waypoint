/* The driving view (/navigate/{id}): wires position fixes, the engine, the voice and the map.
 *
 * Fixes come from the browser's Geolocation, or in development from the simulator; nothing
 * else differs. The engine (nav-engine.js) decides; this file only draws and speaks what it
 * emits, asks the server for a new route when it says the car is off its route, and keeps the
 * screen safe to glance at: above 5 mph only Mute, Recenter, Overview and End work.
 *
 * Movement (nav-smooth.js): the vehicle and camera move every animation frame, along the route
 * between fixes, blending into each new fix over about a second; the camera eases its bearing,
 * zooms by speed and for a coming turn, and shows more road ahead at speed. Nothing animates
 * while the page is hidden (screen off, app in the background); it picks up at once on return.
 *
 * Look Ahead (lookahead.js decides, lookahead-ui.js draws): the next three items in the Up Next
 * strip under the banner (read-only), the full list in a sheet that opens only when stopped or
 * in Passenger mode, markers on the map, and spoken alerts that wait for a quiet stretch. Ask
 * (or the game's microphone) hears "what's ahead?" and speaks the next three items; listening
 * starts only on that tap, and Ask works while moving, as Mute does.
 *
 * Overnight (overnight.js decides the words): places to stop for the night ahead on the route,
 * from the moon button (stopped or Passenger mode) or by voice after a tap of Ask: "find a place
 * to stop for the night", then "take me to the first one". While moving the places are only
 * spoken. Choosing one makes it the drive's stop: the route runs there (the position sent is a
 * reroute's), and on arrival, once parked, the driver is asked whether it had RV hookups.
 * Reservation links open only when stopped.
 *
 * Road Battle (rb-host.js runs it, rb-panel.js draws it): a voice-hosted trivia game for
 * everyone in the car. Its scoreboard sits at the top of the bottom bar; while moving its only
 * control is Pause, the rest is voice or Passenger mode. It speaks on the lowest channel of the
 * voice, and never starts a question with a turn prompt due within 45 seconds.
 *
 * Positions leave the browser only in a reroute request. Look Ahead and Road Battle ask with
 * the distance along the route alone (progress_m), never a position.
 *
 * In the Waypoint Android app (native-bridge.js), the same page gets its fixes from the app's
 * foreground service (they keep coming with the screen off, under a "Waypoint is navigating"
 * notification), speaks with Android's voice (which ducks music), hears Road Battle answers
 * with Android's recognizer and keeps the screen on with the app's flag. Go walks the app's
 * permission steps first. In a browser none of that applies and nothing changes.
 */
import * as maplibregl from 'maplibre-gl';
import { createMap, currentTheme, fitTo, mapUnavailableReason, refreshMapTheme, tokenColor, UNAVAILABLE_MESSAGES } from 'waypoint/map-core';
import { NavEngine, THRESHOLDS, alertDistance, formatDistance, formatDuration, limitNumber, overLimit, prepareDistance, speedNumber, splitRoute } from '/js/nav-engine.js';
import { NavVoice } from '/js/nav-voice.js';
import { NavSim } from '/js/nav-sim.js';
import { shortStreetName } from '/js/street-name.js';
import { LookAheadAnnouncer, LookAheadSchedule, RefreshPolicy, mergeRefresh, nextRestAreasText, upNext, upNextText, whatsAheadText } from '/js/lookahead.js';
import { DiscoveryScheduler, FACT_RULES, detectDiscoveryCommand, detectRestAreaCommand } from '/js/discovery.js';
import { OutcomeCounter, heardCaption, outcomeSender } from '/js/listening.js';
import { CameraSmoother, FrameStats, RouteSmoother, lookAheadShare, metresPerPixel, targetZoom } from '/js/nav-smooth.js';
import { createPuck } from '/js/vehicle-icon.js';
import { detectCommand } from '/js/rb-callouts.js';
import { CHOOSE_WITHIN_MS, chosenText, detectOvernight, hookupStatus, notInListText, overnightSummary, rangeFrom, resultFacts, spokenPicks } from '/js/overnight.js';
import { LookAheadLayer, formatEta, renderList } from '/js/lookahead-ui.js';
import { HOST_RULES, RoadBattleHost, SpeechListener, battleApi, lowConfidence, secondsToNextPrompt } from '/js/rb-host.js';
import { BattlePanel, renderSummary } from '/js/rb-panel.js';
import { wireSetup } from '/js/battle-setup.js';
import { HEARTBEAT_MS, clearReport, publishReport } from '/js/drive-state.js';
import { NativeFixSource, NativeSynth, NativeUtterance, createKeepAwake, nativeListening, nativeMicrophone, nativeRecognition, nativeShell, nativeSpeechAvailable, onDeviceSpeech, openAppSettings, prepareNativeDrive } from '/js/native-bridge.js';

const screen = document.querySelector('[data-nav-screen]');

/** Maneuver::TYPES => the arrow drawn for it (views/navigate/_maneuver-icons.php). */
export const MANEUVER_ICONS = {
	start: 'mv-start', start_right: 'mv-start', start_left: 'mv-start',
	destination: 'mv-destination', destination_right: 'mv-destination-right', destination_left: 'mv-destination-left',
	becomes: 'mv-straight', continue: 'mv-straight', stay_straight: 'mv-straight', ramp_straight: 'mv-straight',
	slight_right: 'mv-slight-right', right: 'mv-right', sharp_right: 'mv-sharp-right', uturn_right: 'mv-uturn-right',
	uturn_left: 'mv-uturn-left', sharp_left: 'mv-sharp-left', left: 'mv-left', slight_left: 'mv-slight-left',
	ramp_right: 'mv-ramp-right', ramp_left: 'mv-ramp-left',
	exit_right: 'mv-exit-right', exit_left: 'mv-exit-left',
	stay_right: 'mv-keep-right', stay_left: 'mv-keep-left',
	merge: 'mv-merge', merge_right: 'mv-merge-right', merge_left: 'mv-merge-left',
	roundabout_enter: 'mv-roundabout', roundabout_exit: 'mv-roundabout-exit',
	ferry_enter: 'mv-ferry', ferry_exit: 'mv-ferry',
	other: 'mv-straight',
};

/** Degrees the sun is above the horizon at a place and time (a short NOAA approximation). */
export function sunAltitude(date, lat, lng) {
	const rad = Math.PI / 180;
	const days = date.getTime() / 86400000 - 10957.5;
	const anomaly = (357.529 + 0.98560028 * days) * rad;
	const meanLongitude = 280.459 + 0.98564736 * days;
	const longitude = (meanLongitude + 1.915 * Math.sin(anomaly) + 0.02 * Math.sin(2 * anomaly)) * rad;
	const obliquity = (23.439 - 0.00000036 * days) * rad;
	const ascension = Math.atan2(Math.cos(obliquity) * Math.sin(longitude), Math.cos(longitude));
	const declination = Math.asin(Math.sin(obliquity) * Math.sin(longitude));
	const sidereal = ((18.697374558 + 24.06570982441908 * days) % 24) * 15;
	const hourAngle = (sidereal + lng) * rad - ascension;

	return Math.asin(Math.sin(lat * rad) * Math.sin(declination) + Math.cos(lat * rad) * Math.cos(declination) * Math.cos(hourAngle)) / rad;
}

function start(screen) {
	const $ = (selector, root = screen) => root.querySelector(selector);
	const data = JSON.parse(screen.dataset.nav);
	const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
	const units = data.units;
	const destination = data.destination;

	const el = {
		banner: $('[data-banner]'),
		arrow: $('[data-arrow]'),
		exitCount: $('[data-exit-count]'),
		distance: $('[data-distance]'),
		street: $('[data-street]'),
		then: $('[data-then]'),
		thenArrow: $('[data-then-arrow]'),
		thenText: $('[data-then-text]'),
		gpsLost: $('[data-gps-lost]'),
		live: $('[data-live]'),
		messages: $('[data-messages]'),
		eta: $('[data-eta]'),
		timeLeft: $('[data-time-left]'),
		distanceLeft: $('[data-distance-left]'),
		bottom: $('.nav-bottom'),
		side: $('.nav-side'),
		mute: $('[data-mute]'),
		muteLabel: $('[data-mute-label]'),
		overview: $('[data-overview]'),
		recenter: $('[data-recenter]'),
		speed: $('[data-speed]'),
		speedSign: $('[data-speed-sign]'),
		speedLimit: $('[data-speed-limit]'),
		speedNow: $('[data-speed-now]'),
		endOpen: $('[data-end-open]'),
		endConfirm: $('[data-end-confirm]'),
		passenger: $('[data-passenger]'),
		stepsOpen: $('[data-steps-open]'),
		steps: $('[data-steps]'),
		clearanceOpen: $('[data-clearance-open]'),
		predrive: $('[data-predrive]'),
		predriveMessage: $('[data-predrive-message]'),
		go: $('[data-go]'),
		cancel: $('[data-cancel]'),
		arrived: $('[data-arrived]'),
		arrivedSummary: $('[data-arrived-summary]'),
		fallback: $('[data-map-fallback]'),
		sim: $('[data-sim]'),
		upNext: $('[data-upnext]'),
		ask: $('[data-ask]'),
		askLabel: $('[data-ask-label]'),
		heard: $('[data-heard]'),
		factCard: $('[data-fact-card]'),
		factPlace: $('[data-fact-place]'),
		factText: $('[data-fact-text]'),
		lookOpen: $('[data-lookahead-open]'),
		lookList: $('[data-lookahead-list]'),
		lookStatus: $('[data-lookahead-status]'),
		lookAttribution: $('[data-lookahead-attribution]'),
		overnightOpen: $('[data-overnight-open]'),
		overnightList: $('[data-overnight-list]'),
		overnightStatus: $('[data-overnight-status]'),
		overnightRange: $('[data-overnight-range]'),
		overnightStop: $('[data-overnight-stop]'),
		overnightStopLabel: $('[data-overnight-stop-label]'),
		overnightClear: $('[data-overnight-clear]'),
		stopArrived: $('[data-stop-arrived]'),
		stopArrivedLabel: $('[data-stop-arrived-label]'),
		stopQuestion: $('[data-stop-question]'),
		stopQuestionWait: $('[data-stop-question-wait]'),
		stopThanks: $('[data-stop-thanks]'),
		stopContinue: $('[data-stop-continue]'),
		stopEnd: $('[data-stop-end]'),
		dialogs: {
			end: $('#end-dialog'),
			steps: $('#steps-dialog'),
			clearance: $('#clearance-dialog'),
			lookahead: $('#lookahead-sheet'),
			overnight: $('#overnight-sheet'),
			battle: $('#battle-sheet'),
			battleSummary: $('#battle-summary'),
			appLocation: $('#app-location-dialog'),
		},
		battleOpen: $('[data-battle-open]'),
		battlePanel: $('[data-rb-panel]'),
		battleForm: $('[data-battle-form]'),
		battleFormError: $('[data-battle-form-error]'),
		messageTemplate: $('#nav-message-template'),
	};

	const state = {
		driving: false,
		finished: false,
		following: true,
		passenger: false,
		moving: false,
		progress: null,
		latestFix: null,
		lastRenderAt: 0,
		rerouting: false,
		retryTimer: null,
		recenterTimer: null,
		watchId: null,
		/** The app's GPS for this drive (NativeFixSource), in the Android app only. */
		fixSource: null,
		tickTimer: null,
		announcedIndex: null,
	};

	/** Overnight: the last places found, which "the first one" means, and the range picked. */
	const overnight = {
		results: [],
		// The ones the voice read out, in its order: what "the first one" means.
		spoken: [],
		rangeH: rangeFrom(globalThis.localStorage?.getItem('waypoint-overnight-range')),
		// When the list was last spoken (or shown): "take me to the first one" refers to it for a while.
		listedAt: 0,
		searching: false,
		choosing: false,
		failed: false,
		searched: false,
	};

	/**
	 * Arrived at a stop on the way: guidance is done, the GPS only says when the vehicle has
	 * parked (PARKED_MS below walking pace), and then the hookups question is asked.
	 */
	const stopVisit = {
		active: false,
		parked: false,
		movingAt: 0,
		answered: null,
		timer: null,
		watch: () => {},
	};

	/** What happened, in order, for checks from dev tools (window.waypointNav.log). */
	const log = [];
	const record = (type, detail = {}) => log.push({ t: Math.round(performance.now()), type, ...detail });

	/** The Android app's plugins, or null in a browser (native-bridge.js). */
	const native = nativeShell();
	// With a stop on the way (an overnight stop), the route ends there: so does guidance.
	const headingToStop = () => Boolean(data.stop && !data.stop.arrived);
	const engine = new NavEngine({ route: data.route, units, destination: headingToStop() ? data.stop : destination });
	const voice = new NavVoice({
		storageKey: `waypoint-nav-muted:${data.user_id}`,
		language: data.language,
		...(native ? { synth: new NativeSynth(native), Utterance: NativeUtterance } : {}),
	});
	const awake = createKeepAwake(native);
	let sim = null;

	/* --- Listening: what was heard, and how listens go (counts only) -------------------- */

	const listen = {
		// In the app: the microphone the shell picked for the last listen (bluetooth or phone).
		microphone: 'unknown',
		caption: heardCaption(el.heard),
		outcomes: new OutcomeCounter({ send: outcomeSender(csrfToken, { platform: native ? 'app' : 'browser', microphone: () => listen.microphone }) }),
	};

	/** The microphone going on or off: in the app, music ducks and a Bluetooth microphone is used. */
	function microphoneActive(on) {
		record('microphone', { on });

		if (!native) {
			return;
		}

		nativeListening(native, on).then((result) => {
			if (on) {
				listen.microphone = result.microphone;
				record('microphone-route', { microphone: result.microphone, ducking: result.ducking });
			}
		});
	}

	/* --- Requests ------------------------------------------------------------- */

	/** JSON to Waypoint. Never throws: a dropped connection comes back as status 0. */
	async function api(url, body, { keepalive = false, timeout = 30000 } = {}) {
		const timer = new AbortController();
		const timeoutId = setTimeout(() => timer.abort(), timeout);

		try {
			const response = await fetch(url, {
				method: 'POST',
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
				body: JSON.stringify(body),
				credentials: 'same-origin',
				keepalive,
				signal: timer.signal,
			});

			return { ok: response.ok, status: response.status, data: await response.json().catch(() => ({})) };
		} catch (error) {
			return { ok: false, status: 0, data: { error: timer.signal.aborted ? 'Waypoint took too long to answer.' : 'Waypoint can\'t be reached right now.' } };
		} finally {
			clearTimeout(timeoutId);
		}
	}

	/** GET JSON from Waypoint. Never throws, like api(). */
	async function getJson(url, { timeout = 20000 } = {}) {
		const timer = new AbortController();
		const timeoutId = setTimeout(() => timer.abort(), timeout);

		try {
			const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: timer.signal });
			return { ok: response.ok, status: response.status, data: await response.json().catch(() => ({})) };
		} catch (error) {
			return { ok: false, status: 0, data: {} };
		} finally {
			clearTimeout(timeoutId);
		}
	}

	/* --- Messages ------------------------------------------------------------- */

	/** One message per id, over the map: tone is bad, warn, info or good. */
	function showMessage(id, { tone = 'warn', title, text = '', actions = [], into = el.messages }) {
		const node = el.messageTemplate.content.firstElementChild.cloneNode(true);
		node.classList.add(`alert-${tone}`);
		node.dataset.messageId = id;
		$('[data-message-title]', node).textContent = title;
		$('[data-message-text]', node).textContent = text;
		$('[data-message-text]', node).hidden = text === '';

		const row = $('[data-message-actions]', node);
		for (const action of actions) {
			const control = document.createElement(action.href ? 'a' : 'button');
			control.className = 'btn btn-sm nav-control';
			control.textContent = action.label;

			if (action.href) {
				control.href = action.href;
			} else {
				control.type = 'button';
				control.addEventListener('click', action.onClick);
			}

			row.append(control);
		}
		row.hidden = actions.length === 0;

		clearMessage(id);
		into.append(node);
	}

	function clearMessage(id) {
		screen.querySelectorAll(`[data-message-id="${id}"]`).forEach((node) => node.remove());
	}

	/* --- Layout: where the banner ends and the bottom bar starts ------------------ */

	// A short, wide screen puts the banner on the left instead of over the top (keel.css sets
	// --nav-layout: wide); the camera then aims at the map to its right.
	const layout = { wide: false };

	const syncLayout = () => {
		layout.wide = getComputedStyle(screen).getPropertyValue('--nav-layout').trim() === 'wide';
		const banner = el.banner.getBoundingClientRect();
		const bottom = el.bottom.getBoundingClientRect();
		screen.style.setProperty('--nav-top', `${Math.round(banner.bottom)}px`);
		screen.style.setProperty('--nav-bottom-h', `${Math.round(bottom.height)}px`);

		// The rail wraps into more columns when it doesn't fit; with no room under the banner for
		// one row of it plus Recenter (large text on a small screen), it becomes a row above the
		// bottom bar (keel.css .nav-side). Either way every control stays on screen. On a wide
		// layout it is a column at the top right, beside the banner, not under it.
		const tap = el.side.firstElementChild?.getBoundingClientRect().height || 56;
		const gap = parseFloat(getComputedStyle(el.banner).marginInlineStart) || 12;
		screen.dataset.rail = layout.wide || bottom.top - banner.bottom >= tap * 2 + gap * 3 ? 'side' : 'tight';
		const side = el.side.getBoundingClientRect();
		screen.style.setProperty('--nav-side-w', `${Math.round(side.width)}px`);
		screen.style.setProperty('--nav-side-h', `${Math.round(side.height)}px`);
		// The map the camera aims into, measured here rather than every frame.
		layout.area = visibleMap();
		fitUpNext();
	};
	new ResizeObserver(syncLayout).observe(el.banner);
	new ResizeObserver(syncLayout).observe(el.bottom);
	new ResizeObserver(syncLayout).observe(el.side);
	new ResizeObserver(syncLayout).observe(screen);
	syncLayout();

	/* --- Theme: the system's or the toggle's, and a dark map at night on auto ----- */

	function explicitTheme() {
		const theme = document.documentElement.getAttribute('data-theme');
		return theme === 'light' || theme === 'dark' ? theme : null;
	}

	function isNight() {
		const here = state.progress?.position ?? destination;
		return sunAltitude(new Date(), here.lat, here.lng) < -0.833;
	}

	function mapTheme() {
		return explicitTheme() ?? (isNight() ? 'dark' : currentTheme());
	}

	function applyTheme() {
		// Auto at night: the whole driving view goes dark, not just the map.
		if (explicitTheme() === null && isNight()) {
			screen.setAttribute('data-theme', 'dark');
		} else {
			screen.removeAttribute('data-theme');
		}

		if (map) {
			refreshMapTheme(map);
		}
	}

	new MutationObserver(applyTheme).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
	setInterval(applyTheme, 60000);

	/* --- The map -------------------------------------------------------------- */

	let map = null;
	let layers = null;
	let lookLayer = null;
	let puck = null;

	function showMapFallback(reason) {
		const [title, text] = UNAVAILABLE_MESSAGES[reason] ?? UNAVAILABLE_MESSAGES['tiles-failed'];
		$('[data-map-fallback-title]').textContent = title;
		$('[data-map-fallback-text]').textContent = `${text} Guidance still works: follow the banner and the voice.`;
		el.fallback.hidden = false;
	}

	applyTheme();
	const unavailable = mapUnavailableReason(screen.dataset.tilesUrl);

	if (unavailable) {
		showMapFallback(unavailable);
	} else {
		try {
			map = createMap({ container: $('[data-map]'), tilesUrl: screen.dataset.tilesUrl, onFailure: showMapFallback, theme: mapTheme });
			layers = new NavLayers(map, screen);
			lookLayer = new LookAheadLayer(map, screen, { onPick: (item) => showLookAheadItem(item) });
			// The vehicle's own icon (views/partials/vehicle-icons.php), lying flat on the map and
			// turning with the heading, over a halo the size of the GPS accuracy.
			const element = createPuck(data.vehicle.icon ?? 'vi-arrow', data.vehicle.icon_color ?? 'brand', data.vehicle.type);
			puck = new maplibregl.Marker({ element, rotationAlignment: 'map', pitchAlignment: 'map' });
		} catch (error) {
			record('map-failed', { error: String(error) });
			console.error(error);
			map = null;
			showMapFallback('no-webgl');
		}
	}

	if (map) {
		const start = engine.route.coordinates[0];
		map.jumpTo({ center: start, zoom: 15 });
		layers.setRoute(engine.route, 0);
		puck.setLngLat(start).addTo(map);

		// A finger on the map takes it out of follow mode.
		for (const type of ['dragstart', 'zoomstart', 'rotatestart', 'pitchstart']) {
			map.on(type, (event) => {
				if (event.originalEvent && state.driving) {
					stopFollowing();
				}
			});
		}

		$('[data-map]').addEventListener('pointerdown', () => {
			if (!state.following) {
				scheduleRecenter();
			}
		});
		$('[data-map]').addEventListener('wheel', () => {
			if (!state.following) {
				scheduleRecenter();
			}
		}, { passive: true });
	}

	/**
	 * The map the banner and bottom bar leave visible: below the banner, or on a wide layout to
	 * its right (and left of the controls' column).
	 */
	function visibleMap() {
		const banner = el.banner.getBoundingClientRect();
		const bottom = innerHeight - el.bottom.getBoundingClientRect().top;

		if (layout.wide) {
			// The maneuver card and the trip card share the left column; the controls are a
			// column at the right edge (or, with too little height for two of them, a row along
			// the top). The map is what's between, top to bottom.
			const side = el.side.getBoundingClientRect();
			const tap = el.side.firstElementChild?.getBoundingClientRect().height || 56;
			const left = Math.max(banner.right, el.bottom.getBoundingClientRect().right);
			return side.height < tap * 1.5
				? { top: side.bottom, bottom: 0, left, right: 0 }
				: { top: 0, bottom: 0, left, right: Math.max(0, innerWidth - side.left) };
		}

		return { top: banner.bottom, bottom, left: 0, right: 0 };
	}

	/**
	 * Padding that puts the puck $share of the way down the visible map (more road ahead at
	 * speed: nav-smooth lookAheadShare), centred across it. The visible area is measured when
	 * the layout changes, never per frame.
	 */
	function cameraPadding(share = 0.35) {
		const area = layout.area ?? visibleMap();
		const visible = Math.max(0, innerHeight - area.top - area.bottom);

		return { top: area.top + visible * share, bottom: area.bottom + 8, left: area.left, right: area.right };
	}

	/* --- Smooth movement: every frame, between fixes (nav-smooth.js) ------------------------ */

	const smooth = {
		smoother: new RouteSmoother(engine.route),
		camera: new CameraSmoother(),
		frames: new FrameStats(),
		raf: 0,
		running: false,
		pose: null,
		accuracy: null,
		haloPx: -1,
	};

	/** Starts the frame loop (after Go, and when the page is shown again). */
	function startFrames() {
		if (smooth.running || !map || document.hidden) {
			return;
		}

		smooth.running = true;
		smooth.raf = requestAnimationFrame(frame);
	}

	function stopFrames() {
		smooth.running = false;
		cancelAnimationFrame(smooth.raf);
		smooth.frames.pause();
	}

	function frame(now) {
		if (!smooth.running) {
			return;
		}

		smooth.raf = requestAnimationFrame(frame);
		smooth.frames.add(now);
		const pose = smooth.smoother.frame(now);

		if (!pose) {
			return;
		}

		smooth.pose = pose;
		puck.setLngLat(pose.point);

		if (pose.heading !== null) {
			puck.setRotation(pose.heading);
		}

		drawHalo(pose);

		if (state.following) {
			followFrame(pose, now);
		}
	}

	/** The camera for this frame: on the vehicle, eased bearing, zoom by speed and for the coming turn. */
	function followFrame(pose, now) {
		const progress = state.progress;
		const next = progress?.nextIndex != null ? engine.route.maneuvers[progress.nextIndex] : null;
		const toTurn = next && !next.isDestination && pose.alongM !== null ? Math.max(0, next.at - pose.alongM) : Infinity;
		const speed = pose.speedMps ?? 0;
		const camera = smooth.camera.step({
			bearing: speed > THRESHOLDS.stoppedMps ? pose.heading : null,
			zoom: targetZoom(speed, toTurn),
			share: lookAheadShare(speed),
		}, now);

		map.jumpTo({ center: pose.point, bearing: camera.bearing, pitch: 50, zoom: camera.zoom, padding: cameraPadding(camera.share) });
	}

	/** The accuracy halo: shown only once it is bigger than the icon (a poor fix). */
	function drawHalo(pose) {
		const accuracy = smooth.accuracy;
		const element = puck.getElement();
		const px = accuracy ? Math.round((2 * accuracy) / metresPerPixel(pose.point[1], map.getZoom())) : 0;

		if (Math.abs(px - smooth.haloPx) >= 2) {
			smooth.haloPx = px;
			element.style.setProperty('--halo', `${Math.min(px, 600)}px`);
		}
	}

	/** Back on the vehicle at once: the next frame jumps, and before the drive the camera is placed now. */
	function follow(instant = true) {
		if (!map || !state.following) {
			return;
		}

		if (instant) {
			smooth.camera.reset();
		}

		if (!smooth.running && smooth.pose) {
			followFrame(smooth.pose, performance.now());
		}
	}

	function stopFollowing() {
		state.following = false;
		el.recenter.hidden = false;
		scheduleRecenter();
	}

	function scheduleRecenter() {
		clearTimeout(state.recenterTimer);
		state.recenterTimer = setTimeout(recenter, 15000);
	}

	function recenter() {
		clearTimeout(state.recenterTimer);
		clearMessage('lookahead-item');
		lookLayer?.select(null);
		state.following = true;
		el.recenter.hidden = true;
		el.overview.setAttribute('aria-pressed', 'false');
		follow(true);
	}

	function overview() {
		if (!map) {
			return;
		}

		if (el.overview.getAttribute('aria-pressed') === 'true') {
			recenter();
			return;
		}

		stopFollowing();
		el.overview.setAttribute('aria-pressed', 'true');
		const ahead = splitRoute(engine.route, engine.alongM).ahead;
		const bounds = ahead.reduce((box, point) => box.extend(point), new maplibregl.LngLatBounds(ahead[0], ahead[0]));
		const area = visibleMap();
		// MapLibre adds fitBounds' padding to the padding the follow camera left on the map; both
		// together are more than the screen at large text sizes, and the fit then silently does
		// nothing. Recenter sets the follow padding again.
		map.jumpTo({ bearing: 0, pitch: 0, padding: { top: 0, bottom: 0, left: 0, right: 0 } });
		fitTo(map, bounds, { top: area.top + 24, bottom: area.bottom + 24, left: area.left + 24, right: layout.wide ? area.right + 24 : 80 });
	}

	el.recenter.addEventListener('click', recenter);
	el.overview.addEventListener('click', overview);

	/* --- Banner and trip figures ---------------------------------------------- */

	/** The banner's name for a maneuver: the street as signs write it ("S Broadway St"). */
	function maneuverName(maneuver) {
		if (maneuver.isDestination) {
			// The end of the route: the stop on the way while there is one.
			return headingToStop() ? data.stop.label : destination.label;
		}

		const street = maneuver.street_names?.[0];
		return street ? shortStreetName(street) : maneuver.instruction;
	}

	function renderBanner(progress) {
		const maneuvers = engine.route.maneuvers;
		const next = progress.nextIndex !== null ? maneuvers[progress.nextIndex] : maneuvers[maneuvers.length - 1];
		el.arrow.setAttribute('href', `#${MANEUVER_ICONS[next.type] ?? 'mv-straight'}`);

		const exits = next.type === 'roundabout_enter' ? next.roundabout_exit_count : null;
		el.exitCount.hidden = !exits;
		el.exitCount.textContent = exits ? String(exits) : '';

		el.distance.textContent = progress.distanceToNextM < 15 ? 'Now' : formatDistance(progress.distanceToNextM, units);
		el.street.textContent = maneuverName(next);

		const then = progress.thenIndex !== null ? maneuvers[progress.thenIndex] : null;
		el.then.hidden = then === null;

		if (then) {
			el.thenArrow.setAttribute('href', `#${MANEUVER_ICONS[then.type] ?? 'mv-straight'}`);
			el.thenText.textContent = maneuverName(then);
		}

		if (state.announcedIndex !== next.index) {
			state.announcedIndex = next.index;
			el.live.textContent = next.instruction;
		}
	}

	function renderTrip(progress) {
		el.eta.textContent = new Date(Date.now() + progress.remainingS * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
		el.timeLeft.textContent = formatDuration(progress.remainingS);
		el.distanceLeft.textContent = formatDistance(progress.remainingM, units);
	}

	/**
	 * The speed display: how fast the car is going, and the posted limit where it is (the
	 * route's, from OpenStreetMap through the server). No sign where the limit isn't known; the
	 * speed turns red at 3 mph (5 km/h) over. Once the drive is under way only.
	 */
	function renderSpeed(progress) {
		if (!state.driving || state.finished) {
			return;
		}

		const speed = speedNumber(progress.speed ?? 0, units);
		const limit = progress.speedLimitKph ? limitNumber(progress.speedLimitKph, units) : null;

		el.speedNow.textContent = String(speed);
		el.speedSign.hidden = limit === null;
		el.speedLimit.textContent = limit === null ? '' : String(limit);
		el.speed.dataset.over = overLimit(speed, limit, units) ? 'true' : 'false';
		el.speed.hidden = false;
	}

	function renderSteps() {
		const maneuvers = engine.route.maneuvers;
		const from = state.progress?.nextIndex ?? 1;
		el.steps.replaceChildren(...maneuvers.slice(from).map((maneuver) => {
			const row = document.createElement('li');
			row.className = 'list-row';
			const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
			icon.setAttribute('class', 'nav-step-arrow');
			icon.setAttribute('aria-hidden', 'true');
			const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
			use.setAttribute('href', `#${MANEUVER_ICONS[maneuver.type] ?? 'mv-straight'}`);
			icon.append(use);
			const text = Object.assign(document.createElement('span'), { className: 'list-main', textContent: maneuver.instruction });
			const distance = Object.assign(document.createElement('span'), { className: 'text-sm text-muted nums', textContent: formatDistance(Math.max(0, maneuver.at - engine.alongM), units) });
			row.append(icon, text, distance);
			return row;
		}));
	}

	function renderPredrive() {
		const duration = data.route.duration_s ?? engine.route.durationS;
		$('[data-predrive-eta]').textContent = new Date(Date.now() + duration * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
		$('[data-predrive-duration]').textContent = formatDuration(duration);
		$('[data-predrive-distance]').textContent = formatDistance(data.route.distance_m ?? engine.route.total, units);
		el.eta.textContent = $('[data-predrive-eta]').textContent;
		el.timeLeft.textContent = formatDuration(duration);
		el.distanceLeft.textContent = formatDistance(data.route.distance_m ?? engine.route.total, units);
	}

	/* --- Safety lock ------------------------------------------------------------ */

	/** Tells the map screens in this browser whether 3D is allowed (drive-state.js); never the position. */
	function reportDrive() {
		if (state.driving && !state.finished) {
			publishReport({ id: data.session_id, moving: state.moving, passenger: state.passenger });
		}
	}

	function applyLock() {
		const locked = state.moving && !state.passenger;
		screen.dataset.locked = locked ? 'true' : 'false';
		reportDrive();

		screen.querySelectorAll('[data-lockable], .nav-side [data-deck-theme]').forEach((control) => {
			control.disabled = locked;
		});

		// Passenger mode can only be switched on while stopped; it can always be switched off.
		el.passenger.disabled = state.moving && !state.passenger;
		el.passenger.setAttribute('aria-pressed', state.passenger ? 'true' : 'false');

		if (locked) {
			el.dialogs.steps?.close();
			el.dialogs.clearance?.close();
			el.dialogs.lookahead?.close();
			el.dialogs.overnight?.close();
			el.dialogs.battle?.close();
		}

		// Reservation links open only when stopped (not in Passenger mode while moving either).
		renderOvernightLinks();

		// Resume and the typed box depend on the lock.
		if (battle.panel && battle.host) {
			battle.panel.render(battle.host.snapshot());
		}

		battleTyped();
	}

	el.passenger.addEventListener('click', () => {
		if (!state.passenger && state.moving) {
			return;
		}

		state.passenger = !state.passenger;
		record('passenger', { on: state.passenger });
		applyLock();
		window.Deck?.toast({ kind: 'info', title: state.passenger ? 'Passenger mode on' : 'Passenger mode off', text: state.passenger ? 'Every control works while moving, for whoever is not driving.' : '' });
	});

	/** A tap on a locked control says why nothing happened (at most every few seconds). */
	let lockExplainedAt = 0;
	function explainLock() {
		if (Date.now() - lockExplainedAt < 4000) {
			return;
		}

		lockExplainedAt = Date.now();
		window.Deck?.toast({
			kind: 'info',
			title: 'Locked while moving',
			text: 'Stop to use these, or turn on Passenger mode (the people button) while stopped.',
		});
	}

	// A disabled button ignores taps (Deck gives it pointer-events: none), so a tap on a locked
	// control lands on the rail itself.
	el.side.addEventListener('click', (event) => {
		if (screen.dataset.locked === 'true' && !event.target.closest('button:not([disabled])')) {
			explainLock();
		}
	});

	el.stepsOpen?.addEventListener('click', () => {
		renderSteps();
		el.dialogs.steps.showModal();
	});
	el.clearanceOpen?.addEventListener('click', () => el.dialogs.clearance.showModal());

	/* --- Voice ------------------------------------------------------------------ */

	function renderMute() {
		el.mute.setAttribute('aria-pressed', voice.muted ? 'true' : 'false');
		el.muteLabel.textContent = voice.muted ? 'Unmute' : 'Mute';
		el.mute.title = el.muteLabel.textContent;
		el.mute.disabled = !voice.available;
	}

	el.mute.addEventListener('click', () => {
		voice.setMuted(!voice.muted);
		record('mute', { muted: voice.muted });
	});
	voice.onChange(renderMute);
	renderMute();

	/* --- Engine events ------------------------------------------------------------- */

	engine.on('progress', (progress) => {
		if (progress.poor) {
			// Nothing moves on it: the vehicle carries on where it was drawn, faint, with a halo
			// as wide as the fix is unsure.
			smooth.accuracy = progress.accuracy ?? null;
			if (puck) {
				puck.getElement().dataset.poor = '';
			}
			return;
		}

		state.progress = progress;
		const wasMoving = state.moving;
		state.moving = (progress.speed ?? 0) > THRESHOLDS.movingMps;

		if (wasMoving !== state.moving) {
			applyLock();
		}

		// The frame loop draws the vehicle and camera from here (nav-smooth.js).
		smooth.accuracy = progress.accuracy ?? null;
		smooth.smoother.fix({
			onRoute: progress.onRoute,
			alongM: progress.alongM,
			position: progress.position,
			speedMps: progress.speed ?? 0,
			heading: progress.fixHeading ?? progress.heading ?? null,
		}, performance.now());

		if (puck) {
			delete puck.getElement().dataset.poor;
		}

		if (document.hidden) {
			return;
		}

		if (!smooth.running && puck) {
			// Before Go, or with no animation running: draw this fix as it is.
			const pose = smooth.smoother.frame(performance.now());
			puck.setLngLat(pose.point);
			puck.setRotation(pose.heading ?? 0);
			smooth.pose = pose;
		}

		renderBanner(progress);
		renderTrip(progress);
		renderSpeed(progress);
		layers?.setProgress(engine.route, progress.alongM);
		lookAheadTick(progress);
		discoveryTick(progress);
	});

	engine.on('announce', ({ text, kind, maneuverIndex }) => {
		record('announce', { text, kind, maneuverIndex });
		voice.speak(text, kind);
	});

	engine.on('maneuverchange', ({ index }) => record('maneuverchange', { index }));

	engine.on('offroute', (detail) => {
		record('offroute', { reason: detail.reason });
		voice.speak('Rerouting.', 'now');
		requestReroute();
	});

	engine.on('rerouted', () => {
		record('rerouted', { maneuvers: engine.route.maneuvers.length });
		smooth.smoother.setRoute(engine.route);
		layers?.setRoute(engine.route, 0);
		state.announcedIndex = null;

		// The old list was measured along the old route. The server already has the new one.
		look.items = [];
		look.policy.reset();
		renderLookAhead();
		// Traffic too, whatever its interval: the old incidents were placed on the old route.
		refreshLookAhead('reroute', true);
		// Fun facts: the new route has its own state lines, towns and landmarks.
		discovery.scheduler.reset();
		discovery.policy.reset();
		refreshDiscovery('reroute');
		prepareDiscovery('reroute');
	});

	engine.on('gpslost', () => {
		record('gpslost');
		el.gpsLost.hidden = false;
		screen.dataset.gps = 'lost';
		if (puck) {
			puck.getElement().dataset.gps = 'lost';
		}
		// A speed from before the signal went is not the speed now.
		el.speed.hidden = true;
	});

	engine.on('gpsrestored', () => {
		record('gpsrestored');
		el.gpsLost.hidden = true;
		delete screen.dataset.gps;
		if (puck) {
			delete puck.getElement().dataset.gps;
		}
	});

	// At a stop on the way the drive goes on (tomorrow, say); at the destination it ends.
	engine.on('arrived', (detail) => (headingToStop() ? arriveAtStop(detail) : finish(detail)));

	/* --- Rerouting ------------------------------------------------------------------ */

	async function requestReroute() {
		if (state.rerouting || state.finished) {
			return;
		}

		state.rerouting = true;
		clearTimeout(state.retryTimer);
		const [lng, lat] = engine.lastFix.point;
		const body = {
			lat: Number(lat.toFixed(6)),
			lng: Number(lng.toFixed(6)),
			heading: Number.isFinite(engine.heading) ? Math.round(engine.heading) : null,
			speed: Number(engine.speedMps.toFixed(1)),
		};
		record('reroute-request', { heading: body.heading, speed: body.speed });
		el.street.textContent = 'Finding a new route…';

		const response = await api(`/api/navigation/${data.session_id}/reroute`, body);
		state.rerouting = false;

		if (state.finished) {
			return;
		}

		if (response.ok) {
			clearMessage('reroute');
			engine.setRoute(response.data.route);
			sim?.setRoute(engine.route.coordinates);
			record('reroute-ok', { reroute_count: response.data.reroute_count });
			return;
		}

		if (response.status === 404 || response.status === 409) {
			sessionGone(response.status);
			return;
		}

		// Keep driving the old route, and try again.
		const wait = Math.max(3, Number(response.data.retry_after) || 10);
		record('reroute-failed', { status: response.status });
		showMessage('reroute', {
			tone: 'warn',
			title: 'Couldn\'t reroute',
			text: `${response.data.error ?? 'No new route yet.'} Keeping the old route; trying again in ${wait} s.`,
		});
		state.retryTimer = setTimeout(() => {
			if (engine.isOffRoute && !state.finished) {
				requestReroute();
			} else {
				clearMessage('reroute');
			}
		}, wait * 1000);
	}

	/* --- Starting, arriving and ending ---------------------------------------------- */

	function clock() {
		return sim ? sim.now() : Date.now();
	}

	function onFix(fix) {
		state.latestFix = fix;

		// Arrived at a stop: fixes only tell whether the vehicle has parked yet.
		if (stopVisit.active) {
			stopVisit.watch(fix);
			return;
		}

		engine.update(fix);
	}

	function startGps() {
		if (native) {
			// The app's GPS: its foreground service keeps fixes coming with the screen off.
			state.fixSource = new NativeFixSource(native, { title: 'Waypoint is navigating', text: `To ${destination.label}. Tap to return to your directions.` });
			state.fixSource.start(onFix, appLocationProblem).catch(() => appLocationProblem('unavailable'));
			record('gps', { source: 'app' });
			return;
		}

		if (!window.isSecureContext) {
			locationProblem('insecure');
			return;
		}

		if (!('geolocation' in navigator)) {
			locationProblem('unsupported');
			return;
		}

		state.watchId = navigator.geolocation.watchPosition(
			(position) => onFix({
				lat: position.coords.latitude,
				lng: position.coords.longitude,
				accuracy: position.coords.accuracy,
				heading: Number.isFinite(position.coords.heading) ? position.coords.heading : null,
				speed: Number.isFinite(position.coords.speed) ? position.coords.speed : null,
				timestamp: position.timestamp,
			}),
			(error) => {
				// Unavailable and timeout are a weak signal: "Searching for GPS" covers them.
				if (error.code === 1) {
					locationProblem('denied');
				}
			},
			{ enableHighAccuracy: true, maximumAge: 0, timeout: 20000 },
		);
	}

	const LOCATION_PROBLEMS = {
		insecure: ['Navigation needs a secure connection', 'Browsers only share your location with https sites. Open this page over https.'],
		unsupported: ['This browser can\'t share your location', 'Navigation needs your location. Try another browser.'],
		denied: ['Location access is off for Waypoint', 'Allow location for this site in your browser\'s settings, then reload this page.'],
	};

	function locationProblem(reason) {
		const [title, text] = LOCATION_PROBLEMS[reason];
		record('location-problem', { reason });
		screen.dataset.location = reason;
		const actions = [{ label: 'Reload', onClick: () => location.reload() }];

		if (data.debug) {
			actions.push({ label: 'Simulate instead', href: `/navigate/${data.session_id}?simulate=1` });
		}

		showMessage('location', { tone: 'bad', title, text, actions });
		el.street.textContent = 'Waiting for your location';
	}

	const APP_LOCATION_PROBLEMS = {
		denied: ['Location is off for Waypoint', 'Allow location for Waypoint in its settings (Permissions, Location, "Allow only while using the app" with Precise on), then come back.', 'app'],
		'services-off': ['Your phone\'s location is off', 'Turn on Location in your phone\'s settings, then come back.', 'location'],
		unavailable: ['GPS didn\'t start', 'Waypoint couldn\'t start your phone\'s GPS. Reload this page to try again.', 'app'],
	};

	/** The app's GPS can't run mid-drive: what is off, and the way to turn it back on. */
	function appLocationProblem(reason) {
		const [title, text, settings] = APP_LOCATION_PROBLEMS[reason] ?? APP_LOCATION_PROBLEMS.unavailable;
		record('location-problem', { reason, source: 'app' });
		screen.dataset.location = reason;
		const actions = [
			{ label: 'Open settings', onClick: () => openAppSettings(native, settings) },
			{ label: 'Reload', onClick: () => location.reload() },
		];

		if (data.debug) {
			actions.push({ label: 'Simulate instead', href: `/navigate/${data.session_id}?simulate=1` });
		}

		showMessage('location', { tone: 'bad', title, text, actions });
		el.street.textContent = 'Waiting for your location';
	}

	function startSim() {
		sim = new NavSim({ coordinates: engine.route.coordinates, mph: simSpeed, multiplier: simFast ? 4 : 1, onFix });
		// Dead reckoning runs on the simulator's clock too.
		smooth.smoother.timeScale = simFast ? 4 : 1;
		sim.start();
	}

	async function keepAwake() {
		if (!awake.supported) {
			wakeTip();
			return;
		}

		try {
			await awake.acquire();
			record('wakelock', { held: true, source: awake.native ? 'app' : 'browser' });
		} catch (error) {
			record('wakelock', { held: false });
			wakeTip();
		}
	}

	function wakeTip() {
		try {
			if (localStorage.getItem('waypoint-nav-wake-tip') === '1') {
				return;
			}
			localStorage.setItem('waypoint-nav-wake-tip', '1');
		} catch (error) {
			// No storage: show it every drive rather than never.
		}

		showMessage('wake', {
			tone: 'info',
			title: 'Keep your screen on',
			text: 'This browser can\'t stop your screen from sleeping. Set your phone\'s auto-lock to Never while driving.',
			actions: [{ label: 'OK', onClick: () => clearMessage('wake') }],
		});
	}

	/** Starts guidance: what the Go tap does once the drive may start. */
	function goLive() {
		// Inside this tap: browsers allow speech, and the screen lock, only after a touch.
		voice.unlock();
		keepAwake();

		state.driving = true;
		screen.dataset.state = 'driving';
		el.predrive.hidden = true;
		renderAsk();
		record('go', { simulate: data.simulate, app: native !== null });

		if (!voice.available) {
			showMessage('speech', { tone: 'info', title: 'Voice guidance isn\'t available', text: 'This browser can\'t speak. Follow the banner at the top.' });
		} else if (native) {
			nativeSpeechAvailable(native).then((available) => {
				if (!available) {
					showMessage('speech', { tone: 'info', title: 'Voice guidance isn\'t available', text: 'This phone has no text-to-speech voice. Install or turn on "Speech Services by Google", then reload. Follow the banner meanwhile.' });
				}
			});
		}

		if (data.simulate) {
			startSim();
		} else {
			startGps();
		}

		state.tickTimer = setInterval(() => engine.tick(clock()), 250);
		startFrames();
		state.reportTimer = setInterval(reportDrive, HEARTBEAT_MS);
		applyLock();
		refreshLookAhead('start');
		// Facts for the next 90 minutes are made ready in the background, then fetched.
		prepareDiscovery('start');
		refreshDiscovery('start');
		battle.host?.start();
	}

	/* The app's permission steps (native-bridge.js prepareNativeDrive), in #app-location-dialog:
	 * an explanation before Android first asks, and a way on from every refusal. */
	const appPermissions = {
		explain: () => askApp('explain'),
		problem: (step) => askApp(step),
		returned: () => new Promise((resolve) => {
			const back = () => {
				if (document.visibilityState === 'visible') {
					document.removeEventListener('visibilitychange', back);
					resolve();
				}
			};
			document.addEventListener('visibilitychange', back);
		}),
		notificationsOff: () => showMessage('notifications', {
			tone: 'info',
			title: 'The navigating notification is off',
			text: 'Guidance still works with the screen off, but Android won\'t show the "Waypoint is navigating" notification while it does. Turn on notifications for Waypoint to see it.',
			actions: [
				{ label: 'Open settings', onClick: () => { clearMessage('notifications'); openAppSettings(native, 'notifications'); } },
				{ label: 'OK', onClick: () => clearMessage('notifications') },
			],
		}),
	};

	/** Shows one step of the dialog; resolves its button's action (explain: true for Continue). */
	function askApp(step) {
		const dialog = el.dialogs.appLocation;
		dialog.querySelectorAll('[data-app-step]').forEach((section) => {
			section.hidden = section.dataset.appStep !== step;
		});
		record('app-permission-step', { step });

		return new Promise((resolve) => {
			let settled = false;
			const done = (action) => {
				if (settled) {
					return;
				}
				settled = true;
				dialog.removeEventListener('click', onClick);
				dialog.removeEventListener('close', onClose);
				if (dialog.open) {
					dialog.close();
				}
				resolve(step === 'explain' ? action === 'continue' : action);
			};
			const onClick = (event) => {
				const button = event.target.closest('[data-app-action]');
				if (button) {
					done(button.dataset.appAction);
				}
			};
			const onClose = () => done('cancel');

			dialog.addEventListener('click', onClick);
			dialog.addEventListener('close', onClose);
			dialog.showModal();
		});
	}

	let preparing = false;

	async function startInApp() {
		if (preparing) {
			return;
		}

		preparing = true;
		el.go.disabled = true;

		try {
			if (await prepareNativeDrive(native, appPermissions)) {
				goLive();
			}
		} catch (error) {
			// The app didn't answer: start anyway, and the drive says if GPS can't run.
			record('app-permissions-failed', { error: String(error?.message ?? error) });
			goLive();
		} finally {
			preparing = false;
			el.go.disabled = false;
		}
	}

	el.go.addEventListener('click', () => {
		// In the app, a real drive asks for what it needs first. A simulated one needs no GPS.
		if (native && !data.simulate) {
			startInApp();
			return;
		}

		goLive();
	});

	el.cancel.addEventListener('click', async () => {
		el.cancel.disabled = true;
		clearReport(data.session_id);
		await api(`/api/navigation/${data.session_id}/end`, { status: 'abandoned', distance_driven_m: 0 }, { keepalive: true });
		location.assign('/map');
	});

	function stopSources() {
		sim?.stop();
		stopFrames();
		clearInterval(state.tickTimer);
		clearInterval(state.reportTimer);
		clearTimeout(state.retryTimer);
		clearReport(data.session_id);

		if (state.watchId !== null) {
			navigator.geolocation.clearWatch(state.watchId);
			state.watchId = null;
		}

		// In the app: the watcher, the notification and the drive's wake lock go at once.
		state.fixSource?.stop();
		state.fixSource = null;

		awake.release();
	}

	// Leaving or reloading the page mid-drive stops the app's GPS too (the app also does this
	// itself when a page starts loading, in case this never runs).
	window.addEventListener('pagehide', () => {
		state.fixSource?.stop();
		state.fixSource = null;
	});

	async function finish({ text, distanceDrivenM }) {
		if (state.finished) {
			return;
		}

		state.finished = true;
		state.moving = false;
		applyLock();
		stopSources();
		stopAsk();
		renderUpNext();
		record('arrived', { distanceDrivenM: Math.round(distanceDrivenM) });
		voice.speak(text, 'now');
		battle.host?.endGame();

		screen.dataset.state = 'arrived';
		el.speed.hidden = true;
		el.arrived.hidden = false;
		el.arrivedSummary.textContent = `${formatDistance(distanceDrivenM, units)} driven.`;

		const response = await api(`/api/navigation/${data.session_id}/end`, { status: 'completed', distance_driven_m: Math.round(distanceDrivenM) }, { keepalive: true });
		record('ended', { status: response.data?.session?.status ?? null });
	}

	el.endOpen.addEventListener('click', () => el.dialogs.end.showModal());
	el.endConfirm.addEventListener('click', async () => {
		el.endConfirm.disabled = true;
		state.finished = true;
		stopSources();
		await api(`/api/navigation/${data.session_id}/end`, { status: 'abandoned', distance_driven_m: Math.round(engine.distanceDrivenM) }, { keepalive: true });
		location.assign('/map');
	});

	/** The server says this drive is gone (404) or already over (409). */
	function sessionGone(status) {
		state.finished = true;
		stopSources();
		record('session-gone', { status });
		showMessage('session', {
			tone: 'bad',
			title: status === 404 ? 'This drive wasn\'t found' : 'This drive has ended',
			text: 'Guidance has stopped. Start again from the map.',
			actions: [{ label: 'Back to the map', href: '/map' }],
		});
	}

	/* --- Coming back to the page ---------------------------------------------------- */

	document.addEventListener('visibilitychange', () => {
		// Screen off, or the app in the background: nothing is drawn, so nothing animates.
		if (document.visibilityState !== 'visible') {
			stopFrames();
			return;
		}

		if (!state.driving || state.finished) {
			return;
		}

		// The lock is dropped whenever the page is hidden.
		keepAwake();

		// Draw where the car is now, straight away, from the latest fix.
		if (state.progress) {
			renderBanner(state.progress);
			renderTrip(state.progress);
			layers?.setProgress(engine.route, state.progress.alongM);
		}

		// The vehicle goes straight to the latest fix (no catching up on screen), and moves on.
		smooth.smoother.settle(performance.now());
		smooth.camera.reset();
		startFrames();

		if (!sim && state.watchId !== null) {
			navigator.geolocation.getCurrentPosition((position) => onFix({
				lat: position.coords.latitude,
				lng: position.coords.longitude,
				accuracy: position.coords.accuracy,
				heading: Number.isFinite(position.coords.heading) ? position.coords.heading : null,
				speed: Number.isFinite(position.coords.speed) ? position.coords.speed : null,
				timestamp: position.timestamp,
			}), () => {}, { enableHighAccuracy: true, maximumAge: 0, timeout: 5000 });
		}
	});

	/* --- Look Ahead ----------------------------------------------------------------- */

	const look = {
		items: [],
		notes: [],
		attribution: null,
		failed: false,
		fetching: false,
		// Weather every 5 min / 10 mi; traffic every TRAFFIC_DRIVE_REFRESH_MINUTES; both after a reroute.
		policy: new LookAheadSchedule({ trafficEveryMs: (data.traffic_refresh_minutes ?? 10) * 60000 }),
		trafficUnavailable: false,
		announcer: new LookAheadAnnouncer({ units, categories: data.spoken_categories ?? undefined }),
		upNextKey: null,
	};

	/** Asks for the next 100 miles from where the car is along the route: the distance alone. */
	async function refreshLookAhead(reason, traffic = true) {
		if (look.fetching || state.finished) {
			return;
		}

		look.fetching = true;
		const version = engine.routeVersion;
		const progress = Math.max(0, Math.round(engine.alongM));
		// Counted from the attempt, so a failing server is asked again in 5 min, not every second.
		look.policy.fetched(clock(), engine.distanceDrivenM, { traffic });
		record('lookahead-request', { reason, progress_m: progress, traffic });

		const response = await getJson(`/api/navigation/${data.session_id}/lookahead?progress_m=${progress}&traffic=${traffic ? 1 : 0}`);
		look.fetching = false;

		if (state.finished) {
			return;
		}

		if (version !== engine.routeVersion) {
			// Rerouted while asking: this answer is for the old route.
			refreshLookAhead('reroute', true);
			return;
		}

		if (!response.ok) {
			record('lookahead-failed', { status: response.status });
			look.failed = look.items.length === 0;
			renderLookAhead();
			return;
		}

		applyLookAhead(response.data);
	}

	function applyLookAhead(payload) {
		const refreshedTraffic = payload.traffic?.refreshed !== false;
		// A weather-only refresh keeps the traffic items, attribution and outage from the last one.
		look.items = mergeRefresh(look.items, payload);
		look.notes = payload.notes ?? [];

		if (refreshedTraffic) {
			look.attribution = payload.traffic?.enabled ? payload.traffic.attribution : null;
			look.trafficUnavailable = payload.traffic?.enabled === true && payload.traffic.available === false;
		} else if (look.trafficUnavailable && !look.notes.includes('Some info unavailable')) {
			look.notes = [...look.notes, 'Some info unavailable'];
		}

		look.failed = false;
		record('lookahead', { count: look.items.length, reroute_count: payload.reroute_count, notes: look.notes, ids: look.items.map((item) => item.id), traffic: refreshedTraffic });
		renderLookAhead();
	}

	/**
	 * The Up Next strip: the next three items as icon, distance and a word or three, large, to
	 * read at a glance. Read-only: nothing in it is a control. Redrawn only when its text changes.
	 */
	function renderUpNext() {
		const along = smooth.pose?.alongM ?? engine.alongM;
		const next = state.driving ? upNext(look.items, along) : [];
		const rows = next.map((item) => ({ icon: item.icon, text: upNextText(item, units), severity: item.severity, kind: item.kind }));
		const key = rows.map((row) => `${row.icon}${row.text}${row.severity}`).join('|');

		if (key === look.upNextKey) {
			return;
		}

		look.upNextKey = key;
		el.upNext.hidden = rows.length === 0;
		requestAnimationFrame(fitUpNext);
		el.upNext.replaceChildren(...rows.map((row) => {
			const li = document.createElement('li');
			li.className = 'nav-upnext-item';
			li.dataset.severity = row.severity;
			li.dataset.kind = row.kind;
			const icon = Object.assign(document.createElement('span'), { className: 'emoji nav-upnext-icon', textContent: row.icon });
			icon.setAttribute('aria-hidden', 'true');
			li.append(icon, Object.assign(document.createElement('span'), { className: 'nav-upnext-text truncate nums', textContent: row.text }));
			return li;
		}));
	}

	/**
	 * On a short, wide screen the strip shares the left column with the trip card: items that
	 * would run under it are left out (the nearest always shows).
	 */
	function fitUpNext() {
		const items = [...el.upNext.children];
		items.forEach((item) => {
			item.hidden = false;
		});

		if (!layout.wide || items.length < 2) {
			return;
		}

		const limit = el.bottom.getBoundingClientRect().top - 4;
		let hiding = false;

		for (const item of items.slice(1)) {
			hiding = hiding || item.getBoundingClientRect().bottom > limit;
			item.hidden = hiding;
		}
	}

	function renderLookAhead() {
		renderUpNext();
		lookLayer?.setItems(look.items, engine.alongM);

		if (el.dialogs.lookahead.open) {
			renderLookList();
		}
	}

	function renderLookList() {
		const count = renderList(el.lookList, look.items, { units, alongM: engine.alongM, onSelect: showLookAheadItem });
		const status = look.failed
			? 'Look Ahead isn\'t available right now. Guidance is unaffected.'
			: [look.fetching && count === 0 ? 'Loading…' : '', ...look.notes].filter(Boolean).join(' · ');
		el.lookStatus.textContent = status;
		el.lookStatus.hidden = status === '';
		el.lookAttribution.textContent = look.attribution ?? '';
		el.lookAttribution.hidden = !look.attribution;
	}

	function openLookAhead() {
		if (screen.dataset.locked === 'true') {
			explainLock();
			return;
		}

		renderLookList();
		el.dialogs.lookahead.showModal();
		record('lookahead-open');
	}

	/** From the list or a marker: the map goes to the item and a card says what it is. */
	function showLookAheadItem(item) {
		el.dialogs.lookahead.close();
		const distance = formatDistance(Math.max(0, item.along_m - engine.alongM), units);
		const eta = formatEta(item.eta);

		if (map) {
			stopFollowing();
			el.overview.setAttribute('aria-pressed', 'false');
			lookLayer?.select(item.id);
			map.easeTo({ center: [item.lng, item.lat], zoom: 13.5, bearing: 0, pitch: 0, padding: cameraPadding(), duration: 600 });
		}

		showMessage('lookahead-item', {
			tone: item.severity === 'warning' ? 'bad' : item.severity === 'notice' ? 'warn' : 'info',
			title: `${item.icon} ${item.title}`,
			text: [`${distance} ahead${eta ? `, about ${eta}` : ''}`, item.detail, `Source: ${item.source}`].filter(Boolean).join(' · '),
			actions: [{ label: 'Back to driving', onClick: recenter }],
		});
		record('lookahead-show', { id: item.id });
	}

	el.lookOpen.addEventListener('click', openLookAhead);

	/** On every fix: refresh when due, keep the chip's distance current, speak what is due. */
	function lookAheadTick(progress) {
		if (!state.driving || state.finished) {
			return;
		}

		const due = look.policy.due(clock(), engine.distanceDrivenM);

		if (due) {
			refreshLookAhead('interval', due.traffic);
		}

		renderUpNext();
		speakLookAhead(progress);
	}

	function speakLookAhead(progress) {
		// Off in settings, or guidance is being said: never start over it. Road Battle's lines
		// don't count: an alert goes before them (and waits while a round is in play).
		if (!data.spoken_alerts || look.items.length === 0 || voice.busyWithGuidance) {
			return;
		}

		// Ask is listening: an alert now would end the listen (and be heard as the question).
		// It waits; a turn prompt doesn't.
		if (ask.active) {
			return;
		}

		const next = progress.nextIndex !== null ? engine.route.maneuvers[progress.nextIndex] : null;
		const due = look.announcer.due(look.items, {
			alongM: progress.alongM,
			distanceToNextM: next ? progress.distanceToNextM : Infinity,
			speedMps: progress.speed ?? 0,
			nextAlertSaid: next ? engine.spoken.has(engine.key(next.index, 'alert')) : false,
			drivenM: engine.distanceDrivenM,
		});

		if (!due) {
			return;
		}

		// Once per item, muted or not: unmuting later does not bring old alerts back.
		look.announcer.markSpoken(due, engine.distanceDrivenM);
		record('lookahead-alert', { id: due.id, text: due.text, muted: voice.muted });
		// A road closure is urgent: it cuts into a Road Battle round like a turn prompt does.
		voice.speak(due.text, 'lookahead', { urgent: due.kind === 'closure' });
	}

	/* --- Road Battle ----------------------------------------------------------------- */

	const battle = {
		host: null,
		panel: null,
		summary: null,
		// In the app: Android's recognizer, on the phone itself when it has English installed.
		onDevice: false,
		listener: new SpeechListener({ lang: 'en-US', onActive: microphoneActive, ...(native?.recognition ? { Recognition: nativeRecognition(native, { onDevice: () => battle.onDevice }) } : {}) }),
	};

	if (native?.recognition) {
		onDeviceSpeech(native, 'en-US').then((installed) => {
			battle.onDevice = installed;
		});
	}

	/* --- Ask: "what's ahead?" ----------------------------------------------------------- */

	/**
	 * The microphone opens only on a tap of Ask (or while Road Battle is listening anyway, whose
	 * microphone hears the same question). It shares Road Battle's listener, so the two never
	 * run at once: a game that starts listening takes over, and still answers the question.
	 * Without speech recognition, or with the microphone off, the tap itself is the question.
	 */
	const ask = { active: false, timer: null, onText: null };
	const ASK_LISTEN_MS = 7000;

	function renderAsk() {
		el.ask.hidden = !state.driving || state.finished;
		el.ask.setAttribute('aria-pressed', ask.active ? 'true' : 'false');
		el.askLabel.textContent = ask.active ? 'Listening…' : 'Ask';
	}

	function stopAsk() {
		clearTimeout(ask.timer);

		if (ask.active && battle.listener.onText === ask.onText) {
			battle.listener.stop();
		}

		// How the listen went, counted (never the words).
		if (ask.active) {
			listen.outcomes.add('ask', ask.outcome ?? (ask.unclear ? 'low_confidence' : 'not_heard'));
		}

		ask.active = false;
		renderAsk();
	}

	/** Speaks the next three Look Ahead items. Any turn instruction still comes first. */
	function sayWhatsAhead(source = 'ask') {
		const text = whatsAheadText(look.items, smooth.pose?.alongM ?? engine.alongM, { units, failed: look.failed });
		record('whats-ahead', { source, text, muted: voice.muted });

		if (voice.muted) {
			window.Deck?.toast({ kind: 'info', title: 'Voice is muted', text: 'Unmute to hear what\'s ahead.' });
			return;
		}

		// Urgent: it goes before other alerts and cuts into a game line, never a turn prompt.
		voice.speak(text, 'lookahead', { urgent: true });
	}

	async function microphoneReady() {
		if (!native?.recognition) {
			return battle.listener.available;
		}

		const status = await nativeMicrophone(native, { request: false });

		if (status === 'granted') {
			return true;
		}

		// Android asks for the microphone only while stopped, never mid-drive.
		return status === 'prompt' && !state.moving ? (await nativeMicrophone(native, { request: true })) === 'granted' : false;
	}

	async function startAsk() {
		if (ask.active) {
			stopAsk();
			return;
		}

		if (battle.host?.snapshot().listening) {
			// The game's microphone is already on and hears "what's ahead?" too.
			window.Deck?.toast({ kind: 'info', title: 'Listening', text: 'Say "what\'s ahead?"' });
			return;
		}

		if (!(await microphoneReady())) {
			record('ask', { listened: false });
			sayWhatsAhead('ask-tap');
			return;
		}

		ask.active = true;
		ask.outcome = null;
		ask.unclear = false;
		ask.onText = (text, info = {}) => {
			const command = detectCommand(text);
			const known = command === 'ahead' || detectOvernight(text) !== null || detectDiscoveryCommand(text) !== null || detectRestAreaCommand(text);
			record('ask-heard', { command, known, words: String(text).split(/\s+/).length, confidence: info?.confidence ?? null });
			ask.outcome = known ? 'heard' : 'low_confidence';
			listen.caption.show(text, known ? null : (lowConfidence(info?.confidence) ? 'Not sure that was heard right' : 'Not a question Waypoint knows'));
			stopAsk();

			if (voiceCommand(text, 'ask')) {
				return;
			}

			if (command === 'ahead') {
				sayWhatsAhead('ask');
			} else if (!voice.muted) {
				voice.speak('Try saying: what\'s ahead? Next rest area? Or: find a place to stop for the night.', 'lookahead', { urgent: true });
			}
		};
		record('ask', { listened: true });
		battle.listener.start(ask.onText, (code) => {
			record('ask-error', { code });
			stopAsk();
			sayWhatsAhead('ask-error');
		}, () => {
			ask.unclear = true;
			listen.caption.show('…', 'Couldn\'t make out the words');
		});
		ask.timer = setTimeout(stopAsk, ASK_LISTEN_MS);
		renderAsk();
	}

	el.ask.addEventListener('click', startAsk);
	// Waypoint starting to speak ends a listen, so the microphone never hears the voice.
	voice.onSpeech((event) => {
		if (event.type === 'start' && ask.active) {
			stopAsk();
		}
	});

	/**
	 * Anything heard by Ask or the game's microphone that the driving view answers itself:
	 * Overnight, "tell me more" / "that's wrong" (fun facts) and "next rest area?". True when
	 * it was one of those, and the game then ignores it.
	 */
	function voiceCommand(text, source) {
		if (overnightCommand(text, source)) {
			return true;
		}

		const fact = detectDiscoveryCommand(text);

		if (fact) {
			discoveryCommand(fact, source);
			return true;
		}

		if (detectRestAreaCommand(text)) {
			sayNextRestAreas(source);
			return true;
		}

		return false;
	}

	/** The next two rest areas serving the direction of travel. Any turn instruction still comes first. */
	function sayNextRestAreas(source) {
		const text = nextRestAreasText(look.items, smooth.pose?.alongM ?? engine.alongM, { units, failed: look.failed });
		record('rest-areas', { source, text, muted: voice.muted });

		if (voice.muted) {
			window.Deck?.toast({ kind: 'info', title: 'Voice is muted', text });
			return;
		}

		voice.speak(text, 'lookahead', { urgent: true });
	}

	/* --- Discovery: fun facts about the places on the way ---------------------------------- */

	/**
	 * The server works out where the route crosses into a state, enters a town or passes a
	 * landmark, and keeps facts ready (prepare, at the start and as the drive goes on); this asks
	 * for the triggers near the car (the distance along the route alone) and says a fact when the
	 * car is within one, at most as often as the setting allows. Never over guidance, a Road
	 * Battle round, Ask listening, or with a turn near.
	 */
	const discovery = {
		// On the drive's clock: the simulator's when simulating, so its speed-up applies to the limit too.
		scheduler: new DiscoveryScheduler({ frequency: data.fun_facts ?? 'occasional', now: () => clock() }),
		policy: new RefreshPolicy(),
		fetching: false,
		preparing: false,
		prepareTimer: null,
		preparedAtM: null,
		failures: 0,
		cardTimer: null,
	};

	/** Distance driven between background prepares, so facts stay ready 90 minutes ahead. */
	const PREPARE_EVERY_M = 30 * 1609.344;

	async function refreshDiscovery(reason) {
		if (discovery.scheduler.off || discovery.fetching || state.finished) {
			return;
		}

		discovery.fetching = true;
		const version = engine.routeVersion;
		const progress = Math.max(0, Math.round(engine.alongM));
		discovery.policy.fetched(clock(), engine.distanceDrivenM);
		const response = await getJson(`/api/navigation/${data.session_id}/discovery?progress_m=${progress}`);
		discovery.fetching = false;

		if (state.finished) {
			return;
		}

		if (version !== engine.routeVersion) {
			refreshDiscovery('reroute');
			return;
		}

		if (!response.ok) {
			record('discovery-failed', { status: response.status });
			return;
		}

		const triggers = response.data.triggers ?? [];
		discovery.scheduler.update(triggers);
		record('discovery', { reason, triggers: triggers.length, facts: triggers.reduce((sum, trigger) => sum + (trigger.facts?.length ?? 0), 0) });
	}

	/** One step of getting facts ready on the server; again shortly while it isn't done. */
	async function prepareDiscovery(reason) {
		if (discovery.scheduler.off || discovery.preparing || state.finished) {
			return;
		}

		clearTimeout(discovery.prepareTimer);
		discovery.preparing = true;
		discovery.preparedAtM = engine.distanceDrivenM;
		const response = await api(`/api/navigation/${data.session_id}/discovery/prepare`, { progress_m: Math.max(0, Math.round(engine.alongM)) }, { timeout: 150000 });
		discovery.preparing = false;
		record('discovery-prepare', { reason, status: response.status, ready: response.data?.ready ?? null, generated: response.data?.generated ?? 0, why: response.data?.reason ?? null });

		if (state.finished) {
			return;
		}

		if (response.ok && response.data.generated > 0) {
			refreshDiscovery('prepared');
		}

		if (!response.ok || response.data.ready === false) {
			discovery.failures = response.ok && response.data.reason !== 'throttled' ? 0 : discovery.failures + 1;
			const wait = discovery.failures === 0 ? 5000 : Math.min(5 * 60 * 1000, 30000 * 2 ** (discovery.failures - 1));
			discovery.prepareTimer = setTimeout(() => prepareDiscovery('more'), wait);
		}
	}

	/** Whether a fact would finish before the next turn's prompt. */
	function factQuiet(progress) {
		const next = progress.nextIndex !== null ? engine.route.maneuvers[progress.nextIndex] : null;

		if (!next) {
			return true;
		}

		const speed = Math.max(progress.speed ?? 0, THRESHOLDS.movingMps, 30 * 0.44704);
		const prompt = engine.spoken.has(engine.key(next.index, 'alert')) ? prepareDistance(speed) : alertDistance(speed);

		return progress.distanceToNextM - prompt >= speed * FACT_RULES.speakingS;
	}

	/** A Road Battle round in play (or its command window): facts wait until it resolves. */
	function gameBusy() {
		const host = battle.host;
		return !!host && (host.roundActive || !['idle', 'waiting', 'paused', 'finished'].includes(host.phase));
	}

	function discoveryTick(progress) {
		if (!state.driving || state.finished || discovery.scheduler.off) {
			return;
		}

		if (discovery.policy.due(clock(), engine.distanceDrivenM)) {
			refreshDiscovery('interval');
		}

		if (discovery.preparedAtM !== null && engine.distanceDrivenM - discovery.preparedAtM >= PREPARE_EVERY_M) {
			prepareDiscovery('ahead');
		}

		if (listen.outcomes.due()) {
			listen.outcomes.flush();
		}

		if (voice.muted || voice.busy || ask.active || gameBusy() || !factQuiet(progress)) {
			return;
		}

		const due = discovery.scheduler.due(smooth.pose?.alongM ?? progress.alongM);

		if (due) {
			sayFact(due, 'trigger');
		}
	}

	/** Says a fact (and shows it), and tells the server it was heard once it was. */
	function sayFact(due, source) {
		discovery.scheduler.markSpoken(due);
		showFact(due.trigger.name, due.fact.text);
		record('fact', { source, id: due.fact.id, key: due.trigger.key, text: due.text });
		voice.speak(due.text, 'discovery', {
			onDone: (outcome) => {
				record('fact-done', { id: due.fact.id, outcome });

				if (outcome === 'spoken') {
					api(`/api/facts/${due.fact.id}/played`, {});
				} else if (outcome === 'interrupted' || outcome === 'dropped') {
					discovery.scheduler.interrupted(due);
				}
			},
		});
	}

	function showFact(place, text) {
		if (!el.factCard) {
			return;
		}

		el.factPlace.textContent = place;
		el.factText.textContent = text;
		el.factCard.hidden = false;
		clearTimeout(discovery.cardTimer);
		discovery.cardTimer = setTimeout(() => {
			el.factCard.hidden = true;
		}, 25000);
	}

	/** "Tell me more" and "that's wrong", from Ask or the game's microphone. */
	async function discoveryCommand(kind, source) {
		record('fact-command', { kind, source });

		if (kind === 'more') {
			const more = discovery.scheduler.more(smooth.pose?.alongM ?? engine.alongM);

			if (more.fact) {
				sayFact(more, 'more');
			} else {
				sayOvernight(more.text, 'fact-more');
			}

			return;
		}

		const target = discovery.scheduler.flagTarget();

		if (!target) {
			sayOvernight('There\'s no fun fact to flag right now.', 'fact-flag');
			return;
		}

		const response = await api(`/api/facts/${target.id}/flag`, {});
		record('fact-flagged', { id: target.id, status: response.status, counted: response.data?.counted ?? null, retired: response.data?.retired ?? null });
		sayOvernight(response.ok ? response.data.message : 'That flag didn\'t go through. Try again in a moment.', 'fact-flag');
	}

	window.addEventListener('pagehide', () => {
		listen.outcomes.flush({ keepalive: true });
	});

	/* --- Overnight: a place to stop for the night ---------------------------------------- */

	/** Says something on the Look Ahead channel, before game lines; a toast instead when muted. */
	function sayOvernight(text, source) {
		record('overnight-say', { source, text, muted: voice.muted });

		if (voice.muted) {
			window.Deck?.toast({ kind: 'info', title: 'Voice is muted', text });
			return;
		}

		voice.speak(text, 'lookahead', { urgent: true });
	}

	/**
	 * Something heard by Ask or the game's microphone that is an Overnight command. True when it
	 * was one (and has been acted on), so it is nothing else.
	 */
	function overnightCommand(text, source) {
		const heard = detectOvernight(text);

		if (!heard || !state.driving || state.finished) {
			return false;
		}

		record('overnight-command', { source, ...heard });

		if (heard.command === 'overnight') {
			if (heard.hours) {
				setRange(heard.hours);
			}
			searchOvernight({ speak: true, source });
			return true;
		}

		if (heard.command === 'cancel_stop') {
			if (headingToStop()) {
				clearStop(source);
			} else {
				sayOvernight('There\'s no stop to cancel.', source);
			}
			return true;
		}

		// "Take me to the first one": only right after a list was spoken, and from that list.
		if (Date.now() - overnight.listedAt > CHOOSE_WITHIN_MS || overnight.spoken.length === 0) {
			sayOvernight(notInListText(0), source);
		} else if (heard.index >= overnight.spoken.length) {
			sayOvernight(notInListText(overnight.spoken.length), source);
		} else {
			chooseOvernight(overnight.spoken[heard.index], source);
		}

		return true;
	}

	function setRange(hours) {
		overnight.rangeH = rangeFrom(hours);
		globalThis.localStorage?.setItem('waypoint-overnight-range', String(overnight.rangeH));
		el.overnightRange?.querySelectorAll('[data-range]').forEach((button) => {
			button.setAttribute('aria-pressed', Number(button.dataset.range) === overnight.rangeH ? 'true' : 'false');
		});
	}

	/** Asks for places from where the car is along the route: the distance alone, as Look Ahead does. */
	async function searchOvernight({ speak = false, source = 'sheet' } = {}) {
		if (overnight.searching || state.finished) {
			return;
		}

		overnight.searching = true;
		renderOvernightList();
		const version = engine.routeVersion;
		const progress = Math.max(0, Math.round(smooth.pose?.alongM ?? engine.alongM));
		record('overnight-request', { source, progress_m: progress, range_h: overnight.rangeH });

		const response = await getJson(`/api/navigation/${data.session_id}/overnight?progress_m=${progress}&range_h=${overnight.rangeH}`);
		overnight.searching = false;
		overnight.searched = true;

		if (version !== engine.routeVersion && response.ok) {
			// Rerouted meanwhile: the places were measured on the old route.
			record('overnight-stale');
			searchOvernight({ speak, source });
			return;
		}

		overnight.failed = !response.ok;
		overnight.results = response.ok ? (response.data.results ?? []) : [];
		record('overnight', { status: response.status, count: overnight.results.length, refs: overnight.results.map((result) => result.ref), times: overnight.results.map((result) => result.time_s) });
		renderOvernightList();

		if (speak) {
			overnight.spoken = spokenPicks(overnight.results);
			overnight.listedAt = Date.now();
			sayOvernight(overnightSummary(overnight.results, { units, rangeH: overnight.rangeH, failed: overnight.failed }), source);
		}
	}

	/** Makes a place the drive's stop: the route now runs there. The body is a reroute's. */
	async function chooseOvernight(result, source) {
		if (overnight.choosing || state.finished || !engine.lastFix) {
			if (!engine.lastFix) {
				sayOvernight('Waiting for GPS. Try again in a moment.', source);
			}
			return;
		}

		overnight.choosing = true;
		const [lng, lat] = engine.lastFix.point;
		record('overnight-choose', { source, ref: result.ref });
		const response = await api(`/api/navigation/${data.session_id}/stop`, {
			ref: result.ref,
			lat: Number(lat.toFixed(6)),
			lng: Number(lng.toFixed(6)),
			heading: Number.isFinite(engine.heading) ? Math.round(engine.heading) : null,
			speed: Number(engine.speedMps.toFixed(1)),
		});
		overnight.choosing = false;

		if (state.finished) {
			return;
		}

		if (!response.ok) {
			if (response.status === 404 && response.data.reason !== 'not_found') {
				sessionGone(404);
				return;
			}

			if (response.status === 409) {
				sessionGone(409);
				return;
			}

			record('overnight-choose-failed', { status: response.status });
			sayOvernight(`Couldn't add that stop. ${response.data.error ?? ''}`.trim(), source);
			return;
		}

		data.stop = response.data.stop;
		engine.destination = [data.stop.lng, data.stop.lat];
		engine.setRoute(response.data.route);
		sim?.setRoute(engine.route.coordinates);
		el.dialogs.overnight?.close();
		renderOvernightStop();
		record('overnight-chosen', { ref: data.stop.ref });
		sayOvernight(chosenText(result, units), source);
	}

	/** Drops the stop: the route runs on to the destination from where the car is. */
	async function clearStop(source) {
		if (!engine.lastFix || overnight.choosing) {
			return;
		}

		overnight.choosing = true;
		const [lng, lat] = engine.lastFix.point;
		const response = await api(`/api/navigation/${data.session_id}/stop/clear`, {
			lat: Number(lat.toFixed(6)),
			lng: Number(lng.toFixed(6)),
			heading: Number.isFinite(engine.heading) ? Math.round(engine.heading) : null,
			speed: Number(engine.speedMps.toFixed(1)),
		});
		overnight.choosing = false;

		if (!response.ok) {
			sayOvernight(`Couldn't cancel the stop. ${response.data.error ?? ''}`.trim(), source);
			return;
		}

		data.stop = null;
		engine.destination = [destination.lng, destination.lat];
		engine.setRoute(response.data.route);
		sim?.setRoute(engine.route.coordinates);
		renderOvernightStop();
		record('overnight-cleared', { source });
		sayOvernight(`Stop cancelled. Continuing to ${destination.label}.`, source);
	}

	function renderOvernightStop() {
		const stop = headingToStop() ? data.stop : null;
		el.overnightStop.hidden = stop === null;
		el.overnightStopLabel.textContent = stop?.label ?? '';
	}

	/** The sheet's list. Built with the DOM (never innerHTML): names come from the server. */
	function renderOvernightList() {
		const list = el.overnightList;
		list.replaceChildren();

		const status = overnight.searching
			? 'Searching…'
			: overnight.failed
				? 'The overnight search isn\'t available right now. Guidance is unaffected.'
				: overnight.searched && overnight.results.length === 0
					? `Nothing found in the next ${overnight.rangeH} ${overnight.rangeH === 1 ? 'hour' : 'hours'} of driving, within 3 miles of the route.`
					: '';
		el.overnightStatus.textContent = status;
		el.overnightStatus.hidden = status === '';

		overnight.results.forEach((result) => {
			const item = document.createElement('li');
			item.className = 'list-row overnight-item';
			item.dataset.ref = result.ref;

			const body = document.createElement('div');
			body.className = 'stack stack-1 grow';

			const name = document.createElement('p');
			name.className = 'fw-semi';
			name.textContent = result.name;

			const hookups = hookupStatus(result);
			const badge = document.createElement('span');
			badge.className = `badge overnight-hookups${hookups.tone === 'good' ? ' badge-good' : hookups.tone === 'bad' ? ' badge-bad' : ''}`;
			badge.dataset.hookups = result.rv_hookups;
			badge.textContent = hookups.text;

			const facts = document.createElement('p');
			facts.className = 'text-sm text-muted';
			facts.textContent = resultFacts(result, units).join(' · ');

			body.append(name, badge, facts);

			const actions = document.createElement('div');
			actions.className = 'cluster cluster-tight';

			const go = document.createElement('button');
			go.type = 'button';
			go.className = 'btn btn-primary btn-sm nav-control';
			go.textContent = 'Go here';
			go.dataset.overnightGo = result.ref;
			go.addEventListener('click', () => chooseOvernight(result, 'sheet'));
			actions.append(go);

			if (result.reservation_url) {
				const reserve = document.createElement('a');
				reserve.className = 'btn btn-sm nav-control';
				reserve.href = result.reservation_url;
				reserve.target = '_blank';
				reserve.rel = 'noopener noreferrer';
				reserve.textContent = 'Reserve';
				reserve.dataset.overnightReserve = '';
				actions.append(reserve);
			}

			body.append(actions);
			item.append(body);
			list.append(item);
		});

		renderOvernightLinks();
	}

	/** Reservation links work only when the vehicle is stopped, Passenger mode or not. */
	function renderOvernightLinks() {
		el.overnightList?.querySelectorAll('[data-overnight-reserve]').forEach((link) => {
			const blocked = state.moving;
			link.toggleAttribute('aria-disabled', blocked);
			link.tabIndex = blocked ? -1 : 0;
			link.title = blocked ? 'Opens when stopped' : 'Opens in your browser';
		});
	}

	el.overnightList?.addEventListener('click', (event) => {
		const link = event.target.closest('[data-overnight-reserve]');

		if (link && state.moving) {
			event.preventDefault();
			window.Deck?.toast({ kind: 'info', title: 'Reservations open when stopped', text: 'Stop first, then tap Reserve.' });
		}
	});

	function openOvernight() {
		if (screen.dataset.locked === 'true') {
			explainLock();
			return;
		}

		renderOvernightStop();
		renderOvernightList();
		el.dialogs.overnight.showModal();
		record('overnight-open');
		searchOvernight({ source: 'sheet' });
	}

	el.overnightOpen?.addEventListener('click', openOvernight);
	el.overnightRange?.addEventListener('click', (event) => {
		const button = event.target.closest('[data-range]');

		if (button) {
			setRange(Number(button.dataset.range));
			searchOvernight({ source: 'sheet' });
		}
	});
	el.overnightClear?.addEventListener('click', () => clearStop('sheet'));
	setRange(overnight.rangeH);

	/* --- Arriving at the stop -------------------------------------------------------------- */

	/** Below this, with no faster fix for PARKED_MS, the vehicle has parked. */
	const PARKED_MPS = 1;
	const PARKED_MS = 4000;

	/**
	 * The stop is reached: guidance stops, the server plans the way on from the stop (no position
	 * sent), and once parked the driver is asked about hookups. Continue reloads the page, which
	 * offers the way on to the destination; End finishes the drive here.
	 */
	async function arriveAtStop({ text }) {
		stopVisit.active = true;
		stopVisit.movingAt = Date.now();
		record('stop-arrived', { ref: data.stop?.ref });
		voice.speak(text, 'now');
		stopAsk();
		battle.host?.pause?.();
		stopFrames();

		screen.dataset.state = 'arrived';
		el.speed.hidden = true;
		el.stopArrived.hidden = false;
		el.stopArrivedLabel.textContent = data.stop?.label ?? '';
		el.stopQuestion.hidden = true;
		el.stopQuestionWait.hidden = false;

		// Parked when no fix has been faster than walking pace for a few seconds (or none came).
		stopVisit.watch = (fix) => {
			if ((fix.speed ?? 0) > PARKED_MPS) {
				stopVisit.movingAt = Date.now();
			}
		};
		stopVisit.timer = setInterval(() => {
			if (!stopVisit.parked && Date.now() - stopVisit.movingAt >= PARKED_MS) {
				parked();
			}
		}, 500);

		const response = await api(`/api/navigation/${data.session_id}/stop/arrived`, {});
		record('stop-arrived-saved', { status: response.status });

		if (response.ok) {
			data.stop = response.data.stop;
			stopVisit.answered = response.data.answered;
		}

		renderStopQuestion();
	}

	function parked() {
		stopVisit.parked = true;
		clearInterval(stopVisit.timer);
		state.moving = false;
		applyLock();
		// Parked for the night: the GPS, the screen lock and the drive report can go.
		stopSources();
		record('stop-parked');
		renderStopQuestion();
	}

	/** The hookups question: only once parked, and only if this user hasn't answered it. */
	function renderStopQuestion() {
		const ready = stopVisit.parked && data.stop?.arrived === true;
		el.stopQuestionWait.hidden = stopVisit.parked;
		el.stopQuestion.hidden = !ready || stopVisit.answered !== null;
		el.stopThanks.hidden = stopVisit.answered === null;
	}

	el.stopQuestion?.addEventListener('click', async (event) => {
		const button = event.target.closest('[data-hookups-answer]');

		if (!button || !stopVisit.parked) {
			return;
		}

		const answer = button.dataset.hookupsAnswer === 'yes';
		el.stopQuestion.querySelectorAll('button').forEach((b) => { b.disabled = true; });
		const response = await api(`/api/navigation/${data.session_id}/stop/report`, { has_hookups: answer });
		record('stop-report', { status: response.status, answer, rv_hookups: response.data?.rv_hookups ?? null });

		if (response.ok) {
			stopVisit.answered = answer;
		} else {
			window.Deck?.toast({ kind: 'warn', title: 'Couldn\'t send that', text: response.data.error ?? 'Try again in a moment.' });
			el.stopQuestion.querySelectorAll('button').forEach((b) => { b.disabled = false; });
		}

		renderStopQuestion();
	});

	el.stopContinue?.addEventListener('click', () => {
		// The drive's route now runs from the stop to the destination: the page offers it again.
		location.reload();
	});

	el.stopEnd?.addEventListener('click', async () => {
		el.stopEnd.disabled = true;
		state.finished = true;
		stopSources();
		await api(`/api/navigation/${data.session_id}/end`, { status: 'completed', distance_driven_m: Math.round(engine.distanceDrivenM) }, { keepalive: true });
		location.assign('/map');
	});

	renderOvernightStop();

	/**
	 * Whether a question may start now: driving, on the route, and no turn prompt due within
	 * 45 seconds at the current speed. Every other guard (guidance being said, mute) is the host's.
	 */
	function battleGate() {
		if (!state.driving || state.finished || state.rerouting || engine.isOffRoute || !state.progress) {
			return { ok: false, reason: 'guidance' };
		}

		const seconds = secondsToNextPrompt({
			maneuvers: engine.route.maneuvers,
			currentIndex: engine.maneuverIndex ?? 0,
			alongM: engine.alongM,
			speedMps: engine.speedMps,
			said: (index, kind) => engine.spoken.has(engine.key(index, kind)),
		});

		return seconds >= HOST_RULES.guardS ? { ok: true, seconds } : { ok: false, reason: 'maneuver', seconds };
	}

	/** The typed box: development, Passenger mode, or no speech recognition while stopped. */
	function battleTyped() {
		if (!battle.panel || !battle.host) {
			return;
		}

		const snapshot = battle.host.snapshot();
		const typable = !state.moving || state.passenger;
		const visible = data.battle.typed_box || state.passenger || (snapshot.speechMode === 'typed' && typable);
		battle.panel.showTyped(visible && snapshot.phase !== 'finished');
	}

	function startBattle(gameState, { autostart }) {
		battle.host?.finished(null);
		el.battlePanel.hidden = false;
		battle.panel ??= new BattlePanel(el.battlePanel, {
			onPause: () => battle.host?.togglePause(),
			// Pause is a tap any time; Resume only when stopped or in Passenger mode.
			canResume: () => !state.moving || state.passenger,
			onTyped: (text) => battle.host?.typed(text),
		});
		battle.host = new RoadBattleHost({
			state: gameState,
			api: battleApi(gameState.game.id, csrfToken),
			voice,
			listener: battle.listener,
			gate: battleGate,
			// The distance along the route is all the server is told about where the car is.
			progress: () => engine.alongM,
			listenMs: data.battle.listen_seconds * 1000,
			pausedListenMs: data.battle.paused_listen_seconds * 1000,
			typedAllowed: () => !state.moving || state.passenger,
			// "What's ahead?" heard by the game's microphone.
			onAhead: () => sayWhatsAhead('game'),
			// "Find a place to stop for the night" too, "take me to the first one", "tell me
			// more", "that's wrong" and "next rest area?".
			driveCommand: (text) => voiceCommand(text, 'game'),
			// What the game heard, large on screen for passengers.
			onHeard: (text, note) => listen.caption.show(text, note),
			onListenOutcome: (outcome) => listen.outcomes.add('game', outcome),
			// The game's facts count against the fun facts setting.
			onFact: () => discovery.scheduler.noteFact(),
		});
		battle.host.onChange((snapshot) => {
			battle.panel.render(snapshot);
			battleTyped();

			if (snapshot.phase === 'finished') {
				battleFinished(snapshot.summary);
			}
		});
		battle.panel.render(battle.host.snapshot());
		battleTyped();
		record('battle', { game: gameState.game.id, status: gameState.game.status });

		if (autostart) {
			battle.host.start();
		}
	}

	function battleFinished(summary) {
		if (battle.summary === summary) {
			return;
		}

		battle.summary = summary;
		battle.panel.render({ ...battle.host.snapshot(), message: 'Game over. Tap Road Battle for the results when stopped.' });

		if (summary) {
			renderSummary($('[data-battle-summary]'), summary);

			if (screen.dataset.locked !== 'true') {
				el.dialogs.battleSummary.showModal();
			}
		}
	}

	el.battleOpen.addEventListener('click', () => {
		if (screen.dataset.locked === 'true') {
			return;
		}

		// After a game: its results first. A new game can be set up from there.
		if (battle.host?.phase === 'finished' && battle.summary && !el.dialogs.battleSummary.open) {
			el.dialogs.battleSummary.showModal();
			return;
		}

		el.battleFormError.hidden = true;
		el.dialogs.battleSummary.close();
		el.dialogs.battle.showModal();
		record('battle-open');
	});

	wireSetup(el.battleForm);

	el.battleForm.addEventListener('submit', async (event) => {
		event.preventDefault();
		const form = new FormData(el.battleForm);
		const players = [];

		for (let i = 0; form.has(`players[${i}][name]`); i++) {
			players.push({
				name: form.get(`players[${i}][name]`),
				nicknames: form.get(`players[${i}][nicknames]`) ?? '',
				age_group: form.get(`players[${i}][age_group]`) ?? 'adult',
			});
		}

		const submit = $('[data-battle-submit]', el.battleForm);
		submit.disabled = true;

		// In the app, Android asks for the microphone here, as the game starts, if it hasn't
		// been allowed yet. Refused, the game is played by typing (and the setup says how to
		// turn the microphone on).
		if (native?.recognition) {
			await nativeMicrophone(native, { request: true });
		}

		const response = await api('/api/battle', {
			navigation_session_id: data.session_id,
			players,
			round_limit: form.get('round_limit') ?? '10',
			theme: form.get('theme') ?? 'mixed',
			speech_notice: form.get('speech_notice') === '1',
		});
		submit.disabled = false;

		if (!response.ok) {
			const errors = Object.values(response.data.errors ?? {});
			el.battleFormError.textContent = errors[0] ?? response.data.error ?? 'Road Battle couldn\'t start.';
			el.battleFormError.hidden = false;
			return;
		}

		$('[data-speech-notice]', el.battleForm)?.remove();
		el.dialogs.battle.close();
		battle.summary = null;
		// Inside the tap: speech recognition starts without asking again.
		startBattle(response.data, { autostart: true });
	});

	if (data.battle.state && data.battle.state.game.status !== 'finished') {
		// A reload mid-game: it carries on after Go.
		startBattle(data.battle.state, { autostart: false });
	}

	/* --- Simulator (development only) ------------------------------------------------ */

	let simSpeed = 45;
	let simFast = false;

	if (el.sim) {
		el.sim.querySelectorAll('[data-sim-speed]').forEach((button) => button.addEventListener('click', () => {
			simSpeed = Number(button.dataset.simSpeed);
			el.sim.querySelectorAll('[data-sim-speed]').forEach((other) => other.setAttribute('aria-pressed', other === button ? 'true' : 'false'));
			sim?.setSpeed(simSpeed);
			record('sim', { speed: simSpeed });
		}));
		$('[data-sim-fast]').addEventListener('click', (event) => {
			simFast = !simFast;
			event.currentTarget.setAttribute('aria-pressed', simFast ? 'true' : 'false');
			sim?.setMultiplier(simFast ? 4 : 1);
			smooth.smoother.timeScale = simFast ? 4 : 1;
		});
		$('[data-sim-wrong-turn]').addEventListener('click', () => {
			record('sim', { inject: 'wrong-turn' });
			sim?.wrongTurn();
		});
		$('[data-sim-gps-loss]').addEventListener('click', () => {
			record('sim', { inject: 'gps-loss' });
			sim?.gpsLoss(15);
		});
		$('[data-sim-poor]').addEventListener('click', () => {
			record('sim', { inject: 'poor-accuracy' });
			sim?.poorAccuracy(20);
		});
		// Look Ahead events go through the server's simulated providers, placed on the route
		// from the progress alone.
		el.sim.querySelectorAll('[data-sim-lookahead]').forEach((button) => button.addEventListener('click', async () => {
			const kind = button.dataset.simLookahead;
			record('sim', { inject: `lookahead-${kind}` });
			const response = await api(`/api/navigation/${data.session_id}/lookahead/simulate`, { kind, progress_m: Math.max(0, Math.round(engine.alongM)) });

			if (response.ok) {
				applyLookAhead(response.data);
			} else {
				record('sim-failed', { kind, status: response.status });
			}
		}));
	}

	renderPredrive();
	applyLock();

	if (data.debug) {
		window.waypointNav = { engine, voice, log, state, look, battle, battleGate, smooth, ask, sayWhatsAhead, overnight, stopVisit, overnightCommand, searchOvernight, discovery, listen, voiceCommand, refreshDiscovery, prepareDiscovery, startBattle, get stop() { return data.stop; }, app: native !== null, frames: () => smooth.frames.summary(), get sim() { return sim; }, get map() { return map; } };
	}
}

/**
 * The route on the map: the part already driven muted, the part ahead in the brand colour,
 * and the destination. Put back, in the theme's colours, whenever the style reloads.
 */
class NavLayers {
	constructor(map, root) {
		this.map = map;
		this.root = root;
		this.behind = [];
		this.ahead = [];
		this.end = null;
		map.on('style.load', () => this.install());

		if (map.isStyleLoaded()) {
			this.install();
		}
	}

	setRoute(route, alongM) {
		this.end = route.coordinates[route.coordinates.length - 1];
		this.setProgress(route, alongM);
		this.map.getSource('nav-end')?.setData(this.endData());
	}

	setProgress(route, alongM) {
		const { behind, ahead } = splitRoute(route, alongM);
		this.behind = behind;
		this.ahead = ahead;
		this.map.getSource('nav-behind')?.setData(line(behind));
		this.map.getSource('nav-ahead')?.setData(line(ahead));
	}

	endData() {
		return { type: 'FeatureCollection', features: this.end ? [{ type: 'Feature', properties: {}, geometry: { type: 'Point', coordinates: this.end } }] : [] };
	}

	install() {
		const map = this.map;
		const color = (token) => tokenColor(token, this.root);
		const round = { 'line-join': 'round', 'line-cap': 'round' };
		const width = (stops) => ['interpolate', ['linear'], ['zoom'], ...stops];
		const casing = color('--surface');

		map.addSource('nav-behind', { type: 'geojson', data: line(this.behind) });
		map.addSource('nav-ahead', { type: 'geojson', data: line(this.ahead) });
		map.addSource('nav-end', { type: 'geojson', data: this.endData() });

		map.addLayer({ id: 'nav-behind', type: 'line', source: 'nav-behind', layout: round, paint: { 'line-color': color('--ink-400'), 'line-opacity': 0.7, 'line-width': width([10, 4, 16, 9]) } });
		map.addLayer({ id: 'nav-ahead-casing', type: 'line', source: 'nav-ahead', layout: round, paint: { 'line-color': casing, 'line-width': width([10, 8, 16, 18]) } });
		map.addLayer({ id: 'nav-ahead', type: 'line', source: 'nav-ahead', layout: round, paint: { 'line-color': color('--brand'), 'line-width': width([10, 5, 16, 12]) } });
		map.addLayer({ id: 'nav-end', type: 'circle', source: 'nav-end', paint: { 'circle-radius': 9, 'circle-color': color('--brand'), 'circle-stroke-color': casing, 'circle-stroke-width': 3 } });
	}
}

function line(coordinates) {
	return coordinates.length > 1
		? { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates } }
		: { type: 'FeatureCollection', features: [] };
}

// Last, once NavLayers and everything else in this module is defined: a class is not hoisted,
// so starting any earlier threw a ReferenceError and the driving view never got its map.
if (screen) {
	start(screen);
}
