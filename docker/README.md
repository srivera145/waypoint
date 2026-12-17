# Waypoint's map stack

Everything the map screen needs runs on your own machines. Nothing calls a third-party tile, geocoding or routing service, and nothing needs an API key.

| Piece | What it does | Where | Address |
|---|---|---|---|
| Valhalla | routes and elevation | [valhalla/](valhalla/README.md) | `http://127.0.0.1:8002` |
| Photon | place search and reverse lookup | [photon/](photon/README.md) | `http://127.0.0.1:2322` |
| Basemap | one Protomaps `.pmtiles` file, served by Waypoint itself | [tiles/](#map-tiles) builds it into `storage/maps/` | `/tiles/basemap.pmtiles` |
| Map libraries | MapLibre GL, PMTiles, Protomaps styles, fonts and sprites | [public_html/vendor/](../public_html/vendor/README.md) | served with the app |

All three data sets, and the `places` table Look Ahead and Road Battle read, cover the same area: the one `DEV_REGIONS` names, the whole United States now. Search never offers a place routing can't reach, and the map has tiles wherever there's a route.

## Development regions

`DEV_REGIONS` in Waypoint's `.env` names the area, by its names in [`regions.json`](regions.json): `us` for the whole country (lower 48, Alaska, Hawaii), or a list of states for a quicker build:

```dotenv
DEV_REGIONS=us
# DEV_REGIONS=utah,new-mexico
```

One command builds everything for it, without Docker, on Windows (Git Bash or PowerShell, from the project root):

```bash
php scripts/build_regions.php          # download, clip, routing, search, tiles, places, clean
php scripts/build_regions.php sizes    # disk used per service
```

Each step can be run on its own (`php scripts/build_regions.php routing search`), and re-running one is safe. The set's files are named after the list (`us`, or `utah+new-mexico`):

| Piece | Built into | Serves from |
|---|---|---|
| Routing | `docker/valhalla/custom_files/<set>/` (tiles and elevation) | `valhalla_service.exe valhalla.json 4` in that folder |
| Place search | `docker/photon/data/<set>/photon_data` | `java -jar data/bin/photon-1.3.0.jar serve -data-dir data/<set> ...` |
| Basemap | `storage/maps/<set>.pmtiles` (and the outline it was cut to, `.geojson`) | Waypoint itself, as soon as the file exists |
| Places | the `places` table | Waypoint itself |

The build goes beside whatever is running, so routing and search keep answering until you switch them. It prints the two commands to start Valhalla and Photon on the new set; stop the old ones first.

**The whole country** (`us`) differs from a list of states in four ways:

- One extract, Geofabrik's `us-latest.osm.pbf` (12 GB), so nothing is merged.
- Place search imports all of the USA Photon dump, streamed into Photon with nothing written in between.
- The tiles are cut to the boundary Geofabrik cut the extract with (`us.poly`).
- `clean` deletes the 12 GB extract too: a rebuild should start from fresh data anyway.

Run the heavy steps with the options that keep the laptop usable:

```bash
php scripts/build_regions.php --regions=us --dry-run tiles        # the archive's size, nothing downloaded
php scripts/build_regions.php --regions=us download
php scripts/build_regions.php --regions=us --java-heap=4g search
php scripts/build_regions.php --regions=us --threads=4 --cache-mb=256 routing
php scripts/build_regions.php --regions=us tiles places clean
```

`--threads` is how many threads Valhalla's stages use; enhance always runs on one (its multithreaded run crashes on Windows). Each thread keeps its own tile cache, so `--cache-mb` × `--threads` is roughly the build's extra memory. The times and sizes measured for the US are in [What it takes](#what-the-whole-us-takes).

To start both after a reboot, run `scripts\start-map-stack.ps1` ([docs/road-trip-setup.md](../docs/road-trip-setup.md)). It starts whichever of Valhalla and Photon isn't answering, on the set `DEV_REGIONS` names. By hand, in PowerShell from the project root (each runs on in the background, logging into its folder):

```powershell
$set = 'us'
$vh = "$PWD\docker\valhalla\custom_files\vh\Lib\site-packages"
$env:PATH = "$vh\pyvalhalla.libs;$vh\valhalla\bin;$env:PATH"
Start-Process "$vh\valhalla\bin\valhalla_service.exe" -ArgumentList 'valhalla.json', '4' -WorkingDirectory "docker\valhalla\custom_files\$set" -WindowStyle Hidden -RedirectStandardOutput "docker\valhalla\custom_files\$set\service.log" -RedirectStandardError "docker\valhalla\custom_files\$set\service.err.log"
Start-Process java -ArgumentList '-Xmx2g', '-jar', 'data/bin/photon-1.3.0.jar', 'serve', '-data-dir', "data/$set", '-listen-ip', '127.0.0.1', '-listen-port', '2322', '-default-language', 'en' -WorkingDirectory docker\photon -WindowStyle Hidden -RedirectStandardOutput "docker\photon\data\$set\photon-serve.log" -RedirectStandardError "docker\photon\data\$set\photon-serve.err.log"
```

Stop them with `Get-Process valhalla_service | Stop-Process`, and for Photon, the `java` process whose command line has `photon-1.3.0.jar` (`Get-CimInstance Win32_Process -Filter "Name='java.exe'"` lists them; other Java programs may be running).

**Connectors.** Utah and New Mexico touch only at the Four Corners point, and no road crosses there: every road between them runs through Colorado or Arizona. `regions.json` defines a *connector* for that, a strip cut from the Colorado and Arizona extracts (`-110.0,36.6` to `-108.2,38.0`, which holds US-491, US-160 and US-64). It is added on its own whenever every state it joins is listed, so Salt Lake City to Albuquerque routes and the map shows the roads it takes. A connector's source states are downloaded only to cut the strip and are deleted afterwards.

### What the whole US takes

Measured on 2026-11-22 on a laptop with a 14-thread Core Ultra 7 155U, 32 GB of RAM and an NVMe SSD. The heavy steps ran at below-normal priority with the options above. Sizes are as Windows shows them.

| Piece | Download | Build | On disk afterwards |
|---|---|---|---|
| Routing (Valhalla) | `us-latest.osm.pbf`, 12.3 GB: 3 h 44 min (Geofabrik sends about 0.9 MB/s). Elevation: 1,216 tiles in 11 min | 4 h 38 min: build 72 min, elevation download 11, enhance 84 (one thread), filter to cleanup 111 | 51.7 GB: 20.1 GB of routing tiles, 31.7 GB of elevation (1,311 one-degree tiles) |
| Place search (Photon) | USA dump, 5.15 GB: 25 min over four connections | 114 min to import 54.7 million places | 13.4 GB |
| Map tiles | 18 GB transferred for a 17 GB archive: 17 min | none | 16.0 GB (`us.pmtiles`, 14.4 million tiles) |
| Places | none (reads the routing extract) | 27 min, 876,525 places | 0.2 GB in MariaDB |

From the first download to the last build stage took about 8½ hours, with Photon, the tiles and the places running while Valhalla downloaded or built. After `clean` the four data sets come to about 81 GB.

Things to plan for:

- **Disk.** During its build stage, Valhalla keeps its working files beside the tiles: the folder reached 70 GB before the last stage deleted them. With the downloads, have about 100 GB free.
- **Memory.** Valhalla's build stage maps those working files into memory. On 32 GB, available memory fell to 0.3 GB for most of its 72 minutes and other programs were slow. Run it overnight or while the laptop isn't otherwise in use. Its other stages, Photon's import (4 GB heap) and the places import (about 2 GB) are light.
- **Windows.** Valhalla's enhance stage runs on one thread (it crashes multithreaded); it is the slowest stage after filter to cleanup.
- **Serving.** Valhalla is ready about 2 s after it starts and answers a 1,500-mile RV route in under 2 s; Photon is ready in about 15 s. Waypoint's `/api/routes` took 8 s for Albuquerque to Perry, FL, with three routes and their elevation profiles.

### Add a state

1. If `regions.json` doesn't have it yet, add an entry under `regions`, named like Geofabrik's file (`colorado` for `colorado-latest.osm.pbf`):
   - `pbf_url`: the extract's URL from [Geofabrik's US page](https://download.geofabrik.de/north-america/us.html), `https://download.geofabrik.de/north-america/us/<name>-latest.osm.pbf`.
   - `bbox`: `[min_lon, min_lat, max_lon, max_lat]` around the state, for place search.
   - `outline`: the state's border a few hundredths of a degree outside it, as a closed ring of `[lon, lat]` points (first point repeated last), for map tiles. A rectangle works for a rectangular state.
   - If it shares no road with a state already listed, add a connector the way `four-corners` is written.
2. Add it to `DEV_REGIONS` in `.env`: `DEV_REGIONS=utah,new-mexico,colorado`.
3. Run `php scripts/build_regions.php`. Routing is rebuilt from every listed state together, so routes cross between them. The places import reads them all; place search needs the USA Photon dump again (the `clean` step deletes it), which the `search` step downloads by itself (about 5 GB).
4. Start Valhalla and Photon on the new set (the commands it prints), and stop the old ones.
5. `php scripts/build_regions.php sizes`, then delete the previous set's folders (`docker/valhalla/custom_files/<old set>`, `docker/photon/data/<old set>`, `storage/maps/<old set>.*`) once the new one serves. Keep `docker/valhalla/custom_files/downloads/`: the state extracts there are reused.

Tools it needs: PHP 8.2, Java 21 (Photon), the pyvalhalla wheel in `docker/valhalla/custom_files/vh` ([valhalla/README.md](valhalla/README.md#without-docker-windows-development-only)), the pyosmium virtual environment in `scripts/places/.venv` ([docs/places-import.md](../docs/places-import.md)), `zstd.exe` in `docker/photon/data/bin/` ([photon/README.md](photon/README.md#without-docker-windows-development-only)) and `pmtiles.exe` in `docker/tiles/bin/` ([Map tiles](#map-tiles)).

## Start the full stack

### With Docker (Windows Docker Desktop, or Linux)

Copy each `.env.example` to `.env` first: `docker/valhalla`, `docker/photon` and `docker/tiles`. The first start of each downloads and builds its data. See each README for times and sizes.

```bash
# 1. Routing (first start: about 10 minutes for Utah)
cd docker/valhalla && docker compose up -d && cd ../..

# 2. Place search (first start: download the USA dump, then about 8 minutes to import Utah)
cd docker/photon && docker compose up -d --build && cd ../..

# 3. Basemap tiles: once, and again whenever you want fresher tiles (about 290 MB for Utah)
cd docker/tiles && docker compose run --rm extract && cd ../..

# 4. The app: Helm's Apache and MariaDB serve it at http://waypoint.local
php database/migrate.php
```

In PowerShell the steps are the same, with `Copy-Item .env.example .env` and `cd docker\photon`.

Check each piece:

```bash
curl http://127.0.0.1:8002/status                       # Valhalla
curl http://127.0.0.1:2322/status                       # Photon
curl -s -o /dev/null -w '%{http_code}\n' -H 'Range: bytes=0-16383' http://waypoint.local/tiles/basemap.pmtiles   # 206
vendor/bin/phpunit --testsuite Integration              # talks to Valhalla and Photon
```

### Without Docker (Windows, development)

Valhalla and Photon both run natively. [valhalla/README.md](valhalla/README.md#without-docker-windows-development-only) uses the `pyvalhalla` wheel. [photon/README.md](photon/README.md#without-docker-windows-development-only) runs the Photon jar on Java 21. Once each has built its data, starting the stack is two long-running commands plus Helm:

```bash
# Valhalla, from the set's folder, docker/valhalla/custom_files/us
# (with the wheel's DLL folder on PATH, as its README shows)
valhalla_service.exe valhalla.json 4

# Photon, from docker/photon
java -Xmx2g -jar data/bin/photon-1.3.0.jar serve -data-dir data/us -listen-ip 127.0.0.1 -listen-port 2322 -default-language en
```

The PowerShell commands under [Development regions](#development-regions) do the same in the background.

For tiles without Docker, use the `pmtiles` CLI as shown below.

## Map tiles

The basemap is a single [Protomaps](https://protomaps.com) `.pmtiles` archive: vector tiles for zoom 0–15 in one file. The browser reads it a range at a time (a header, a directory, then each tile), so whatever serves it must answer HTTP range requests with `206 Partial Content`.

### Get a regional archive

Protomaps publishes a planet build at `https://build.protomaps.com/<YYYYMMDD>.pmtiles` (about 140 GB). You never download it whole. `pmtiles extract` reads just the tiles inside a bounding box straight from the remote file.

**With Docker:** set the build date and box in `docker/tiles/.env`, then:

```bash
cd docker/tiles
docker compose run --rm extract      # writes storage/maps/utah.pmtiles
```

**Without Docker:** download `go-pmtiles` for your platform from [its releases](https://github.com/protomaps/go-pmtiles/releases) (v1.31.2 was used here; check the archive against the release's SHA-256), then:

```bash
pmtiles extract https://build.protomaps.com/20261008.pmtiles storage/maps/utah.pmtiles \
  --bbox=-114.06,36.99,-109.03,42.01
pmtiles show storage/maps/utah.pmtiles     # bounds, zoom 0-15, "version 4.x"
```

For several states, `--region=outline.geojson` cuts to their outlines instead of one box; `php scripts/build_regions.php tiles` writes that outline from `regions.json` (`storage/maps/<set>.geojson`) and runs the extract with `docker/tiles/bin/pmtiles.exe` (go-pmtiles v1.31.2 for Windows, `go-pmtiles_1.31.2_Windows_x86_64.zip`, checked against the SHA-256 GitHub lists for it, `a658baa4…e785a1`). Utah, New Mexico and the Four Corners strip from the 2026-11-22 build: 559 MB at zoom 15, fetched in about a minute.

Add `--dry-run` first to see the size. Measured on 2026-10-08 for Utah: zoom 15 is 291 MB, zoom 14 is 138 MB and zoom 13 is 64 MB. Below 15, the map still works but stretches the last zoom's tiles, so streets look softer when zoomed in. For the whole US, use a bigger box, or `--region` with a GeoJSON outline that includes Alaska and Hawaii. Expect tens of GB.

Pick a recent build from [maps.protomaps.com/builds](https://maps.protomaps.com/builds/). The archive must be basemap **version 4**, the schema `@protomaps/basemaps` 5.x draws. Every current build is.

### Serve it

Waypoint's `.env` decides where the browser loads the archive from:

```dotenv
# Development: Waypoint serves this file at /tiles/basemap.pmtiles, with range requests.
# With DEV_REGIONS set, the archive built for it (storage/maps/us.pmtiles)
# is used instead once it exists, and this is ignored.
MAP_TILES_PATH=storage/maps/utah.pmtiles

# Production: point the browser at a static server or CDN that answers range requests.
# When this is set, it wins and MAP_TILES_PATH is ignored.
MAP_TILES_URL=
```

`storage/maps/` is git-ignored. Waypoint's own endpoint (`TileController`) answers `206` with `Content-Range` for a range, `416` for a range past the end, and `200` without one. It sends `Accept-Ranges` and an `ETag` that changes when the file is replaced, and it needs no sign-in, since basemap tiles are public OpenStreetMap data. Each range boots PHP, which is fine for a few users. Under real traffic, put the file behind nginx, Apache, or object storage with a CDN in front, and set `MAP_TILES_URL`. All of these serve ranges with no extra configuration.

### Light and dark

The style isn't a file. The browser builds it from `@protomaps/basemaps` (`light` or `dark` flavor) with glyphs and sprites from `public_html/vendor/protomaps-basemaps-assets@028c18f`. The map follows the system theme and Deck's theme switch, restyling in place when either changes. Nothing about tiles changes between themes.
