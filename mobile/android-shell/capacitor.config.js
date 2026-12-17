/*
 * The Waypoint Android shell's Capacitor config. The app is not a copy of the web files: it
 * loads the Waypoint site from server.url, which comes from targets.json for the target named in
 * WAYPOINT_TARGET (dev, staging or production; dev when unset), or from WAYPOINT_URL when given.
 * `npm run sync:<target>` sets both and writes this into the Android project
 * (android/app/src/main/assets/capacitor.config.json), so switching sites is a sync and a build.
 *
 * Only dev may use plain http, and only to this computer through adb reverse (localhost or
 * 127.0.0.1): a phone treats localhost as a secure context, so geolocation works without a
 * certificate. Every other target must be https.
 */
const targets = require('./targets.json');

const target = process.env.WAYPOINT_TARGET || 'dev';

if (!targets[target]) {
	throw new Error(`Unknown WAYPOINT_TARGET "${target}". Use one of: ${Object.keys(targets).join(', ')}.`);
}

const url = (process.env.WAYPOINT_URL || targets[target].url || '').replace(/\/+$/, '');

if (url === '') {
	throw new Error(`No URL for the "${target}" target. Set it in targets.json, or pass WAYPOINT_URL.`);
}

const parsed = new URL(url);
const local = parsed.hostname === 'localhost' || parsed.hostname === '127.0.0.1';

if (parsed.protocol !== 'https:' && !(target === 'dev' && local && parsed.protocol === 'http:')) {
	throw new Error(`The "${target}" target must use https (plain http is only for dev on localhost): ${url}`);
}

/** Where the app opens: Waypoint's home screen (a signed-out driver is sent to sign in). */
const START_PATH = '/dashboard';

/** @type {import('@capacitor/cli').CapacitorConfig} */
module.exports = {
	appId: 'io.echodial.waypoint',
	appName: 'Waypoint',
	// Only the offline page lives in the app; everything else is the site at server.url.
	webDir: 'www',
	server: {
		url: url + START_PATH,
		// Plain http is allowed for dev's localhost only, by the debug build's network security
		// config (android/app/src/debug/res/xml/network_security_config.xml), not by this flag.
		cleartext: false,
		// No other site opens inside the app: links elsewhere go to the phone's browser.
		allowNavigation: [],
		// Shown (from www/) only when the site can't be reached at all; MainActivity keeps the
		// site's own page for HTTP errors such as a 404.
		errorPath: 'offline.html',
	},
	android: {
		// Native-to-page messages through evaluateJavascript, which keep arriving while the app
		// is in the background (the newer message channel stalls there after about five minutes:
		// capacitor-community/background-geolocation#89). Native GPS fixes depend on it.
		useLegacyBridge: true,
		// webContentsDebuggingEnabled is left to Capacitor: debug builds only (chrome://inspect).
		allowMixedContent: false,
	},
	plugins: {
		SystemBars: {
			// Waypoint's pages lay themselves out with env(safe-area-inset-*).
			insetsHandling: 'css',
		},
	},
};
