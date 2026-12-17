<?php

namespace Keel\App\Services\LookAhead;

use Keel\App\Services\Http\HttpClient;
use Keel\App\Services\Overnight\DatabaseOvernightSource;
use Keel\App\Services\Overnight\OvernightSource;
use Keel\App\Services\LookAhead\Simulation\SimulatedPlaceSource;
use Keel\App\Services\LookAhead\Simulation\SimulatedTrafficProvider;
use Keel\App\Services\LookAhead\Simulation\SimulatedWeatherProvider;
use Keel\App\Services\Places\DatabasePlaceSource;
use Keel\App\Services\Places\PlaceSource;
use Keel\App\Services\RestAreas\RestAreaDirections;
use Keel\App\Services\RestAreas\RestAreaService;
use Keel\App\Services\Traffic\TomTomProvider;
use Keel\App\Services\Traffic\TrafficProvider;
use Keel\App\Services\Traffic\TrafficReport;
use Keel\App\Services\Weather\NwsProvider;
use Keel\App\Services\Weather\WeatherProvider;
use Keel\App\Services\Weather\WeatherReport;
use Keel\Core\Env;

/**
 * Picks Look Ahead's providers from config: WEATHER_PROVIDER (nws or none) and
 * TRAFFIC_PROVIDER (tomtom or none). With LOOKAHEAD_SIMULATION on, outside production, each
 * is wrapped in its simulated version for a drive the simulator has injected events into, which
 * adds them. With nothing injected (and always when planning) the real providers answer alone.
 */
class LookAheadProviders
{
    private static ?WeatherProvider $weather = null;
    private static ?TrafficProvider $traffic = null;
    private static ?PlaceSource $places = null;
    private static ?OvernightSource $overnight = null;

    public static function simulationEnabled(): bool
    {
        return Env::get('APP_ENV') !== 'production' && Env::get('LOOKAHEAD_SIMULATION', false) === true;
    }

    /**
     * Each call makes a new provider: one per Look Ahead request, which is what keeps
     * TomTomProvider's tile reuse to that request.
     *
     * @param list<array> $injections the drive's simulator injections, if any
     * @param ?HttpClient $http shared with traffic(), so weather and traffic run at once
     */
    public static function weather(array $injections = [], ?HttpClient $http = null): WeatherProvider
    {
        $provider = self::$weather ?? match (strtolower(trim((string) Env::get('WEATHER_PROVIDER', NwsProvider::NAME)))) {
            NwsProvider::NAME => NwsProvider::fromEnv($http),
            default => self::noWeather(),
        };

        return self::simulationEnabled() && $injections !== [] ? new SimulatedWeatherProvider($provider, $injections) : $provider;
    }

    /** @param ?HttpClient $http shared with weather() */
    public static function traffic(array $injections = [], ?HttpClient $http = null): TrafficProvider
    {
        $provider = self::$traffic ?? match (strtolower(trim((string) Env::get('TRAFFIC_PROVIDER', TomTomProvider::NAME)))) {
            TomTomProvider::NAME => TomTomProvider::fromEnv($http),
            default => self::noTraffic(),
        };

        return self::simulationEnabled() && $injections !== [] ? new SimulatedTrafficProvider($provider, $injections) : $provider;
    }

    public static function places(array $injections = []): PlaceSource
    {
        $source = self::$places ?? new DatabasePlaceSource();

        return self::simulationEnabled() && $injections !== [] ? new SimulatedPlaceSource($source, $injections) : $source;
    }

    /** Overnight stops (overnight_stops): Look Ahead's confirmed RV hookups and the overnight search. */
    /**
     * Rest areas for the direction of travel, checked with the configured routing engine. Logs
     * each route's counts to REST_AREA_LOG (default storage/logs/rest-areas.log; empty: off).
     */
    public static function restAreas(array $injections = []): RestAreaService
    {
        $log = Env::get('REST_AREA_LOG');
        $log = $log === '' || $log === false ? '' : (is_string($log) && $log !== '' ? $log : null);

        return new RestAreaService(new CorridorService(self::places($injections)), new RestAreaDirections(), $log);
    }

    public static function overnight(): OvernightSource
    {
        return self::$overnight ?? new DatabaseOvernightSource();
    }

    /** Tests only: use these instead of the configured providers. Null puts the config back. */
    public static function useForTesting(?WeatherProvider $weather = null, ?TrafficProvider $traffic = null, ?PlaceSource $places = null, ?OvernightSource $overnight = null): void
    {
        self::$weather = $weather;
        self::$traffic = $traffic;
        self::$places = $places;
        self::$overnight = $overnight;
    }

    private static function noWeather(): WeatherProvider
    {
        return new class implements WeatherProvider {
            public function name(): string
            {
                return 'none';
            }

            public function forecast(array $samples, string $vehicleType, string $unitSystem, float $deadline): WeatherReport
            {
                return WeatherReport::disabled();
            }
        };
    }

    private static function noTraffic(): TrafficProvider
    {
        return new class implements TrafficProvider {
            public function name(): string
            {
                return 'none';
            }

            public function enabled(): bool
            {
                return false;
            }

            public function allowedInNavigation(): bool
            {
                return false;
            }

            public function prefetch(array $boxes, int $userId, string $language, float $deadline): void
            {
            }

            public function incidents(array $boxes, int $userId, string $language, float $deadline): TrafficReport
            {
                return TrafficReport::disabled();
            }
        };
    }
}
