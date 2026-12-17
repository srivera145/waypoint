<?php

namespace Keel\App\Services\Maps;

use Keel\Core\Env;

/**
 * What the 3D route view (/map and saved routes) draws on, from config:
 *
 *   CESIUM_ION_TOKEN              a Cesium ion access token: Cesium World Terrain plus ion imagery.
 *                                 Empty: a smooth globe with Waypoint's own basemap draped on it.
 *   CESIUM_ION_IMAGERY_ASSET_ID   the ion imagery asset. Empty means CesiumJS's default world
 *                                 imagery, Bing Maps Aerial (asset 2). Bing's terms rule out
 *                                 turn-by-turn and in-vehicle use; 3954 (Sentinel-2, Cesium's own
 *                                 content) avoids them. See docs/3d-view.md.
 *
 * The token reaches the browser only through GET /api/map/3d, which the page calls when the
 * user opens 3D, so it is never in page HTML. It is a public-scope token by design (CesiumJS
 * sends it with every ion request); restrict it to assets:read, these assets and this site's
 * URLs in the ion dashboard.
 */
class Map3d
{
    public const WORLD_TERRAIN_ASSET_ID = 1;

    /** @return array{ion: ?array{token: string, terrain_asset_id: int, imagery_asset_id: ?int}, tiles_url: ?string} */
    public static function config(): array
    {
        $token = trim((string) Env::get('CESIUM_ION_TOKEN', ''));
        $imagery = trim((string) Env::get('CESIUM_ION_IMAGERY_ASSET_ID', ''));

        return [
            'ion' => $token === '' ? null : [
                'token' => $token,
                'terrain_asset_id' => self::WORLD_TERRAIN_ASSET_ID,
                'imagery_asset_id' => ctype_digit($imagery) && (int) $imagery > 0 ? (int) $imagery : null,
            ],
            'tiles_url' => MapTiles::browserUrl(),
        ];
    }
}
