# Waypoint for Android

The Waypoint Android app: a [Capacitor](https://capacitorjs.com) shell that opens the Waypoint
site (it is not a copy of the web files) and adds what a browser can't do on a real drive:

| In the app | Instead of the browser's | Why |
| --- | --- | --- |
| GPS from a foreground service (type `location`) with a "Waypoint is navigating" notification | `navigator.geolocation` | Keeps coming with the screen off or another app in front |
| Android text-to-speech, holding audio focus that ducks music | `speechSynthesis` | Speaks in the background; music dips under each prompt |
| Android speech recognition, on the phone itself when English is installed for it | Web Speech recognition | Road Battle answers without the browser's online service |
| While listening: music ducks, and a connected Bluetooth headset or car hands-free microphone is used | (nothing) | Answers heard over road noise and music (docs/listening.md) |
| The window's keep-screen-on flag | Wake Lock API | Works every drive |

The PHP app stays build-free. The only web-side piece is `public_html/js/native-bridge.js`: it
finds the app's plugins (Capacitor puts `window.Capacitor.Plugins` on every page) and plugs them
into the driving view, the saved-route page and Road Battle. In a plain browser it finds nothing
and every page runs exactly as before.

App id `io.echodial.waypoint`, name "Waypoint". Android 7.0+ (minSdk 24), targets Android 16
(targetSdk 36). Capacitor 8.6.2.

## What's in this folder

| Path | What it is |
| --- | --- |
| `capacitor.config.js` | The app's config. `server.url` comes from `targets.json` (see [Sites](#sites-dev-staging-production)) |
| `targets.json` | The site each build target loads |
| `www/` | Only the offline page the app shows when the site can't be reached |
| `android/` | The Android project. `MainActivity.java` and `WaypointShellPlugin.java` are Waypoint's own code; the rest is Capacitor's template |
| `android/app/src/main/java/com/equimaps/.../WatcherReset.java` | Waypoint's: stops a location watcher a page left running (sits in the plugin's package on purpose) |
| `scripts/` | `npm run` helpers: sync, build, install, the dev server |
| `dev/router.php` | Router for PHP's built-in server (the dev site for the phone) |

## Plugins

| Plugin | Version | License | Used for |
| --- | --- | --- | --- |
| `@capacitor-community/background-geolocation` | 1.3.1 | MIT | GPS in a foreground service (type `location`) with the navigating notification |
| `@capgo/capacitor-speech-recognition` | 8.6.0 | MPL-2.0 | Road Battle answers, on-device when available (used unmodified) |
| `@capacitor-community/keep-awake` | 8.0.1 | MIT | Keeping the screen on while driving |
| `WaypointShell` (in `android/app`) | — | this project | Text-to-speech with audio focus, permission states and requests, settings screens, a wake lock during a drive, the on-device speech check, and while listening: ducking and the Bluetooth microphone (`listening`; the speech recognition plugin does neither) |

`@capacitor-community/text-to-speech` 8.0.2 (MIT) was checked and not used: it never asks for
audio focus, so music would play at full volume under every prompt, and an utterance that is cut
off never settles its promise, which would stall Waypoint's prompt queue.

## Tools

Checked on this computer on 2026-11-22:

| Tool | Status here | Needed for |
| --- | --- | --- |
| JDK 21 | Installed: Microsoft OpenJDK 21.0.12 (`JAVA_HOME` set) | Gradle |
| Android Studio | Installed: 2026.1.4, with the Android SDK in `%LOCALAPPDATA%\Android\Sdk` | The SDK and its tools |
| Android SDK Platform 36, Build-Tools 35 | Installed on 2026-11-22 by the first build (Gradle fetches them automatically; licenses were already accepted) | Compiling |
| Platform tools (`adb`) 37.0.1 | Installed (also on `PATH` through winget) | Installing on the phone |
| Gradle | Not installed globally, not needed: the project's wrapper (`android/gradlew.bat`) downloads Gradle 8.14.3 into `%USERPROFILE%\.gradle` | Building |
| Node.js 22 | Installed: 22.23 with npm 11 | `npm run ...` |
| PHP 8.2 | Installed (Helm) | The dev site |

### Installing them on another Windows PC

1. **Android Studio** (includes a JDK, the SDK and `adb`):
   1. Download it from <https://developer.android.com/studio> and run the installer with the
      default options ("Android Virtual Device" can be left ticked or not).
   2. Open Android Studio. In the setup wizard choose **Standard**, accept the licenses (select
      each license on the left, then **Accept**), and click **Finish**. It downloads the SDK into
      `%LOCALAPPDATA%\Android\Sdk`.
   3. Confirm: in a new PowerShell window,
      `& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" version` prints a version.
2. **JDK 21** (optional: the build scripts fall back to Android Studio's bundled JDK in
   `C:\Program Files\Android\Android Studio\jbr`):
   1. `winget install Microsoft.OpenJDK.21`, or download the MSI from
      <https://learn.microsoft.com/java/openjdk/download> and tick "Set JAVA_HOME variable".
   2. Confirm: `java -version` in a new window prints `openjdk version "21...`.
3. **Node.js 22**: download the Windows installer (LTS) from <https://nodejs.org>, keep the
   defaults. Confirm: `node -v` prints `v22...` and `npm -v` prints a version.

## Connect the phone (wireless debugging)

Once per phone (and again if you revoke debugging authorizations):

1. On the phone: **Settings > About phone**, tap **Build number** seven times to turn on
   Developer options.
2. **Settings > System > Developer options > Wireless debugging**: turn it on (same Wi-Fi as the
   computer) and allow the network.
3. Tap **Pair device with pairing code**. It shows an IP address and port, and a 6-digit code.
4. On the computer: `adb pair 192.168.1.206:41234 123456` (the IP:port and code from step 3).
   It answers `Successfully paired`.

Every time after that:

1. The **Wireless debugging** screen shows **IP address & Port** (the port changes whenever
   wireless debugging restarts). Run `adb connect 192.168.1.206:35543` with those.
2. `adb devices -l` lists the phone as `model:Pixel_11_Pro_Fold`. Its first column is the
   serial the commands below take (for example `192.168.1.206:35543`).

More than one device is often connected here (a TV is on adb too), so every command below names
the phone with `--serial` or `adb -s`. A USB cable works the same way: with USB debugging on, the
serial is the phone's hardware serial instead of an IP.

## Dev setup: the phone on this computer's Waypoint

The phone loads `http://localhost:8765`. `adb reverse` makes the phone's port 8765 this
computer's port 8765, where PHP's built-in server runs the Waypoint checkout. Android treats
`localhost` as a secure context, so location works without a certificate. Plain http is allowed
only to `localhost`/`127.0.0.1`, and only in debug builds (`android/app/src/debug/res/xml/network_security_config.xml`).

In PowerShell, from `mobile\android-shell`:

1. First time only: `npm install`
2. Valhalla, Photon and MariaDB running, as for `waypoint.local` (`docker/README.md`).
3. Point the app at the dev site and build it:

   ```powershell
   npm run sync:dev
   npm run build:debug
   ```

   The APK is `android\app\build\outputs\apk\debug\app-debug.apk`.
4. Install it on the phone:

   ```powershell
   npm run install:debug -- --serial 192.168.1.206:35543
   ```

5. Start the dev site for the phone (leave it running; Ctrl+C stops it and removes the reverse):

   ```powershell
   npm run serve
   ```

   With one device connected to adb, it uses that one. With several (a TV on the same
   network, say), name the phone: `npm run serve -- --serial 192.168.1.206:35543`, or set
   `ANDROID_SERIAL`. To override `.env` for this server only, set variables first, for example
   `$env:TRIVIA_PROVIDER = 'fake'; npm run serve` keeps Road Battle off the Claude API.
6. Open **Waypoint** on the phone and sign in with your email code.

The same by hand: `adb -s <serial> reverse tcp:8765 tcp:8765`, then from the repository root
`php -d variables_order=EGPCS -S 127.0.0.1:8765 -t public_html mobile/android-shell/dev/router.php`.

The reverse lasts only while the phone is connected to adb, so `npm run serve` checks it every
5 seconds. When the cable comes out (or Wi-Fi debugging drops), it says "The phone
disconnected. Waiting for it". When the phone is back, it adds the reverse again and says "The
phone is back: adb reverse restored". If the app shows **Waypoint can't be reached**, the server isn't running or the
phone isn't connected; fix that and tap **Try again**.

PHP's built-in server answers one request at a time on Windows, so a slow Look Ahead (weather
waits up to 6 s) holds up map tiles for that long. The dev site works only while the phone can
reach this computer through adb. For a drive with the laptop in the vehicle and the phone on its
USB cable, see [docs/road-trip-setup.md](../../docs/road-trip-setup.md).

## Reinstalling later

From `mobile\android-shell` in PowerShell, with the phone connected (`adb devices -l` lists it):

```powershell
npm run build:debug
npm run install:debug -- --serial <serial>
```

or, with an APK already built,
`adb -s <serial> install -r android\app\build\outputs\apk\debug\app-debug.apk`.
`-r` keeps the app's data, permissions and sign-in. To start clean:
`adb -s <serial> uninstall io.echodial.waypoint`, then install again.

After pulling changes to the plugins, `package.json` or `capacitor.config.js`, run
`npm install` and `npm run sync:dev` before building. Changes to the PHP site or
`public_html/js` need no rebuild: the app loads them from the site.

## Sites: dev, staging, production

`targets.json` holds each target's URL; `npm run sync:<target>` writes it into the Android
project, and the next build carries it:

```powershell
npm run sync:staging -- --url https://staging.example.com
npm run build:debug
```

`--url` (or `WAYPOINT_URL`) overrides `targets.json`. Staging and production must be https;
the sync refuses anything else. Run `npm run sync:dev` to go back to the dev site. Only debug
builds are set up: a release build needs a signing key (Android Studio, **Build > Generate
Signed App Bundle**), which this project doesn't have yet.

No API keys are in the app: it only knows the site's address. Every key stays on the server.

## Permissions, as the app asks for them

| When | What | If refused |
| --- | --- | --- |
| First tap on **Go** | An explanation screen (location keeps working with the screen off, the notification shows the whole time, location stops at End or arrival), then Android's location prompt ("While using the app", Precise), then notifications (Android 13+) | Location: **Allow location** asks again; once Android won't ask, **Open settings** and back carries on by itself. Approximate only: **Allow precise**. Phone location off: opens the location switch. Notifications: the drive still starts, with a message and **Open settings** |
| **Start** on a route saved from "Your location" | Android's location prompt if not yet allowed | **Try again**, **Open settings**, or **Plan this trip again** from a starting point |
| Starting Road Battle | The microphone | Answers are typed (by a passenger, while moving); the setup offers **Allow the microphone** or **Open settings** |

"Not now" always goes back to the pre-drive card, where **Go** tries again and **Cancel** ends
the drive. "Allow all the time" (`ACCESS_BACKGROUND_LOCATION`) is never asked for: location
from a foreground service started by a drive counts as use while the app is in use.

Location runs only during a drive: the watcher starts on **Go** and is removed at once on
**End**, arrival, **Cancel**, or leaving or reloading the driving page (the app also removes a
watcher a page left behind). A drive abandoned from somewhere else (starting another drive on
another device) stops this phone's GPS at the driving view's next request to Waypoint, which
Look Ahead makes at least every 5 minutes. Positions stay in the page; only a reroute, or
starting a route saved from your location, sends one to Waypoint, in the request body.

## Testing

* Bridge unit tests (Node, fake plugins): from the repository root,
  `node --test tests/js/native-bridge.test.mjs`, or the whole JS suite with
  `node --test "tests/js/*.test.mjs"`.
* Inspect the app's page: debug builds can be inspected from `chrome://inspect` on the computer
  (the phone connected through adb). On the driving view, `window.waypointNav.app` is `true` in
  the app.
* A drive at the desk without moving: the driving view's **Simulate** (dev only) runs the
  route with a pretend GPS inside the page (the app's voice and keep-awake, not its GPS).
  The app's own GPS can't be faked from adb on this phone: Android's shell test providers
  (`adb shell cmd location providers ...`) don't reach Google's fused location, which keeps
  using the phone's real position. Test the GPS path, and the screen-off checks, on a real
  drive with a staging or production build.
* Fold and unfold without folding: `adb -s <serial> shell cmd device_state state 2` (open),
  `... state 0` (closed), and `... state reset` afterwards to follow the hinge again.

## Limits

* The dev site's map, place search and roads cover the states in `DEV_REGIONS` (Utah and New
  Mexico, plus the Four Corners strip between them). The app knows where the phone is anywhere,
  but outside those the map around it is blank and a route can't start from there ("not near a
  road"). Adding a state is `docker/README.md`, "Add a state".
* Road Battle listens only with the screen on: Android gives the microphone to apps in the
  background only through a microphone foreground service, which the app doesn't run. Guidance
  and the game's questions are still spoken with the screen off.
* Signing in lasts until Android ends the app's process: Keel's session cookie has no expiry
  date (`lifetime => 0` in `src/Core/Session.php`), so the WebView drops it with the process,
  as a browser does when it quits. During a drive the app's foreground service keeps the
  process alive. Staying signed in across restarts would be a Keel change.
* Android Auto, CarPlay and iOS are out of scope.
* The pages run edge to edge; they lay out around the status and gesture bars with
  `env(safe-area-inset-*)`.
