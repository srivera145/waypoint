<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Models\PlaceFact;
use Keel\App\Models\TriviaQuestion;
use Keel\App\Services\Discovery\FactBrief;
use Keel\App\Services\AiService;
use Keel\Core\Env;

/**
 * Questions written, and uncertain answers judged, by Claude through Keel's AiService. The key
 * stays on the server: the browser never talks to the API.
 *
 * Writing and judging are configured apart, because they want different models: writing needs
 * the facts right (TRIVIA_GENERATION_MODEL, default claude-opus-5-5), judging needs to be fast
 * (TRIVIA_JUDGE_MODEL, default claude-haiku-5-5).
 *   writing  TRIVIA_GENERATION_MODEL, _EFFORT (medium), _MAX_TOKENS (8000), _TIMEOUT_S (60),
 *            _FALLBACKS (true). The older TRIVIA_MODEL, TRIVIA_EFFORT, TRIVIA_MAX_TOKENS and
 *            TRIVIA_FALLBACKS still apply when the new names aren't set.
 *   judging  TRIVIA_JUDGE_MODEL, _EFFORT (low), _MAX_TOKENS (1024), _TIMEOUT_S (4, read by
 *            TriviaService), _FALLBACKS (false)
 * Server-side refusal fallbacks are never sent to a Haiku model: it has none, and Anthropic's
 * docs say not to send the parameter to it (a list of fallback models is a 400).
 *
 * Every call is logged, one line each, to TRIVIA_CALL_LOG (default storage/logs/
 * trivia-calls.log; empty turns it off): when, which call, the model asked for and the one that
 * answered, how long it took, the tokens and the outcome. Never the prompt, the answer or a key.
 */
class ClaudeTriviaProvider implements TriviaProvider
{
    public const NAME = 'claude';
    public const DEFAULT_MODEL = 'claude-opus-5-5';
    public const DEFAULT_JUDGE_MODEL = 'claude-haiku-5-5';
    public const DEFAULT_CALL_LOG = 'storage/logs/trivia-calls.log';

    private AiService $ai;
    private ?string $callLog;

    /** @param ?string $callLog where calls are logged; null reads TRIVIA_CALL_LOG, '' turns it off */
    public function __construct(?AiService $ai = null, ?string $callLog = null)
    {
        $this->ai = $ai ?? new AiService();
        $this->callLog = $callLog ?? self::configuredCallLog();
    }

    /** The model that writes questions: stored with each question it writes. */
    public function model(): string
    {
        return self::env(['TRIVIA_GENERATION_MODEL', 'TRIVIA_MODEL'], self::DEFAULT_MODEL);
    }

    public function judgeModel(): string
    {
        return self::env(['TRIVIA_JUDGE_MODEL'], self::DEFAULT_JUDGE_MODEL);
    }

    public function generate(TriviaBrief $brief, int $count): string
    {
        $model = $this->model();
        $options = [
            'model' => $model,
            'system' => self::SYSTEM,
            'effort' => self::env(['TRIVIA_GENERATION_EFFORT', 'TRIVIA_EFFORT'], 'medium'),
            'maxTokens' => max(1024, (int) self::env(['TRIVIA_GENERATION_MAX_TOKENS', 'TRIVIA_MAX_TOKENS'], '8000')),
            'timeout' => max(5.0, (float) self::env(['TRIVIA_GENERATION_TIMEOUT_S'], '60')),
            'fallbacks' => self::fallbacks($model, ['TRIVIA_GENERATION_FALLBACKS', 'TRIVIA_FALLBACKS'], true),
        ];

        return $this->call('generate', $model, fn (): string => $this->ai->completeStructured(self::prompt($brief, $count), self::schema(), $options));
    }

    /** Discovery's facts: the same writer (model, effort, fallbacks) as the questions. */
    public function generateFacts(FactBrief $brief): string
    {
        $model = $this->model();
        $options = [
            'model' => $model,
            'system' => self::FACT_SYSTEM,
            'effort' => self::env(['TRIVIA_GENERATION_EFFORT', 'TRIVIA_EFFORT'], 'medium'),
            'maxTokens' => max(1024, (int) self::env(['TRIVIA_GENERATION_MAX_TOKENS', 'TRIVIA_MAX_TOKENS'], '8000')),
            'timeout' => max(5.0, (float) self::env(['TRIVIA_GENERATION_TIMEOUT_S'], '60')),
            'fallbacks' => self::fallbacks($model, ['TRIVIA_GENERATION_FALLBACKS', 'TRIVIA_FALLBACKS'], true),
        ];

        return $this->call('facts', $model, fn (): string => $this->ai->completeStructured(self::factPrompt($brief), self::factSchema(), $options));
    }

    private const FACT_SYSTEM = <<<'TEXT'
        You write fun facts that a navigation app reads aloud to people in a car as they cross
        into a state, enter a town, or pass a landmark. The voice says "Welcome to Texas." or
        "Now entering El Paso." first, then your fact, so it is heard while driving.

        Rules for every fact:
        - At most 40 words: one or two short sentences of plain spoken English. No parentheses,
          abbreviations, lists, symbols or URLs a voice would stumble over.
        - About the place you are given, specifically: something a passing traveller would
          enjoy hearing. Not a generic fact that would be true of many places.
        - True. Only facts you are confident of. confidence is how sure you are, from 0 to 1,
          that the fact is true and current. Be honest: below 0.8 when you are not sure, and
          then prefer a different, safer fact.
        - Never a question, never "fun fact" or "did you know" (the app adds its own words),
          never an opinion ("the best", "the prettiest").
        - category: history, geography, science, food, sports, pop_culture or nature. Vary them.
        - place_ref is exactly the place_ref you were given for that place.

        Facts that can go out of date:
        - Set time_sensitive to true when the fact depends on current events, who holds an
          office or title, records, rankings, "largest" or "newest" claims, populations,
          upcoming plans, or anything else likely to change, and give it an expires_at
          (YYYY-MM-DD): the first day it may no longer be true. Be cautious: when unsure,
          choose an earlier date. Prefer timeless facts.
        - A fact that will stay true: time_sensitive false, expires_at null.
        TEXT;

    public static function factPrompt(FactBrief $brief, ?string $today = null): string
    {
        $lines = [
            sprintf(
                'Write %d facts for every one of these places (%d of them, %d facts in all), each fact about its own place only. Leave out a place only if you know nothing true about it.',
                $brief->perPlace,
                count($brief->places),
                $brief->perPlace * count($brief->places),
            ),
            'Today is ' . ($today ?? gmdate('Y-m-d')) . '.',
            json_encode($brief->forPrompt(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];

        if ($brief->avoid !== []) {
            $lines[] = 'These facts are already known. Do not repeat them or say the same thing another way:';

            foreach ($brief->avoid as $known) {
                $lines[] = '- ' . $known['place_ref'] . ': ' . $known['fact'];
            }
        }

        return implode("\n", $lines);
    }

    public static function factSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'facts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'place_ref' => ['type' => 'string'],
                            'fact' => ['type' => 'string'],
                            'category' => ['type' => 'string', 'enum' => PlaceFact::CATEGORIES],
                            'confidence' => ['type' => 'number'],
                            'time_sensitive' => ['type' => 'boolean'],
                            'expires_at' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'null']]],
                        ],
                        'required' => ['place_ref', 'fact', 'category', 'confidence', 'time_sensitive', 'expires_at'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['facts'],
            'additionalProperties' => false,
        ];
    }

    public function judge(array $question, string $heard, float $timeoutS): ?bool
    {
        $prompt = "Trivia question: {$question['question']}\n"
            . "Correct answer: {$question['answer']}\n"
            . 'Also accepted: ' . implode('; ', (array) $question['accepted_answers']) . "\n"
            . "What a player said (from speech recognition, so spelling may be off): {$heard}\n\n"
            . 'Is what the player said the correct answer? Accept misspellings, sound-alikes, '
            . 'short forms and the same number said in words. Reject a different answer, a vaguer '
            . 'answer that would also fit other things, or more than one answer at once.';
        $model = $this->judgeModel();
        $options = [
            'model' => $model,
            'effort' => self::env(['TRIVIA_JUDGE_EFFORT'], 'low'),
            'maxTokens' => max(256, (int) self::env(['TRIVIA_JUDGE_MAX_TOKENS'], '1024')),
            'timeout' => $timeoutS,
            'fallbacks' => self::fallbacks($model, ['TRIVIA_JUDGE_FALLBACKS'], false),
        ];
        $schema = [
            'type' => 'object',
            'properties' => ['correct' => ['type' => 'boolean']],
            'required' => ['correct'],
            'additionalProperties' => false,
        ];

        try {
            $text = $this->call('judge', $model, fn (): string => $this->ai->completeStructured($prompt, $schema, $options));
        } catch (\RuntimeException) {
            return null;
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) && is_bool($decoded['correct'] ?? null) ? $decoded['correct'] : null;
    }

    /** Runs one API call and logs it, whatever happens. */
    private function call(string $kind, string $model, callable $request): string
    {
        $started = microtime(true);

        try {
            $text = $request();
            $this->log($kind, $model, $started, 'ok');

            return $text;
        } catch (\Throwable $exception) {
            $this->log($kind, $model, $started, 'error: ' . $exception->getMessage());
            throw $exception;
        }
    }

    private function log(string $kind, string $model, float $started, string $outcome): void
    {
        if ($this->callLog === null || $this->callLog === '') {
            return;
        }

        $usage = $outcome === 'ok' ? ($this->ai->lastUsage() ?? []) : [];
        $line = json_encode([
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'call' => $kind,
            'model' => $model,
            'answered_by' => $outcome === 'ok' ? $this->ai->lastModel() : null,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'input_tokens' => $usage['input_tokens'] ?? null,
            'output_tokens' => $usage['output_tokens'] ?? null,
            'outcome' => $outcome,
        ], JSON_UNESCAPED_SLASHES) . "\n";

        @mkdir(dirname($this->callLog), 0775, true);
        @file_put_contents($this->callLog, $line, FILE_APPEND | LOCK_EX);
    }

    private const SYSTEM = <<<'TEXT'
        You write questions for Road Battle, a trivia game read aloud by a voice host to everyone
        in a moving car. Players shout their answers, so every question has to work spoken.

        Rules for every question:
        - One clear, unambiguous answer. No trick questions, no "which of these", no multiple choice.
        - The answer is a few words at most (a name, a place, a number, a thing). Never a date
          range, a list, an explanation or an opinion ("best", "favorite", "most beautiful").
        - At most 30 words in the question, plain spoken English, ending with a question mark.
          No parentheses, abbreviations or symbols a voice would stumble over.
        - accepted_answers lists other ways a right answer may be heard: spellings, short forms
          ("Timp" for Mount Timpanogos), a surname alone, numbers in digits and in words.
          Every accepted answer must name the same thing as the answer. Never a related or
          nearby place, a broader category ("Gelatin" for Jell-O), or a word or phrase that
          already appears in the question.
        - fact is one short sentence read after the answer, adding something interesting.
        - confidence is how sure you are, from 0 to 1, that the answer and the fact are both
          true and current. Be honest: say below 0.8 when you are not sure.

        Questions that can go out of date:
        - Set time_sensitive to true when the question, its answer or its fact depends on current
          events, who holds an office or title now, records, rankings, "largest" or "newest"
          claims, upcoming plans or announcements, or anything else likely to change.
        - Give every time-sensitive question an expires_at (YYYY-MM-DD): the first day it may no
          longer be true. Be cautious: when unsure, choose an earlier date. Prefer timeless
          questions; a time-sensitive question with no expires_at is thrown away.
        - For a question that will stay true, set time_sensitive to false and expires_at to null.

        Location questions:
        - Ask about the places you are given. A question about a specific landmark or town may
          only use facts you are confident are true. If you are not, ask about the county or the
          state instead, and anchor the question there.
        - anchor says what the question is about: "landmark" or "town" (with its name exactly as
          given), "county", "state", "road" (a road you were given), or "general" for a
          question about nothing in particular.
        TEXT;

    private const AGE_NOTES = [
        'kid' => 'for children about 6 to 11: familiar topics, simple words',
        'teen' => 'for teenagers',
        'adult' => 'for adults',
    ];

    private const DIFFICULTY_NOTES = [
        'easy' => 'easy: most people in the age group would know it',
        'medium' => 'medium: about half would know it',
        'hard' => 'hard: only a well-read player would know it',
    ];

    public static function prompt(TriviaBrief $brief, int $count, ?string $today = null): string
    {
        $lines = [
            "Write {$count} trivia questions.",
            'Today is ' . ($today ?? gmdate('Y-m-d')) . '.',
            'Audience: ' . self::AGE_NOTES[$brief->ageGroup] . '.',
            'Difficulty: ' . self::DIFFICULTY_NOTES[$brief->difficulty] . '. Set "difficulty" to "' . $brief->difficulty . '" on each.',
            $brief->category === null
                ? 'Categories: mix them, from ' . implode(', ', TriviaQuestion::CATEGORIES) . '.'
                : "Category: {$brief->category} for every question.",
        ];

        if ($brief->kind === TriviaBrief::LOCATION && $brief->context !== null) {
            $lines[] = 'Every question is about this place or something near it (anchor it there):';
            $lines[] = json_encode($brief->context->forPrompt(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = 'Prefer the landmarks and towns listed, when you know solid facts about them.';
        } else {
            $lines[] = 'General knowledge: nothing to do with any particular place. Anchor each one "general".';
        }

        if ($brief->avoid !== []) {
            $lines[] = 'These questions are already in the game. Do not repeat these topics:';

            foreach ($brief->avoid as $summary) {
                $lines[] = '- ' . $summary;
            }
        }

        return implode("\n", $lines);
    }

    public static function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => $string,
                            'answer' => $string,
                            'accepted_answers' => ['type' => 'array', 'items' => $string],
                            'fact' => $string,
                            'category' => ['type' => 'string', 'enum' => TriviaQuestion::CATEGORIES],
                            'difficulty' => ['type' => 'string', 'enum' => TriviaQuestion::DIFFICULTIES],
                            'confidence' => ['type' => 'number'],
                            'time_sensitive' => ['type' => 'boolean'],
                            'expires_at' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'null']]],
                            'anchor' => [
                                'type' => 'object',
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => TriviaQuestionValidator::ANCHORS],
                                    'name' => $string,
                                ],
                                'required' => ['type', 'name'],
                                'additionalProperties' => false,
                            ],
                        ],
                        'required' => ['question', 'answer', 'accepted_answers', 'fact', 'category', 'difficulty', 'confidence', 'time_sensitive', 'expires_at', 'anchor'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['questions'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Whether to send refusal fallbacks: the first of $keys that is set, else $default. Never
     * for a Haiku model, which has no server-side fallback.
     */
    public static function fallbacks(string $model, array $keys, bool $default): bool
    {
        if (str_starts_with($model, 'claude-haiku')) {
            return false;
        }

        foreach ($keys as $key) {
            $value = Env::get($key);

            if ($value !== null && $value !== '') {
                return $value !== false && strtolower((string) $value) !== 'false' && (string) $value !== '0';
            }
        }

        return $default;
    }

    private static function configuredCallLog(): string
    {
        $path = Env::get('TRIVIA_CALL_LOG');

        if ($path === '' || $path === false) {
            return '';
        }

        $path = is_string($path) && $path !== '' ? $path : self::DEFAULT_CALL_LOG;

        return preg_match('#^([a-zA-Z]:)?[\\\\/]#', $path) ? $path : dirname(__DIR__, 4) . '/' . $path;
    }

    /** The first of $keys that is set (not empty), else $default. */
    private static function env(array $keys, string $default): string
    {
        foreach ($keys as $key) {
            $value = trim((string) Env::get($key, ''));

            if ($value !== '') {
                return $value;
            }
        }

        return $default;
    }
}
