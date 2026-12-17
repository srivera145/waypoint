<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Models\TriviaQuestion;

/**
 * Checks what a question writer returned before anything is stored. Structured outputs fix
 * the shape when the model honours them; this checks again, plus what a schema cannot:
 *   - malformed JSON, or an item missing a field or with the wrong type: dropped
 *   - confidence below 0.8: dropped
 *   - a question over 30 words (it is read aloud while driving): dropped
 *   - an answer over 5 words, a date range ("1861-1865"), or an opinion question: dropped
 *   - a landmark the context does not list: kept, but as a question about the county
 *   - time_sensitive with no expires_at after today: dropped
 *   - an accepted answer that is a word or phrase of the question (unless it is also the main
 *     answer): that accepted answer dropped and logged, the question kept
 * (Repeats of questions already stored are caught later, by TriviaService, with duplicates().)
 * The same question twice in a batch is kept once.
 */
class TriviaQuestionValidator
{
    public const ANCHORS = ['landmark', 'town', 'county', 'state', 'road', 'general'];

    public const MAX_QUESTION_WORDS = 30;
    public const MAX_ANSWER_WORDS = 5;
    public const MAX_FACT_WORDS = 45;

    private const OPINION = '/\b(best|worst|favou?rite|greatest|coolest|prettiest|most beautiful|nicest|should)\b/i';
    private const DATE_RANGE = '/\b\d{2,4}\s*(-|–|—|to|through|until)\s*\d{2,4}\b|\bbetween\b.*\band\b/i';

    /**
     * @return array{questions: list<array>, dropped: list<string>} rows ready for
     *   TriviaQuestion::create (without model), and why each dropped item was dropped
     */
    public static function batch(string $raw, TriviaBrief $brief): array
    {
        $decoded = json_decode(self::stripFences($raw), true);
        $items = is_array($decoded) ? ($decoded['questions'] ?? (array_is_list($decoded) ? $decoded : null)) : null;

        if (!is_array($items) || !array_is_list($items)) {
            return ['questions' => [], 'dropped' => ['malformed: not a JSON list of questions']];
        }

        $questions = [];
        $dropped = [];
        $seen = [];

        foreach ($items as $index => $item) {
            $result = self::item($item, $brief);

            if (is_string($result)) {
                $dropped[] = "#{$index}: {$result}";
                continue;
            }

            $hash = TriviaQuestion::hash($result['question'], $result['answer']);

            if (isset($seen[$hash])) {
                $dropped[] = "#{$index}: duplicate";
                continue;
            }

            $seen[$hash] = true;
            $questions[] = $result;
        }

        return ['questions' => $questions, 'dropped' => $dropped];
    }

    /** A row for TriviaQuestion::create, or why the item is not usable. */
    public static function item(mixed $item, TriviaBrief $brief): array|string
    {
        if (!is_array($item)) {
            return 'malformed: not an object';
        }

        foreach (['question', 'answer', 'fact', 'category', 'difficulty'] as $field) {
            if (!is_string($item[$field] ?? null) || trim($item[$field]) === '') {
                return "malformed: {$field} missing";
            }
        }

        if (!is_array($item['accepted_answers'] ?? null) || !array_is_list($item['accepted_answers'])) {
            return 'malformed: accepted_answers missing';
        }

        if (!is_int($item['confidence'] ?? null) && !is_float($item['confidence'] ?? null)) {
            return 'malformed: confidence missing';
        }

        $anchor = $item['anchor'] ?? null;

        if (!is_array($anchor) || !in_array($anchor['type'] ?? null, self::ANCHORS, true) || !is_string($anchor['name'] ?? null)) {
            return 'malformed: anchor missing';
        }

        $question = self::clean($item['question']);
        $answer = self::clean($item['answer']);
        $fact = self::clean($item['fact']);
        $confidence = (float) $item['confidence'];

        if (!in_array($item['category'], TriviaQuestion::CATEGORIES, true) || !in_array($item['difficulty'], TriviaQuestion::DIFFICULTIES, true)) {
            return 'malformed: unknown category or difficulty';
        }

        if ($confidence < 0 || $confidence > 1) {
            return 'malformed: confidence out of range';
        }

        if ($confidence < TriviaQuestion::MIN_CONFIDENCE) {
            return 'low confidence';
        }

        if (self::words($question) > self::MAX_QUESTION_WORDS) {
            return 'question too long';
        }

        if (!str_ends_with($question, '?')) {
            return 'not a question';
        }

        if (self::words($answer) > self::MAX_ANSWER_WORDS || mb_strlen($answer) > 60) {
            return 'answer too long';
        }

        if (preg_match(self::DATE_RANGE, $answer) || preg_match(self::OPINION, $question)) {
            return 'date range or opinion';
        }

        if (self::words($fact) > self::MAX_FACT_WORDS || mb_strlen($fact) > 400) {
            return 'fact too long';
        }

        // Anything that can go out of date needs a date it stops being asked.
        $timeSensitive = ($item['time_sensitive'] ?? false) === true;
        $expiresAt = self::futureDate($item['expires_at'] ?? null);

        if ($timeSensitive && $expiresAt === null) {
            return 'time-sensitive with no future expires_at';
        }

        $accepted = [];

        foreach ($item['accepted_answers'] as $alternative) {
            if (is_string($alternative) && trim($alternative) !== '' && mb_strlen($alternative) <= 60 && count($accepted) < 10) {
                $accepted[] = self::clean($alternative);
            }
        }

        // An accepted answer the question already says would be a giveaway ("Gelatin" for a
        // question about a "wobbly gelatin dessert"): dropped, and logged.
        $giveaways = self::acceptedInQuestion($question, $answer, $accepted);

        foreach ($giveaways as $giveaway) {
            error_log(sprintf('[Waypoint] Road Battle: dropped accepted answer "%s" (it is in the question): %s', $giveaway, $question));
        }

        $accepted = array_values(array_diff($accepted, $giveaways));

        return [
            ...self::placement((string) $anchor['type'], self::clean($anchor['name']), $brief),
            'category' => $item['category'],
            'difficulty' => $item['difficulty'],
            'age_group' => $brief->ageGroup,
            'question' => $question,
            'answer' => $answer,
            'accepted_answers' => array_values(array_unique($accepted)),
            'fact' => $fact,
            'confidence' => round($confidence, 2),
            'time_sensitive' => $timeSensitive,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Where a question belongs: region_key, anchor_type, anchor_ref. A question anchored to a
     * place in a general batch, or with no context to place it, becomes general.
     *
     * @return array{region_key: string, anchor_type: string, anchor_ref: ?string}
     */
    public static function placement(string $type, string $name, TriviaBrief $brief): array
    {
        $context = $brief->context;
        $general = ['region_key' => TriviaQuestion::GENERAL_REGION, 'anchor_type' => 'general', 'anchor_ref' => null];

        if ($type === 'general' || $brief->kind === TriviaBrief::GENERAL || $context === null || $context->stateKey() === null) {
            return $general;
        }

        $county = $context->regionKey() ?? $context->stateKey();

        return match ($type) {
            'landmark' => ($landmark = $context->landmarkNamed($name)) !== null
                ? ['region_key' => $county, 'anchor_type' => 'landmark', 'anchor_ref' => $landmark['ref']]
                : ['region_key' => $county, 'anchor_type' => 'place', 'anchor_ref' => $context->county ?? $context->state],
            'town' => ['region_key' => $county, 'anchor_type' => 'town', 'anchor_ref' => mb_substr($name !== '' ? $name : (string) $context->town, 0, 200)],
            'county' => ['region_key' => $county, 'anchor_type' => 'place', 'anchor_ref' => $context->county ?? $context->state],
            'road' => ['region_key' => $context->stateKey(), 'anchor_type' => 'route', 'anchor_ref' => mb_substr($name, 0, 200)],
            default => ['region_key' => $context->stateKey(), 'anchor_type' => 'place', 'anchor_ref' => $context->state],
        };
    }

    /**
     * The accepted answers that are a word or phrase of the question itself, once both are
     * normalized like answers are (AnswerMatcher::tokens: case, punctuation, articles, numbers).
     * One that is also the main answer stays: the question naming its own answer is a
     * different problem, not the accepted list's.
     *
     * @param list<string> $accepted
     * @return list<string> the ones to drop, as given
     */
    public static function acceptedInQuestion(string $question, string $answer, array $accepted): array
    {
        $questionWords = AnswerMatcher::tokens($question);
        $answerWords = AnswerMatcher::tokens($answer);
        $dropped = [];

        foreach ($accepted as $alternative) {
            $words = AnswerMatcher::tokens($alternative);

            if ($words === [] || $words === $answerWords) {
                continue;
            }

            for ($i = 0; $i + count($words) <= count($questionWords); $i++) {
                if (array_slice($questionWords, $i, count($words)) === $words) {
                    $dropped[] = $alternative;
                    break;
                }
            }
        }

        return $dropped;
    }

    /** "2027-01-01", when it is a real date after today (UTC); otherwise null. */
    public static function futureDate(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        if ($date === false || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $date > new \DateTimeImmutable('today', new \DateTimeZone('UTC')) ? $value : null;
    }

    /** Words that say nothing about a question's topic, left out when comparing wording. */
    private const STOPWORDS = [
        'a', 'an', 'the', 'of', 'in', 'on', 'at', 'to', 'for', 'by', 'with', 'from', 'and', 'or',
        'is', 'was', 'are', 'were', 'be', 'been', 'has', 'have', 'had', 'it', 'its', 'this', 'that',
        'which', 'what', 'who', 'whom', 'whose', 'where', 'when', 'how', 'why', 'do', 'does', 'did',
        'every', 'each', 'as', 'into', 'than', 'more', 'most', 'one', 'name', 'called', 'known',
    ];

    /**
     * How much two questions' wording overlaps, 0 to 1: the share of the shorter one's topic
     * words (lowercase, punctuation and filler words gone) that the other one also has.
     */
    public static function wordOverlap(string $a, string $b): float
    {
        $words = static fn (string $text): array => array_values(array_unique(array_diff(AnswerMatcher::tokens($text), self::STOPWORDS)));
        $first = $words($a);
        $second = $words($b);

        if ($first === [] || $second === []) {
            return 0.0;
        }

        return count(array_intersect($first, $second)) / min(count($first), count($second));
    }

    /** A new question repeats a stored one: the same answer, and wording that overlaps by 60% or more. */
    public const DUPLICATE_OVERLAP = 0.6;

    public static function duplicates(array $new, array $existing): bool
    {
        return AnswerMatcher::match($existing['answer'], $existing['accepted_answers'], $new['answer'])['verdict'] === AnswerMatcher::CORRECT
            && self::wordOverlap($new['question'], $existing['question']) >= self::DUPLICATE_OVERLAP;
    }

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** A model that wraps its JSON in a ```json fence anyway. */
    private static function stripFences(string $raw): string
    {
        $raw = trim($raw);

        return preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $raw, $match) ? $match[1] : $raw;
    }
}
