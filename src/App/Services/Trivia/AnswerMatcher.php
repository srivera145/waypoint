<?php

namespace Keel\App\Services\Trivia;

/**
 * Whether what a player said matches a question's answer. public_html/js/rb-match.js is the
 * same algorithm, line for line, so the browser's instant feedback agrees with the server's
 * decision; tests/fixtures/answer-matcher.json holds the cases both suites check.
 *
 * Verdicts:
 *   correct    certain: the same words once normalized, a number said either way, a surname,
 *              the answer said inside a few other words, or a near miss within the
 *              edit-distance threshold for the answer's length
 *   uncertain  close but not certain: a judge (TriviaProvider::judge) decides
 *   wrong      anything else
 *
 * Normalizing: lowercase, accents dropped, punctuation dropped, "the"/"a"/"an" dropped,
 * number words read as numbers ("sixteen" = "16", "nineteen eighty four" = "1984"), and
 * words like "lake", "mount" and "national park" optional ("superior" = "Lake Superior").
 */
class AnswerMatcher
{
    public const CORRECT = 'correct';
    public const UNCERTAIN = 'uncertain';
    public const WRONG = 'wrong';

    private const ARTICLES = ['the', 'a', 'an'];

    /** Said before an answer without being part of it: dropped from the front only. */
    private const FILLER = ['um', 'uh', 'er', 'erm', 'hmm', 'oh', 'maybe', 'i', 'think', 'it', 'is', 'guess', 'answer', 'my', 'say', 'like', 'okay', 'ok', 'so', 'well', 'was', 'were', 'its'];

    /** Said around an answer to stand by it ("Silver, yes"): no more than filler. */
    private const AFFIRM = ['yes', 'yeah', 'yep', 'sure', 'definitely', 'probably'];

    /** Words a player may leave off a place name. */
    private const GENERIC = [
        'lake', 'lakes', 'mount', 'mt', 'mountain', 'mountains', 'river', 'reservoir', 'canyon',
        'peak', 'national', 'park', 'monument', 'state', 'county', 'city', 'island', 'bay',
        'valley', 'desert', 'forest', 'falls', 'arch', 'of', 'and',
    ];

    /** First words of names whose last word alone is not the name ("York" is not New York). */
    private const PREFIXES = [
        'new', 'san', 'santa', 'los', 'las', 'el', 'la', 'st', 'fort', 'port', 'north', 'south',
        'east', 'west', 'great', 'salt', 'little', 'big', 'upper', 'lower', 'old', 'mount', 'lake',
    ];

    private const ONES = [
        'zero' => 0, 'oh' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
        'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
    ];
    private const TEENS = [
        'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14,
        'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19,
    ];
    private const TENS = [
        'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60,
        'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];
    private const SCALES = ['hundred' => 100, 'thousand' => 1000, 'million' => 1000000, 'billion' => 1000000000];
    private const ORDINALS = [
        'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6,
        'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10, 'eleventh' => 11, 'twelfth' => 12,
        'thirteenth' => 13, 'fourteenth' => 14, 'fifteenth' => 15, 'sixteenth' => 16,
        'seventeenth' => 17, 'eighteenth' => 18, 'nineteenth' => 19, 'twentieth' => 20,
        'thirtieth' => 30, 'fortieth' => 40, 'fiftieth' => 50,
    ];

    /**
     * @param list<string> $accepted
     * @return array{verdict: string, matched: ?string, distance: ?int}
     */
    public static function match(string $answer, array $accepted, string $heard): array
    {
        $said = self::dropFiller(self::tokens($heard));

        if ($said === []) {
            return ['verdict' => self::WRONG, 'matched' => null, 'distance' => null];
        }

        $best = ['verdict' => self::WRONG, 'matched' => null, 'distance' => null];
        $rank = [self::WRONG => 0, self::UNCERTAIN => 1, self::CORRECT => 2];

        foreach (array_merge([$answer], $accepted) as $candidate) {
            $tokens = self::tokens((string) $candidate);

            if ($tokens === []) {
                continue;
            }

            [$verdict, $distance] = self::compare($tokens, $said);

            if ($rank[$verdict] > $rank[$best['verdict']]
                || ($verdict === $best['verdict'] && $distance !== null && ($best['distance'] === null || $distance < $best['distance']))) {
                $best = ['verdict' => $verdict, 'matched' => (string) $candidate, 'distance' => $distance];
            }

            if ($verdict === self::CORRECT) {
                break;
            }
        }

        return $best;
    }

    /** Lowercase words, with accents, punctuation and articles gone and numbers as digits. */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');

        if (class_exists(\Normalizer::class)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D));
        }

        $text = str_replace('&', ' and ', $text);
        // 1,000 is one number; o'brien is one word.
        $text = (string) preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $text);
        $text = (string) preg_replace("/['\u{2019}]/u", '', $text);
        $text = (string) preg_replace('/(\d+)(st|nd|rd|th)\b/', '$1', $text);
        $text = (string) preg_replace('/[^a-z0-9]+/', ' ', $text);
        $words = array_values(array_filter(explode(' ', $text), static fn (string $word): bool => $word !== '' && !in_array($word, self::ARTICLES, true)));

        return self::numbers($words);
    }

    /**
     * Runs of number words as digits. "twenty four" = 24, "two thousand twenty four" = 2024,
     * "nineteen eighty four" and "eighteen oh five" = years, "sixteenth" = 16.
     *
     * @param list<string> $words
     * @return list<string>
     */
    public static function numbers(array $words): array
    {
        $out = [];
        $count = count($words);

        for ($i = 0; $i < $count; $i++) {
            if (!self::isNumberWord($words[$i]) || $words[$i] === 'oh') {
                $out[] = $words[$i];
                continue;
            }

            $run = [];

            while ($i < $count && (self::isNumberWord($words[$i]) || ($words[$i] === 'and' && $run !== [] && $i + 1 < $count && self::isNumberWord($words[$i + 1])))) {
                if ($words[$i] !== 'and') {
                    $run[] = $words[$i];
                }

                $i++;
            }

            $i--;
            $out = array_merge($out, self::runValue($run));
        }

        return $out;
    }

    /** @return array{0: string, 1: ?int} the verdict and the edit distance it rests on */
    private static function compare(array $answer, array $said): array
    {
        $answerCore = self::core($answer);
        $saidCore = self::core($said);

        if ($answer === $said) {
            return [self::CORRECT, 0];
        }

        // The same once "lake", "city" and the like are dropped. But a place word the answer
        // doesn't have makes it another place: "Salt Lake County" is not Salt Lake City.
        if ($answerCore === $saidCore) {
            return [array_diff(self::generic($said), $answer) === [] ? self::CORRECT : self::UNCERTAIN, 0];
        }

        // Numbers are right or wrong, never close: "Apollo 12" is not Apollo 11, and "1983" is
        // not 1984. A number said among other words counts when it is the only number said.
        if (self::numerals($answer) !== [] || self::numerals($said) !== []) {
            if (self::numerals($answer) !== self::numerals($said)) {
                return [self::WRONG, null];
            }

            if (self::allNumeric($answerCore)) {
                return [self::CORRECT, 0];
            }
        }

        // A surname: "Lincoln" for Abraham Lincoln (but never "York" for New York).
        if (count($answer) >= 2 && count($said) === 1 && !in_array($answer[0], self::PREFIXES, true)
            && strlen($said[0]) >= 4 && $said[0] === $answer[count($answer) - 1]) {
            return [self::CORRECT, 0];
        }

        // Said inside other words: "Lake Superior, I think" is right; "salt lick" (for Salt
        // Lake City) or "Uinta Wasatch" (two answers) is for the judge. Only filler around the
        // answer keeps it certain.
        $at = self::indexOf($saidCore, $answerCore);

        if ($at !== null) {
            $extra = array_merge(array_slice($saidCore, 0, $at), array_slice($saidCore, $at + count($answerCore)));
            $onlyFiller = array_diff($extra, self::FILLER, self::AFFIRM) === [];

            return [$onlyFiller ? self::CORRECT : self::UNCERTAIN, 0];
        }

        $target = implode(' ', $answerCore);
        $distance = min(levenshtein($target, implode(' ', $saidCore)), levenshtein(implode(' ', $answer), implode(' ', $said)));
        $threshold = self::threshold(strlen($target));

        if ($distance <= $threshold) {
            return [self::CORRECT, $distance];
        }

        // Part of the name ("Brigham" for Brigham Young, "York" for New York): a judge decides.
        if (array_diff($saidCore, $answerCore) === []) {
            return [self::UNCERTAIN, $distance];
        }

        // The same last word of a longer name ("Abe Lincoln" for Abraham Lincoln).
        if (count($answerCore) >= 2 && count($saidCore) >= 2 && end($saidCore) === end($answerCore)) {
            return [self::UNCERTAIN, $distance];
        }

        // A little past the threshold: one more edit, or two for a long answer.
        if (strlen($target) > 3 && $distance <= $threshold + max(1, intdiv(strlen($target), 8))) {
            return [self::UNCERTAIN, $distance];
        }

        return [self::WRONG, $distance];
    }

    /** Edits allowed for an answer this many letters long: none up to 3, then about one in four. */
    public static function threshold(int $length): int
    {
        return match (true) {
            $length <= 3 => 0,
            $length <= 5 => 1,
            $length <= 8 => 2,
            default => max(3, intdiv($length, 4)),
        };
    }

    /** The place words ("lake", "city") among the words. */
    private static function generic(array $tokens): array
    {
        return array_values(array_filter($tokens, static fn (string $word): bool => in_array($word, self::GENERIC, true)));
    }

    private static function core(array $tokens): array
    {
        $core = array_values(array_filter($tokens, static fn (string $word): bool => !in_array($word, self::GENERIC, true)));

        return $core === [] ? $tokens : $core;
    }

    private static function dropFiller(array $tokens): array
    {
        // "i 80" is the interstate, not "I" followed by an answer.
        while (count($tokens) > 1 && in_array($tokens[0], self::FILLER, true) && !ctype_digit($tokens[1])) {
            array_shift($tokens);
        }

        return $tokens;
    }

    /** The numbers among the words, in order. */
    private static function numerals(array $tokens): array
    {
        return array_values(array_filter($tokens, 'ctype_digit'));
    }

    private static function indexOf(array $haystack, array $needle): ?int
    {
        $n = count($needle);

        for ($i = 0; $i + $n <= count($haystack); $i++) {
            if (array_slice($haystack, $i, $n) === $needle) {
                return $i;
            }
        }

        return null;
    }

    private static function allNumeric(array $tokens): bool
    {
        return $tokens !== [] && array_filter($tokens, static fn (string $word): bool => !ctype_digit($word)) === [];
    }

    private static function isNumberWord(string $word): bool
    {
        return isset(self::ONES[$word]) || isset(self::TEENS[$word]) || isset(self::TENS[$word]) || isset(self::SCALES[$word]) || isset(self::ORDINALS[$word]);
    }

    /** @return list<string> */
    private static function runValue(array $run): array
    {
        $hasScale = array_filter($run, static fn (string $word): bool => isset(self::SCALES[$word])) !== [];

        if (!$hasScale) {
            // Groups of up to two digits: "twenty four", "nineteen", "oh five".
            $groups = [];
            $i = 0;

            while ($i < count($run)) {
                $word = $run[$i];

                if (isset(self::ORDINALS[$word])) {
                    $groups[] = self::ORDINALS[$word];
                    $i++;
                } elseif (isset(self::TENS[$word])) {
                    $value = self::TENS[$word];
                    $next = $run[$i + 1] ?? null;

                    if ($next !== null && isset(self::ONES[$next]) && $next !== 'zero' && $next !== 'oh') {
                        $value += self::ONES[$next];
                        $i++;
                    } elseif ($next !== null && isset(self::ORDINALS[$next]) && self::ORDINALS[$next] < 10) {
                        $value += self::ORDINALS[$next];
                        $i++;
                    }

                    $groups[] = $value;
                    $i++;
                } elseif (isset(self::TEENS[$word])) {
                    $groups[] = self::TEENS[$word];
                    $i++;
                } elseif ($word === 'oh' && isset($run[$i + 1], self::ONES[$run[$i + 1]])) {
                    $groups[] = self::ONES[$run[$i + 1]];
                    $i += 2;
                } else {
                    $groups[] = self::ONES[$word] ?? 0;
                    $i++;
                }
            }

            // A year: "nineteen eighty four", "twenty twenty four", "eighteen oh five".
            if (count($groups) === 2 && $groups[0] >= 10 && $groups[0] <= 99) {
                return [(string) ($groups[0] * 100 + $groups[1])];
            }

            return array_map('strval', $groups);
        }

        $total = 0;
        $current = 0;

        foreach ($run as $word) {
            if (isset(self::SCALES[$word])) {
                $scale = self::SCALES[$word];

                if ($scale === 100) {
                    $current = max(1, $current) * 100;
                } else {
                    $total += max(1, $current) * $scale;
                    $current = 0;
                }
            } else {
                $current += self::ONES[$word] ?? self::TEENS[$word] ?? self::TENS[$word] ?? self::ORDINALS[$word] ?? 0;
            }
        }

        return [(string) ($total + $current)];
    }
}
