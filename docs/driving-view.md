# The driving view: movement and the vehicle icon

How `/navigate/{id}` draws the vehicle and moves the camera. Look Ahead's Up Next strip, Ask
and the spoken announcements are in docs/look-ahead.md; finding a place to stop for the night
(the moon button, "find a place to stop for the night") is in docs/overnight.md. Rest areas for
the direction of travel are in docs/rest-areas.md; fun facts (the card under the banner, "tell me
more", "that's wrong") in docs/discovery.md; what the microphone heard (shown large mid-screen
for a few seconds) and "say it again" in docs/listening.md.

## Smooth movement (`public_html/js/nav-smooth.js`)

Fixes come about once a second; the vehicle and camera move on every animation frame
(`requestAnimationFrame` in `navigate.js`). The math is a pure module, tested by
`tests/js/nav-smooth.test.mjs`.

- **Along the route, not across it.** Between fixes the vehicle carries on from the last fix's
  snapped progress (the engine's `alongM`) at its speed, along the route line, so it follows
  curves. Dead reckoning stops after 2.5 s without a fix and holds (a late fix, a tunnel).
- **Blending.** A new fix is not snapped to: the difference between what is drawn and the fix
  is eased out over 1 s (`SMOOTH.blendMs`). A fix more than 400 m ahead (after a gap, or a
  hidden page) is jumped to.
- **Never backward.** The progress drawn never decreases. A noisy fix behind the drawn
  vehicle makes it wait for the fix's track to catch up instead of reversing.
- **Off the route** (a wrong turn) there is no line to follow: the vehicle glides to each fix
  over the blend time, and onto the new route after a reroute.
- **Heading.** On the route, the direction of the route over the next 12 m or more (so a
  corner turns smoothly), filtered with a 0.25 s time constant. Off the route, the fix's own
  heading, ignoring changes under 4 degrees. Stopped (under 1 m/s), the heading is held.
- **Camera.** Eased bearing (0.6 s), zoom by speed (17 at a standstill to 14.8 at 75 mph),
  closer as a turn approaches (from about 12 s or 300 m out, reaching 17 at the turn), and
  more road ahead at speed: the vehicle sits 30% down the visible map when stopped, 58% at
  60 mph and up. The visible area is measured on layout changes, never per frame.
- **Screen off, app hidden.** The loop stops while the page is hidden (the Android app with
  the screen off or in the background: fixes still come and guidance still speaks). On
  return the vehicle goes straight to the latest fix and the loop starts again.
- **Simulator.** Its 4x clock speeds dead reckoning up to match (`timeScale`).
- **Checks.** In development, `window.waypointNav.frames()` gives the frame timing (frames,
  fps, interval percentiles, frames over 25 and 50 ms) since the loop last started.

## The vehicle icon

- One top-down drawing per vehicle type in `views/partials/vehicle-icons.php`: car, SUV,
  pickup, RV (a Class C: the narrower cab and hood in front, the cab-over bunk lighter, an air
  conditioner on the roof), truck, truck and trailer, motorcycle; bike and walking routes keep
  an arrow. Inline SVG symbols, front facing north on a 48-unit box, with a white outline
  (dark round a white vehicle) and an offset shadow so they read on light, dark and satellite
  maps. `Keel\App\Models\VehicleIcon` maps types to symbols and holds the color choices.
- **Color:** picked on the vehicle form (`vehicles.icon_color`): Waypoint color (the theme's
  brand color, the default), red, orange, yellow, green, blue, white, graphite. The paints are
  in keel.css (`.vehicle-icon[data-color]`).
- **2D (driving view):** `vehicle-icon.js` `createPuck()`, a MapLibre marker lying flat on the
  map and turned to the smoothed heading. A soft halo shows the GPS accuracy once it is wider
  than the icon; a poor fix fades the icon; lost GPS turns it grey inside a pulsing ring.
- **3D:** the same drawing as a Cesium billboard (`standaloneSvg()` inlines the symbol with
  its colors resolved), lying along the route: it rides the Journey and marks the elevation
  profile's reading.
- **Vehicle list:** the icon in each row's tile.
- A page that uses `<use href="#vi-...">` must give its `<svg>` the viewBox `0 0 48 48`: a
  `<use>` puts the symbol's corner at the origin.
