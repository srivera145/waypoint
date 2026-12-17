<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Models\ProviderCache;
use Keel\App\Models\TriviaQuestion;
use Keel\App\Models\TriviaUsage;
use Keel\Core\Env;
use Keel\Core\RateLimiter;

/**
 * Road Battle's questions: picked from the shared bank when one fits, written in batches when
 * none does.
 *
 * Pick order for a round:
 *   1. a question from the bank that is active, unexpired, sure enough (confidence 0.8 or
 *      more), the right difficulty and age group, and never asked to this user before (so
 *      never in this game), least used first. For a location round, looked for: near (a
 *      landmark at hand, this town or the next, a county or state question), then anywhere
 *      in the county, then anywhere in the state, then general. In the theme's category
 *      first, then any.
 *   2. a new batch of 5 written for the brief and stored, then step 1 again
 *   3. anything from step 1 except that it was asked in an earlier game (none new left)
 *
 * Generation is capped per user per day at TRIVIA_DAILY_QUESTION_LIMIT questions (default
 * 200), counted in batches as they are requested, and to TRIVIA_GENERATION_PER_MINUTE batches
 * a minute (default 3). When nothing at the right level is left, a question at any level is
 * better than none.
 */
class TriviaService
{
    public const BATCH = 5;
    public const DEFAULT_DAILY_LIMIT = 200;

    private TriviaProvider $provider;

    private const FRESH = ['generated' => 0, 'dropped' => [], 'duplicates' => [], 'capped' => false, 'throttled' => false, 'discarded' => false, 'error' => null, 'source' => null, 'tier' => null];

    /** What the last pick() did, for the round's response and for tests. */
    public array $lastPick = [];

    public function __construct(?TriviaProvider $provider = null)
    {
        $this->provider = $provider ?? TriviaProviders::resolve();
    }

    /**
     * @param ?callable(): bool $stillWanted asked before and after writing a batch: false (the
     *   game ended meanwhile) and the batch is never written, or is thrown away unstored
     * @return ?array a trivia_questions row, or null when nothing at all can be asked
     */
    public function pick(int $userId, int $gameId, TriviaBrief $brief, ?callable $stillWanted = null): ?array
    {
        $this->lastPick = self::FRESH;
        $attempts = self::attempts($brief);

        if (($question = $this->first($attempts, $userId, $gameId, true)) !== null) {
            $this->lastPick['source'] = 'bank';
            return $question;
        }

        // Nothing unused anywhere: one batch for the round, as asked (location or general).
        $this->generate($userId, $brief, $stillWanted);

        if ($this->lastPick['discarded']) {
            return null;
        }

        if (($question = $this->first($attempts, $userId, $gameId, true)) !== null) {
            $this->lastPick['source'] = $this->lastPick['generated'] > 0 ? 'generated' : 'bank';
            return $question;
        }

        if (($question = $this->first($attempts, $userId, $gameId, false)) !== null) {
            $this->lastPick['source'] = 'repeat';
            return $question;
        }

        // Last: any level, rather than no question at all.
        $anyLevel = array_map(static fn (array $attempt): array => [$attempt[0], ['difficulty' => null, 'age_group' => null] + $attempt[1]], $attempts);

        if (($question = $this->first($anyLevel, $userId, $gameId, false)) !== null) {
            $this->lastPick['source'] = 'any_level';
            return $question;
        }

        return null;
    }

    /**
     * Where to look, in order, before writing anything. A location brief looks near (the
     * landmarks and towns at hand), then anywhere in the county, then anywhere in the state,
     * then general questions; a themed brief does all that in its category first, then in any.
     *
     * @return list<array{0: string, 1: array}> [tier label, criteria]
     */
    public static function attempts(TriviaBrief $brief): array
    {
        $variants = $brief->category !== null ? [$brief, $brief->withoutCategory()] : [$brief];
        $attempts = [];

        foreach ($variants as $variant) {
            if ($variant->isLocation()) {
                foreach (TriviaQuestion::TIERS as $tier) {
                    $attempts[] = [$tier, $variant->criteria($tier)];
                }
            }

            $attempts[] = ['general', $variant->withKind(TriviaBrief::GENERAL)->criteria()];
        }

        return $attempts;
    }

    private function first(array $attempts, int $userId, int $gameId, bool $unseenOnly): ?array
    {
        foreach ($attempts as [$tier, $criteria]) {
            if (($question = TriviaQuestion::candidates($criteria, $userId, $gameId, $unseenOnly)[0] ?? null) !== null) {
                $this->lastPick['tier'] = $tier;
                return $question;
            }
        }

        return null;
    }

    /**
     * Writes a batch for $brief and stores what passes validation and repeats nothing stored.
     * The writer is told up to 30 of the region's questions not to repeat. A new question with
     * the same answer as an active one in its region (at the same level), worded alike (60%
     * word overlap), is dropped and logged.
     *
     * @param ?callable(): bool $stillWanted see pick()
     * @return list<int> ids stored (new, or the same question already in the bank)
     */
    public function generate(int $userId, TriviaBrief $brief, ?callable $stillWanted = null): array
    {
        $this->lastPick += self::FRESH;

        if ($stillWanted !== null && !$stillWanted()) {
            $this->lastPick['discarded'] = true;
            return [];
        }

        // A few batches a minute at most, so a game retrying after a failure (or a batch that
        // was all repeats) can't spend the day's allowance, or the API bill, in a loop.
        if (!RateLimiter::attempt('trivia-generate|user:' . $userId, max(1, (int) Env::get('TRIVIA_GENERATION_PER_MINUTE', 3)), 1)) {
            $this->lastPick['throttled'] = true;
            return [];
        }

        if (!TriviaUsage::claim($userId, self::BATCH, self::dailyLimit())) {
            $this->lastPick['capped'] = true;
            return [];
        }

        $brief = $brief->withAvoid(TriviaQuestion::summaries($brief->regions(), self::AVOID_LIMIT));

        try {
            $raw = $this->provider->generate($brief, self::BATCH);
        } catch (\Throwable $exception) {
            error_log('[Waypoint] Road Battle question writing failed: ' . $exception->getMessage());
            $this->lastPick['error'] = 'unavailable';
            return [];
        }

        // The game ended while the batch was written: nothing is stored, and it isn't counted.
        if ($stillWanted !== null && !$stillWanted()) {
            TriviaUsage::release($userId, self::BATCH);
            $this->lastPick['discarded'] = true;
            error_log('[Waypoint] Road Battle: a batch arrived after its game ended and was discarded.');
            return [];
        }

        $result = TriviaQuestionValidator::batch($raw, $brief);
        $this->lastPick['dropped'] = $result['dropped'];
        $stored = [];
        $ids = [];

        foreach ($result['questions'] as $question) {
            $key = $question['region_key'] . '|' . $question['difficulty'] . '|' . $question['age_group'];
            $stored[$key] ??= TriviaQuestion::activeInRegion($question['region_key'], $question['difficulty'], $question['age_group']);
            $repeat = null;

            foreach ($stored[$key] as $existing) {
                if (TriviaQuestionValidator::duplicates($question, $existing)) {
                    $repeat = $existing;
                    break;
                }
            }

            if ($repeat !== null) {
                $this->lastPick['duplicates'][] = ['question' => $question['question'], 'repeats' => $repeat['id']];
                error_log(sprintf('[Waypoint] Road Battle: dropped a new question that repeats #%d (%s): %s', $repeat['id'], $question['region_key'], $question['question']));
                continue;
            }

            $id = TriviaQuestion::create($question + ['model' => $this->provider->model()]);
            $ids[] = $id;
            // The rest of the batch is checked against this one too.
            $stored[$key][] = TriviaQuestion::find($id);
        }

        $this->lastPick['generated'] = count($ids);

        return $ids;
    }

    /** How many of the region's questions the writer is told not to repeat. */
    public const AVOID_LIMIT = 30;

    /**
     * The judge's decision on an answer the matcher was unsure of: true, false, or null when
     * it did not answer within TRIVIA_JUDGE_TIMEOUT_S. Kept per user for 10 minutes under
     * $cacheKey so asking again (a retried request) does not ask the judge twice.
     */
    public function judge(int $userId, array $question, string $heard, string $cacheKey): ?bool
    {
        $cached = ProviderCache::get($cacheKey, $userId);

        if ($cached !== null && array_key_exists('correct', $cached)) {
            return $cached['correct'];
        }

        $verdict = $this->provider->judge($question, $heard, self::judgeTimeout());

        // A timeout is not remembered: a retry may get an answer.
        if ($verdict !== null) {
            ProviderCache::put($cacheKey, ['correct' => $verdict], 600, $userId);
        }

        return $verdict;
    }

    public static function dailyLimit(): int
    {
        return max(0, (int) Env::get('TRIVIA_DAILY_QUESTION_LIMIT', self::DEFAULT_DAILY_LIMIT));
    }

    public static function judgeTimeout(): float
    {
        return max(0.5, (float) Env::get('TRIVIA_JUDGE_TIMEOUT_S', 4));
    }
}
