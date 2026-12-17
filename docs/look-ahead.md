# Look Ahead

What is coming on the next 100 miles of a route, in one list ordered by distance:

- road closures, accidents, road work and lane closures;
- weather at the time the vehicle gets there;
- fuel, food, campgrounds, RV dump stations and truck stops; rest areas, service plazas and
  welcome centers only where they serve the route's direction of travel, checked against the
  road network (`docs/rest-areas.md`), each with how far the next one is, and gaps of 100 miles
  or more with none;
- stretches of 60 miles or more with no fuel;
- the destination.

## Where it shows

### Planning (`/map`)

`POST /api/routes` adds `look_ahead` to every route option:

```
look_ahead: {
  items: [...],
  weather: { enabled, available, count, warnings, worst },
  traffic: { enabled, available, count, warnings, worst, attribution },
  notes: [...]
}
```

- Each route card shows a weather badge and a traffic badge, each with the worst item.
- The bottom sheet has a **Look Ahead** tab listing the selected route's items, with markers
  on the map.
- "Why this route?" gets one more sentence only when the data backs it: when the fastest
  route has a reported closure and this option's own traffic data has none. For example,
  "Avoids a road closure reported 23 mi ahead on the fastest route."
- "No traffic data" never counts as "no closure".

### Driving (`/navigate/{id}`)

- **Data:** `GET /api/navigation/{id}/lookahead?progress_m=12345` returns the same items for
  the next 100 miles of the drive's current route.
  - The browser sends only how far along the route it is, plus `traffic=0` on refreshes that
    leave traffic out (see Refresh). A request with any other parameter, such as a position, is
    refused with 422. Without `traffic`, traffic is included.
  - The answer's `traffic.refreshed` says whether traffic was asked for this time.
  - The server keeps the current route on the drive (`navigation_sessions.route_json`) and
    replaces it on every reroute.
  - The endpoint is limited to `LOOKAHEAD_RATE_LIMIT_PER_MINUTE` requests per user (30), and
    another user's drive is a 404.
- **Up Next:** under the maneuver banner, the next three items as icon, distance and one to
  three words (each item's `label` from the server): "12 mi · Love's · Exit 155", "4 mi · Road
  work". Large type, read-only (nothing in it is a control), updated as the drive goes on.
  `upNext()` in `js/lookahead.js` picks them: nearest first; no food, dump stations or the
  destination; at most one plain fuel station (a fuel gap still shows); OSM's reported
  construction left out within a mile of TomTom road work. On a short, wide screen (the
  folded phone) the items that would run under the trip card are left out, nearest kept.
- **Ask:** the button at the end of Up Next. A tap opens the microphone for 7 seconds; saying
  "what's ahead?" (or "what's coming up?") speaks the next three items: "Three things ahead.
  Love's Travel Stop in about 10 miles, exit 155. Road work in about 15 miles. Rest area in
  about 30 miles." It works while moving, like Mute; listening never starts without the tap.
  Road Battle's microphone, when it is listening anyway, hears the same question. Without
  speech recognition, or with the microphone off (Android is asked only while stopped), the
  tap itself is the question. It shares Road Battle's listener, so the two never listen at once.
- **List:** the full list opens as a sheet from the eye button, only when stopped or in
  Passenger mode. Above 5 mph it is locked like the other controls, and it closes if it is
  open. Tapping an item moves the map to it and shows its details.
- **Refresh:** two cadences, one request (`LookAheadSchedule` in `js/lookahead.js`):
  - places and weather every 5 minutes or 10 miles driven, whichever is first;
  - traffic every `TRAFFIC_DRIVE_REFRESH_MINUTES` (10), by time alone;
  - both at the start and straight after a reroute, whatever the intervals.
  - A refresh without traffic keeps the traffic items, attribution and any traffic outage note
    from the last one that had it. They were placed on the same route, since a reroute always
    asks for traffic again.
  - The clock is the simulator's when simulating, so a 4× drive refreshes every 5 and 10
    simulated minutes.
- **Markers:** warnings are large and red, notices amber, everything else small and grey.

## Spoken alerts

Spoken alerts go through `nav-voice.js` as the lowest-priority kind, `lookahead`:

- They wait behind every maneuver prompt and never interrupt one.
- An alert only starts when the next turn's prompt is far enough off for it to finish.
- If a "now" instruction cuts an alert off, the alert is said again once afterwards.
- Each item is said once (construction twice). The same thing (kind and label) is not said
  again within 30 miles, even if a refresh gives it a new id; for truck stops "the same" is
  the same chain (or any unbranded stop), so two Flying Js six miles apart are one announcement.

| What | When | Example | Category |
|---|---|---|---|
| Weather warnings | within 50 miles | "Heavy rain expected in about 40 miles." | always |
| Road closures and accidents | within 15 miles | "Road closure reported in about 15 miles." | always |
| Construction (TomTom road work, OSM reported) | about 10 miles, again at 2 | "Road work in 10 miles." / "Reported construction in 10 miles. It may be outdated." | construction |
| Truck stops and travel centers | about 10 miles | "Love's Travel Stop in 10 miles, exit 155." | truck stops |
| Fuel gaps | 3 miles before the last fuel stop | "Last fuel for 74 miles, coming up in 3 miles." | fuel gaps |
| Rest areas (your direction of travel only, `docs/rest-areas.md`) | about 10 miles | "Eastbound rest area in 10 miles. The next one is 80 miles after that." | rest areas |
| Campgrounds | about 10 miles | "Campground, Lake Charles KOA in 10 miles." | campgrounds |
| Overnight stops with confirmed RV hookups | about 10 miles | "Love's with RV hookups in 10 miles, exit 155." | overnight stops |

- "About 10 miles" is from 10.5 miles in. An item first seen nearer is said at once; a
  construction call first due inside 2.5 miles waits for the 2-mile one.
- Mute silences them.
- The **Spoken alerts** setting on `/vehicles` (`users.spoken_alerts`, on by default) turns
  them all off. Under it, the categories (`users.spoken_categories`): construction, truck
  stops, fuel gaps and rest areas on by default (rest areas since 2026-12-15); campgrounds and
  overnight stops off. Closures,
  accidents and weather warnings are always said while spoken alerts are on.
- Overnight stops (`docs/overnight.md`) are a Look Ahead item (kind `overnight`, 🔌) only when
  their RV hookups are confirmed, by an admin or by three drivers. A stop that is also a listed
  place (a Love's with hookups) replaces that place's truck stop line and keeps its exit:
  "Love's · RV hookups · Exit 155".
- Distances are rounded the way they are heard: to the nearest 5 from 10 up, whole numbers
  from 2, then "half a mile".

## Truck stops, exits and construction

- **By brand:** a fuel station of a known travel center chain (`TravelCenters`: Love's,
  Pilot, Flying J, TA, Petro, Buc-ee's, Sapp Bros, AMBEST, Road Ranger, Bosselman, Little
  America, Iowa 80, Kenly 95, Town Pump), from OSM's brand, operator or name, is a truck stop
  in Look Ahead even without OSM's hgv tag, and so is a fuel station whose name says "Truck
  Stop" or "Travel Center/Plaza". Services (`highway=services`) of a chain count too.
  Large-vehicle access is "likely" only for truck stop chains and hgv-tagged stops: Buc-ee's
  bans tractor-trailers, so it stays "unverified".
- **Exit numbers:** a truck stop or fuel station more than 60 m off the route gets the number
  of the motorway exit (`highway=motorway_junction` with a `ref`, category `junction` in the
  places table) on the route up to 2 miles before it, or 0.5 mile after; before wins. The
  first of several refs ("12A;12B") is used.
- **One stop, several objects:** within half a mile of a listed truck stop, a fuel station of
  the same brand (or any, for a large vehicle), another piece of the same chain, an unnamed
  truck stop (its truck lanes) and services named after the stop are dropped.
- **Reported construction:** OSM roads under construction (category `construction`, with the
  way's simplified line in `tags._line`) along the route: a road being built must run beside
  the route (two or more points within 40 m, over at least 100 m); a road tagged
  `construction=*` that the route itself uses counts from one point within 25 m. Work within
  800 m along the route is one item. Always titled "Reported construction" with "From
  OpenStreetMap: may be outdated" in its detail: OSM is often behind the real world.

## Sources

| Source | Provider | Cache | Off when |
|---|---|---|---|
| Places, fuel gaps | `places` table (docs/places-import.md) | none needed | table empty |
| Weather | `NwsProvider` (api.weather.gov) | gridpoints 30 days, forecasts 30 min, alerts 5 min; shared | `WEATHER_PROVIDER=none` |
| Traffic | `TomTomProvider` (Incident Details v5) | per user, max-age bounded, at most 2 min | no `TOMTOM_API_KEY` |

### Failures

- Every source can fail on its own. A failure costs that source's items and adds the note
  "Some info unavailable". A weather failure also shows "Weather unavailable" on the cards.
- Nothing ever fails routing or navigation.
- Weather and traffic run at the same time, each with its own budget:
  `WEATHER_TIMEOUT_MS` (6000) and `TRAFFIC_TIMEOUT_MS` (4000). A request waits for the longer of
  the two at most. A plan shares the two budgets across all its options.
  - Both providers use one `Services/Http/HttpClient`, a shared `curl_multi` handle.
    `start()` puts a batch on the wire and returns at once; waiting on any batch moves them all
    forward. Traffic is started first, so it arrives while places and weather are worked out.
    A hanging NWS costs only the weather (`tests/Unit/LookAheadConcurrencyTest.php` checks
    this against local servers).
  - Each request has its own curl timeout, so a batch never outlives its source's budget.
  - Requests within one step go out together, so a down provider costs one timeout, not one
    per request.
- A request that was never sent because its budget had already run out is logged as
  "not sent: the weather (or traffic) time budget ran out first", not as a timeout.

### Weather (NWS)

1. **Where to sample:** the route is sampled about every 10 miles (fewer on short routes,
   never under two points). The time the vehicle reaches each point comes from the
   maneuvers' own times (`RouteLine::timeAt`).
2. **Gridpoints:** each point is looked up through `/points`, rounded to 0.01° (about a
   kilometre). That gives its forecast gridpoint and its zones.
3. **Forecasts:** each gridpoint's hourly forecast gives the chance and kind of precipitation
   in the hour the vehicle arrives. Its raw grid data gives wind gusts and visibility.
4. **Alerts:** active alerts for every zone the route touches are fetched in one request.

Items:

- **Precipitation:** rain, snow, ice or thunderstorms at 40% or more.
  - Snow, ice, thunderstorms and anything "heavy" are warnings, and spoken.
  - Rain alone is a notice.
- **Visibility:** under 1 mile is a notice; under a quarter mile is a warning.
- **Alerts:** any active NWS alert in a zone the route crosses. A Warning (or Severe/Extreme)
  is a warning; a Watch or Advisory is a notice.
- **High wind:** RVs and trucks only. Gusts of 40 mph or more read
  "High wind — high-profile vehicles."

User-Agent: NWS asks for one that names the app and a contact.

- It is `Waypoint/1.0 (APP_URL, NWS_CONTACT_EMAIL)`.
- Set `NWS_CONTACT_EMAIL` in production.
- The cache is shared because its keys are gridpoints and zones, never a route.

### Traffic (TomTom): read before turning it on

TomTom's current terms were read on 2026-11-20:

- "TomTom Portal Terms & Conditions", now at https://docs.tomtom.com/legal/terms-and-conditions.
  It has no version or date, and TomTom may change it without notice.
- The Third Party Product Terms (2026.09).
- The pricing FAQ.

They limit this feature in four ways. Confirm each with TomTom in writing before production.

1. **Navigation.** §2.1 licenses the APIs "excluding any Automotive Usage or Navigation
   Functionality except as specifically permitted ... under a separate written agreement".
   Navigation Functionality is defined as real-time turn-by-turn directions from the user's
   location, which is exactly the driving view.
   - So `TomTomProvider::allowedInNavigation()` is false unless
     `TOMTOM_NAVIGATION_LICENSED=true`.
   - Planning on `/map` uses TomTom.
   - A drive shows no TomTom incidents (and makes no TomTom requests) until that flag is set.
2. **Caching and storage.** §11.4 prohibits caching or storing results, with one exception:
   results may be cached "in clients" for no longer than the response's Cache-Control
   max-age, and "nothing ... entitles any form of caching for the purpose of scaling results
   to serve multiple clients or users".
   - So TomTom answers are cached per user only (`provider_cache.user_id`), for
     min(`TOMTOM_CACHE_SECONDS`, max-age).
   - A response without max-age, or with no-store, is not cached at all.
   - Incidents are never written anywhere else, and nothing is derived from them (§11.6.1).
   - **Ambiguous:** whether a per-user server-side cache counts as "in clients". Set
     `TOMTOM_CACHE_SECONDS=0` to cache nothing.
3. **A non-TomTom map.** The terms say nothing either way about showing TomTom data on
   another provider's map.
   - Incidents are drawn as a separate layer over the OpenStreetMap basemap and are never
     merged into OSM data. §20.2.3 and §3.1.5 forbid combining TomTom content with
     open-source or ODbL data in ways that would bring it under those licences.
   - Attribution (§17.3) is meant to come from TomTom's Copyright API. That is **not built**.
     The UI shows the static line "Traffic incidents © TomTom" wherever TomTom items appear.
     Add the Copyright API before going live.
4. **Free tier.**
   - The pricing page lists 2,500 free Incident Details requests a month per account, shared
     across keys. After that, requests are blocked.
   - "Evaluation Use" (§2.2) covers internal testing only.
   - §2.1 ties the licence to a "Permitted Solution" with "Asset Management Functionality".
     It is unclear whether a consumer route planner qualifies.
   - The default QPS is 10, and going over it returns 429.

API use:

- Boxes are the route's own boxes, snapped outward to a 0.1° grid, split to stay under
  TomTom's 10,000 km² limit, and fetched in parallel.
- `categoryFilter=1,7,8,9`: accident, lane closed, road closed, road works.
  `timeValidityFilter=present`.
- An incident counts when any of its points is within 100 m of the route. It is placed where
  the route first reaches it.
- `delay` (seconds) is shown only when TomTom gives a positive one. Its 0 for closures is not
  shown as a delay, and no delay is ever estimated.
- **The road and the cross streets.** TomTom writes `from` and `to` as "cross street (road)":
  "UT-68/S Redwood Rd (W 200 S)" is W 200 S at Redwood Rd. The bracketed road is the item's main
  line ("Road closed · W 200 S") and the cross streets are its detail ("Between UT-68/S Redwood
  Rd and S 900 W"), in the order the route meets them. Without brackets the road is
  `roadNumbers` if any, else none ("Road closed", "Between Orange St and Montgomery St").
- **Merging.** TomTom lists each direction and segment of a closure on its own. Incidents of
  one type on one road whose stretches of route are within 300 m of each other are one item. It
  is placed where the route first reaches any of them and carries the largest delay any of them
  gives (`incident_count` says how many were merged). Incidents with no road named are never
  merged.
- **Request-scoped deduplication (not caching).** One `TomTomProvider` object serves one Look
  Ahead request for one user: a plan with all its options, or one drive refresh. Within it
  each tile is fetched once and its answer is handed to every option that needs it. A plan
  starts every option's tiles at once, before any weather.
  - The answer lives in that object's memory only and is gone when the request ends.
  - Nothing extra is written to `provider_cache`, and nothing is shared across requests or
    users.
  - This is the same response used for the request that asked for it, not a stored copy, so the
    no-max-age rule above is unchanged: TomTom sends no `Cache-Control` today, so nothing is
    cached.
  - A tile that failed is not asked again within the request.

Quota (Incident Details requests), measured offline with the request code, 2026-11-20:

| What | Before | Now |
|---|---|---|
| Plan SLC downtown → airport (3 options) | 4 | 2 |
| Plan SLC → Park City (2 options) | 8 | 6 |
| Plan SLC → St. George (2 options, which share only 2 tiles) | 22 | 20 |
| Highway driving, first hour (65 or 75 mph) | 132 | 66 |
| The whole SLC → St. George drive (316 mi, 65 mph) | about 550 | 276 |

- A drive refresh asks about 11 tiles while 100 miles or more remain.
- Traffic is asked 6 times an hour at the default 10 minutes, and once more per reroute.
- At about 66 requests an hour, the 2,500 free requests last roughly 38 hours of highway
  driving a month, less what planning uses.

## Vehicle wording

Nothing says a road, stop or campground fits the vehicle:

| For RVs and trucks | Wording |
|---|---|
| Fuel stop tagged `hgv=yes`/`designated`, or a truck stop | "Large-vehicle access likely" |
| Any other fuel stop | "Large-vehicle access unverified" |
| Campground tagged `motorhome=yes` or `caravans=yes` | "RV sites likely" |
| Any other campground | "RV access unverified" |

## Simulator (development only)

With `LOOKAHEAD_SIMULATION=true`, and never when `APP_ENV=production`, `LookAheadProviders`
wraps each real provider in its simulated version:

- `SimulatedTrafficProvider`
- `SimulatedWeatherProvider`
- `SimulatedPlaceSource`

The real providers have no simulation code in them.

The driving view's simulator panel then gets three buttons, which call
`POST /api/navigation/{id}/lookahead/simulate` with the kind and `progress_m`. The server puts
each event on the drive's route itself:

| Button | Injects |
|---|---|
| "Closure 20 mi ahead" | a road closure 20 miles on |
| "Heavy rain 45 mi ahead" | a heavy-rain warning 45 miles on |
| "70 mi fuel gap" | a pretend fuel stop 4 miles ahead, then hides all fuel for the 70 miles after it |

Injections are stored on the drive (`navigation_sessions.lookahead_sim_json`) and cleared when
it ends.
