# Overnight: a place to stop for the night

RV drivers can find somewhere to stay the night ahead on their route, mostly by voice:
overnight stops Waypoint keeps (`overnight_stops`) and campgrounds and RV parks from
OpenStreetMap (the places table). Each says whether it has RV hookups: **confirmed**, **none**,
or **unknown**, and unknown is never presented as anything else.

## Where the data comes from (and where it doesn't)

Researched on 2026-12-15, before any code. No chain publishes hookup locations Waypoint may
copy, so Waypoint keeps its own curated list (option b), filled only from sources it may use,
and confirmed by drivers' reports.

| Source | What it has | May Waypoint use it? |
|---|---|---|
| Love's website, [Terms of Use](https://www.loves.com/legal-pages/terms-of-use) (July 2023) | Love's has [RV hookups at "over 60 locations"](https://loves.com/RVFAQs), with 23 more RV Stops [planned for 2026](https://www.rvtravel.com/loves-plans-23-rv-stops-2026/). The list is on its site, its app and lovesrvstops.com. | **No.** "Without the prior written consent of Love's, you are not allowed (i) to modify, copy, mine, scrape…" any information from its online properties, and the licence is "personal" and for "non-commercial informational purposes". |
| Love's RV FAQ, [loves.com/RVFAQs](https://www.loves.com/RVFAQs) | Its "RV Locations" and "Book now" links go to a third-party booking site ([camplife.com](https://www.camplife.com/campground/Loves+RV+Stops)). | No data feed, API or download was found. lovesrvstops.com couldn't be read; camplife.com's terms were not checked. |
| TravelCenters of America / Petro, [Terms & Conditions](https://www.ta-petro.com/terms-conditions-web/) (rev. 2023-12-13) | No RV hookups found on its site. It has a [developer API](https://www.ta-petro.com/developers/) (location and amenities lookup) behind a token. | **No** scraping: "Use any robot, spider or other automatic device, process or means to access this Website for any purpose" and "Use any manual process to monitor or copy any of the material" are prohibited. The API would need TA's agreement. |
| Pilot / Flying J | RV parking at many stops, and Good Sam discounts; no hookup programme was found. | Its site now redirects to pilotcompany.com; its terms were not read. Nothing was taken from it. |
| Buc-ee's, [FAQ](https://buc-ees.com/about/frequently-asked-questions/) | "Can I park my vehicle in your parking lot and rest there?" "No." | Not an overnight option. |
| OpenStreetMap ([ODbL](https://www.openstreetmap.org/copyright)) | `tourism=caravan_site` (RV parks) and `tourism=camp_site`, already imported as campgrounds. Tags such as `power_supply=yes` describe a campsite's electricity; there is no established tag for RV hookups at truck stops. | **Yes**, with attribution. Campgrounds show with hookups unknown. |

So: Love's (or another chain) hookups get into Waypoint only from the admin's own checks (a call,
a visit), the operator's written permission or data it licenses to Waypoint, or open data,
added by hand or as a CSV at `/admin/overnight`. Every stop records its `source`. Asking Love's
for permission, or for a data licence, is the way to have its whole list.

## In the driving view

- **Moving:** tap **Ask** and say "find a place to stop for the night" (optionally "in the next
  three hours"). Waypoint says the three best options, soonest first: "Three options ahead.
  Love's with RV hookups in 48 miles, about 45 minutes. Pine Lakes RV Park, RV hookups unknown,
  in 31 miles, about 30 minutes. ..." Then tap Ask and say "take me to the first one" (second,
  third; within 5 minutes of the list). "Cancel the stop" drops it. The game's microphone hears
  these too, and never takes them as an answer.
- **Stopped, or in Passenger mode:** the moon button opens **Stop for the night**: a range of 1,
  2 (default, remembered), 3 or 4 hours of driving, then each place's name, hookups status
  (with types, and who confirmed it and when), distance and time, RV sites, reservations, and
  **Go here**. **Reserve** opens the stop's booking link in the browser only when the vehicle is
  stopped, Passenger mode or not.
- **Choosing one** makes it the drive's stop (`navigation_sessions.stop_json`). The route now runs
  there, planned with the drive's vehicle and preferences (so an RV's height, weight and length
  restrictions apply), and reroutes go there too. The banner and Look Ahead end at the stop.
- **Arriving:** guidance stops and the card says "You've arrived at your stop". Once parked (no
  fix faster than walking pace for 4 seconds) it asks "Did this place have RV hookups?" Yes / No.
  **Continue to {destination}** brings back the drive, now planned on from the stop. **End the
  drive here** ends it.

The safety lock is unchanged: while moving (without Passenger mode) the only controls are Mute,
Recenter, Overview, End, Ask and the game's Pause. Nothing to read at length; the list is spoken.

### Which places, in what order

Within 3 miles of the route, ahead of the vehicle, and reachable within the range:

1. Every stop with confirmed hookups.
2. Then the best place in each eighth of the range, so a city's many campgrounds don't crowd out
   the evening ahead.
3. Then the best of the rest, up to 8.

Best means, in order: confirmed hookups, another listed stop, a named campground, an unnamed
one. The list is shown soonest first. Time and distance to a place off the route add a rough
detour (1.4 times the straight line at about 30 mph), so both are "about".
A campground OpenStreetMap marks `motorhome=no` (or `caravans=no`) is left out; for a large
vehicle, so is a tents-only site.

### Privacy

The search sends the drive's progress along its route (`progress_m`) and the range, nothing
else: a request with a position in it is refused, as Look Ahead's is. Choosing or dropping a
stop sends the position a reroute sends, used to plan from and kept nowhere. Arriving plans
on from the stop's own coordinates.

## Hookup status and reports

`overnight_stops.rv_hookups` is `yes`, `no` or `unknown` (the default).

- An admin sets it (by hand or in a CSV). A known status from an admin is `status_source` admin.
- Drivers' answers go to `overnight_reports`: one per user per stop, replaced if given again,
  and only from someone whose drive arrived at that stop in Waypoint (the server checks).
- **A single report never changes a stop.** Three matching answers from different users, given
  since the stop was last verified, and outnumbering the other answer, do. The stop is then
  verified now, by reports, and the count starts again. "No" also clears the hookup types.
- A campground's first report makes it a stop (`source` OpenStreetMap, linked to its place).
- Hookup types (30A, 50A, water, sewer) are only ever stored with `yes`.

## Admin: `/admin/overnight` (super admins)

- The list: counts by brand and status, search by name, brand or source, filter by status or
  retired, and each stop's facts, source, last check and reports since.
- **Add a stop**, **Edit**, **Mark checked today** (verify), **Retire** (out of searches and
  Look Ahead), **Restore**. A stop is linked to the OpenStreetMap place it is when one within
  150 m is the same chain or shares its name.
- **Import a CSV**: a file, or pasted text. The first row names the columns, in any order:

  | Column | Required | Values |
  |---|---|---|
  | `name` | yes | up to 200 characters |
  | `lat`, `lng` | yes | decimal degrees |
  | `source` | yes | where the information came from, up to 120 characters |
  | `brand` | | e.g. Love's (spoken as the stop's name) |
  | `rv_hookups` | | yes, no, unknown (blank is unknown) |
  | `hookup_types` | | 30A, 50A, water, sewer, separated by `;`; only with `rv_hookups` yes |
  | `sites` | | number of RV sites |
  | `reservable` | | yes, no, unknown |
  | `reservation_url` | | https:// link |
  | `notes` | | up to 500 characters |
  | `last_verified` | | YYYY-MM-DD, not in the future |

  Bad rows are listed by row number with what to fix, and not imported; the good rows are, in
  one transaction. A row with the same name as a current stop within 150 m updates it (only the
  columns the file has), so importing a file again doesn't add anything twice. Up to 5,000 rows,
  2 MB. [`docs/samples/overnight-sample.csv`](samples/overnight-sample.csv) is a sample with
  made-up places and two bad rows.

## Look Ahead

Stops with confirmed hookups are their own Look Ahead category: 🔌 "Love's · RV hookups · Exit 155". They can be
spoken ("Love's with RV hookups in 10 miles, exit 155"): **Overnight stops with confirmed RV
hookups** in the spoken categories on `/vehicles`, off by default.

## Files

- `database/migrations/037`–`040` (with down files): `overnight_stops`, `overnight_reports`,
  `navigation_sessions.stop_json`, the `overnight` spoken category.
- `src/App/Models/OvernightStop.php`, `OvernightReport.php`
- `src/App/Services/Overnight/`: `OvernightSearch` (the search and its ranking), `OvernightImporter`
  (CSV), `OvernightStopValidator`, `PlaceLink`, `OvernightSource` and `DatabaseOvernightSource`
- `src/App/Controllers/OvernightController.php` (the driving view's API),
  `OvernightAdminController.php`, `views/admin/overnight/`
- `public_html/js/overnight.js` (voice commands and wording; `tests/js/overnight.test.mjs`)
