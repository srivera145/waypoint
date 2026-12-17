<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\SavedRoute;
use Keel\App\Models\Vehicle;
use Tests\TestCase;

/** The 3D route view's server side: its config endpoint, and what the pages carry for it. */
class Map3dFeatureTest extends TestCase
{
    private array $envBackup = [];

    private string $archive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archive = tempnam(sys_get_temp_dir(), 'tiles');
        file_put_contents($this->archive, 'PMTiles');

        foreach (['MAP_TILES_PATH', 'MAP_TILES_URL', 'CESIUM_ION_TOKEN', 'CESIUM_ION_IMAGERY_ASSET_ID'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? null;
        }

        $_ENV['MAP_TILES_PATH'] = $this->archive;
        $_ENV['MAP_TILES_URL'] = '';
        $_ENV['CESIUM_ION_TOKEN'] = '';
        $_ENV['CESIUM_ION_IMAGERY_ASSET_ID'] = '';
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            $_ENV[$key] = $value;
        }

        @unlink($this->archive);

        parent::tearDown();
    }

    public function testTheConfigNeedsSignIn(): void
    {
        $response = $this->getJson('/api/map/3d');

        self::assertNotSame(200, $response->status);
        self::assertStringNotContainsString('token', $response->body);
    }

    public function testWithoutATokenThe3dViewDrapesTheBasemap(): void
    {
        $this->actingAs();

        $response = $this->getJson('/api/map/3d');

        self::assertSame(200, $response->status);
        self::assertSame(['ion' => null, 'tiles_url' => '/tiles/basemap.pmtiles'], $response->json());
        self::assertSame('no-store', $response->header('Cache-Control'));
    }

    public function testTheTokenComesOnlyFromTheEndpointNeverInPageHtml(): void
    {
        $_ENV['CESIUM_ION_TOKEN'] = 'test-ion-token-abc';
        $_ENV['CESIUM_ION_IMAGERY_ASSET_ID'] = '3954';
        $user = $this->actingAs();

        self::assertSame(
            ['token' => 'test-ion-token-abc', 'terrain_asset_id' => 1, 'imagery_asset_id' => 3954],
            $this->getJson('/api/map/3d')->json()['ion'],
        );

        self::assertStringNotContainsString('test-ion-token-abc', $this->get('/map')->body);
        self::assertStringNotContainsString('test-ion-token-abc', $this->get('/routes/' . $this->savedRoute((int) $user['id']))->body);
    }

    public function testAnImageryAssetThatIsNotAnIdMeansCesiumsDefault(): void
    {
        $_ENV['CESIUM_ION_TOKEN'] = 'tok';
        $_ENV['CESIUM_ION_IMAGERY_ASSET_ID'] = '2; drop';
        $this->actingAs();

        self::assertNull($this->getJson('/api/map/3d')->json()['ion']['imagery_asset_id']);
    }

    public function testTheMapAndASavedRouteOfferThe3dSwitchWithoutLoadingCesium(): void
    {
        $user = $this->actingAs();
        $pages = ['/map' => $this->get('/map')->body, 'saved route' => $this->get('/routes/' . $this->savedRoute((int) $user['id']))->body];

        foreach ($pages as $name => $page) {
            self::assertStringContainsString('data-view-toggle', $page, $name);
            self::assertStringContainsString('data-view-option="3d"', $page, $name);
            self::assertStringContainsString('data-map-3d ', $page, $name);
            self::assertStringContainsString('Terrain unavailable', $page, $name);
            // Cesium is named in the import map (which fetches nothing) and never as a script or stylesheet.
            self::assertStringContainsString('"cesium":"/vendor/cesium@1.147.0/index.js"', $page, $name);
            self::assertDoesNotMatchRegularExpression('#<(script|link)[^>]+cesium#i', $page, $name);
            self::assertStringNotContainsString('widgets.css', $page, $name);
        }
    }

    private function savedRoute(int $userId): int
    {
        $vehicleId = Vehicle::create($userId, ['name' => 'My RV', 'type' => 'rv', 'length_m' => 10.7, 'width_m' => 2.6, 'height_m' => 3.81, 'weight_kg' => 10000], true);

        return (int) SavedRoute::create($userId, [
            'vehicle_id' => $vehicleId,
            'name' => 'Salt Lake City to Park City',
            'provider' => 'valhalla',
            'request' => ['origin' => ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'], 'destination' => ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City']],
            'summary' => ['option' => ['label' => 'fastest', 'title' => 'Fastest', 'elevation' => ['available' => false]]],
            'polyline' => '_c`|@~vbgF??',
            'distance_m' => 53300,
            'duration_s' => 2157,
        ]);
    }
}
