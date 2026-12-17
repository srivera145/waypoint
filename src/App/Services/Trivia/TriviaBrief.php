<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Models\TriviaQuestion;

/**
 * What one round needs from the question bank: a location or a general question, how hard,
 * for which age group, in which category (null: any), and where the game is. avoid holds short
 * versions of questions already in the bank for the region, for the question writer.
 */
readonly class TriviaBrief
{
    public const LOCATION = 'location';
    public const GENERAL = 'general';

    /** @param list<string> $avoid */
    public function __construct(
        public string $kind,
        public string $difficulty,
        public string $ageGroup,
        public ?string $category = null,
        public ?LocationContext $context = null,
        public array $avoid = [],
    ) {
    }

    public function withKind(string $kind): self
    {
        return new self($kind, $this->difficulty, $this->ageGroup, $this->category, $this->context, $this->avoid);
    }

    public function withoutCategory(): self
    {
        return new self($this->kind, $this->difficulty, $this->ageGroup, null, $this->context, $this->avoid);
    }

    /** @param list<string> $avoid */
    public function withAvoid(array $avoid): self
    {
        return new self($this->kind, $this->difficulty, $this->ageGroup, $this->category, $this->context, array_values($avoid));
    }

    public function isLocation(): bool
    {
        return $this->kind === self::LOCATION && $this->context !== null;
    }

    /** The region keys this brief's questions belong to: the county and state, or "general". */
    public function regions(): array
    {
        return $this->isLocation() ? $this->context->regions() : [TriviaQuestion::GENERAL_REGION];
    }

    /** What TriviaQuestion::candidates() matches on, at a reuse tier (location briefs). */
    public function criteria(string $tier = TriviaQuestion::NEARBY): array
    {
        $location = $this->isLocation();

        return [
            'difficulty' => $this->difficulty,
            'age_group' => $this->ageGroup,
            'category' => $this->category,
            'general' => !$location,
            'tier' => $tier,
            'regions' => $location ? $this->context->regions() : [],
            'landmarks' => $location ? $this->context->landmarkRefs() : [],
            'towns' => $location ? $this->context->towns() : [],
            'county' => $location && $this->context->county !== null ? $this->context->regionKey() : null,
            'state' => $location ? $this->context->stateKey() : null,
        ];
    }
}
