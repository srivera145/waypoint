# Importing places for Look Ahead and Road Battle

Look Ahead lists fuel, food, rest areas, campgrounds, RV dump stations and truck stops along a
route; Road Battle asks trivia about the landmarks near it. They come from the `places` table, which is filled from the same OpenStreetMap `.pbf`
that Valhalla builds its routing tiles from. No API is called while driving or planning.

## What gets imported

| Category | OpenStreetMap tags |
|---|---|
| `truck_stop` | `amenity=fuel` with `hgv=yes`/`designated` or `fuel:HGV_diesel=yes`; or `highway=services` with `hgv=yes`/`designated` |
| `fuel` | `amenity=fuel` (every other fuel station) |
| `food` | `amenity=restaurant`, `fast_food` or `cafe` |
| `rest_area` | `highway=rest_area` or `highway=services`, or a state welcome center (`tourism=information`, an office, named "Welcome Center", "Travel Information Center" and the like). Their amenity tags are kept (`toilets`, `dog`, `capacity:hgv`, `capacity:caravans`, `maxstay`, `overnight`, `destination`...): `docs/rest-areas.md` |
| `campground` | `tourism=camp_site` or `caravan_site` |
| `dump_station` | `amenity=sanitary_dump_station` |
| `junction` | `highway=motorway_junction` with a `ref` (or `junction:ref`): a numbered exit, which gives truck stops their exit number |
| `construction` | `highway=construction` of a road class a driver meets (motorway to tertiary and their links, or unclassed/`yes`), or one of those roads tagged `construction=yes/minor/major/widening/bridge/resurfacing` or a road class. The way's line, cut to 24 points, is kept in `tags._line`; its point is the middle node |
| `landmark` | Named only: `tourism=attraction`, `museum` or `viewpoint`; `historic=monument`, `memorial`, `battlefield`, `fort` or `ruins`; `natural=peak`, `waterfall`, `arch` or `hot_spring`; lakes and reservoirs (`natural=water` with `water=lake`/`reservoir`, `landuse=reservoir`, or a bare `natural=water` named "... Lake" or "... Reservoir") |

Places tagged `access=private` or `access=no` are skipped (except roads under construction,
which are often closed while they are built), and so is a landmark with no name.
The other categories win over `landmark`: a museum café is `food`. Look Ahead never asks for
landmarks; Road Battle never asks for anything else. Each place gets one point: a node is
its own point, a way (a station drawn as a building, a rest area drawn as an area) is the
average of its nodes, and a multipolygon is the average of its outer rings. Only the tags
Waypoint reads are kept in `places.tags`: name, brand, operator, amenity, highway, tourism,
access, hgv, `fuel:diesel`, `fuel:HGV_diesel`, sanitary_dump_station, caravans, motorhome,
opening_hours, historic, natural, water, landuse, ele (a peak's elevation), ref and
`junction:ref` (exit numbers), and construction.

## The PBF reader: pyosmium

The spec allowed osmium-tool or a maintained PBF reader that runs on Windows without Docker.

- **osmium-tool** has no official Windows build. The only Windows builds come through
  conda-forge, which means installing a conda distribution.
- **pyosmium**, the Python binding of the same libosmium library, is maintained by the
  OpenStreetMap osmcode project and ships Windows wheels on PyPI. Python 3.13 is already
  installed here for Valhalla's tools.

So: pyosmium 4.3.2 (released 2026-10-18), pinned with hashes in
`scripts/places/requirements.txt`. It is installed into its own virtual environment,
`scripts/places/.venv/`, which is git-ignored. It is installed with `--no-deps`: its one
dependency, `requests`, is only used by its replication tools.

The work is split in two:

- `scripts/places/extract_places.py` (Python) reads the PBF and prints one JSON object per
  matching place.
- `scripts/import_places.php` (PHP) decides each place's category, using
  `Keel\App\Services\Places\PlaceImporter`, which is covered by `tests/Unit/PlaceImporterTest.php`.
  It writes the rows in batches of 500.

## Setting it up (once)

From the project root, in Git Bash:

```bash
python -m venv scripts/places/.venv
scripts/places/.venv/Scripts/python.exe -m pip install --no-deps --require-hashes -r scripts/places/requirements.txt
```

On Linux or macOS the interpreter is `scripts/places/.venv/bin/python`. The hashes in the
requirements file cover the CPython 3.11–3.13 wheels for Windows, Linux (x86_64) and macOS.
Add another platform's hash from https://pypi.org/project/osmium/4.3.2/#files if you need it.

Run `php database/migrate.php` first so the `places` table exists (migration 020).

## Running the import

```bash
php scripts/import_places.php
```

Defaults:

- **PBFs:** with `DEV_REGIONS` set (`us`, or `utah,new-mexico`), each listed region's extract in
  `docker/valhalla/custom_files/downloads/`, plus any connector strip between them
  (docker/README.md, "Development regions"). Without it, `PLACES_PBF_PATH`.
- **Python:** `PLACES_PYTHON`, or the venv above.

A PBF over 1 GB (the whole US is 12 GB) is cut down before it is read: the extractor first copies
out just the objects it could keep and the nodes and ways they refer to (pyosmium's
`BackReferenceWriter`, two passes over the file), then reads that copy. Reading the whole file
directly would hold a location for every node in it in memory, billions of them for the US. On
Utah both ways give the same 16,235 places.

`php scripts/build_regions.php places` runs it for the set it built. Override either for one
run; `--pbf` can be repeated:

```bash
php scripts/import_places.php --pbf=path/to/one.osm.pbf --pbf=path/to/two.osm.pbf --python=path/to/python
```

To add or refresh only some categories, leaving every other row as it is, pass `--only`. Only
rows of those categories that the run didn't see are deleted afterwards. This is how exits and
construction were added on 2026-12-13 for Texas and Louisiana (the I-10 Houston to Baton Rouge
check), from the state extracts, in about 2 minutes:

```bash
php scripts/import_places.php --pbf=docker/valhalla/custom_files/downloads/texas-latest.osm.pbf --pbf=docker/valhalla/custom_files/downloads/louisiana-latest.osm.pbf --only=junction,construction
```

That gave 5,097 exits and 4,270 construction ways. The rest of the US has neither until the
whole-US PBF (12.3 GB, about 12 hours at the 0.29 MB/s Geofabrik gave on 2026-12-13) is read
the same way, or with a full import; until then truck stops elsewhere show no exit number and
there is no OSM construction there (TomTom road work still shows).

With several PBFs, places that are in none of them are deleted only after all of them were read,
so importing New Mexico never removes Utah. A place on a border, in two extracts, is one row.

To add a state, add it to `DEV_REGIONS` and run `php scripts/build_regions.php` (docker/README.md,
"Add a state"): its `places` step imports every listed state again.

It is safe to re-run:

- Rows are keyed on `(osm_type, osm_id)`, so a second run updates rows instead of adding them.
- Places that are no longer in the PBF (closed, or retagged) are deleted at the end.
- Pass `--keep-missing` to keep them.
- If the extractor fails, nothing is deleted.

It prints:

- the counts per category for this run;
- how many places it removed;
- the totals now in the table;
- the landmarks by kind.

For example, Utah on 2026-11-20, landmarks included, in about 20 seconds:

```
Read 16234 objects ({"node": 10149, "way": 5742, "relation": 343, "skipped": 0}), skipped 596.
  fuel            1269
  food            5820
  rest_area         72
  campground      2390
  dump_station      61
  truck_stop        67
  landmark        5959
Landmarks by kind:
  peak            2631
  reservoir        809
  lake             784
  attraction       720
  viewpoint        475
  museum           169
  memorial         149
  monument         125
  ruins             49
  arch              31
  hot spring        16
  fort               1
```

The skipped objects are `access=private` or `access=no` places, and water that is neither a
lake nor a reservoir (a named river or pond). Running it again gives the same 15,638 rows: one
per OpenStreetMap object. Utah has no `historic=battlefield` or `natural=waterfall` with a name
in this extract.

**MariaDB note.** `Place::inBox` ignores `idx_category`: with this many rows MariaDB 10.11 pairs
the spatial index with a rowid filter from it, and that plan fails with error 1207 ("Update
locks cannot be acquired during a READ UNCOMMITTED transaction").

## When to re-run

Whenever Valhalla's PBF is updated, so places and roads come from the same data. For a
bigger region, change `PLACES_PBF_PATH` (or `--pbf`) to the same file Valhalla builds from.

The whole US (`us-latest.osm.pbf`, 12 GB) took 27 minutes on 2026-11-22, at below-normal
priority while Valhalla built its tiles alongside: 913,291 objects read, 36,766 skipped.

| Category | Whole US, 2026-11-22 |
|---|---|
| fuel | 107,808 |
| food | 446,612 |
| rest_area | 3,551 |
| campground | 44,591 |
| dump_station | 1,698 |
| truck_stop | 4,812 |
| landmark | 267,453 |

## Limits of the data

- OpenStreetMap is volunteer-mapped. Rest areas include some mis-tagged parking lots, a large
  stop is often mapped as several objects (the shop, the truck lanes), and fuel stations
  near a route may be missing.
- Look Ahead never says a stop fits a vehicle. For RVs and trucks, a fuel stop tagged
  `hgv=yes`, or a truck stop, reads "Large-vehicle access likely"; every other fuel stop
  reads "Large-vehicle access unverified".
