/* Whether a drive in progress rules out the 3D view, shared between the driving view, which
 * knows (navigate.js publishes its state here), and the map screens, which ask (map.js,
 * saved-route.js). The state lives in this browser's localStorage only; nothing about where
 * the vehicle is goes to the server.
 *
 * Rule: while a drive is active and the vehicle is moving, 3D stays shut unless Passenger
 * mode is on in the driving view. When the driving view hasn't reported for a while (closed,
 * or a background tab), the map screen's own speed reading decides, if it has one.
 *
 * Pure apart from the storage helpers, so tests/js/drive-state.test.mjs loads it in Node.
 */

export const DRIVE_STATE_KEY = 'waypoint-drive';

/** The driving view reports at least this often while it runs (background tabs may be throttled to once a minute). */
export const HEARTBEAT_MS = 15000;

/** A report older than this no longer says whether the vehicle is moving. */
export const FRESH_MS = 3 * 60 * 1000;

/** The driving view's threshold for moving (nav-engine THRESHOLDS.movingMps: 5 mph). */
export const MOVING_MPS = 5 * 0.44704;

/**
 * Whether 3D is shut now.
 *   activeDriveId  the drive the server says is active, or null
 *   report         the driving view's last report {id, moving, passenger, at}, or null
 *   speedMps       this page's own reading of the device's speed, or null when it has none
 */
export function threeDLock({ activeDriveId, report = null, speedMps = null, now = Date.now() }) {
	if (!activeDriveId) {
		return { locked: false };
	}

	const sameDrive = report !== null && Number(report.id) === Number(activeDriveId);

	// Passenger mode stays on until it is switched off, so an old report still counts for it.
	if (sameDrive && report.passenger) {
		return { locked: false, passenger: true };
	}

	if (sameDrive && now - Number(report.at) <= FRESH_MS) {
		return { locked: Boolean(report.moving) };
	}

	return { locked: speedMps !== null && speedMps > MOVING_MPS };
}

/* --- Storage ------------------------------------------------------------------------- */

export function readReport(storage = globalThis.localStorage) {
	try {
		const report = JSON.parse(storage?.getItem(DRIVE_STATE_KEY) ?? 'null');
		return report && typeof report === 'object' ? report : null;
	} catch (error) {
		return null;
	}
}

export function publishReport({ id, moving, passenger }, storage = globalThis.localStorage, now = Date.now()) {
	try {
		storage?.setItem(DRIVE_STATE_KEY, JSON.stringify({ id: Number(id), moving: Boolean(moving), passenger: Boolean(passenger), at: now }));
	} catch (error) {
		// No storage (private window, blocked site data): the map screen falls back to its own speed reading.
	}
}

export function clearReport(id, storage = globalThis.localStorage) {
	try {
		if (Number(readReport(storage)?.id) === Number(id)) {
			storage?.removeItem(DRIVE_STATE_KEY);
		}
	} catch (error) {
		// As above.
	}
}
