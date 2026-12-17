# Rest areas for your direction of travel

Look Ahead lists, shows and says only the rest areas a driver can use without turning around:
heading east on I-10, eastbound rest areas (and any that serve both directions); heading west,
westbound ones. A rest area whose direction can't be confirmed is never shown or said.

What counts: `highway=rest_area`, `highway=services` (a service plaza; a chain's travel center
mapped as services is a truck stop instead) and state welcome centers (`tourism=information`,
an office, named "Welcome Center", "Travel Information Center" and the like), within half a mile
of the route (`places` category `rest_area`, scripts/import_places.php).

## How the direction is worked out

From the road network, not from which side of the line a rest area sits on
(`src/App/Services/RestAreas/RestAreaDirections.php`). For each rest area near the route, the
routing engine (Valhalla) is asked for the shortest drive:

- **from** a point on the route 3 km before the rest area, travelling at the route's heading, so
  it starts on the route's own one-way carriageway;
- **through** the rest area, joined only on a service road or smaller within 400 m (never a ramp
  or the highway itself), without a U-turn there;
- **to** a point 3 km after it, again at the route's heading: back on the same carriageway.

Then:

| The path... | Result |
|---|---|
| goes back along the route by more than 1 km | `other_way`: the only way in is to turn around at an exit, so it serves the other direction |
| is more than 4 km longer than the route between the two points | `other_way` |
| doesn't exist (nothing to join near it, or no route) | `unknown` |
| otherwise | `serves`: the entrance is reachable from this carriageway and the exit comes back onto it |

A rest area in the median or on an overpass, reachable from both carriageways, passes in both
directions. So does one at an exit across the highway (it goes back a few hundred metres to
cross over, 466 and 516 m on I-10 in Louisiana); one on the far carriageway goes back a whole
interchange (1.7 km and more on the same road), because it can only be left the wrong way.

OSM tags back this up where they name a direction (the name, `destination`, `description`,
`direction`: "Rest Area I-10 (West Bound)", "EB"): a name saying the opposite way makes it
`unknown`, and one that agrees is noted. A name alone never makes a rest area count.

The way the route is going, for "Eastbound rest area": "I 10 East" in the road's name if it says
so; an Interstate or US route says east or west when its number is even, north or south when odd;
any other road, the nearest of the four.

Checks are stored in `rest_area_checks` (place, heading, result, reason, detour, backtrack) and
reused for 30 days by routes passing the same rest area the same way (heading within 25°). A
routing outage is never stored: the next request tries again. Valhalla is asked one request at a
time: the Windows build of `valhalla_service` crashed when four arrived together (2026-12-15).

## During a drive

The whole route is worked out once, on the first Look Ahead request, and kept with the drive
(`navigation_sessions.rest_areas_json`, keyed to the route's polyline). A reroute, or a turn onto
another highway by way of one, makes a new route and so a new analysis, in its direction.
Each route's counts (shown, other way, unknown) go to `storage/logs/rest-areas.log`
(`REST_AREA_LOG`; empty turns it off), so how many get dropped can be reviewed:

```
php scripts/rest_area_report.php --from=32.3199,-106.7637 --to=31.7619,-106.4850 [--fresh] [--json]
```

lists every rest area near a route, shown and left out, with the reason, the "next" distances
and the gaps.

## What the driver gets

- **Look Ahead list:** "Eastbound rest area" (or the welcome center's or service plaza's name),
  with what the data says it has (restrooms, RV and truck parking, pet area, drinking water,
  open 24 hours, overnight parking rules), never more, and "Next eastbound rest area: 90 mi after
  this".
- **Up Next:** the next rest area only, with the one after it: `35 mi · Rest area · next 90 mi`.
  The first one past the 100-mile window is included, so the next is always known.
- **Spoken** at about 10 miles, once, never over a turn prompt: "Eastbound rest area in 10 miles.
  The next one is 80 miles after that." Before a long stretch: "It's the last one for 140
  miles." Rest areas are in the spoken categories on `/vehicles`, on by default (and turned on
  for existing users by migration 045).
- **Gaps:** a stretch of 100 miles or more with no rest area for the direction of travel is a
  `rest_gap` item in the list: "No rest area for 140 mi".
- **"Next rest area?"** (tap Ask, or to the game's microphone): "Next eastbound rest area in about
  35 miles. The one after that is about 90 miles further on."

## Data

Rest areas' amenity tags (`toilets`, `dog`, `capacity:hgv`, `capacity:caravans`, `maxstay`,
`overnight`, ...) and welcome centers come with a places import that includes them
(`scripts/places/extract_places.py`, since 2026-12-15). Re-import just rest areas:

```
php scripts/import_places.php --only=rest_area --keep-missing --pbf=docker/valhalla/custom_files/downloads/texas-latest.osm.pbf
```

On 2026-12-15 that was run for New Mexico, Texas and Louisiana; elsewhere rest areas are still
shown (and checked), without amenities until the next full import.
