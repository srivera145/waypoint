<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Services\Discovery\FactBrief;

/**
 * Where Road Battle's questions (and Discovery's fun facts) come from, and who judges an answer
 * the matcher is unsure of.
 * ClaudeTriviaProvider is the real one; FakeTriviaProvider stands in for tests and for
 * development without an API key (TRIVIA_PROVIDER=fake).
 */
interface TriviaProvider
{
    /** The model id stored with each question it writes. */
    public function model(): string;

    /**
     * A batch of $count questions for $brief, as the raw text the writer returned: JSON
     * {"questions": [...]}. TriviaQuestionValidator decides what of it is usable.
     *
     * @throws \RuntimeException when the writer cannot be reached
     */
    public function generate(TriviaBrief $brief, int $count): string;

    /**
     * Whether $heard is an acceptable answer to $question. Null when no decision came within
     * $timeoutS seconds (or at all): the caller counts the answer wrong and allows a dispute.
     */
    public function judge(array $question, string $heard, float $timeoutS): ?bool;

    /**
     * Discovery's fun facts for the places in $brief, as the raw text the writer returned:
     * JSON {"facts": [...]}. FactValidator decides what of it is usable.
     *
     * @throws \RuntimeException when the writer cannot be reached
     */
    public function generateFacts(FactBrief $brief): string;
}
