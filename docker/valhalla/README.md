# Valhalla for Waypoint

Waypoint routes through a self-hosted [Valhalla](https://github.com/valhalla/valhalla) server. This folder runs it in Docker, builds routing tiles from an OpenStreetMap extract, and downloads elevation tiles so `/height` works. Waypoint's grade analysis depends on `/height`.

- **Image:** `ghcr.io/valhalla/valhalla-scripted`, the image the Valhalla project maintains. It is pinned to `3.9.0`, published 2026-09-19 and checked on GHCR on 2026-10-08. It is not pinned to `latest`, because tiles built by one release aren't guaranteed to load in another.
- **Data:** the area `DEV_REGIONS` names, from [Geofabrik](https://download.geofabrik.de/north-america/us.html): the whole US (`us`) now, or a list of states built together so routes cross between them. Without Docker, `php scripts/build_regions.php` builds it ([docker/README.md](../README.md#development-regions)). In Docker, moving to the whole US is a two-line change in `.env`.
- **Address:** `http://127.0.0.1:8002`. By default it listens on localhost only.

All settings live in `.env` (copy it from `.env.example`). Nothing is hard-coded in `docker-compose.yml`.

## What it takes

| Region | Download | On disk after build | RAM for the build | First build |
|---|---|---|---|---|
| Utah | 161 MB PBF, about 44 elevation tiles | about 1.5 GB (300 MB of routing tiles, 1.1 GB of elevation) | 4 GB is plenty | about 10 minutes on 8 cores |
| Utah + New Mexico (+ Four Corners strip) | 172 + 137 MB PBFs (plus 695 MB of Colorado and Arizona, deleted once the strip is cut), 95 elevation tiles | 2.8 GB (543 MB of routing tiles, 2.3 GB of elevation), plus the 310 MB of extracts kept for rebuilds | 4 GB is plenty | about 25 minutes without Docker, single-threaded, most of it merging the PBFs |
| Whole US | 12.3 GB PBF, 1,311 elevation tiles | 51.7 GB (20.1 GB of routing tiles, 31.7 GB of elevation); 70 GB of working files at the peak, deleted at the end | 32 GB was enough at 4 threads, but other programs were slow during the build stage | 4 h 38 min without Docker at 4 threads (enhance on one) |

All figures were measured with Valhalla 3.9.0, the US on 2026-11-22 ([docker/README.md](../README.md#what-the-whole-us-takes) has the breakdown). If the build is killed, lower `VALHALLA_THREADS`.

## Windows (Docker Desktop)

You need Docker Desktop with the WSL 2 backend. If you'll build the whole US, give WSL enough memory: Docker Desktop → Settings → Resources, or a `.wslconfig` file.

```powershell
cd C:\Helm\resources\server\sites\waypoint\docker\valhalla
Copy-Item .env.example .env
docker compose up -d
docker compose logs -f valhalla
```

The first start downloads the PBF and builds the tiles. It then downloads the elevation tiles and starts the server. Valhalla is ready once `/status` answers:

```powershell
curl.exe http://127.0.0.1:8002/status
```

Keep the default named volume on Windows (leave `VALHALLA_DATA` unset). A bind mount to a Windows folder goes through the WSL file share, which makes a tile build far slower.

## Linux

You need Docker Engine with the compose plugin (`docker compose version` should work).

```bash
cd /path/to/waypoint/docker/valhalla
cp .env.example .env
docker compose up -d
docker compose logs -f valhalla
curl http://127.0.0.1:8002/status
```

On Linux a bind mount is fast. Set `VALHALLA_DATA=./custom_files` if you want the tiles visible on the host. `custom_files/` is git-ignored.

## Check that it works

Run these from Git Bash or a Linux shell. In PowerShell, use `curl.exe` and put the JSON body in a file with `--data-binary @body.json`.

```bash
# A route: Salt Lake City to Park City as a 3.8 m, 10 t RV
curl -s http://127.0.0.1:8002/route -H 'Content-Type: application/json' -d '{
  "locations": [{"lat": 40.7608, "lon": -111.891}, {"lat": 40.6461, "lon": -111.498}],
  "costing": "truck", "costing_options": {"truck": {"height": 3.8, "weight": 10.0}},
  "alternates": 2, "directions_type": "none"}'

# Elevation: should return heights near 1,300 m, not nulls
curl -s http://127.0.0.1:8002/height -H 'Content-Type: application/json' -d '{
  "shape": [{"lat": 40.7608, "lon": -111.891}, {"lat": 40.6461, "lon": -111.498}],
  "range": true}'
```

If `/height` returns `null` heights, the elevation tiles are missing. Rebuild with `VALHALLA_FORCE_REBUILD=True`.

Then, from the Waypoint root:

```bash
vendor/bin/phpunit --testsuite Integration
```

## Point Waypoint at it

Waypoint's own `.env` holds the provider settings:

```dotenv
ROUTING_PROVIDER=valhalla
VALHALLA_URL=http://127.0.0.1:8002
VALHALLA_CONNECT_TIMEOUT=3
VALHALLA_TIMEOUT=20
ROUTING_CACHE_TTL_MINUTES=10
ROUTING_RATE_LIMIT_PER_MINUTE=20
```

If Valhalla is down, `POST /api/routes` returns a 503 with a plain error. It never returns a made-up route.

## Several states

`VALHALLA_PBF_URL` takes several extracts, separated by spaces, and the image builds them into one routing graph. For Utah and New Mexico in Docker, list Colorado and Arizona too: the two states share no road, and every route between them crosses one of those. (Without Docker, `scripts/build_regions.php` cuts just the Four Corners strip from those two instead; see [docker/README.md](../README.md#development-regions).)

```dotenv
VALHALLA_REGION=utah+new-mexico
VALHALLA_PBF_URL=https://download.geofabrik.de/north-america/us/utah-latest.osm.pbf https://download.geofabrik.de/north-america/us/new-mexico-latest.osm.pbf https://download.geofabrik.de/north-america/us/colorado-latest.osm.pbf https://download.geofabrik.de/north-america/us/arizona-latest.osm.pbf
```

## Switch from Utah to the whole US

Edit `.env`:

```dotenv
VALHALLA_REGION=us
VALHALLA_PBF_URL=https://download.geofabrik.de/north-america/us-latest.osm.pbf
```

Then run `docker compose up -d`. Each region builds in its own folder (`/custom_files/<region>`), so the Utah build stays intact. Switching back is the same two lines.

## Refresh the map data

The image downloads a PBF only when the region's folder has none. To rebuild from fresh OpenStreetMap data, delete that region's folder and start again:

```bash
docker compose run --rm --entrypoint sh valhalla -c 'rm -rf /custom_files/utah'
docker compose up -d
```

`VALHALLA_FORCE_REBUILD=True` rebuilds tiles from the PBF already on disk. It doesn't download a new one. Set it back to `False` once the rebuild is done.

## Upgrade Valhalla

Change `VALHALLA_IMAGE_TAG`, set `VALHALLA_FORCE_REBUILD=True` for one start, then set it back. Run the Integration suite afterwards.

## Without Docker (Windows, development only)

For the area in `DEV_REGIONS`, `php scripts/build_regions.php routing` does all of the below for you into `custom_files/<set>/` (merging a list of states' extracts into one PBF first; the whole US is one extract), and prints the command that serves it. The steps here are what it runs, for one state by hand.

When Docker isn't installed, the [`pyvalhalla`](https://pypi.org/project/pyvalhalla/) wheel ships the same Valhalla binaries for Windows. Waypoint's integration tests were verified against one of these. It needs Python 3.12 or later. The wheel's `python -m valhalla <tool>` launcher fails on Windows ("Can't find executable"), so call the binaries in `site-packages\valhalla\bin` directly, with the bundled DLL folder on `PATH`. From Git Bash:

```bash
python -m venv vh && vh/Scripts/python -m pip install pyvalhalla==3.9.0
SITE="$PWD/vh/Lib/site-packages"
export PATH="$(cygpath -u "$SITE/pyvalhalla.libs"):$(cygpath -u "$SITE/valhalla/bin"):$PATH"
mkdir -p utah && cd utah
curl -fLo utah-latest.osm.pbf https://download.geofabrik.de/north-america/us/utah/utah-latest.osm.pbf
../vh/Scripts/valhalla_build_config.exe --mjolnir-tile-dir "$PWD/valhalla_tiles" \
  --mjolnir-tile-extract "$PWD/valhalla_tiles.tar" --additional-data-elevation "$PWD/elevation_data" > valhalla.json
valhalla_build_tiles.exe -c valhalla.json -e build utah-latest.osm.pbf
../vh/Scripts/valhalla_build_elevation.exe --from-tiles --decompress -c valhalla.json -v
valhalla_build_tiles.exe -c valhalla.json -s enhance utah-latest.osm.pbf
valhalla_service.exe valhalla.json 4
```

This mirrors what the Docker image does: build, then download elevation, then enhance. It skips the admin and timezone databases. Waypoint doesn't need them, even for the whole US: it never sends Valhalla a departure time (`date_time`), so routes don't depend on time zones, and the phone works out arrival times in its own clock's time zone. Without the admin database, Valhalla falls back to its defaults (driving on the right, no per-country access rules), which suit a US-only build.

If the enhance step exits with no error message (Windows codes `0xC0000005` or `0xC0000409`), set `"concurrency": 1` under `"mjolnir"` in `valhalla.json` and run both `valhalla_build_tiles` lines again. The pyvalhalla 3.9.0 build's multithreaded enhance crashed this way on 2026-11-20; single-threaded, it takes about 50 seconds for Utah. The elevation download (44 tiles, 1.1 GB) took under a minute that day. Keep `valhalla_tiles/`, `elevation_data/` and `valhalla.json` in `custom_files/`, which git ignores, so they outlive the session that built them.

## Clearance data

Valhalla's height, width and weight limits come from OpenStreetMap tags, and those tags are incomplete. Waypoint shows every RV, truck and semi route with the notice *"Clearance data comes from OpenStreetMap and may be incomplete. Watch posted clearances."* It never presents a route as clearance-guaranteed.
