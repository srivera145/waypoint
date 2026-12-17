<?php

namespace Keel\App\Services\Trivia;

use Keel\Core\Env;

/** Picks the TriviaProvider named by TRIVIA_PROVIDER: claude (default) or fake. */
class TriviaProviders
{
    private static ?TriviaProvider $override = null;

    public static function resolve(): TriviaProvider
    {
        if (self::$override !== null) {
            return self::$override;
        }

        return match (strtolower(trim((string) Env::get('TRIVIA_PROVIDER', ClaudeTriviaProvider::NAME)))) {
            FakeTriviaProvider::NAME => new FakeTriviaProvider(varied: true),
            default => new ClaudeTriviaProvider(),
        };
    }

    /** Tests only: use $provider instead of the configured one. Null puts the config back. */
    public static function useForTesting(?TriviaProvider $provider): void
    {
        self::$override = $provider;
    }
}
