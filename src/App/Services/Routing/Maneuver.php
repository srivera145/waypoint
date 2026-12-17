<?php

namespace Keel\App\Services\Routing;

/**
 * One instruction along a route, in provider-neutral terms. A provider maps its own maneuver
 * data into this; navigation reads only this.
 *
 * Distances are metres and times seconds, whatever units the provider worded its text in.
 * Shape indexes point into the route's decoded polyline: the maneuver happens at
 * beginShapeIndex and its stretch of road runs to endShapeIndex.
 *
 * The verbal strings are for speech and already carry the user's units ("Continue for 5
 * miles."): $verbalAlert is said well ahead, $verbalPre just before, $verbalPost just after.
 */
readonly class Maneuver
{
    /** Every type a maneuver can have. The driving view draws an arrow for each. */
    public const TYPES = [
        'start', 'start_right', 'start_left',
        'destination', 'destination_right', 'destination_left',
        'becomes', 'continue',
        'slight_right', 'right', 'sharp_right', 'uturn_right',
        'uturn_left', 'sharp_left', 'left', 'slight_left',
        'ramp_straight', 'ramp_right', 'ramp_left',
        'exit_right', 'exit_left',
        'stay_straight', 'stay_right', 'stay_left',
        'merge', 'merge_right', 'merge_left',
        'roundabout_enter', 'roundabout_exit',
        'ferry_enter', 'ferry_exit',
        'other',
    ];

    /**
     * @param list<string> $streetNames the road the maneuver puts you on
     */
    public function __construct(
        public string $type,
        public string $instruction,
        public ?string $verbalAlert,
        public ?string $verbalPre,
        public ?string $verbalPost,
        public array $streetNames,
        public float $lengthM,
        public float $timeS,
        public int $beginShapeIndex,
        public int $endShapeIndex,
        public ?int $roundaboutExitCount = null,
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unknown maneuver type: ' . $type);
        }
    }

    /** The JSON shape sent to the browser and kept in the route cache and saved routes. */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'instruction' => $this->instruction,
            'verbal_alert' => $this->verbalAlert,
            'verbal_pre' => $this->verbalPre,
            'verbal_post' => $this->verbalPost,
            'street_names' => $this->streetNames,
            'length_m' => $this->lengthM,
            'time_s' => $this->timeS,
            'begin_shape_index' => $this->beginShapeIndex,
            'end_shape_index' => $this->endShapeIndex,
            'roundabout_exit_count' => $this->roundaboutExitCount,
        ];
    }

    public static function fromArray(array $data): self
    {
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $type = (string) ($data['type'] ?? 'other');

        return new self(
            type: in_array($type, self::TYPES, true) ? $type : 'other',
            instruction: (string) ($data['instruction'] ?? ''),
            verbalAlert: $text($data['verbal_alert'] ?? null),
            verbalPre: $text($data['verbal_pre'] ?? null),
            verbalPost: $text($data['verbal_post'] ?? null),
            streetNames: array_values(array_map('strval', (array) ($data['street_names'] ?? []))),
            lengthM: (float) ($data['length_m'] ?? 0),
            timeS: (float) ($data['time_s'] ?? 0),
            beginShapeIndex: (int) ($data['begin_shape_index'] ?? 0),
            endShapeIndex: (int) ($data['end_shape_index'] ?? 0),
            roundaboutExitCount: isset($data['roundabout_exit_count']) ? (int) $data['roundabout_exit_count'] : null,
        );
    }
}
