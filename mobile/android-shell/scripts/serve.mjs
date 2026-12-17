// npm run serve [-- --serial <id>] [--port 8765]
//
// The dev site for the app: PHP's built-in server for Waypoint on 127.0.0.1:<port> (the
// dev target's port, targets.json), and `adb reverse` so the phone's http://localhost:<port>
// reaches it. Ctrl+C stops the server and removes the reverse.
//
// --serial picks the phone; without it, the one device adb has (a phone on a USB cable). The
// reverse ends whenever the phone disconnects (cable out, laptop asleep, adb restarted), so it
// is checked every few seconds and put back as soon as the phone is there again.
//
// Environment variables override .env for this server only (php -d variables_order=EGPCS),
// for example TRIVIA_PROVIDER=fake to keep Road Battle off the Claude API while testing.
import { execFile, execFileSync, spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import targets from '../targets.json' with { type: 'json' };

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const site = join(root, '..', '..');
const args = process.argv.slice(2);
const flag = (name) => {
	const at = args.indexOf(`--${name}`);
	return at !== -1 ? args[at + 1] : undefined;
};
const port = Number(flag('port') ?? new URL(targets.dev.url).port ?? 8765);
const windows = process.platform === 'win32';
const sdk = process.env.ANDROID_HOME ?? (windows ? join(process.env.LOCALAPPDATA ?? '', 'Android', 'Sdk') : join(process.env.HOME ?? '', 'Android', 'Sdk'));
const adb = existsSync(join(sdk, 'platform-tools')) ? join(sdk, 'platform-tools', windows ? 'adb.exe' : 'adb') : 'adb';

/** Serials of the devices adb can talk to now ("device" state, not "offline"/"unauthorized"). */
function connectedSerials() {
	try {
		return execFileSync(adb, ['devices'], { encoding: 'utf8' })
			.split('\n')
			.slice(1)
			.map((line) => line.trim().split(/\s+/))
			.filter(([id, state]) => id && state === 'device')
			.map(([id]) => id);
	} catch (error) {
		return [];
	}
}

let serial = flag('serial') ?? process.env.ANDROID_SERIAL;

if (!serial) {
	const serials = connectedSerials();

	if (serials.length !== 1) {
		console.error(serials.length === 0
			? 'No phone is connected. Plug it in by USB (and allow USB debugging on it), or pass --serial <id>.'
			: `Several devices are connected (${serials.join(', ')}). Say which phone: npm run serve -- --serial <id>.`);
		process.exit(1);
	}

	serial = serials[0];
	console.log(`Phone: ${serial}`);
}

execFileSync(adb, ['-s', serial, 'reverse', `tcp:${port}`, `tcp:${port}`], { stdio: 'inherit' });
console.log(`adb reverse: the phone's http://localhost:${port} now reaches this computer's port ${port}.`);

// Keep the reverse up: it vanishes when the phone disconnects, and nothing else puts it back.
let tunnel = 'up';
const keepTunnel = setInterval(() => {
	execFile(adb, ['-s', serial, 'reverse', '--list'], { encoding: 'utf8', timeout: 4000 }, (error, stdout) => {
		if (error) {
			if (tunnel !== 'down') {
				console.log(`${new Date().toLocaleTimeString()} The phone disconnected. Waiting for it (plug the cable back in, or wake the laptop).`);
				tunnel = 'down';
			}
			return;
		}

		if (stdout.includes(`tcp:${port}`)) {
			return;
		}

		execFile(adb, ['-s', serial, 'reverse', `tcp:${port}`, `tcp:${port}`], { timeout: 4000 }, (addError) => {
			if (!addError) {
				console.log(`${new Date().toLocaleTimeString()} The phone is back: adb reverse restored, the app reaches Waypoint again.`);
				tunnel = 'up';
			}
		});
	});
}, 5000);

const php = spawn('php', ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${port}`, '-t', join(site, 'public_html'), join(root, 'dev', 'router.php')], {
	cwd: site,
	stdio: 'inherit',
});

const stop = () => {
	clearInterval(keepTunnel);
	try {
		execFileSync(adb, ['-s', serial, 'reverse', '--remove', `tcp:${port}`], { stdio: 'ignore' });
	} catch (error) {
		// The phone went away first: nothing to remove.
	}
	php.kill();
};

process.on('SIGINT', () => {
	stop();
	process.exit(0);
});

php.on('exit', (code) => {
	stop();
	process.exit(code ?? 0);
});
