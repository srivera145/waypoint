// npm run build:debug                      builds android/app/build/outputs/apk/debug/app-debug.apk
// npm run install:debug -- --serial <id>    builds it, then installs it on that one device
//
// Finds the Android SDK (ANDROID_HOME, else Android Studio's default folder) and a JDK
// (JAVA_HOME, else Android Studio's bundled one), writes android/local.properties, and runs the
// Gradle wrapper. Installing goes through adb with an explicit device, never "every device".
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const android = join(root, 'android');
const args = process.argv.slice(2);
const task = args.find((arg) => !arg.startsWith('--')) ?? 'assembleDebug';
const serialFlag = args.indexOf('--serial');
const serial = serialFlag !== -1 ? args[serialFlag + 1] : process.env.ANDROID_SERIAL;
const windows = process.platform === 'win32';

function fail(message) {
	console.error(`\n${message}`);
	process.exit(1);
}

const sdk = process.env.ANDROID_HOME
	?? process.env.ANDROID_SDK_ROOT
	?? (windows ? join(process.env.LOCALAPPDATA ?? '', 'Android', 'Sdk') : join(process.env.HOME ?? '', 'Android', 'Sdk'));

if (!existsSync(join(sdk, 'platform-tools'))) {
	fail(`No Android SDK at ${sdk}. Install Android Studio (README: Tools), or set ANDROID_HOME.`);
}

const studioJbr = windows ? 'C:\\Program Files\\Android\\Android Studio\\jbr' : '/opt/android-studio/jbr';
const javaHome = process.env.JAVA_HOME && existsSync(process.env.JAVA_HOME) ? process.env.JAVA_HOME : (existsSync(studioJbr) ? studioJbr : null);

if (javaHome === null) {
	fail('No JDK found. Install JDK 21 or Android Studio (README: Tools), or set JAVA_HOME.');
}

// Gradle reads the SDK from here; the file is machine-specific and git-ignored.
writeFileSync(join(android, 'local.properties'), `sdk.dir=${sdk.replace(/\\/g, '\\\\').replace(/:/g, '\\:')}\n`);

const env = { ...process.env, ANDROID_HOME: sdk, JAVA_HOME: javaHome };
const gradlew = join(android, windows ? 'gradlew.bat' : 'gradlew');
const buildTask = task === 'installDebug' ? 'assembleDebug' : task;
const build = spawnSync(gradlew, [buildTask, '--console=plain'], { cwd: android, env, stdio: 'inherit', shell: windows });

if (build.status !== 0) {
	process.exit(build.status ?? 1);
}

const apk = join(android, 'app', 'build', 'outputs', 'apk', 'debug', 'app-debug.apk');

if (existsSync(apk)) {
	console.log(`\nAPK: ${apk} (${(statSync(apk).size / 1048576).toFixed(1)} MB)`);
}

if (task !== 'installDebug') {
	process.exit(0);
}

const adb = join(sdk, 'platform-tools', windows ? 'adb.exe' : 'adb');
const devices = execFileSync(adb, ['devices', '-l'], { encoding: 'utf8' })
	.split(/\r?\n/)
	.slice(1)
	.filter((line) => /\sdevice\s/.test(line))
	.map((line) => line.trim());

if (!serial) {
	fail(`Say which device to install on: npm run install:debug -- --serial <id>\nConnected:\n${devices.join('\n') || '(none: connect the phone first, README: Connect the phone)'}`);
}

if (!devices.some((line) => line.startsWith(`${serial} `))) {
	fail(`${serial} isn't connected. Connected:\n${devices.join('\n') || '(none)'}`);
}

const install = spawnSync(adb, ['-s', serial, 'install', '-r', apk], { stdio: 'inherit' });
process.exit(install.status ?? 1);
