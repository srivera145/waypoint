<?php
/**
 * The 3D view's markup for a .map-screen (the map screen and a saved route's page): the
 * 2D / 3D switch, the element Cesium draws in, and the controls over it. Hidden until
 * public_html/js/map-3d-toggle.js shows the switch; nothing here loads anything. Require it
 * right after the page's .map-canvas, and set $map3d = true before partials/map-assets.php.
 */
use EchoDial\Deck\Deck;
?>
<?php // The vehicle's icon rides the Journey and marks the profile reading (map-3d.js). ?>
<?php require __DIR__ . '/vehicle-icons.php'; ?>
<div class="map-3d" data-map-3d hidden></div>

<div class="map-3d-ui" data-map-3d-ui hidden>
    <p class="badge map-3d-terrain" data-terrain-note role="status" hidden><?= Deck::icon('info-sm', 'icon icon-sm') ?> Terrain unavailable</p>
    <div class="cluster cluster-tight map-3d-bar">
        <button type="button" class="btn btn-round map-3d-button" data-journey>
            <?= Deck::icon('send', 'icon icon-sm') ?> Journey
        </button>
        <button type="button" class="btn btn-round map-3d-button" aria-pressed="false" data-journey-pause hidden>
            <span data-journey-pause-label>Pause</span>
        </button>
        <button type="button" class="btn btn-round map-3d-button" data-journey-exit hidden>
            <?= Deck::icon('x-sm', 'icon icon-sm') ?> Exit
        </button>
    </div>
    <div class="map-3d-credits" data-map-3d-credits></div>
</div>

<div class="map-view-toggle" data-view-toggle<?= \Keel\Core\Env::get('APP_ENV') !== 'production' ? ' data-debug' : '' ?> hidden>
    <p class="badge badge-warn map-view-note" id="map-view-note" data-view-note hidden>3D is off while moving</p>
    <div class="segmented" role="group" aria-label="Map view">
        <button type="button" aria-pressed="true" data-view-option="2d">2D</button>
        <button type="button" aria-pressed="false" aria-describedby="map-view-note" data-view-option="3d">3D</button>
    </div>
</div>
