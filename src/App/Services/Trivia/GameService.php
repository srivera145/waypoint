<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Models\Game;
use Keel\App\Models\NavigationSession;
use Keel\App\Models\TriviaQuestion;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\Core\Activity;

/**
 * Road Battle games: rounds, scoring, streaks, disputes and the end.
 *
 * Rounds. Each round gets a question for a brief: location (3 rounds in 5) or general (2 in
 * 5), the theme's category 3 rounds in 4 when there is one, at the difficulty of the youngest
 * player's age group (kid easy, teen and adult medium). A player on 5, 10, 15... correct in a
 * row gets a hard question for their age group that only they can win. A round a turn prompt
 * interrupted is asked again with the same question, number and target.
 *
 * Scoring: easy 100, medium 150, hard 200, plus 50 for each answer in a row past the third
 * (the 4th +50, the 5th +100...), at most +200. A correct answer adds one to the winner's
 * streak and ends everyone else's; a round nobody wins ends every streak. Skipped and
 * interrupted rounds change nothing.
 *
 * The browser sends callouts (player and what they said) in speaking order; the server judges
 * them again with the same rules as the browser (AnswerMatcher, the first correct callout wins,
 * a wrong one locks that player out, a targeted round counts only its target) and decides.
 */
class GameService
{
    public const BASE_POINTS = ['easy' => 100, 'medium' => 150, 'hard' => 200];
    public const STREAK_STEP = 50;
    public const STREAK_FROM = 3;
    public const STREAK_CAP = 200;

    /** Correct answers in a row that earn a targeted hard question (and every multiple of it). */
    public const TARGET_STREAK = 5;

    public const AGE_DIFFICULTY = ['kid' => 'easy', 'teen' => 'medium', 'adult' => 'medium'];
    private const AGE_ORDER = ['kid' => 0, 'teen' => 1, 'adult' => 2];

    /** 3 location rounds in 5: rounds 1, 3 and 5 of each five. */
    private const LOCATION_ROUNDS = [1, 3, 5];

    public const MAX_PLAYERS = 6;

    private ?TriviaService $trivia;
    private ?LocationContextBuilder $locations;

    public function __construct(?TriviaService $trivia = null, ?LocationContextBuilder $locations = null)
    {
        $this->trivia = $trivia;
        $this->locations = $locations;
    }

    public static function points(string $difficulty, int $streak): int
    {
        $bonus = min(self::STREAK_CAP, max(0, $streak - self::STREAK_FROM) * self::STREAK_STEP);

        return (self::BASE_POINTS[$difficulty] ?? self::BASE_POINTS['medium']) + $bonus;
    }

    /**
     * Starts a game. Any other unfinished game of the user's ends first (transcripts deleted).
     *
     * @param list<array{name: string, aliases: list<string>, age_group: string}> $players
     */
    public function create(int $userId, array $attributes, array $players): ?int
    {
        $id = Game::create($userId, $attributes, $players);

        if ($id !== null) {
            foreach (Game::unfinishedIds($userId, $id) as $other) {
                Game::finish($other, $userId);
            }

            Activity::log('battle.created', 'Game', $id, ['players' => count($players), 'drive' => $attributes['navigation_session_id'] !== null]);
        }

        return $id;
    }

    /** What the game screens need: the game, its players and the round in play. */
    public function state(array $game, int $userId): array
    {
        $players = Game::players($game['id'], $userId);
        $rounds = Game::rounds($game['id'], $userId);
        $open = null;

        foreach (array_reverse($rounds) as $round) {
            if ($round['outcome'] === null) {
                $open = $round;
                break;
            }
        }

        return [
            'game' => [
                'id' => $game['id'],
                'status' => $game['status'],
                'round_limit' => $game['round_limit'],
                'theme' => $game['theme'],
                'place_label' => $game['place_label'],
                'navigation_session_id' => $game['navigation_session_id'],
                'rounds_played' => self::played($rounds),
            ],
            'players' => array_map(self::playerPayload(...), $players),
            'round' => $open === null ? null : $this->roundPayload($open, $userId),
            'last_resolved' => self::lastPlayed($rounds) === null ? null : self::lastPlayed($rounds)['id'],
        ];
    }

    /**
     * The round to ask now: the one still open, the interrupted one again, or a new one.
     * Returns ['finished' => true] when the round limit has been reached (the game ends), or
     * ['error' => ...] when no question can be had.
     *
     * @param ?float $progressM metres along the drive's route (drive games only)
     */
    public function nextRound(array $game, int $userId, ?float $progressM): array
    {
        $rounds = Game::rounds($game['id'], $userId);

        foreach (array_reverse($rounds) as $round) {
            if ($round['outcome'] === null) {
                return ['round' => $this->roundPayload($round, $userId)];
            }
        }

        $played = self::played($rounds);

        if ($game['round_limit'] !== null && $played >= $game['round_limit']) {
            $this->finish($game, $userId);

            return ['finished' => true];
        }

        if ($game['status'] !== Game::ACTIVE) {
            Game::setStatus($game['id'], $userId, Game::ACTIVE);
        }

        $players = Game::players($game['id'], $userId);
        $last = $rounds === [] ? null : $rounds[count($rounds) - 1];
        $context = $this->context($game, $userId, $progressM);

        // Interrupted: the same question, number and target, introduced again.
        if ($last !== null && $last['outcome'] === Game::INTERRUPTED) {
            $question = TriviaQuestion::find($last['trivia_question_id']);

            if ($question !== null && $question['status'] === TriviaQuestion::ACTIVE) {
                $target = self::findPlayer($players, $last['target_player_id']);
                $id = Game::createRound($game['id'], $userId, [
                    'trivia_question_id' => $question['id'],
                    'round_number' => $last['round_number'],
                    'target_player_id' => $target['id'] ?? null,
                    'intro' => self::intro($question, $context, $target),
                ]);

                if ($id === null) {
                    return ['finished' => true];
                }

                return ['round' => $this->roundPayload(Game::round($id, $game['id'], $userId), $userId), 'repeat' => true];
            }
        }

        $number = $played + 1;
        $target = self::target($players);
        $brief = self::brief($game, $players, $target, $number, $context);
        $this->trivia ??= new TriviaService();
        // The game can end while a batch is being written (this is often a prefetch): then the
        // batch is thrown away, not counted, and no round is made.
        $stillPlaying = static fn (): bool => (Game::findForUser($game['id'], $userId)['status'] ?? Game::FINISHED) !== Game::FINISHED;
        $question = $this->trivia->pick($userId, $game['id'], $brief, $stillPlaying);

        if (!$stillPlaying()) {
            return ['finished' => true];
        }

        if ($question === null) {
            $pick = $this->trivia->lastPick;

            return ['error' => $pick['capped']
                ? 'Road Battle has written all the questions it can for today. Try again tomorrow.'
                : 'Road Battle couldn\'t get a question right now. Try again in a moment.',
                'reason' => $pick['capped'] ? 'capped' : 'unavailable'];
        }

        $id = Game::createRound($game['id'], $userId, [
            'trivia_question_id' => $question['id'],
            'round_number' => $number,
            'target_player_id' => $target['id'] ?? null,
            'intro' => self::intro($question, $context, $target),
        ]);

        if ($id === null) {
            return ['finished' => true];
        }

        TriviaQuestion::markUsed($question['id']);

        return ['round' => $this->roundPayload(Game::round($id, $game['id'], $userId), $userId), 'source' => $this->trivia->lastPick['source'], 'tier' => $this->trivia->lastPick['tier']];
    }

    /**
     * Judges a round's callouts, in speaking order. With a winner, or with $final (the
     * listening window closed), the round resolves; otherwise it stays open and the answer
     * says who is locked out so far.
     *
     * @param list<array{player_id: int, answer: string}> $callouts
     */
    public function resolve(array $game, array $round, int $userId, array $callouts, string $transcript, bool $final): array
    {
        $players = Game::players($game['id'], $userId);
        $question = TriviaQuestion::find($round['trivia_question_id']);

        if ($round['outcome'] !== null) {
            return $this->resolvedPayload($game, $round, $userId);
        }

        $ruling = $this->referee($round, $question, $players, $callouts, $userId);

        if ($ruling['winner'] === null && !$final) {
            return ['resolved' => false, 'locked' => $ruling['locked'], 'judged' => $ruling['judged']];
        }

        $transcript = mb_substr(trim($transcript), 0, 2000);

        if ($ruling['winner'] !== null) {
            $winner = self::findPlayer($players, $ruling['winner']);
            $streak = $winner['streak'] + 1;
            $points = self::points($question['difficulty'], $streak);

            if (Game::resolveRound($round['id'], $game['id'], $userId, Game::CORRECT, $winner['id'], $points, $transcript, $ruling['timeout'])) {
                Game::updatePlayer($game['id'], $userId, $winner['id'], $points, $streak);
                self::endStreaks($game['id'], $userId, $players, $winner['id']);
            }
        } elseif (Game::resolveRound($round['id'], $game['id'], $userId, Game::NO_ANSWER, null, 0, $transcript, $ruling['timeout'])) {
            self::endStreaks($game['id'], $userId, $players, null);
        }

        return $this->resolvedPayload($game, Game::round($round['id'], $game['id'], $userId), $userId) + ['judged' => $ruling['judged']];
    }

    /** Skipped or interrupted: the round ends with no points and no change to any streak. */
    public function close(array $game, array $round, int $userId, string $outcome): array
    {
        Game::resolveRound($round['id'], $game['id'], $userId, $outcome);

        return $this->state(Game::findForUser($game['id'], $userId), $userId);
    }

    /**
     * Disputes the last answered round. Usually: the question gets a flag (3 take it out of
     * use) and the winner's points are taken back. When the round had no winner only because
     * the answer check timed out on someone's answer, that player gets the points instead and
     * the question is not flagged.
     */
    public function dispute(array $game, int $userId): array
    {
        $rounds = Game::rounds($game['id'], $userId);
        $round = self::lastPlayed($rounds);

        if ($round === null) {
            return ['ok' => false, 'reason' => 'nothing', 'message' => 'There\'s no answered question to dispute yet.'];
        }

        if ($round['disputed_at'] !== null) {
            return ['ok' => false, 'reason' => 'already', 'message' => 'That question has already been disputed.'];
        }

        $players = Game::players($game['id'], $userId);
        $question = TriviaQuestion::find($round['trivia_question_id']);

        if ($round['outcome'] === Game::NO_ANSWER && $round['timeout_player_id'] !== null && ($player = self::findPlayer($players, $round['timeout_player_id'])) !== null) {
            $points = self::points($question['difficulty'], $player['streak'] + 1);

            if (Game::markDisputed($round['id'], $game['id'], $userId, $points, $player['id'])) {
                Game::updatePlayer($game['id'], $userId, $player['id'], $points, $player['streak'] + 1);
            }

            return [
                'ok' => true,
                'kind' => 'awarded',
                'player_id' => $player['id'],
                'points' => $points,
                'message' => "Dispute accepted. {$player['name']} gets {$points} points for that one.",
                'players' => array_map(self::playerPayload(...), Game::players($game['id'], $userId)),
            ];
        }

        $winner = self::findPlayer($players, $round['winner_player_id']);

        if (!Game::markDisputed($round['id'], $game['id'], $userId, 0, null)) {
            return ['ok' => false, 'reason' => 'already', 'message' => 'That question has already been disputed.'];
        }

        if ($winner !== null && $round['points'] > 0) {
            Game::updatePlayer($game['id'], $userId, $winner['id'], -$round['points'], max(0, $winner['streak'] - 1));
        }

        // One flag per user per question, however many games it is disputed in.
        $flagged = $question;

        if (!Game::userDisputed($question['id'], $userId, $round['id'])) {
            $flagged = TriviaQuestion::addFlag($question['id']);
        }

        $message = $winner !== null && $round['points'] > 0
            ? "Disputed. {$winner['name']}'s {$round['points']} points are taken back, and that question is flagged."
            : 'Disputed. That question is flagged.';

        return [
            'ok' => true,
            'kind' => 'flagged',
            'player_id' => $winner['id'] ?? null,
            'points' => -$round['points'],
            'question_status' => $flagged['status'] ?? null,
            'message' => $message,
            'players' => array_map(self::playerPayload(...), Game::players($game['id'], $userId)),
        ];
    }

    /** Ends the game: transcripts deleted, results kept. Returns the summary. */
    public function finish(array $game, int $userId): array
    {
        if ($game['status'] !== Game::FINISHED) {
            Game::finish($game['id'], $userId);
            Activity::log('battle.finished', 'Game', $game['id'], []);
        }

        return $this->summary(Game::findForUser($game['id'], $userId), $userId);
    }

    /** Ends the game played during a drive, when the drive ends. */
    public function finishForNavigation(int $navigationSessionId, int $userId): void
    {
        $game = Game::openForNavigation($navigationSessionId, $userId);

        if ($game !== null) {
            $this->finish($game, $userId);
        }
    }

    /** The winner(s), the scores, the best streak and a few of the facts learned. */
    public function summary(array $game, int $userId): array
    {
        $players = Game::players($game['id'], $userId);
        $rounds = Game::rounds($game['id'], $userId);
        $ranked = $players;
        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: $a['position'] <=> $b['position']);
        $top = $ranked[0]['score'] ?? 0;
        $winners = array_values(array_filter($ranked, static fn (array $player): bool => $player['score'] === $top && $top > 0));
        $best = null;

        foreach ($players as $player) {
            if ($player['best_streak'] > 0 && ($best === null || $player['best_streak'] > $best['best_streak'])) {
                $best = $player;
            }
        }

        $facts = [];

        foreach ($rounds as $round) {
            if (in_array($round['outcome'], Game::PLAYED, true) && $round['disputed_at'] === null && !isset($facts[$round['trivia_question_id']])) {
                $question = TriviaQuestion::find($round['trivia_question_id']);

                if ($question !== null) {
                    $facts[$question['id']] = ['question' => $question['question'], 'answer' => $question['answer'], 'fact' => $question['fact']];
                }
            }
        }

        return [
            'game' => ['id' => $game['id'], 'status' => $game['status'], 'place_label' => $game['place_label'], 'rounds_played' => self::played($rounds)],
            'winners' => array_map(self::playerPayload(...), $winners),
            'players' => array_map(self::playerPayload(...), $ranked),
            'best_streak' => $best === null ? null : ['player_id' => $best['id'], 'name' => $best['name'], 'streak' => $best['best_streak']],
            'facts' => array_slice(array_values($facts), -3),
        ];
    }

    /**
     * The rules, applied in speaking order. Returns the winner (or null), who is locked out,
     * each callout's verdict, and a player whose answer timed out at the judge.
     */
    public function referee(array $round, array $question, array $players, array $callouts, int $userId): array
    {
        $ids = array_column($players, 'id');
        $locked = [];
        $judged = [];
        $timeout = null;

        foreach ($callouts as $callout) {
            $playerId = (int) ($callout['player_id'] ?? 0);
            $answer = trim((string) ($callout['answer'] ?? ''));

            if (!in_array($playerId, $ids, true) || $answer === ''
                || ($round['target_player_id'] !== null && $playerId !== $round['target_player_id'])
                || in_array($playerId, $locked, true)) {
                continue;
            }

            $match = AnswerMatcher::match($question['answer'], $question['accepted_answers'], $answer);
            $verdict = $match['verdict'];
            $by = 'match';

            if ($verdict === AnswerMatcher::UNCERTAIN) {
                $this->trivia ??= new TriviaService();
                $key = 'trivia-judge:' . $round['id'] . ':' . $playerId . ':' . sha1(implode(' ', AnswerMatcher::tokens($answer)));
                $decision = $this->trivia->judge($userId, $question, $answer, $key);
                $by = $decision === null ? 'timeout' : 'judge';
                $verdict = $decision === true ? AnswerMatcher::CORRECT : AnswerMatcher::WRONG;

                if ($decision === null && $timeout === null) {
                    $timeout = $playerId;
                }
            }

            $judged[] = ['player_id' => $playerId, 'verdict' => $verdict, 'by' => $by];

            if ($verdict === AnswerMatcher::CORRECT) {
                return ['winner' => $playerId, 'locked' => $locked, 'judged' => $judged, 'timeout' => $timeout];
            }

            $locked[] = $playerId;
        }

        return ['winner' => null, 'locked' => $locked, 'judged' => $judged, 'timeout' => $timeout];
    }

    /** The player on a multiple of 5 in a row, the longest streak first. */
    public static function target(array $players): ?array
    {
        $candidates = array_values(array_filter($players, static fn (array $player): bool => $player['streak'] > 0 && $player['streak'] % self::TARGET_STREAK === 0));
        usort($candidates, static fn (array $a, array $b): int => $b['streak'] <=> $a['streak'] ?: $a['position'] <=> $b['position']);

        return $candidates[0] ?? null;
    }

    public static function brief(array $game, array $players, ?array $target, int $number, ?LocationContext $context): TriviaBrief
    {
        $age = $target['age_group'] ?? self::youngest($players);
        $difficulty = $target !== null ? 'hard' : self::AGE_DIFFICULTY[$age];
        $position = ($number - 1) % 5 + 1;
        $kind = in_array($position, self::LOCATION_ROUNDS, true) && $context !== null && $context->known() ? TriviaBrief::LOCATION : TriviaBrief::GENERAL;
        $category = $game['theme'] !== null && $number % 4 !== 0 ? $game['theme'] : null;

        return new TriviaBrief($kind, $difficulty, $age, $category, $context);
    }

    public static function youngest(array $players): string
    {
        $age = 'adult';

        foreach ($players as $player) {
            if (self::AGE_ORDER[$player['age_group']] < self::AGE_ORDER[$age]) {
                $age = $player['age_group'];
            }
        }

        return $age;
    }

    /**
     * What is said before the question: the target, and for a question about something coming
     * up on the route, how far away it is ("You're about 20 miles from Park City."). Imperial.
     */
    public static function intro(array $question, ?LocationContext $context, ?array $target): string
    {
        $parts = [];

        if ($target !== null) {
            $count = self::countWord($target['streak']);
            $parts[] = "{$target['name']} has {$count} in a row. This one's for {$target['name']}, hard question.";
        }

        if ($context !== null && $context->source === LocationContext::DRIVE) {
            if ($question['anchor_type'] === 'landmark' && ($landmark = $context->landmark((string) $question['anchor_ref'])) !== null && ($landmark['ahead_m'] ?? 0) >= RouteLine::METRES_PER_MILE) {
                $parts[] = "You're " . self::aboutMiles((float) $landmark['ahead_m']) . " from {$landmark['name']}.";
            } elseif ($question['anchor_type'] === 'town' && ($context->nextTown['name'] ?? null) === $question['anchor_ref']) {
                $parts[] = "You're " . self::aboutMiles((float) $context->nextTown['ahead_m']) . " from {$context->nextTown['name']}.";
            }
        }

        return implode(' ', $parts);
    }

    /** "about 20 miles" (nearest 5 from 10 up), "about 7 miles", "about a mile". */
    public static function aboutMiles(float $metres): string
    {
        $miles = $metres / RouteLine::METRES_PER_MILE;

        if ($miles >= 10) {
            return 'about ' . (int) (round($miles / 5) * 5) . ' miles';
        }

        if ($miles >= 1.5) {
            return 'about ' . (int) round($miles) . ' miles';
        }

        return 'about a mile';
    }

    public function roundPayload(array $round, int $userId): array
    {
        $question = TriviaQuestion::find($round['trivia_question_id']);

        return [
            'id' => $round['id'],
            'number' => $round['round_number'],
            'target_player_id' => $round['target_player_id'],
            'intro' => (string) ($round['intro'] ?? ''),
            'question' => $question['question'],
            'difficulty' => $question['difficulty'],
            'category' => $question['category'],
            'location' => $question['anchor_type'] !== 'general',
            // The browser's matcher needs these for instant feedback; the server decides.
            'answer' => $question['answer'],
            'accepted_answers' => $question['accepted_answers'],
            'fact' => $question['fact'],
            'outcome' => $round['outcome'],
        ];
    }

    private function resolvedPayload(array $game, array $round, int $userId): array
    {
        $players = Game::players($game['id'], $userId);
        $rounds = Game::rounds($game['id'], $userId);
        $limitReached = $game['round_limit'] !== null && self::played($rounds) >= $game['round_limit'];

        return [
            'resolved' => true,
            'outcome' => $round['outcome'],
            'winner_player_id' => $round['winner_player_id'],
            'points' => $round['points'],
            'timeout_player_id' => $round['timeout_player_id'],
            'round' => $this->roundPayload($round, $userId),
            'players' => array_map(self::playerPayload(...), $players),
            'rounds_played' => self::played($rounds),
            'game_over' => $limitReached,
        ];
    }

    private function context(array $game, int $userId, ?float $progressM): ?LocationContext
    {
        if ($game['navigation_session_id'] !== null) {
            $session = NavigationSession::findForUser($game['navigation_session_id'], $userId);

            if ($session === null || $session['status'] !== NavigationSession::ACTIVE) {
                return null;
            }

            $this->locations ??= new LocationContextBuilder();

            return $this->locations->forDrive($session, $progressM ?? 0.0);
        }

        return $game['context'] !== null ? LocationContext::fromArray($game['context']) : null;
    }

    private static function endStreaks(int $gameId, int $userId, array $players, ?int $exceptId): void
    {
        foreach ($players as $player) {
            if ($player['id'] !== $exceptId && $player['streak'] !== 0) {
                Game::updatePlayer($gameId, $userId, $player['id'], 0, 0);
            }
        }
    }

    private static function played(array $rounds): int
    {
        return count(array_filter($rounds, static fn (array $round): bool => in_array($round['outcome'], Game::PLAYED, true)));
    }

    private static function lastPlayed(array $rounds): ?array
    {
        foreach (array_reverse($rounds) as $round) {
            if (in_array($round['outcome'], Game::PLAYED, true)) {
                return $round;
            }
        }

        return null;
    }

    private static function findPlayer(array $players, ?int $id): ?array
    {
        foreach ($players as $player) {
            if ($player['id'] === $id) {
                return $player;
            }
        }

        return null;
    }

    public static function playerPayload(array $player): array
    {
        return [
            'id' => $player['id'],
            'name' => $player['name'],
            'aliases' => $player['aliases'],
            'age_group' => $player['age_group'],
            'score' => $player['score'],
            'streak' => $player['streak'],
            'best_streak' => $player['best_streak'],
        ];
    }

    private static function countWord(int $count): string
    {
        $words = [5 => 'five', 10 => 'ten', 15 => 'fifteen', 20 => 'twenty'];

        return $words[$count] ?? (string) $count;
    }
}
