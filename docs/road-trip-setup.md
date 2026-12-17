# Road trip setup: Waypoint from the laptop in the RV

On the road, the laptop is Waypoint's server and the phone runs the Waypoint app, connected by a USB cable. Routing, place search, the map, posted speed limits and Look Ahead's places all come from data on the laptop, for the whole United States, so they work with no internet at all. Weather, traffic and Road Battle need the laptop to be online.

```text
phone (Waypoint app) --USB cable, adb reverse--> laptop: npm run serve (PHP, port 8765)
                                                    |-- MariaDB (HelmMySQL)
                                                    |-- Valhalla: routing, elevation, speed limits (port 8002)
                                                    |-- Photon: place search (port 2322)
                                                    `-- storage/maps/us.pmtiles: the map
```

Apache (HelmApache) serves the same Waypoint at <https://waypoint.local> in the laptop's browser. The phone doesn't use it.

## Before you leave (at home, with internet)

1. **Check the data covers the whole country.** In `.env`, `DEV_REGIONS=us`. From the project folder:

   ```powershell
   php scripts/build_regions.php sizes
   ```

   It should list `us` under Valhalla, Photon and Map tiles. Building it again (fresher OpenStreetMap data) is in [docker/README.md](../docker/README.md#development-regions).

2. **Sign in on the phone while you have internet.** Sign-in codes come by email. Once signed in, the app keeps you signed in for 30 days after you last use it, with no internet needed.

3. **Stop the laptop sleeping.** A sleeping laptop stops answering the phone. In PowerShell (no admin needed):

   ```powershell
   powercfg /change standby-timeout-ac 0          # never sleep on RV power
   powercfg /change standby-timeout-dc 0          # ...or on battery
   powercfg /setacvalueindex SCHEME_CURRENT SUB_BUTTONS LIDACTION 0   # closing the lid does nothing
   powercfg /setdcvalueindex SCHEME_CURRENT SUB_BUTTONS LIDACTION 0
   powercfg /setactive SCHEME_CURRENT
   ```

   To put them back after the trip: Settings → System → Power & battery → Screen, sleep & hibernate timeouts, and Control Panel → Power Options → Choose what closing the lid does.

4. **Trust the laptop for USB debugging.** Plug the phone in by USB. When the phone asks "Allow USB debugging?", tick "Always allow from this computer" and tap Allow. `adb devices` on the laptop should then list the phone as `device`.

5. **Offline voices on the phone.** Directions are spoken by the phone, which needs its voice data stored locally. In the phone's Settings, search for:
   - "Text-to-speech output", then the gear beside Speech Services by Google → Install voice data → English (United States).
   - "On-device speech recognition" → English (US), for Road Battle answers.

6. **Rehearse once.** Turn Wi-Fi off on both, run the steps below, plan a route and start it. Turn Wi-Fi back on afterwards.

## Each time you drive

1. Plug the phone into the laptop with the USB cable. The cable also charges the phone; give the laptop RV power.
2. In PowerShell, from the project folder (`C:\Helm\resources\server\sites\waypoint`):

   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts\start-map-stack.ps1 -Serve
   ```

   It checks that MariaDB and Apache are running, starts Valhalla and Photon if they aren't answering yet, waits until both are ready, then runs `npm run serve`. Valhalla is ready about 2 seconds after it starts and Photon about 15 seconds after; the whole command took 19 seconds on 2026-11-22. You'll see:

   ```text
   Valhalla is ready.
   Photon is ready.
   Phone: <the phone's serial>
   adb reverse: the phone's http://localhost:8765 now reaches this computer's port 8765.
   ```

3. Open Waypoint on the phone, plan the route and tap Start.
4. Leave the PowerShell window open for the whole drive. Closing it stops the app reaching the laptop.

**Time zones.** Arrival times are in the phone's own clock. From New Mexico to Florida you go from Mountain to Central to Eastern time. The phone moves its clock forward as you cross, and the arrival time shown moves with it: an arrival shown as 5:00 PM in New Mexico reads 7:00 PM once you're on Eastern time.

### The same steps by hand

```powershell
# 1. Valhalla (routing): from the project folder
$vh = "$PWD\docker\valhalla\custom_files\vh\Lib\site-packages"
$env:PATH = "$vh\pyvalhalla.libs;$vh\valhalla\bin;$env:PATH"
Start-Process "$vh\valhalla\bin\valhalla_service.exe" -ArgumentList 'valhalla.json', '4' -WorkingDirectory docker\valhalla\custom_files\us -WindowStyle Hidden

# 2. Photon (place search)
Start-Process java -ArgumentList '-Xmx2g', '-jar', 'data/bin/photon-1.3.0.jar', 'serve', '-data-dir', 'data/us', '-listen-ip', '127.0.0.1', '-listen-port', '2322', '-default-language', 'en' -WorkingDirectory docker\photon -WindowStyle Hidden

# 3. Apache and MariaDB: Helm's Windows services start with Windows. If not:
Start-Service HelmMySQL, HelmApache

# 4. Wait until both answer, then serve the phone (the only device adb has, or --serial <id>)
curl.exe http://127.0.0.1:8002/status
curl.exe http://127.0.0.1:2322/status
cd mobile\android-shell; npm run serve
```

## What needs internet on the laptop

| Feature | Needs internet | Without it |
|---|---|---|
| Routing, including RV clearances and elevation grades (Valhalla) | No | Works |
| Place search (Photon) | No | Works |
| The map (`storage/maps/us.pmtiles`) | No | Works |
| Look Ahead places: fuel, food, rest areas, campgrounds, dump stations, truck stops | No | Works (the `places` table) |
| Spoken directions | No | Works, using the phone's voice data (step 5 above) |
| Saved routes, Start, rerouting | No | Works |
| Look Ahead weather (National Weather Service) | Yes | No weather in Look Ahead |
| Look Ahead traffic and closures (TomTom) | Yes | No traffic or closures |
| Road Battle (questions by Claude) | Yes, for new questions and for judging close answers | Asks questions already in its bank for the area (repeating ones from earlier games if it must); when those run out, no new rounds |
| Signing in (emailed code) | Yes | Stay signed in instead (step 2 above) |
| 3D view's satellite imagery (Cesium ion) | Yes | The 3D view draws Waypoint's own map instead |

**Internet from the phone.** If the phone has signal, Settings → Network & internet → Hotspot & tethering → USB tethering gives the laptop the phone's connection over the same cable; weather, traffic and Road Battle then work. USB debugging keeps working alongside it. It uses the phone's data plan.

**No internet at all.** Look Ahead still asks for weather and traffic on every refresh and waits for them to time out (up to 6 seconds). To skip that, turn them off for this server only (your `.env` stays as it is):

```powershell
$env:WEATHER_PROVIDER = 'none'; $env:TRAFFIC_PROVIDER = 'none'
cd mobile\android-shell; npm run serve
```

## If the laptop sleeps or the cable comes out mid-drive

**The drive carries on.** The phone keeps its GPS, the current route, the turn-by-turn directions and the voice, and the map already on screen stays. Pulling the cable never ends a drive; only End or arriving does.

**What pauses until the laptop is back:**

- Rerouting. Leave the route and you'll see "Couldn't reroute: Waypoint can't be reached right now. Keeping the old route; trying again in 10 s." It keeps trying by itself.
- Look Ahead updates.
- Map detail for areas not yet shown.
- Road Battle.

**Getting it back:**

1. Plug the cable back in, or wake the laptop.
2. Within 5 seconds the `npm run serve` window says "The phone is back: adb reverse restored, the app reaches Waypoint again." The app carries on by itself; there's nothing to tap.
3. If the `npm run serve` window is gone, or shows an error, run the start command again. It's safe to run at any time and starts only what isn't answering.
4. If the phone shows "Waypoint can't be reached" (this happens only if the app was opened or reloaded while disconnected), tap **Try again** once the cable is back.
5. If the phone asks "Allow USB debugging?" again, tap Allow.

After the laptop wakes from sleep, Valhalla, Photon, MariaDB and Apache carry on where they were; nothing needs restarting. To check them:

```powershell
curl.exe http://127.0.0.1:8002/status      # Valhalla
curl.exe http://127.0.0.1:2322/status      # Photon
```

## Stopping

`Ctrl+C` in the `npm run serve` window stops the phone's server. Valhalla and Photon can stay running (about 2 GB of memory between them after a cross-country route and a few searches; at most about 3.5 GB: Valhalla's 1 GB tile cache and Photon's 2 GB heap) or be stopped:

```powershell
Get-Process valhalla_service | Stop-Process
Get-CimInstance Win32_Process -Filter "Name='java.exe'" | Where-Object { $_.CommandLine -match 'photon-1.3.0.jar' } | ForEach-Object { Stop-Process -Id $_.ProcessId }
```

## The data on the laptop

All of it was built on 2026-11-22 from OpenStreetMap data of 2026-11-21 (Photon's dump: 2026-11-14), for the lower 48 states, Alaska and Hawaii. Sizes are as Windows shows them.

| What | Where | Size |
|---|---|---|
| Routing tiles (Valhalla) | `docker/valhalla/custom_files/us/valhalla_tiles` | 20.1 GB |
| Elevation (Valhalla, 1,311 one-degree tiles) | `docker/valhalla/custom_files/us/elevation_data` | 31.7 GB |
| Place search (Photon, 54.7 million places) | `docker/photon/data/us/photon_data` | 13.4 GB |
| The map (Protomaps, zoom 0–15) | `storage/maps/us.pmtiles` | 16.0 GB |
| Look Ahead and Road Battle places (876,525 rows) | the `places` table in MariaDB | 0.2 GB |

That's about 81 GB in all. None of it is needed again from the internet until you want fresher data; rebuilding is in [docker/README.md](../docker/README.md#development-regions).
