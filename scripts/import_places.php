<?php

declare(strict_types=1);

/**
 * Imports Look Ahead's places (fuel, food, rest areas, campgrounds, dump stations, truck stops)
 * and Road Battle's named landmarks (attractions, monuments, peaks, lakes...)
 * from the OpenStreetMap PBFs Valhalla builds from. Safe to re-run: rows are keyed on the OSM
 * object, so a second run updates them, and places gone from every PBF are deleted.
 *
 *   php scripts/import_places.php [--pbf=path/to/region.osm.pbf ...] [--python=path/to/python] [--only=junction,construction]
 *
 * --only writes just those categories, and deletes only rows of those categories that the run
 * didn't see: a way to add exits and construction (or refresh one kind) without touching the rest.
 *
 * Which PBFs: every --pbf given; else, with DEV_REGIONS set, each listed state's extract and
 * any connector strip (DevRegions::placesPbfs); else PLACES_PBF_PATH. It prints the counts per
 * category for each one. The PBFs are read by scripts/places/extract_places.py (pyosmium). See
 * docs/places-import.md.
 */

use Keel\App\Models\Place;
use Keel\App\Services\Maps\DevRegions;
use Keel\App\Services\Places\PlaceImporter;
use Keel\Core\Database;
use Keel\Core\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$basePath = dirname(__DIR__);
Env::load($basePath);

$options = getopt('', ['pbf:', 'python:', 'keep-missing', 'only:']);
$only = isset($options['only']) ? array_values(array_filter(array_map('trim', explode(',', (string) $options['only'])))) : null;

if ($only !== null && ($only === [] || array_diff($only, Place::CATEGORIES) !== [])) {
    fwrite(STDERR, '--only takes categories from: ' . implode(', ', Place::CATEGORIES) . "
");
    exit(1);
}
$absolute = static fn (string $path): string => preg_match('#^([a-zA-Z]:)?[\\\\/]#', $path) ? $path : $basePath . '/' . $path;

if (isset($options['pbf'])) {
    $pbfs = [];
    foreach ((array) $options['pbf'] as $path) {
        $pbfs[basename((string) $path)] = $absolute((string) $path);
    }
} elseif (($pbfs = DevRegions::placesPbfs()) !== []) {
    fwrite(STDOUT, 'DEV_REGIONS: ' . implode(', ', DevRegions::names()) . "\n");
} else {
    $path = $absolute((string) Env::get('PLACES_PBF_PATH', '') ?: 'docker/valhalla/custom_files/downloads/utah-latest.osm.pbf');
    $pbfs = [basename($path) => $path];
}

$defaultPython = PHP_OS_FAMILY === 'Windows' ? 'scripts/places/.venv/Scripts/python.exe' : 'scripts/places/.venv/bin/python';
$python = (string) ($options['python'] ?? Env::get('PLACES_PYTHON', '') ?: $defaultPython);
$python = str_contains($python, '/') || str_contains($python, '\\') ? $absolute($python) : $python;
$extractor = $basePath . '/scripts/places/extract_places.py';

foreach ($pbfs as $label => $pbf) {
    if (!is_file($pbf)) {
        fwrite(STDERR, "No PBF for {$label} at {$pbf}. Build the regions first (php scripts/build_regions.php), pass --pbf=..., or set PLACES_PBF_PATH.\n");
        exit(1);
    }
}

if ((str_contains($python, '/') || str_contains($python, '\\')) && !is_file($python)) {
    fwrite(STDERR, "No Python at {$python}. Set it up as docs/places-import.md says, or pass --python=...\n");
    exit(1);
}

$started = (string) Database::connection()->query('SELECT NOW()')->fetchColumn();
$perPbf = [];

foreach ($pbfs as $label => $pbf) {
    fwrite(STDOUT, "Reading {$label} (" . basename($pbf) . ")...\n");

    $process = proc_open([$python, $extractor, $pbf], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start {$python}.\n");
        exit(1);
    }

    $importer = new PlaceImporter($only);

    while (($line = fgets($pipes[1])) !== false) {
        $importer->add($line);
    }

    $importer->flush();
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        fwrite(STDERR, "The extractor failed on {$label} (exit {$exitCode}):\n{$errors}\n");
        fwrite(STDERR, "Nothing was deleted; rows already written were kept.\n");
        exit(1);
    }

    $summary = $importer->summary();
    $perPbf[$label] = $summary['categories'];
    fwrite(STDOUT, sprintf("  read %d objects (%s), skipped %d.\n", $summary['lines'], trim((string) $errors), $summary['skipped']));
}

// Only now, with every PBF read: a place in none of them is gone.
$removed = isset($options['keep-missing']) ? 0 : Place::deleteNotUpdatedSince($started, $only);

$columns = array_keys($perPbf);
$allCategories = array_values(array_unique(array_merge(...array_map('array_keys', array_values($perPbf)))));
fwrite(STDOUT, "\nImported this run, by category and PBF:\n");
fwrite(STDOUT, sprintf("  %-13s", '') . implode('', array_map(static fn (string $label): string => sprintf(' %24s', $label), $columns)) . "\n");
foreach ($allCategories as $category) {
    fwrite(STDOUT, sprintf("  %-13s", $category) . implode('', array_map(static fn (string $label): string => sprintf(' %24d', $perPbf[$label][$category] ?? 0), $columns)) . "\n");
}
fwrite(STDOUT, "(A place in two PBFs along a border is one row, counted under each.)\n");
fwrite(STDOUT, "Removed {$removed} places no longer in any PBF.\n");
fwrite(STDOUT, "In the places table now:\n");
foreach (Place::countsByCategory() as $category => $count) {
    fwrite(STDOUT, sprintf("  %-13s %6d\n", $category, $count));
}
fwrite(STDOUT, "Landmarks by kind:\n");
foreach (Place::landmarkCountsByKind() as $kind => $count) {
    fwrite(STDOUT, sprintf("  %-13s %6d\n", $kind, $count));
}
