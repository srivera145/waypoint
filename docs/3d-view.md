# The 3D route view

The **2D / 3D** switch on `/map` and on a saved route's page shows the routes on 3D terrain:

- Every route option is drawn on the ground. The selected one is bold in the brand colour and
  the others are muted grey. Tapping a line selects it, and the cards follow, with the same
  rules as the 2D map.
- Look Ahead markers are shown too. Warnings are large and red, notices amber, and the rest
  small and grey.
- The camera opens tilted about 45°, north up, with the selected route filling the part of the
  screen the search panel and sheet leave uncovered.
- **The elevation profile is linked to the map.** Hovering or dragging along the profile (or
  focusing it and using the arrow keys) moves a marker along the 3D route. The marker and the
  line under the profile show the height and grade there, read off the same profile the chart
  draws. Tapping a point on a 3D line highlights it on the profile.
- **Journey** flies along the selected route, from start to finish, behind and above it. It
  lasts 30 seconds for trips up to 20 km, rising to 60 seconds at 300 km. It ends on the
  overview, with **Pause** and **Exit** buttons while it flies. With reduced motion on, it goes
  straight to the overview.
- Switching back to 2D keeps the selection. The 2D map is exactly where it was, because it
  stayed underneath.

The driving view never offers 3D and never loads Cesium.

## What it costs a page

Nothing until the 3D button is tapped. Pages that offer 3D load two small modules up front:

- `js/map-3d-toggle.js` runs the switch;
- `js/drive-state.js` holds the driving lock.

On the tap, the page imports `js/map-3d.js`, which imports CesiumJS from
`public_html/vendor/cesium@1.147.0`. That is 4.8 MB, or 1.3 MB with gzip where Apache's
`mod_deflate` is loaded. At the same moment it fetches `GET /api/map/3d` for the
configuration.

Leaving 3D destroys the viewer and its WebGL context, and the hidden basemap renderer too. The
Cesium module stays in the browser's memory until the page is left (ES modules can't be
unloaded), but it draws nothing.

On phones:

- **Request-render mode:** Cesium draws only when something changes. Idle, it draws 0 frames.
- **Small screens** (under 48rem, or 4 or fewer CPU cores) get coarser terrain
  (`maximumScreenSpaceError` 4), a 60-tile cache and no MSAA.
- **During Journey**, basemap tiles stop at level 12.

## Terrain and imagery

| `CESIUM_ION_TOKEN` | Terrain | Imagery |
|---|---|---|
| set, and ion accepts it | Cesium World Terrain (ion asset 1) | `CESIUM_ION_IMAGERY_ASSET_ID`, else CesiumJS's default: Bing Maps Aerial (asset 2) |
| empty, or ion refuses it | a smooth globe, with a **Terrain unavailable** note | Waypoint's own basemap (the `.pmtiles` archive the 2D map uses) draped on the globe; without a basemap, Cesium's bundled Natural Earth image |

**How the basemap is draped:** a hidden MapLibre map draws each Cesium imagery tile from the
same archive and style as the 2D map, in light or dark like the page. It renders a 768 px square
and keeps the middle 512 px, so labels join up across tiles.

It runs one tile at a time on the main thread:

- on a laptop's integrated GPU it takes about 0.1 s a tile;
- in software WebGL it takes about 1.3 s a tile.

No Waypoint basemap is ever drawn over ion imagery: Bing's terms forbid combining it with
other maps.

Without a token, 3D sends nothing new anywhere: only the basemap byte ranges the 2D map already
reads. With one, the browser requests terrain and imagery tiles for the area in view from
Cesium ion (and Bing through it). Waypoint's server sees no new coordinates either way.

## The Cesium ion token

The token reaches the browser only from `GET /api/map/3d`:

- the page calls it when the user opens 3D;
- it needs a signed-in session;
- it is sent with `Cache-Control: no-store`;
- it is never in page HTML.

CesiumJS has to send the token with every ion request, so it is a public-client token by
design. Restrict it:

1. Sign in at <https://ion.cesium.com> and open **Access Tokens**. Create a new token, one
   for Waypoint only. Don't use the account's Default token: Cesium says it is not for
   production.
2. **Scopes:** only `assets:read`. Turn `geocode` off (Waypoint uses Photon; the 3D view has no
   geocoder). Never give a browser token a private scope (`assets:list`, `assets:write`,
   `profile:read`, `tokens:read`, `tokens:write`).
3. **Resources:** choose *Selected assets* and pick only:
   - **1** (Cesium World Terrain);
   - the imagery asset you use: **2** (Bing Maps Aerial) or **3954** (Sentinel-2).
4. **Allowed URLs:** choose *Selected URLs* and add each site origin:
   - `https://waypoint.local` for development;
   - the production origin.

   Write the protocol and host only, with no path. Waypoint sends
   `Referrer-Policy: strict-origin-when-cross-origin`, so ion sees only the origin, and a URL
   with a path would never match. `http://` and `https://` are different URLs.
5. Put the token in `.env` as `CESIUM_ION_TOKEN=…`.

To rotate it, create the new token, deploy it, then revoke the old one: tokens keep working
until revoked. Usage per token is on the ion dashboard's Usage page.

## Cesium ion terms (read 2026-11-20)

Sources:

- the Terms of Service, last major update 2025-08-20 (<https://cesium.com/legal/terms-of-service/>);
- the third-party terms for Bing and Google (Appendix B, B-1, B-2);
- the pricing page;
- the content usage and attribution guide;
- the quotas guide;
- the access-token docs.

What limits Waypoint:

- **Commercial use:** the free Community plan is for "personal and non-commercial use", or for
  "exploratory commercial … development". Paid plans cover "commercial use within your
  organization": Commercial is $149 a month (individual), Premium $499 a month.

  The ToS adds: "This license does not permit you to include ion in your own solution that you
  make commercially available to other organizations". Integrations used outside your
  organization are to contact sales.

  Whether a public consumer app fits the $149 plan or needs integration pricing isn't settled
  by the published terms. **Ask Cesium sales in writing before a commercial launch.**
- **Free-plan usage:**
  - 15 GB of streaming a month (Cesium World Terrain counts; Bing doesn't);
  - 1,000 Global Imagery sessions a month (Bing and Google, combined).

  Each page load that opens 3D with Bing imagery uses one session (refreshes count again), so
  that is about 1,000 3D openings a month. Over quota, the account keeps working and Cesium may
  invoice extra fees; no overage prices are published.
- **Caching:** no copying or storing ion data for offline use. Browser and proxy caching is
  allowed only as "a general caching mechanism … that caches other internet traffic as well".
  Third-party data (Bing) only per its HTTP headers.

  Waypoint adds no cache of its own for ion data, and must not add one: no service worker, no
  ion-only proxy cache, no prefetching a route corridor.
- **Attribution:** the Cesium ion logo must be "prominently" shown, and data credits must not
  be hidden. CesiumJS draws both in `[data-map-3d-credits]`, which the CSS keeps visible at
  every width. Don't hide it.
- **Bing Maps imagery (asset 2, CesiumJS's default) carries Microsoft's terms:**
  - no turn-by-turn guidance synchronized with GPS position;
  - no use "with a vehicle's dashboard, or a device connected to a vehicle's dashboard";
  - no asset tracking, fleet management or routing using Bing assets;
  - no combining Bing assets "with non-Bing maps or with non-Bing imagery".

  Waypoint keeps Bing to the planning screens (3D is locked while driving, below) and never
  drapes its own basemap over it. A route planner showing a non-Bing 2D map and a Bing 3D view
  behind one switch is a judgment call these terms don't settle. **Sentinel-2 (asset 3954) is
  Cesium's own content and avoids all of this**: set `CESIUM_ION_IMAGERY_ASSET_ID=3954`. It is
  coarser, 10 m a pixel.
- **The Bing end date:** Cesium says Bing on ion runs "at least through September 2026", and a
  Cesium product manager wrote that the latest possible end is 2028-06-30. No final date is
  announced. If asset 2 goes away, the 3D view falls back to the draped basemap and says
  "Terrain unavailable" only if the terrain request fails as well.
- **Google imagery** (asset 3830182 etc.) is not used. Its terms rule out text-to-speech use,
  real-time navigation and use near a non-Google map, all of which Waypoint does.

## Not while driving

If the user has an active drive and the vehicle is moving, the 3D button is disabled, with
"3D is off while moving". Tapping it says to turn on Passenger mode in the driving view.

**How a page knows:**

- **The server** marks the page with the active drive's id (`data-drive`, no position).
- **The driving view** writes `{id, moving, passenger, at}` to this browser's `localStorage`
  (`waypoint-drive`). It writes on every lock change and every 15 seconds, and clears it when
  the drive ends.
- **Freshness:** a report older than 3 minutes no longer counts for "moving". Passenger mode
  counts until it is switched off.
- **Fallback:** without a fresh report, the page's own location speed decides, if location is
  already allowed. It never prompts.
- **Open 3D:** if the driving view starts reporting moving without Passenger mode, 3D closes
  with a note.

Nothing about the vehicle's position is sent to Waypoint for this.

## Configuration

```
CESIUM_ION_TOKEN=               # empty: smooth globe + Waypoint's basemap
CESIUM_ION_IMAGERY_ASSET_ID=    # empty: Bing Maps Aerial (2); 3954 = Sentinel-2
```

## Files

| What | Where |
|---|---|
| Config endpoint | `GET /api/map/3d` → `MapController::threeD`, `Services/Maps/Map3d.php` |
| Markup | `views/partials/map-3d.php`, included by `views/map/index.php` and `views/routes/show.php` |
| The switch and the lock | `public_html/js/map-3d-toggle.js`, `public_html/js/drive-state.js` |
| The view | `public_html/js/map-3d.js` (`RouteView`, `ThreeDSession`, `ProfileScrubber`, the basemap renderer) |
| Geometry and wording | `public_html/js/route-geometry.js` |
| Tests | `tests/js/route-geometry.test.mjs`, `tests/Feature/Map3dFeatureTest.php`, `NavigationFeatureTest::testTheDrivingViewCannotLoadThe3dViewAndTheMapKnowsADriveIsOn` |

In development, `window.waypoint3d` is the open 3D session (as `window.waypointNav` is on the
driving view).
