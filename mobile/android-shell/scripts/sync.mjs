// npm run sync:<dev|staging|production> [-- --url https://...]
//
// Writes the target's server.url (capacitor.config.js reads targets.json, or --url / WAYPOINT_URL)
// and the plugins into the Android project. Build and install afterwards: the URL is baked into
// the APK.
import { spawnSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const args = process.argv.slice(2);
const target = args.find((arg) => !arg.startsWith('--')) ?? process.env.WAYPOINT_TARGET ?? 'dev';
const urlFlag = args.indexOf('--url');
const env = { ...process.env, WAYPOINT_TARGET: target };

if (urlFlag !== -1 && args[urlFlag + 1]) {
	env.WAYPOINT_URL = args[urlFlag + 1];
}

const cli = join(root, 'node_modules', '@capacitor', 'cli', 'bin', 'capacitor');
const result = spawnSync(process.execPath, [cli, 'sync', 'android'], { cwd: root, env, stdio: 'inherit' });

if (result.status === 0) {
	Object.assign(process.env, env);
	const { default: config } = await import('../capacitor.config.js');
	console.log(`\nThe app now loads ${config.server.url} (target: ${target}). Build it with: npm run build:debug`);
}

process.exit(result.status ?? 1);
