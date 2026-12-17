/* A saved route's page: the route as it was saved, drawn the same way the map screen drew it,
 * with its elevation profile. Everything else on the page is server-rendered. */
import { createMap, decodePolyline, drawElevation, fitTo, MapLayout, mapUnavailableReason, RouteLayers, UNAVAILABLE_MESSAGES } from 'waypoint/map-core';
import { wire3d } from '/js/map-3d-toggle.js';
import { nativePosition, nativeShell, openAppSettings } from '/js/native-bridge.js';

const screen = document.querySelector('[data-saved-route]');
const starter = document.querySelector('[data-start-saved]');

/** Why the device's position couldn't be had, and what to do about it (browser, then app wording). */
const LOCATION_PROBLEMS = {
	insecure: ['Location needs a secure connection', 'Browsers only share your location with https sites. Plan this trip again from a starting point instead.'],
	unsupported: ['This browser can\'t share your location', 'Plan this trip again from a starting point instead.'],
	denied: ['Location access is off for Waypoint', 'This route starts from where you are. Allow location for this site in your browser\'s settings and try again, or plan this trip again from a starting point.'],
	unavailable: ['Your location isn\'t available right now', 'Your device couldn\'t work out where it is. Try again, or plan this trip again from a starting point.'],
	timeout: ['Finding your location took too long', 'Try again, or plan this trip again from a starting point.'],
};

const APP_LOCATION_PROBLEMS = {
	denied: ['Waypoint needs your location for this route', 'It starts from where you are. Tap Try again and allow location while using the app, or plan this trip again from a starting point.', null],
	blocked: ['Location is off for Waypoint', 'Turn it on in Waypoint\'s settings (Permissions, Location, "Allow only while using the app"), then try again. Or plan this trip again from a starting point.', 'app'],
	'services-off': ['Your phone\'s location is off', 'Turn on Location in your phone\'s settings, then try again.', 'location'],
};

/**
 * Where the device is, for a route saved from the user's location: Start plans it again from
 * here. Resolves {lat, lng}; rejects with a LOCATION_PROBLEMS key. The position goes to the
 * server in the start request's body only, never into a URL.
 */
function devicePosition(native) {
	if (native) {
		return nativePosition(native);
	}

	return new Promise((resolve, reject) => {
		if (!window.isSecureContext) {
			reject('insecure');
			return;
		}

		if (!('geolocation' in navigator)) {
			reject('unsupported');
			return;
		}

		navigator.geolocation.getCurrentPosition(
			(position) => resolve({ lat: position.coords.latitude, lng: position.coords.longitude }),
			(error) => reject({ 1: 'denied', 2: 'unavailable', 3: 'timeout' }[error.code] ?? 'unavailable'),
			{ enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 },
		);
	});
}

/**
 * Start (or Simulate): the server opens a drive on this saved route, planning it again first
 * if it was saved before turn-by-turn steps existed, and answers with its driving view. A route
 * saved from the user's location is planned fresh from where the device is now.
 */
if (starter) {
	const start = starter.querySelector('[data-start]');
	const simulate = starter.querySelector('[data-simulate]');
	const label = starter.querySelector('[data-start-label]');
	const message = starter.querySelector('[data-start-message]');
	const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
	const fromDevice = starter.hasAttribute('data-start-from-device');
	const native = nativeShell();

	const busy = (on) => {
		start.disabled = on;
		if (simulate) {
			simulate.disabled = on;
		}
		label.textContent = on ? 'Starting…' : 'Start';
	};

	const problem = (title, text, actions = []) => {
		const alert = document.createElement('div');
		alert.className = 'alert alert-bad';
		alert.setAttribute('role', 'alert');
		const body = document.createElement('div');
		body.className = 'alert-body stack stack-2';
		const heading = document.createElement('p');
		heading.className = 'alert-title';
		heading.textContent = title;
		const paragraph = document.createElement('p');
		paragraph.textContent = text;
		body.append(heading, paragraph);

		if (actions.length > 0) {
			const row = document.createElement('div');
			row.className = 'cluster cluster-tight';

			for (const action of actions) {
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'btn btn-sm';
				button.textContent = action.label;
				button.addEventListener('click', action.onClick);
				row.append(button);
			}

			body.append(row);
		}

		alert.append(body);
		message.replaceChildren(alert);
	};

	const begin = async (simulated) => {
		busy(true);
		message.replaceChildren();

		const request = { saved_route_id: Number(starter.dataset.startSaved) };

		if (fromDevice) {
			try {
				request.position = await devicePosition(native);
			} catch (reason) {
				busy(false);
				const appProblem = native ? APP_LOCATION_PROBLEMS[reason] : null;
				const [title, text, settings] = appProblem ?? LOCATION_PROBLEMS[reason] ?? LOCATION_PROBLEMS.unavailable;
				const actions = [];

				if (settings) {
					actions.push({ label: 'Open settings', onClick: () => openAppSettings(native, settings) });
				}

				if (reason !== 'insecure' && reason !== 'unsupported') {
					actions.push({ label: 'Try again', onClick: () => begin(simulated) });
				}

				problem(title, text, actions);
				return;
			}
		}

		let response = null;
		let body = {};

		try {
			response = await fetch('/api/navigation/start', {
				method: 'POST',
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
				body: JSON.stringify(request),
				credentials: 'same-origin',
			});
			body = await response.json().catch(() => ({}));
		} catch (error) {
			body = { error: 'Waypoint can\'t be reached. Check your connection, then try again.' };
		}

		if (response?.ok) {
			location.assign(body.url + (simulated ? '?simulate=1' : ''));
			return;
		}

		busy(false);

		const alert = document.createElement('div');
		alert.className = 'alert alert-bad';
		alert.setAttribute('role', 'alert');
		const text = document.createElement('p');
		text.textContent = `Navigation didn't start. ${body.error ?? 'Try again in a moment.'}`;
		alert.append(text);
		message.replaceChildren(alert);
	};

	start.addEventListener('click', () => begin(false));
	simulate?.addEventListener('click', () => begin(true));
}

if (screen) {
	const route = JSON.parse(screen.dataset.route || '{}');
	const layout = new MapLayout(screen);
	const chart = screen.querySelector('[data-elevation-chart]');

	if (chart) {
		drawElevation(chart, route.profile);
	}

	const showFallback = (reason) => {
		const [title, text] = UNAVAILABLE_MESSAGES[reason] ?? UNAVAILABLE_MESSAGES['tiles-failed'];
		screen.querySelector('[data-map-fallback-title]').textContent = title;
		screen.querySelector('[data-map-fallback-text]').textContent = `${text} The route's details are below.`;
		screen.querySelector('[data-map-fallback]').hidden = false;
	};

	const unavailable = mapUnavailableReason(screen.dataset.tilesUrl);
	let line = [];

	try {
		line = decodePolyline(route.polyline ?? '', route.precision ?? 6);
	} catch (error) {
		line = [];
	}

	if (unavailable) {
		showFallback(unavailable);
	} else {
		try {
			const map = createMap({ container: screen.querySelector('[data-map]'), tilesUrl: screen.dataset.tilesUrl, onFailure: showFallback });
			const layers = new RouteLayers(map);

			layers.setRoutes(line.length > 1 ? [line] : [], 0);
			layers.setEnds(route.origin, route.destination);

			const bounds = layers.bounds();

			if (bounds) {
				requestAnimationFrame(() => fitTo(map, bounds, layout.padding()));
			}
		} catch (error) {
			showFallback('no-webgl');
		}
	}

	// One route, nothing to select: tapping its line in 3D highlights that point on the profile.
	if (unavailable !== 'no-webgl') {
		wire3d({
			screen,
			layout,
			host: {
				units: () => route.units ?? 'imperial',
				snapshot: () => ({
					lines: line.length > 1 ? [line] : [],
					selected: 0,
					profile: route.profile?.length > 1 ? route.profile : null,
					ends: { origin: route.origin, destination: route.destination },
					lookahead: [],
				}),
				selectRoute: () => {},
				showLookAheadItem: () => {},
			},
			onView: () => {},
		});
	}
}
