<?php

namespace Keel\App\Services\Discovery;

use Keel\App\Models\PlaceFact;
use Keel\App\Services\Trivia\TriviaQuestionValidator;

/**
 * Checks what the fact writer returned before anything is stored, as TriviaQuestionValidator
 * does for questions:
 *   - malformed JSON, or an item missing a field or with the wrong type: dropped
 *   - a place_ref that wasn't asked for: dropped
 *   - confidence below 0.8: dropped
 *   - over 40 words (it is read aloud while driving), a question, parentheses, a URL, or
 *     opening with "fun fact" / "did you know" (the app says its own words first): dropped
 *   - time_sensitive with no expires_at after today: dropped
 *   - the same fact twice, or one worded like a stored fact about the same place (60% word
 *     overlap, as for trivia): dropped
 */
class FactValidator
{
    /** Word overlap at which two facts about one place say the same thing. */
    public const SAME_FACT_OVERLAP = 0.6;

    private const OPINION = '/\b(best|worst|favou?rite|greatest|coolest|prettiest|most beautiful|nicest|must[- ]see)\b/i';

    /**
     * @param list<array{place_ref: string, fact: string}> $stored active facts about these places
     * @return array{facts: list<array>, dropped: list<string>} rows for PlaceFact::create (without model)
     */
    public static function batch(string $raw, FactBrief $brief, array $stored = []): array
    {
        $raw = trim($raw);
        $raw = preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $raw, $match) ? $match[1] : $raw;
        $decoded = json_decode($raw, true);
        $items = is_array($decoded) ? ($decoded['facts'] ?? null) : null;

        if (!is_array($items) || !array_is_list($items)) {
            return ['facts' => [], 'dropped' => ['malformed: not a JSON list of facts']];
        }

        $facts = [];
        $dropped = [];
        $seen = $stored;

        foreach ($items as $index => $item) {
            $result = self::item($item, $brief);

            if (is_string($result)) {
                $dropped[] = "#{$index}: {$result}";
                continue;
            }

            foreach ($seen as $other) {
                if ($other['place_ref'] === $result['place_ref'] && TriviaQuestionValidator::wordOverlap($other['fact'], $result['fact']) >= self::SAME_FACT_OVERLAP) {
                    $dropped[] = "#{$index}: repeats a known fact";
                    continue 2;
                }
            }

            $seen[] = $result;
            $facts[] = $result;
        }

        return ['facts' => $facts, 'dropped' => $dropped];
    }

    /** A row for PlaceFact::create, or why the item is not usable. */
    public static function item(mixed $item, FactBrief $brief): array|string
    {
        if (!is_array($item)) {
            return 'malformed: not an object';
        }

        foreach (['place_ref', 'fact', 'category'] as $field) {
            if (!is_string($item[$field] ?? null) || trim($item[$field]) === '') {
                return "malformed: {$field} missing";
            }
        }

        if (!is_int($item['confidence'] ?? null) && !is_float($item['confidence'] ?? null)) {
            return 'malformed: confidence missing';
        }

        if (!is_bool($item['time_sensitive'] ?? null)) {
            return 'malformed: time_sensitive missing';
        }

        $place = $brief->place(trim($item['place_ref']));

        if ($place === null) {
            return 'not a place that was asked for';
        }

        if (!in_array($item['category'], PlaceFact::CATEGORIES, true)) {
            return 'malformed: unknown category';
        }

        $confidence = (float) $item['confidence'];

        if ($confidence < 0 || $confidence > 1) {
            return 'malformed: confidence out of range';
        }

        if ($confidence < PlaceFact::MIN_CONFIDENCE) {
            return 'low confidence';
        }

        $fact = trim((string) preg_replace('/\s+/u', ' ', $item['fact']));

        if (TriviaQuestionValidator::words($fact) > PlaceFact::MAX_WORDS) {
            return 'too long';
        }

        if (str_contains($fact, '?')) {
            return 'a question';
        }

        if (preg_match('/[()\[\]{}<>]|https?:|www\./i', $fact)) {
            return 'brackets or a link';
        }

        if (preg_match('/^(fun fact|did you know|here\'s a fact)/i', $fact)) {
            return 'opens with its own framing';
        }

        if (preg_match(self::OPINION, $fact)) {
            return 'an opinion';
        }

        $expires = null;

        if ($item['time_sensitive']) {
            $expires = TriviaQuestionValidator::futureDate($item['expires_at'] ?? null);

            if ($expires === null) {
                return 'time-sensitive with no future expiry';
            }
        }

        if (!preg_match('/[.!]$/', $fact)) {
            $fact .= '.';
        }

        return [
            'place_ref' => $place['ref'],
            'region_key' => $place['region_key'],
            'place_name' => $place['name'],
            'category' => $item['category'],
            'fact' => $fact,
            'confidence' => round($confidence, 2),
            'time_sensitive' => $item['time_sensitive'],
            'expires_at' => $expires,
        ];
    }
}
