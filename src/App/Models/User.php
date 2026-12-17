<?php

namespace Keel\App\Models;

use Keel\Core\Database;

class User
{
    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public static function findByEmail(string $email): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        return $stmt->fetch() ?: null;
    }

    public static function findByStripeCustomerId(string $stripeCustomerId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE stripe_customer_id = ? LIMIT 1');
        $stmt->execute([$stripeCustomerId]);
        return $stmt->fetch() ?: null;
    }

    public static function forOrganization(int $organizationId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE organization_id = ? ORDER BY created_at ASC, id ASC');
        $stmt->execute([$organizationId]);
        return $stmt->fetchAll();
    }

    public static function updateThemePreference(int $id, string $theme): void
    {
        $stmt = Database::connection()->prepare('UPDATE users SET theme_preference = ? WHERE id = ?');
        $stmt->execute([$theme, $id]);
    }

    public static function updateSpokenAlerts(int $id, bool $on): void
    {
        $stmt = Database::connection()->prepare('UPDATE users SET spoken_alerts = ? WHERE id = ?');
        $stmt->execute([$on ? 1 : 0, $id]);
    }

    /**
     * The kinds of thing the driving view announces on its own when spoken alerts are on
     * (users.spoken_categories), key => label. Closures, accidents and severe weather are always
     * said while spoken alerts are on; these are the optional ones.
     */
    public const SPOKEN_CATEGORIES = [
        'construction' => 'Construction',
        'truck_stops' => 'Truck stops and travel centers',
        'fuel_gaps' => 'Fuel gaps (the last fuel before a long stretch)',
        'rest_areas' => 'Rest areas (only those for your direction of travel)',
        'campgrounds' => 'Campgrounds',
        'overnight' => 'Overnight stops with confirmed RV hookups',
    ];

    /** Rest areas are on by default since 2026-12-15: only those serving the direction of travel are said. */
    public const DEFAULT_SPOKEN_CATEGORIES = ['construction', 'truck_stops', 'fuel_gaps', 'rest_areas'];

    /** @return list<string> a user row's spoken categories, in SPOKEN_CATEGORIES order */
    public static function spokenCategories(?array $user): array
    {
        if ($user === null || !array_key_exists('spoken_categories', $user)) {
            return self::DEFAULT_SPOKEN_CATEGORIES;
        }

        $chosen = array_filter(explode(',', (string) $user['spoken_categories']));

        return array_values(array_intersect(array_keys(self::SPOKEN_CATEGORIES), $chosen));
    }

    /** @param list<string> $categories unknown ones are dropped */
    public static function updateSpokenCategories(int $id, array $categories): void
    {
        $categories = array_values(array_intersect(array_keys(self::SPOKEN_CATEGORIES), $categories));
        $stmt = Database::connection()->prepare('UPDATE users SET spoken_categories = ? WHERE id = ?');
        $stmt->execute([implode(',', $categories), $id]);
    }

    /** How often the driving view speaks a fun fact (Discovery): users.fun_facts. */
    public const FUN_FACTS = ['off' => 'Off', 'occasional' => 'Occasional (at most one every 20 minutes)', 'regular' => 'Regular (at most one every 10 minutes)'];

    public const DEFAULT_FUN_FACTS = 'occasional';

    /** How long Road Battle listens for answers, in seconds: users.listen_seconds. */
    public const LISTEN_SECONDS = [8, 12, 16];

    public static function funFacts(?array $user): string
    {
        $value = (string) ($user['fun_facts'] ?? self::DEFAULT_FUN_FACTS);

        return isset(self::FUN_FACTS[$value]) ? $value : self::DEFAULT_FUN_FACTS;
    }

    public static function updateFunFacts(int $id, string $value): void
    {
        if (!isset(self::FUN_FACTS[$value])) {
            throw new \InvalidArgumentException('Not a fun facts setting.');
        }

        Database::connection()->prepare('UPDATE users SET fun_facts = ? WHERE id = ?')->execute([$value, $id]);
    }

    /** The user's listening window, or $default (TRIVIA_LISTEN_SECONDS) when they haven't chosen. */
    public static function listenSeconds(?array $user, int $default): int
    {
        $value = isset($user['listen_seconds']) ? (int) $user['listen_seconds'] : null;

        return in_array($value, self::LISTEN_SECONDS, true) ? $value : $default;
    }

    public static function updateListenSeconds(int $id, int $seconds): void
    {
        if (!in_array($seconds, self::LISTEN_SECONDS, true)) {
            throw new \InvalidArgumentException('Not a listening window.');
        }

        Database::connection()->prepare('UPDATE users SET listen_seconds = ? WHERE id = ?')->execute([$seconds, $id]);
    }

    public static function updateUnitSystem(int $id, string $unitSystem): void
    {
        $stmt = Database::connection()->prepare('UPDATE users SET unit_system = ? WHERE id = ?');
        $stmt->execute([$unitSystem, $id]);
    }
}
