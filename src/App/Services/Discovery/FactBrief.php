<?php

namespace Keel\App\Services\Discovery;

/**
 * What Discovery asks the fact writer for: a few places along a route (a state just crossed
 * into, a town, a landmark), how many facts each, and the facts already stored about them,
 * which must not be repeated.
 */
final class FactBrief
{
    /**
     * @param list<array{ref: string, kind: string, name: string, county?: ?string, state?: ?string, landmark_kind?: ?string, region_key: string}> $places
     * @param list<array{place_ref: string, fact: string}> $avoid
     */
    public function __construct(
        public readonly array $places,
        public readonly int $perPlace = 3,
        public readonly array $avoid = [],
    ) {
    }

    public function withAvoid(array $avoid): self
    {
        return new self($this->places, $this->perPlace, $avoid);
    }

    public function place(string $ref): ?array
    {
        foreach ($this->places as $place) {
            if ($place['ref'] === $ref) {
                return $place;
            }
        }

        return null;
    }

    /** The places as the writer sees them: no internal keys beyond the ref it must echo. */
    public function forPrompt(): array
    {
        return array_map(static fn (array $place): array => array_filter([
            'place_ref' => $place['ref'],
            'kind' => $place['kind'],
            'name' => $place['name'],
            'landmark_type' => $place['landmark_kind'] ?? null,
            'county' => $place['county'] ?? null,
            'state' => $place['state'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''), $this->places);
    }
}
