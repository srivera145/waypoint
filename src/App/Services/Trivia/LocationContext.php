<?php

namespace Keel\App\Services\Trivia;

/**
 * Where a Road Battle game is, in names only: the town, county and state, the landmarks near
 * it (during a drive: within 5 miles of the next 30 miles of route), and the next town ahead.
 * What questions are asked about and looked up by. Never holds coordinates.
 */
readonly class LocationContext
{
    public const DRIVE = 'drive';
    public const PLACE = 'place';

    /**
     * @param list<array{ref: string, name: string, kind: string, ahead_m: ?float}> $landmarks
     *   ahead_m: how far along the route (drive), or null (a standalone game's town)
     * @param ?array{name: string, ahead_m: float} $nextTown
     * @param list<string> $roads the road being driven, as the route names it
     */
    public function __construct(
        public string $source,
        public ?string $town,
        public ?string $county,
        public ?string $state,
        public array $landmarks = [],
        public ?array $nextTown = null,
        public array $roads = [],
    ) {
    }

    /** "utah:summit-county", or "utah" without a county; null without a state. */
    public function regionKey(): ?string
    {
        $state = $this->stateKey();

        if ($state === null) {
            return null;
        }

        return $this->county === null ? $state : $state . ':' . self::slug($this->county);
    }

    public function stateKey(): ?string
    {
        return $this->state === null ? null : self::slug($this->state);
    }

    /** The region keys a location question here may carry: county first, then state. */
    public function regions(): array
    {
        return array_values(array_unique(array_filter([$this->regionKey(), $this->stateKey()])));
    }

    /** @return list<string> */
    public function landmarkRefs(): array
    {
        return array_column($this->landmarks, 'ref');
    }

    /** @return list<string> the town here and the next one */
    public function towns(): array
    {
        return array_values(array_unique(array_filter([$this->town, $this->nextTown['name'] ?? null])));
    }

    /** False when nothing is known about where the game is: only general questions then. */
    public function known(): bool
    {
        return $this->state !== null || $this->landmarks !== [];
    }

    public function landmark(string $ref): ?array
    {
        foreach ($this->landmarks as $landmark) {
            if ($landmark['ref'] === $ref) {
                return $landmark;
            }
        }

        return null;
    }

    /** The landmark with this name (any case), or null. */
    public function landmarkNamed(string $name): ?array
    {
        $wanted = mb_strtolower(trim($name), 'UTF-8');

        foreach ($this->landmarks as $landmark) {
            if (mb_strtolower($landmark['name'], 'UTF-8') === $wanted) {
                return $landmark;
            }
        }

        return null;
    }

    /** What the question writer is told: names and kinds, never positions. */
    public function forPrompt(): array
    {
        return array_filter([
            'town' => $this->town,
            'county' => $this->county,
            'state' => $this->state,
            'road' => $this->roads[0] ?? null,
            'next_town' => $this->nextTown['name'] ?? null,
            'landmarks' => array_map(static fn (array $landmark): array => ['name' => $landmark['name'], 'kind' => $landmark['kind']], $this->landmarks),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'town' => $this->town,
            'county' => $this->county,
            'state' => $this->state,
            'landmarks' => $this->landmarks,
            'next_town' => $this->nextTown,
            'roads' => $this->roads,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            source: (string) ($data['source'] ?? self::PLACE),
            town: isset($data['town']) ? (string) $data['town'] : null,
            county: isset($data['county']) ? (string) $data['county'] : null,
            state: isset($data['state']) ? (string) $data['state'] : null,
            landmarks: array_values(array_filter((array) ($data['landmarks'] ?? []), 'is_array')),
            nextTown: is_array($data['next_town'] ?? null) ? $data['next_town'] : null,
            roads: array_values(array_map('strval', (array) ($data['roads'] ?? []))),
        );
    }

    public static function slug(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($text, 'UTF-8')), '-');
    }
}
