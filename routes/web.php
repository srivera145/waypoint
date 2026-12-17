<?php

use Keel\App\Controllers\AuthController;
use Keel\App\Controllers\BattleController;
use Keel\App\Controllers\ActivityController;
use Keel\App\Controllers\ApiFileController;
use Keel\App\Controllers\ApiTokenController;
use Keel\App\Controllers\BillingController;
use Keel\App\Controllers\DashboardController;
use Keel\App\Controllers\DocsController;
use Keel\App\Controllers\FileController;
use Keel\App\Controllers\HealthController;
use Keel\App\Controllers\LlmsTxtController;
use Keel\App\Controllers\ManifestController;
use Keel\App\Controllers\MapController;
use Keel\App\Controllers\NavigationController;
use Keel\App\Controllers\DiscoveryController;
use Keel\App\Controllers\FactAdminController;
use Keel\App\Controllers\OvernightAdminController;
use Keel\App\Controllers\OvernightController;
use Keel\App\Controllers\OrganizationController;
use Keel\App\Controllers\PlaceController;
use Keel\App\Controllers\RobotsController;
use Keel\App\Controllers\RouteController;
use Keel\App\Controllers\RoutePreferenceController;
use Keel\App\Controllers\SavedRouteController;
use Keel\App\Controllers\SitemapController;
use Keel\App\Controllers\SpokenAlertsController;
use Keel\App\Controllers\SuperAdminController;
use Keel\App\Controllers\ThemeController;
use Keel\App\Controllers\SpeechOutcomeController;
use Keel\App\Controllers\TriviaAdminController;
use Keel\App\Controllers\TileController;
use Keel\App\Controllers\StripeWebhookController;
use Keel\App\Controllers\UnitSystemController;
use Keel\App\Controllers\VehicleController;
use Keel\App\Controllers\WelcomeController;
use Keel\App\Middleware\AuthMiddleware;
use Keel\App\Middleware\ApiAuthMiddleware;
use Keel\App\Middleware\CsrfMiddleware;
use Keel\App\Middleware\RequireOrgAdminMiddleware;
use Keel\App\Middleware\RequireOrganizationMiddleware;
use Keel\App\Middleware\RequireSuperAdminMiddleware;
use Keel\App\Middleware\ThrottleMiddleware;
use Keel\Core\Env;

/** @var \Keel\Core\Router $router */

$multiTenancyEnabled = (bool) Env::get('MULTI_TENANCY_ENABLED', false);

$router->get('/up', [HealthController::class, 'index']);
$router->get('/manifest.webmanifest', [ManifestController::class, 'index']);
$router->get('/sitemap.xml', [SitemapController::class, 'index']);
$router->get('/robots.txt', [RobotsController::class, 'index']);
$router->get('/llms.txt', [LlmsTxtController::class, 'index']);

// The basemap: public OpenStreetMap data, served by byte range. No session or login needed.
$router->get('/tiles/basemap.pmtiles', [TileController::class, 'basemap']);

$router->group(['middleware' => [CsrfMiddleware::class]], function ($router) use ($multiTenancyEnabled) {
    $router->get('/', [WelcomeController::class, 'index'], ['sitemap' => true]);
    $router->get('/docs', [DocsController::class, 'index'], ['sitemap' => true]);
    $router->get('/docs/{slug}', [DocsController::class, 'show']);

    $router->group(['middleware' => [ThrottleMiddleware::class]], function ($router) {
        $router->get('/login', [AuthController::class, 'showLogin'], ['sitemap' => true]);
        $router->post('/auth/otp/request', [AuthController::class, 'requestOtp']);
        $router->post('/auth/otp/verify', [AuthController::class, 'verifyOtp']);
        $router->post('/auth/magic/request', [AuthController::class, 'requestMagicLink']);
        $router->get('/auth/magic', [AuthController::class, 'verifyMagicLink']);
    });

    $router->post('/logout', [AuthController::class, 'logout']);

    if ($multiTenancyEnabled) {
        $router->get('/invite/accept', [OrganizationController::class, 'acceptInvite']);
    }

    $router->group(['middleware' => [AuthMiddleware::class]], function ($router) use ($multiTenancyEnabled) {
        $router->post('/logout/everywhere', [AuthController::class, 'logoutEverywhere']);
        $router->post('/settings/theme', [ThemeController::class, 'update']);

        $router->get('/settings/api-tokens', [ApiTokenController::class, 'index']);
        $router->post('/settings/api-tokens', [ApiTokenController::class, 'store']);
        $router->post('/settings/api-tokens/{id}/revoke', [ApiTokenController::class, 'destroy']);

        if ($multiTenancyEnabled) {
            $router->get('/onboarding/organization', [OrganizationController::class, 'showOnboarding']);
            $router->post('/onboarding/organization', [OrganizationController::class, 'createOrganization']);

            $router->group(['middleware' => [RequireOrgAdminMiddleware::class]], function ($router) {
                $router->get('/settings/organization', [OrganizationController::class, 'showSettings']);
                $router->get('/settings/members', [OrganizationController::class, 'showMembers']);
                $router->get('/settings/activity', [ActivityController::class, 'orgIndex']);
                $router->post('/settings/members/invite', [OrganizationController::class, 'sendInvite']);
            });

            $router->group(['middleware' => [RequireSuperAdminMiddleware::class]], function ($router) {
                $router->get('/super-admin/organizations', [SuperAdminController::class, 'index']);
                $router->get('/super-admin/organizations/{id}', [SuperAdminController::class, 'showOrganization']);
                $router->get('/super-admin/activity', [ActivityController::class, 'platformIndex']);
            });
        }

        $applicationMiddleware = $multiTenancyEnabled ? [RequireOrganizationMiddleware::class] : [];

        $router->group(['middleware' => $applicationMiddleware], function ($router) {
            $router->get('/dashboard', [DashboardController::class, 'index']);
            $router->post('/preferences/travel-mode', [RoutePreferenceController::class, 'updateTravelMode']);
            $router->post('/settings/units', [UnitSystemController::class, 'update']);
            $router->post('/settings/spoken-alerts', [SpokenAlertsController::class, 'update']);
            $router->post('/settings/spoken-categories', [SpokenAlertsController::class, 'updateCategories']);
            $router->post('/settings/fun-facts', [SpokenAlertsController::class, 'updateFunFacts']);
            $router->post('/settings/listening', [SpokenAlertsController::class, 'updateListening']);

            $router->get('/vehicles', [VehicleController::class, 'index']);
            $router->get('/vehicles/create', [VehicleController::class, 'create']);
            $router->post('/vehicles', [VehicleController::class, 'store']);
            $router->get('/vehicles/{id}/edit', [VehicleController::class, 'edit']);
            $router->post('/vehicles/{id}/update', [VehicleController::class, 'update']);
            $router->post('/vehicles/{id}/delete', [VehicleController::class, 'destroy']);
            $router->post('/vehicles/{id}/activate', [VehicleController::class, 'activate']);

            $router->get('/map', [MapController::class, 'index']);
            $router->get('/api/map/3d', [MapController::class, 'threeD']);

            $router->get('/navigate/{id}', [NavigationController::class, 'show']);

            // Road Battle: setup, the standalone game screen, and the speech-service notice.
            $router->get('/battle/new', [BattleController::class, 'create']);
            $router->post('/battle', [BattleController::class, 'store']);
            $router->get('/battle/{id}', [BattleController::class, 'show']);
            $router->post('/settings/speech-notice', [BattleController::class, 'acknowledge']);

            // Road Battle's shared question bank, for super admins (everyone else goes to the dashboard).
            $router->group(['middleware' => [RequireSuperAdminMiddleware::class]], function ($router) {
                $router->get('/admin/trivia', [TriviaAdminController::class, 'index']);
                $router->get('/admin/trivia/{id}/edit', [TriviaAdminController::class, 'edit']);
                $router->post('/admin/trivia/{id}/update', [TriviaAdminController::class, 'update']);
                $router->post('/admin/trivia/{id}/retire', [TriviaAdminController::class, 'retire']);
                $router->post('/admin/trivia/{id}/reactivate', [TriviaAdminController::class, 'reactivate']);

                // Overnight stops: the curated list drivers search from the driving view.
                $router->get('/admin/overnight', [OvernightAdminController::class, 'index']);
                $router->get('/admin/overnight/create', [OvernightAdminController::class, 'create']);
                $router->post('/admin/overnight', [OvernightAdminController::class, 'store']);
                $router->get('/admin/overnight/import', [OvernightAdminController::class, 'importForm']);
                $router->post('/admin/overnight/import', [OvernightAdminController::class, 'import']);
                $router->get('/admin/overnight/{id}/edit', [OvernightAdminController::class, 'edit']);
                $router->post('/admin/overnight/{id}/update', [OvernightAdminController::class, 'update']);
                $router->post('/admin/overnight/{id}/verify', [OvernightAdminController::class, 'verify']);
                $router->post('/admin/overnight/{id}/retire', [OvernightAdminController::class, 'retire']);
                $router->post('/admin/overnight/{id}/restore', [OvernightAdminController::class, 'restore']);

                // Discovery's shared fun facts: list, flag review, edit, retire.
                $router->get('/admin/facts', [FactAdminController::class, 'index']);
                $router->get('/admin/facts/{id}/edit', [FactAdminController::class, 'edit']);
                $router->post('/admin/facts/{id}/update', [FactAdminController::class, 'update']);
                $router->post('/admin/facts/{id}/retire', [FactAdminController::class, 'retire']);
                $router->post('/admin/facts/{id}/reactivate', [FactAdminController::class, 'reactivate']);
            });

            $router->get('/routes', [SavedRouteController::class, 'index']);
            $router->get('/routes/{id}', [SavedRouteController::class, 'show']);
            $router->post('/routes/{id}/rename', [SavedRouteController::class, 'rename']);
            $router->post('/routes/{id}/delete', [SavedRouteController::class, 'destroy']);

            // Session-authenticated JSON for the app's own pages: send X-CSRF-Token with a POST.
            $router->post('/api/routes', [RouteController::class, 'store']);
            $router->post('/api/saved-routes', [SavedRouteController::class, 'store']);
            $router->post('/api/navigation/start', [NavigationController::class, 'start']);
            $router->post('/api/navigation/{id}/reroute', [NavigationController::class, 'reroute']);
            $router->post('/api/navigation/{id}/end', [NavigationController::class, 'end']);
            $router->get('/api/navigation/{id}/lookahead', [NavigationController::class, 'lookAhead']);
            $router->post('/api/navigation/{id}/lookahead/simulate', [NavigationController::class, 'simulateLookAhead']);
            $router->get('/api/navigation/{id}/overnight', [OvernightController::class, 'search']);
            $router->post('/api/navigation/{id}/stop', [OvernightController::class, 'choose']);
            $router->post('/api/navigation/{id}/stop/arrived', [OvernightController::class, 'arrived']);
            $router->post('/api/navigation/{id}/stop/clear', [OvernightController::class, 'clear']);
            $router->post('/api/navigation/{id}/stop/report', [OvernightController::class, 'report']);
            $router->get('/api/navigation/{id}/discovery', [DiscoveryController::class, 'window']);
            $router->post('/api/navigation/{id}/discovery/prepare', [DiscoveryController::class, 'prepare']);
            $router->post('/api/facts/{id}/played', [DiscoveryController::class, 'played']);
            $router->post('/api/facts/{id}/flag', [DiscoveryController::class, 'flag']);
            $router->post('/api/speech/outcomes', [SpeechOutcomeController::class, 'store']);
            $router->post('/api/battle', [BattleController::class, 'storeJson']);
            $router->get('/api/battle/{id}', [BattleController::class, 'state']);
            $router->post('/api/battle/{id}/rounds', [BattleController::class, 'nextRound']);
            $router->post('/api/battle/{id}/rounds/{round}/resolve', [BattleController::class, 'resolve']);
            $router->post('/api/battle/{id}/rounds/{round}/skip', [BattleController::class, 'skip']);
            $router->post('/api/battle/{id}/rounds/{round}/interrupt', [BattleController::class, 'interrupt']);
            $router->post('/api/battle/{id}/pause', [BattleController::class, 'pause']);
            $router->post('/api/battle/{id}/resume', [BattleController::class, 'resume']);
            $router->post('/api/battle/{id}/end', [BattleController::class, 'end']);
            $router->post('/api/battle/{id}/dispute', [BattleController::class, 'dispute']);
            $router->get('/api/places/search', [PlaceController::class, 'search']);
            $router->get('/api/places/reverse', [PlaceController::class, 'reverse']);

            $router->get('/billing/upgrade', [BillingController::class, 'showPlans']);
            $router->get('/billing/success', [BillingController::class, 'success']);
            $router->get('/billing/cancel', [BillingController::class, 'cancel']);
            $router->post('/billing/checkout', [BillingController::class, 'checkout']);
            $router->post('/billing/portal', [BillingController::class, 'portal']);
            $router->post('/files', [FileController::class, 'store']);
            $router->get('/files/{id}', [FileController::class, 'show']);
        });
    });
});

$router->group(['prefix' => '/api/v1', 'middleware' => [ThrottleMiddleware::class, ApiAuthMiddleware::class]], function ($router) {
    $router->get('/files', [ApiFileController::class, 'index']);
});

$router->post('/webhooks/stripe', [StripeWebhookController::class, 'handle']);
