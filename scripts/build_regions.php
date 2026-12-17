<?php

declare(strict_types=1);

/**
 * Builds Waypoint's development map data for the states in DEV_REGIONS (docker/regions.json):
 * routing (Valhalla, with elevation), place search (Photon), the basemap (PMTiles) and the places
 * table, all for the same area. Windows, without Docker, from the project root:
 *
 *   php scripts/build_regions.php                 every step below, in order
 *   php scripts/build_regions.php routing search  just those steps
 *   php scripts/build_regions.php sizes           disk used by each service
 *
 *   --regions=utah,new-mexico   instead of DEV_REGIONS (--regions=us for the whole country)
 *   --tiles-build=20261122      the Protomaps planet build to cut tiles from (default: the latest)
 *   --dry-run                   tiles: report the archive's size without downloading it
 *   --threads=4                 routing: threads for every stage but enhance (default 1)
 *   --cache-mb=256              routing: each build thread's tile cache (Valhalla's default 1000)
 *   --java-heap=4g              search: the Photon import's Java heap (default 3g)
 *
 * Steps:
 *   download  each region's Geofabrik extract (and a connector's source states), MD5-checked
 *   clip      each connector's strip, cut from its source states
 *   routing   one PBF (several are merged first), then Valhalla tiles + elevation in
 *             docker/valhalla/custom_files/<set>
 *   search    the USA Photon dump (cut to the states' boxes; all of it for us), imported into
 *             docker/photon/data/<set>
 *   tiles     storage/maps/<set>.pmtiles, cut to the regions' outlines (storage/maps/<set>.geojson)
 *   places    php scripts/import_places.php for every region and connector strip
 *   clean     deletes what serving and later imports don't need (docker/README.md lists it)
 *
 * It builds beside whatever is serving now; switching Valhalla and Photon to the new set is the
 * commands it prints at the end. See docker/README.md, "Development regions".
 */

use Keel\App\Services\Maps\DevRegions;
use Keel\Core\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$base = dirname(__DIR__);
Env::load($base);

const STEPS = ['download', 'clip', 'routing', 'search', 'tiles', 'places', 'clean'];
const PHOTON_JAR = 'docker/photon/data/bin/photon-1.3.0.jar';
const PHOTON_DUMP = 'docker/photon/data/downloads/photon-dump-usa-1.0-latest.jsonl.zst';
const PHOTON_DUMP_URL = 'https://download1.graphhopper.com/public/north-america/usa/photon-dump-usa-1.0-latest.jsonl.zst';

$options = getopt('', ['regions:', 'tiles-build:', 'dry-run', 'threads:', 'cache-mb:', 'java-heap:'], $restIndex);
$steps = array_slice($argv, $restIndex);
$steps = $steps === [] ? STEPS : $steps;

foreach ($steps as $step) {
    if (!in_array($step, [...STEPS, 'sizes'], true)) {
        fail("Unknown step \"{$step}\". Steps: " . implode(', ', STEPS) . ', sizes.');
    }
}

$names = isset($options['regions'])
    ? array_values(array_filter(array_map('trim', explode(',', strtolower((string) $options['regions'])))))
    : DevRegions::names();

if ($names === []) {
    fail('Set DEV_REGIONS in .env (DEV_REGIONS=utah,new-mexico) or pass --regions=...');
}

$catalog = DevRegions::catalog();
$resolved = DevRegions::resolve($names, $catalog);
$set = DevRegions::setName($names);
$downloads = DevRegions::downloadsDir();
$routing = "{$base}/docker/valhalla/custom_files/{$set}";
$photon = "{$base}/docker/photon/data/{$set}";
$python = $base . (PHP_OS_FAMILY === 'Windows' ? '/scripts/places/.venv/Scripts/python.exe' : '/scripts/places/.venv/bin/python');
$vh = "{$base}/docker/valhalla/custom_files/vh";

say("Regions: " . implode(', ', array_keys($resolved['regions']))
    . ($resolved['connectors'] !== [] ? '; connectors: ' . implode(', ', array_keys($resolved['connectors'])) : '')
    . " (set \"{$set}\")");

foreach ($steps as $step) {
    say("\n== {$step}");
    match ($step) {
        'download' => stepDownload(),
        'clip' => stepClip(),
        'routing' => stepRouting(),
        'search' => stepSearch(),
        'tiles' => stepTiles(),
        'places' => stepPlaces(),
        'clean' => stepClean(),
        'sizes' => stepSizes(),
    };
}

if (array_intersect($steps, ['routing', 'search']) !== []) {
    printServeCommands();
}

/* --- Steps ------------------------------------------------------------------------------ */

function stepDownload(): void
{
    global $resolved, $downloads;
    ensureDir($downloads);

    foreach ($resolved['regions'] as $name => $region) {
        download((string) $region['pbf_url'], DevRegions::regionPbf($name));
    }

    foreach ($resolved['connectors'] as $connector => $definition) {
        foreach ((array) $definition['from'] as $source => $url) {
            if (is_file(DevRegions::connectorPbf($connector, $source))) {
                say("  {$connector} ({$source}) is already cut: its source isn't needed.");
                continue;
            }
            download((string) $url, "{$downloads}/{$source}-latest.osm.pbf");
        }
    }
}

function stepClip(): void
{
    global $resolved, $downloads, $python, $base;

    foreach ($resolved['connectors'] as $connector => $definition) {
        foreach (array_keys((array) $definition['from']) as $source) {
            $target = DevRegions::connectorPbf($connector, $source);

            if (is_file($target)) {
                say('  ' . basename($target) . ' already exists.');
                continue;
            }

            run([$python, '-I', "{$base}/scripts/regions/pbf_tools.py", 'clip', '--bbox=' . implode(',', $definition['bbox']), $target, "{$downloads}/{$source}-latest.osm.pbf"]);
        }
    }
}

function stepRouting(): void
{
    global $resolved, $routing, $python, $base, $vh, $set, $options;
    ensureDir($routing);

    $inputs = [];
    foreach (array_keys($resolved['regions']) as $name) {
        $inputs[] = requireFile(DevRegions::regionPbf($name), 'Run the download step first.');
    }
    foreach ($resolved['connectors'] as $connector => $definition) {
        foreach (array_keys((array) $definition['from']) as $source) {
            $inputs[] = requireFile(DevRegions::connectorPbf($connector, $source), 'Run the clip step first.');
        }
    }

    // Neighbouring extracts share the objects along their border: Valhalla gets each once. A
    // single extract (the whole country) goes in as it is.
    if (count($inputs) === 1) {
        $merged = $inputs[0];
    } else {
        $merged = "{$routing}/{$set}.osm.pbf";
        run([$python, '-I', "{$base}/scripts/regions/pbf_tools.py", 'merge', $merged, ...$inputs]);
    }

    // Elevation tiles already downloaded for another set are copied, not fetched again.
    $elevation = "{$routing}/elevation_data";
    ensureDir($elevation);
    foreach (glob("{$base}/docker/valhalla/custom_files/*/elevation_data/*/*.hgt*") ?: [] as $tile) {
        $target = $elevation . '/' . basename(dirname($tile)) . '/' . basename($tile);
        if (!is_file($target) && !str_starts_with(str_replace('\\', '/', $tile), str_replace('\\', '/', $elevation))) {
            ensureDir(dirname($target));
            copy($tile, $target);
        }
    }

    $config = "{$routing}/valhalla.json";
    $json = capture(["{$vh}/Scripts/valhalla_build_config.exe",
        '--mjolnir-tile-dir', "{$routing}/valhalla_tiles",
        '--mjolnir-tile-extract', "{$routing}/valhalla_tiles.tar",
        '--additional-data-elevation', $elevation]);
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        fail('valhalla_build_config printed no JSON.');
    }
    // pyvalhalla's multithreaded enhance crashes on Windows (docker/valhalla/README.md), so the
    // config says one thread and enhance runs alone on it; the other stages take --threads.
    $decoded['mjolnir']['concurrency'] = 1;
    if (isset($options['cache-mb'])) {
        // Each build thread keeps its own cache of tiles: threads x this is the build's memory.
        $decoded['mjolnir']['max_cache_size'] = max(64, (int) $options['cache-mb']) * 1024 * 1024;
    }
    file_put_contents($config, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $threads = (string) max(1, (int) ($options['threads'] ?? 1));

    $env = ['PATH' => "{$vh}/Lib/site-packages/pyvalhalla.libs" . PATH_SEPARATOR . "{$vh}/Lib/site-packages/valhalla/bin" . PATH_SEPARATOR . getenv('PATH')];
    $bin = "{$vh}/Lib/site-packages/valhalla/bin";
    $timed = static function (string $label, array $command) use ($env, $routing): void {
        $started = time();
        run($command, $env, $routing);
        say(sprintf('  %s took %d min.', $label, intdiv(time() - $started + 30, 60)));
    };
    $timed('build', ["{$bin}/valhalla_build_tiles.exe", '-c', $config, '-j', $threads, '-e', 'build', $merged]);
    $timed('elevation download', ["{$vh}/Scripts/valhalla_build_elevation.exe", '--from-tiles', '--decompress', '-c', $config, '-v']);
    $timed('enhance', ["{$bin}/valhalla_build_tiles.exe", '-c', $config, '-j', '1', '-s', 'enhance', '-e', 'enhance', $merged]);
    $timed('filter to cleanup', ["{$bin}/valhalla_build_tiles.exe", '-c', $config, '-j', $threads, '-s', 'filter', $merged]);

    // For serving: valhalla_service's threads share one tile cache (1 GB) instead of one each,
    // and it answers this computer only (a laptop on campground Wi-Fi serves nobody else).
    $decoded['mjolnir']['max_cache_size'] = 1000000000;
    $decoded['mjolnir']['global_synchronized_cache'] = true;
    $decoded['httpd']['service']['listen'] = 'tcp://127.0.0.1:8002';
    file_put_contents($config, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function stepSearch(): void
{
    global $resolved, $photon, $python, $base, $options;

    $dump = "{$base}/" . PHOTON_DUMP;
    if (!is_file($dump)) {
        ensureDir(dirname($dump));
        say('  Downloading the USA Photon dump (about 5 GB; resumable).');
        run(['curl', '-fL', '-C', '-', '-o', $dump, PHOTON_DUMP_URL]);
    }

    // A region without a box (us) is the whole dump: nothing to cut.
    $boxes = [];
    $whole = false;
    foreach ($resolved['regions'] as $region) {
        if (!isset($region['bbox'])) {
            $whole = true;
            continue;
        }
        $boxes[] = implode(',', $region['bbox']);
    }
    foreach ($resolved['connectors'] as $connector) {
        $boxes[] = implode(',', $connector['bbox']);
    }

    ensureDir($photon);
    $zstd = "{$base}/docker/photon/data/bin/zstd.exe";
    $zstd = escapeshellarg(is_file($zstd) ? $zstd : 'zstd');
    $heap = (string) ($options['java-heap'] ?? '3g');
    if (!preg_match('/^\d+[mg]$/', $heap)) {
        fail('--java-heap takes a size like 3g or 2048m.');
    }

    // A fresh index beside the one serving now (photon_data_new), moved in when complete.
    $next = "{$photon}/photon_data_new";
    removeDir($next);
    $import = sprintf(
        'java -Xmx%s -jar %s import -import-file %%s -data-dir %s -languages en -j 4',
        $heap,
        escapeshellarg("{$base}/" . PHOTON_JAR),
        escapeshellarg($next),
    );
    $started = time();

    if ($whole) {
        // Photon reads the decompressed dump from stdin ("-import-file -"), so the 40-odd GB of
        // JSON never lands on disk.
        runShell(sprintf('%s -dc %s | ', $zstd, escapeshellarg($dump)) . sprintf($import, '-'));
    } else {
        $filtered = "{$photon}/photon-dump.jsonl";
        runShell(sprintf(
            '%s -dc %s | %s -I %s --bbox=%s > %s',
            $zstd,
            escapeshellarg($dump),
            escapeshellarg($python),
            escapeshellarg("{$base}/docker/photon/region_filter.py"),
            escapeshellarg(implode(';', $boxes)),
            escapeshellarg($filtered),
        ));
        runShell(sprintf($import, escapeshellarg($filtered)));
    }

    say(sprintf('  Import took %d min.', intdiv(time() - $started + 30, 60)));
    removeDir("{$photon}/photon_data");
    rename("{$next}/photon_data", "{$photon}/photon_data");
    removeDir($next);
}

function stepTiles(): void
{
    global $resolved, $base, $set, $options;

    $region = ['type' => 'FeatureCollection', 'features' => []];
    foreach ($resolved['regions'] as $name => $definition) {
        $region['features'][] = isset($definition['poly_url'])
            ? polyFeature($name, (string) $definition['poly_url'])
            : feature($name, [$definition['outline']]);
    }
    foreach ($resolved['connectors'] as $name => $definition) {
        [$west, $south, $east, $north] = $definition['bbox'];
        $region['features'][] = feature($name, [[[$west, $south], [$east, $south], [$east, $north], [$west, $north], [$west, $south]]]);
    }

    $geojson = "{$base}/storage/maps/{$set}.geojson";
    file_put_contents($geojson, json_encode($region, JSON_PRETTY_PRINT));

    $build = (string) ($options['tiles-build'] ?? Env::get('TILES_SOURCE_BUILD', '') ?: latestTilesBuild());
    $target = "{$base}/storage/maps/{$set}.pmtiles";
    $partial = "{$target}.part";
    $pmtiles = "{$base}/docker/tiles/bin/pmtiles.exe";

    say("  Protomaps build {$build}.");
    $extract = [is_file($pmtiles) ? $pmtiles : 'pmtiles', 'extract', "https://build.protomaps.com/{$build}.pmtiles", $partial, "--region={$geojson}", '--download-threads=4'];

    if (isset($options['dry-run'])) {
        // Reads only the archive's directories and prints the size the extract would be.
        run([...$extract, '--dry-run']);
        return;
    }

    $started = time();
    run($extract);
    say(sprintf('  Extract took %d min.', intdiv(time() - $started + 30, 60)));
    @unlink($target);
    rename($partial, $target);
    run([is_file($pmtiles) ? $pmtiles : 'pmtiles', 'show', $target]);
}

function stepPlaces(): void
{
    global $resolved, $base;

    $args = [PHP_BINARY, "{$base}/scripts/import_places.php"];
    foreach (array_keys($resolved['regions']) as $name) {
        $args[] = '--pbf=' . requireFile(DevRegions::regionPbf($name), 'Run the download step first.');
    }
    foreach ($resolved['connectors'] as $connector => $definition) {
        foreach (array_keys((array) $definition['from']) as $source) {
            $args[] = '--pbf=' . requireFile(DevRegions::connectorPbf($connector, $source), 'Run the clip step first.');
        }
    }

    run($args);
}

function stepClean(): void
{
    global $resolved, $downloads, $routing, $photon, $set, $base;

    $delete = ["{$routing}/{$set}.osm.pbf", "{$photon}/photon-dump.jsonl", "{$base}/" . PHOTON_DUMP];
    // A whole-country extract (12 GB) isn't kept: rebuilding is when you want fresh data anyway.
    foreach ($resolved['regions'] as $name => $region) {
        if (!isset($region['bbox'])) {
            $delete[] = DevRegions::regionPbf($name);
            $delete[] = DevRegions::regionPbf($name) . '.md5';
        }
    }
    foreach ($resolved['connectors'] as $connector => $definition) {
        foreach (array_keys((array) $definition['from']) as $source) {
            if (is_file(DevRegions::connectorPbf($connector, $source))) {
                $delete[] = "{$downloads}/{$source}-latest.osm.pbf";
                $delete[] = "{$downloads}/{$source}-latest.osm.pbf.md5";
            }
        }
    }

    foreach ($delete as $path) {
        if (is_file($path)) {
            say(sprintf('  deleted %s (%s)', relative($path), human((int) filesize($path))));
            unlink($path);
        }
    }

    say('  Kept: each state\'s extract and the connector strips, if any (the places import and a rebuild read them).');
}

function stepSizes(): void
{
    global $base;

    $rows = [
        'Valhalla' => "{$base}/docker/valhalla/custom_files",
        'Photon' => "{$base}/docker/photon/data",
        'Map tiles' => "{$base}/storage/maps",
    ];
    foreach ($rows as $label => $dir) {
        say(sprintf('  %-10s %10s  %s', $label, human(dirSize($dir)), relative($dir)));
        foreach (glob("{$dir}/*") ?: [] as $entry) {
            say(sprintf('    %-30s %10s', basename($entry), human(is_dir($entry) ? dirSize($entry) : (int) filesize($entry))));
        }
    }
}

function printServeCommands(): void
{
    global $set, $base;

    say("\nServe the new set (stop the old Valhalla and Photon first):");
    say('  Valhalla, from ' . relative("{$base}/docker/valhalla/custom_files/{$set}") . ', with the vh DLL folders on PATH:');
    say('    valhalla_service.exe valhalla.json 4');
    say('  Photon, from docker/photon:');
    say("    java -Xmx2g -jar data/bin/photon-1.3.0.jar serve -data-dir data/{$set} -listen-ip 127.0.0.1 -listen-port 2322 -default-language en");
}

/* --- Helpers ---------------------------------------------------------------------------- */

function feature(string $name, array $rings): array
{
    return ['type' => 'Feature', 'properties' => ['name' => $name], 'geometry' => ['type' => 'Polygon', 'coordinates' => $rings]];
}

/**
 * A region's outline from an Osmosis .poly file, the boundary Geofabrik cuts its extract with,
 * so the tiles cover what routing does. The format: a name line, then sections (a name line,
 * "lon lat" lines, END; a name starting with "!" is a hole in the section before it), then END.
 */
function polyFeature(string $name, string $url): array
{
    $text = @file_get_contents($url);
    if (!is_string($text) || $text === '') {
        fail("Could not download {$url}.");
    }

    $polygons = [];
    $ring = null;
    $hole = false;
    foreach (array_slice(preg_split('/\R/', trim($text)), 1) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if ($ring === null) {
            if ($line === 'END') {
                break;
            }
            $ring = [];
            $hole = str_starts_with($line, '!');
            continue;
        }
        if ($line === 'END') {
            if ($ring !== [] && $ring[0] !== end($ring)) {
                $ring[] = $ring[0];
            }
            if ($hole && $polygons !== []) {
                $polygons[count($polygons) - 1][] = $ring;
            } elseif (!$hole) {
                $polygons[] = [$ring];
            }
            $ring = null;
            continue;
        }
        [$lon, $lat] = array_map('floatval', preg_split('/\s+/', $line));
        $ring[] = [$lon, $lat];
    }

    if ($polygons === []) {
        fail("{$url} has no polygon in it.");
    }

    return ['type' => 'Feature', 'properties' => ['name' => $name], 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => $polygons]];
}

function latestTilesBuild(): string
{
    $builds = json_decode((string) @file_get_contents('https://build-metadata.protomaps.dev/builds.json'), true);
    $last = is_array($builds) ? end($builds) : null;

    if (!is_array($last) || !preg_match('/^(\d{8})\.pmtiles$/', (string) ($last['key'] ?? ''), $match)) {
        fail('Could not read the list of Protomaps builds. Pass --tiles-build=YYYYMMDD.');
    }

    return $match[1];
}

function download(string $url, string $target): void
{
    $md5 = @file_get_contents("{$url}.md5");
    $expected = is_string($md5) ? strtolower(substr(trim($md5), 0, 32)) : null;

    if (is_file($target) && $expected !== null && md5_file($target) === $expected) {
        say('  ' . basename($target) . ' is already here (MD5 matches).');
        return;
    }

    say('  ' . basename($target) . ' from ' . $url);
    run(['curl', '-fL', '-C', '-', '-o', $target, $url]);

    if ($expected !== null && md5_file($target) !== $expected) {
        @unlink($target);
        fail(basename($target) . ' failed its MD5 check and was deleted. Run the download step again.');
    }

    file_put_contents("{$target}.md5", (string) $md5);
}

function run(array $command, array $env = [], ?string $cwd = null): void
{
    $environment = $env === [] ? null : array_merge(getenv(), $env);
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $cwd, $environment);

    if (!is_resource($process) || ($code = proc_close($process)) !== 0) {
        fail('Failed' . (isset($code) ? " (exit {$code})" : '') . ': ' . implode(' ', $command));
    }
}

function runShell(string $command): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);

    if (!is_resource($process) || ($code = proc_close($process)) !== 0) {
        fail('Failed' . (isset($code) ? " (exit {$code})" : '') . ": {$command}");
    }
}

function capture(array $command): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    if (proc_close($process) !== 0) {
        fail('Failed: ' . implode(' ', $command));
    }

    return (string) $output;
}

function requireFile(string $path, string $hint): string
{
    if (!is_file($path)) {
        fail('Missing ' . relative($path) . ". {$hint}");
    }

    return $path;
}

function ensureDir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fail("Could not create {$dir}.");
    }
}

function removeDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

function dirSize(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }

    $size = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $size += $file->isFile() ? $file->getSize() : 0;
    }

    return $size;
}

function human(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = (float) $bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
        $value /= 1024;
        $unit++;
    }

    return sprintf($unit === 0 ? '%d %s' : '%.1f %s', $value, $units[$unit]);
}

function relative(string $path): string
{
    global $base;

    return ltrim(str_replace(str_replace('\\', '/', $base), '', str_replace('\\', '/', $path)), '/');
}

function say(string $line): void
{
    fwrite(STDOUT, $line . "\n");
}

function fail(string $message): never
{
    fwrite(STDERR, "\n{$message}\n");
    exit(1);
}
