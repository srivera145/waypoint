/* The 2D / 3D switch on the map screen and a saved route's page. This file is all the 3D view
 * costs a page that never opens it: Cesium and map-3d.js are imported on the tap, and the
 * Cesium ion token is fetched (GET /api/map/3d) only then.
 *
 * While a drive is active and moving, 3D stays shut unless Passenger mode is on in the
 * driving view (drive-state.js). The page's own speed reading backs that up only when this
 * browser already allows location, so nothing is prompted for and nothing is sent anywhere.
 *
 * wire3d() calls onView(session) when 3D opens and onView(null) when it closes; the page
 * forwards its route changes to the session meanwhile (see ThreeDSession in map-3d.js).
 */
import { DRIVE_STATE_KEY, readReport, threeDLock } from '/js/drive-state.js';
import { locationAllowed } from '/js/native-bridge.js';

const LOCK_NOTE = '3D is off while moving. Turn on Passenger mode in the driving view to open it.';

export function wire3d({ screen, layout, host, onView }) {
	const group = screen.querySelector('[data-view-toggle]');

	if (!group || !document.createElement('canvas').getContext('webgl')) {
		group?.remove();
		return null;
	}

	const two = group.querySelector('[data-view-option="2d"]');
	const three = group.querySelector('[data-view-option="3d"]');
	const note = group.querySelector('[data-view-note]');
	const driveId = Number(screen.dataset.drive || 0) || null;
	let speedMps = null;
	let session = null;
	let opening = null;

	const lock = () => threeDLock({ activeDriveId: driveId, report: readReport(), speedMps });

	function render() {
		const { locked } = lock();
		three.setAttribute('aria-disabled', locked ? 'true' : 'false');
		note.hidden = !locked;

		if (locked && session) {
			close();
			window.Deck?.toast({ kind: 'info', title: 'Back to 2D', text: LOCK_NOTE });
		}
	}

	function pressed(view) {
		two.setAttribute('aria-pressed', view === '2d' ? 'true' : 'false');
		three.setAttribute('aria-pressed', view === '3d' ? 'true' : 'false');
		screen.dataset.view = view;
	}

	const spinner = Object.assign(document.createElement('span'), { className: 'spinner' });
	spinner.setAttribute('aria-hidden', 'true');

	async function open() {
		three.setAttribute('aria-busy', 'true');
		three.append(spinner);
		const attempt = {};
		opening = attempt;

		try {
			const [module, response] = await Promise.all([
				import('waypoint/map-3d'),
				fetch('/api/map/3d', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }),
			]);

			if (!response.ok) {
				throw new Error(response.status === 401 ? 'You\'ve been signed out. Reload the page to sign in again.' : 'Try again in a moment.');
			}

			const config = await response.json();

			if (opening !== attempt) {
				return;
			}

			const next = await module.ThreeDSession.open({ screen, layout, host, config });

			if (opening !== attempt || lock().locked) {
				next.destroy();
				return;
			}

			session = next;
			pressed('3d');
			onView(session);

			// For checks from dev tools, outside production (as window.waypointNav on the driving view).
			if (group.hasAttribute('data-debug')) {
				window.waypoint3d = session;
			}
		} catch (error) {
			if (opening === attempt) {
				pressed('2d');
				window.Deck?.toast({ kind: 'bad', title: 'The 3D view didn\'t open', text: error?.name === 'RuntimeError' || /WebGL/i.test(String(error?.message)) ? 'This browser can\'t draw 3D.' : (error?.message || 'Try again in a moment.') });
			}
		} finally {
			if (opening === attempt) {
				opening = null;
				three.removeAttribute('aria-busy');
				spinner.remove();
			}
		}
	}

	function close() {
		opening = null;
		three.removeAttribute('aria-busy');
		spinner.remove();

		if (session) {
			session.destroy();
			session = null;
			onView(null);
			delete window.waypoint3d;
		}

		pressed('2d');
	}

	three.addEventListener('click', () => {
		if (lock().locked) {
			window.Deck?.toast({ kind: 'info', title: '3D is off while moving', text: 'Turn on Passenger mode in the driving view to open it.' });
			return;
		}

		if (!session && !opening) {
			open();
		}
	});
	two.addEventListener('click', close);

	if (driveId) {
		window.addEventListener('storage', (event) => {
			if (event.key === DRIVE_STATE_KEY) {
				render();
			}
		});
		setInterval(render, 30000);

		// Already allowed: this page's own speed reading, for when the driving view isn't reporting.
		// In the Android app, "allowed" is the app's permission (native-bridge.js).
		locationAllowed().then((allowed) => {
			if (allowed) {
				navigator.geolocation.watchPosition((position) => {
					speedMps = Number.isFinite(position.coords.speed) ? position.coords.speed : null;
					render();
				}, () => {}, { enableHighAccuracy: false, maximumAge: 10000 });
			}
		});
	}

	group.hidden = false;
	render();

	return { close, get session() { return session; } };
}
