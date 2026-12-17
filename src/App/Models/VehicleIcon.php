<?php

namespace Keel\App\Models;

/**
 * The vehicle's icon on the map: a top-down drawing per vehicle type (views/partials/
 * vehicle-icons.php draws them as SVG symbols) in the color the user picked. Not a table: the
 * color is vehicles.icon_color, and these are its allowed values.
 *
 * The same symbols are used by the driving view (2D), the 3D view and the vehicle list, so a
 * vehicle looks the same everywhere. Colors are paint colors, the same in every theme; "brand"
 * is Waypoint's own color, whatever the theme makes of it.
 */
class VehicleIcon
{
    public const DEFAULT_COLOR = 'brand';

    /**
     * key => label, in the picker's order. The paints themselves are in keel.css
     * (.vehicle-icon[data-color]), the one place the page and the 3D view read them from.
     */
    public const COLORS = [
        'brand' => 'Waypoint color',
        'red' => 'Red',
        'orange' => 'Orange',
        'yellow' => 'Yellow',
        'green' => 'Green',
        'blue' => 'Blue',
        'white' => 'White',
        'graphite' => 'Graphite',
    ];

    /** Vehicle type => its symbol in vehicle-icons.php. Bike and walking routes keep an arrow. */
    private const SYMBOLS = [
        'car' => 'vi-car',
        'suv' => 'vi-suv',
        'pickup' => 'vi-pickup',
        'rv' => 'vi-rv',
        'truck' => 'vi-truck',
        'truck_trailer' => 'vi-truck-trailer',
        'motorcycle' => 'vi-motorcycle',
    ];

    public static function symbol(string $type): string
    {
        return self::SYMBOLS[$type] ?? 'vi-arrow';
    }

    /** @return array<string, string> type => symbol id, for the scripts that draw icons */
    public static function symbols(): array
    {
        return self::SYMBOLS;
    }

    public static function isColor(mixed $color): bool
    {
        return is_string($color) && isset(self::COLORS[$color]);
    }

    /** A stored color, or the default when it is missing or no longer offered. */
    public static function color(mixed $color): string
    {
        return self::isColor($color) ? $color : self::DEFAULT_COLOR;
    }

    public static function label(string $color): string
    {
        return self::COLORS[self::color($color)];
    }
}
