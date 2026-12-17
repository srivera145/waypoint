<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\Vehicle;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\Core\Database;
use Tests\Support\FakeRoutingProvider;
use Tests\TestCase;

/**
 * The database's clock is UTC on every connection, like PHP's, whatever the server is set to
 * (this machine's MariaDB runs on America/Denver). Code compares the two clocks: a drive's
 * started_at against time(), a sign-in code's PHP-made expiry against NOW().
 */
class TimeZoneFeatureTest extends TestCase
{
    public function testEveryConnectionRunsInUtc(): void
    {
        $connection = Database::connection();

        self::assertSame(Database::TIME_ZONE, $connection->query('SELECT @@session.time_zone')->fetchColumn());

        $databaseNow = strtotime((string) $connection->query('SELECT NOW()')->fetchColumn());
        self::assertLessThanOrEqual(5, abs($databaseNow - time()), 'NOW() and time() agree.');
    }

    public function testASignInCodeExpiresInTenMinutesNotTenMinutesPlusTheServersOffset(): void
    {
        $email = 'timezone@example.test';
        $this->postJson('/auth/otp/request', ['email' => $email], ['X-CSRF-Token' => $this->csrfToken()]);

        $minutes = (int) Database::connection()->query(
            "SELECT TIMESTAMPDIFF(MINUTE, NOW(), t.expires_at) FROM auth_tokens t JOIN users u ON u.id = t.user_id WHERE u.email = '{$email}' ORDER BY t.id DESC LIMIT 1"
        )->fetchColumn();

        self::assertContains($minutes, [9, 10]);
    }

    public function testADriveJustStartedIsReadyToGoNotResumed(): void
    {
        $fake = new FakeRoutingProvider();
        $fake->addRoute(2157, 53300, static fn (float $d): float => 1300.0, ['hasHighway' => true]);
        RoutingProviders::useForTesting($fake);

        $user = $this->actingAs();
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'My Car', 'type' => 'car', 'length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500], true);
        $headers = ['X-CSRF-Token' => $this->csrfToken()];
        $plan = $this->postJson('/api/routes', ['origin' => ['lat' => 40.7608, 'lng' => -111.891], 'destination' => ['lat' => 40.6461, 'lng' => -111.498], 'vehicle_id' => $vehicleId], $headers)->json();
        $option = $plan['options'][0];
        $start = $this->postJson('/api/navigation/start', [
            'origin' => ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'],
            'destination' => ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'],
            'vehicle_id' => $vehicleId,
            'label' => $option['label'],
            'polyline' => $option['polyline'],
        ], $headers);

        $page = $this->get($start->json()['url']);

        self::assertSame(200, $page->status);
        self::assertStringContainsString('Ready to go', $page->body);
        self::assertStringNotContainsString('Resume navigation', $page->body);
    }
}
