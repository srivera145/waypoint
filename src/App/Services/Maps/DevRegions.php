<?php

namespace Keel\App\Services\Maps;

use Keel\Core\Env;

/**
 * The states Waypoint's development data covers: DEV_REGIONS (utah,new-mexico), each one
 * described in docker/regions.json. scripts/build_regions.php builds routing, place search,
 * map tiles and the places table for the set; this says where each piece lives, so the app
 * (MapTiles), the places import and the build agree.
 *
 *   storage/maps/<set>.pmtiles                         the basemap
 *   docker/valhalla/custom_files/<set>/                Valhalla's tiles and elevation
 *   docker/photon/data/<set>/                           Photon's index
 *   docker/valhalla/custom_files/downloads/             the PBFs it was built from
 *
 * where <set> is the names joined with "+" (utah+new-mexico). A connector (a strip of a
 * neighbouring state) joins the set when every state it joins is in it.
 */
class DevRegions
{
    public const CATALOG = 'docker/regions.json';

    /** The DEV_REGIONS names, in order, lower-case; [] when it is unset. */
    public static function names(): array
    {
        $names = array_map(static fn (string $name): string => strtolower(trim($name)), explode(',', (string) Env::get('DEV_REGIONS', '')));

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    /** "utah+new-mexico", or null when DEV_REGIONS is unset. */
    public static function setName(?array $names = null): ?string
    {
        $names ??= self::names();

        return $names === [] ? null : implode('+', $names);
    }

    public static function basePath(): string
    {
        return dirname(__DIR__, 4);
    }

    /** docker/regions.json, decoded. */
    public static function catalog(?string $path = null): array
    {
        $path ??= self::basePath() . '/' . self::CATALOG;
        $catalog = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (!is_array($catalog) || !is_array($catalog['regions'] ?? null)) {
            throw new \RuntimeException("No region catalog at {$path}.");
        }

        return $catalog;
    }

    /**
     * The listed regions and the connectors they need, from the catalog.
     *
     * @return array{regions: array<string, array>, connectors: array<string, array>}
     * @throws \InvalidArgumentException for a name the catalog doesn't have
     */
    public static function resolve(array $names, array $catalog): array
    {
        $regions = [];

        foreach ($names as $name) {
            if (!isset($catalog['regions'][$name])) {
                throw new \InvalidArgumentException("DEV_REGIONS names \"{$name}\", which " . self::CATALOG . ' does not describe. Add it there first (docker/README.md, "Add a state").');
            }

            $regions[$name] = $catalog['regions'][$name];
        }

        $connectors = [];

        foreach ((array) ($catalog['connectors'] ?? []) as $name => $connector) {
            $joins = (array) ($connector['joins'] ?? []);

            if ($joins !== [] && array_diff($joins, $names) === []) {
                $connectors[$name] = $connector;
            }
        }

        return ['regions' => $regions, 'connectors' => $connectors];
    }

    /**
     * The listed states by name, for people: "Utah and New Mexico". Connector strips aren't
     * named (they hold only the roads between states). null when DEV_REGIONS is unset (the data
     * covers the country) or the catalog can't say.
     */
    public static function coverage(?array $names = null, ?array $catalog = null): ?string
    {
        $names ??= self::names();

        if ($names === []) {
            return null;
        }

        try {
            $regions = self::resolve($names, $catalog ?? self::catalog())['regions'];
        } catch (\RuntimeException | \InvalidArgumentException) {
            return null;
        }

        $labels = [];

        foreach ($regions as $key => $region) {
            $labels[] = (string) ($region['name'] ?? $key);
        }

        $last = array_pop($labels);

        return $labels === [] ? $last : implode(', ', $labels) . ' and ' . $last;
    }

    /** The set's basemap archive (absolute), or null when DEV_REGIONS is unset. */
    public static function tilesPath(): ?string
    {
        $set = self::setName();

        return $set === null ? null : self::basePath() . '/storage/maps/' . $set . '.pmtiles';
    }

    public static function downloadsDir(): string
    {
        return self::basePath() . '/docker/valhalla/custom_files/downloads';
    }

    /** A state's extract, as downloaded. */
    public static function regionPbf(string $name): string
    {
        return self::downloadsDir() . '/' . $name . '-latest.osm.pbf';
    }

    /** A connector's strip, cut from one neighbouring state's extract. */
    public static function connectorPbf(string $connector, string $source): string
    {
        return self::downloadsDir() . '/' . $connector . '-' . $source . '.osm.pbf';
    }

    /**
     * What the places import reads for the set: each state's extract and each connector strip,
     * labelled ("utah", "four-corners (colorado)"). [] when DEV_REGIONS is unset.
     *
     * @return array<string, string> label => absolute path
     */
    public static function placesPbfs(): array
    {
        $names = self::names();

        if ($names === []) {
            return [];
        }

        $resolved = self::resolve($names, self::catalog());
        $pbfs = [];

        foreach (array_keys($resolved['regions']) as $name) {
            $pbfs[$name] = self::regionPbf($name);
        }

        foreach ($resolved['connectors'] as $name => $connector) {
            foreach (array_keys((array) ($connector['from'] ?? [])) as $source) {
                $pbfs["{$name} ({$source})"] = self::connectorPbf($name, $source);
            }
        }

        return $pbfs;
    }
}
