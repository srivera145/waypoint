<?php
/**
 * The map libraries, vendored in public_html/vendor (its README lists versions and sources).
 * Require inside <head>, after partials/head.php and before any module script.
 *
 * MapLibre's stylesheet is imported into app.base: unlayered, it would outrank every layered
 * rule, and keel.css could not place the attribution clear of the bottom sheet.
 *
 * The import map lets page scripts import 'maplibre-gl', 'protomaps-basemaps' and
 * 'waypoint/map-core' by name. Versions and cache-busting live here and nowhere else.
 * pmtiles ships no browser-ready ES module, so it loads as a script and sets window.pmtiles.
 *
 * The navigation and Look Ahead modules import each other by relative path (so Node's test runner can load
 * them unchanged); mapping their full paths here gives those imports the same cache-busting.
 */
$mapAsset = static fn (string $path): string => $path . '?v=' . (int) @filemtime(dirname(__DIR__, 2) . '/public_html' . $path);
$mapImports = [
    'maplibre-gl' => '/vendor/maplibre-gl@6.13.0/maplibre-gl.mjs',
    'protomaps-basemaps' => '/vendor/protomaps-basemaps@5.7.2/basemaps.mjs',
    'waypoint/map-core' => $mapAsset('/js/map-core.js'),
    '/js/nav-engine.js' => $mapAsset('/js/nav-engine.js'),
    '/js/nav-voice.js' => $mapAsset('/js/nav-voice.js'),
    '/js/nav-sim.js' => $mapAsset('/js/nav-sim.js'),
    '/js/lookahead.js' => $mapAsset('/js/lookahead.js'),
    '/js/lookahead-ui.js' => $mapAsset('/js/lookahead-ui.js'),
    '/js/drive-state.js' => $mapAsset('/js/drive-state.js'),
    '/js/native-bridge.js' => $mapAsset('/js/native-bridge.js'),
];

// The 3D view: names only. An import map entry fetches nothing, and map.js / saved-route.js
// import 'waypoint/map-3d' (which imports Cesium) only when the user taps 3D. The driving view
// never sets $map3d, so it cannot load Cesium at all.
if ($map3d ?? false) {
    $mapImports += [
        '/js/map-3d-toggle.js' => $mapAsset('/js/map-3d-toggle.js'),
        'cesium' => '/vendor/cesium@1.147.0/index.js',
        'waypoint/map-3d' => $mapAsset('/js/map-3d.js'),
        '/js/route-geometry.js' => $mapAsset('/js/route-geometry.js'),
    ];
}
?>
<style>@import url("/vendor/maplibre-gl@6.13.0/maplibre-gl.css") layer(app.base);</style>
<script type="importmap"><?= json_encode(['imports' => $mapImports], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<script src="/vendor/pmtiles@4.5.0/pmtiles.js" defer></script>
