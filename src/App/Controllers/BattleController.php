<?php

namespace Keel\App\Controllers;

use Keel\App\Models\Game;
use Keel\App\Models\NavigationSession;
use Keel\App\Models\User;
use Keel\App\Services\NavigationService;
use Keel\App\Services\Trivia\GameService;
use Keel\App\Services\Trivia\LocationContextBuilder;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\Database;
use Keel\Core\Env;
use Keel\Core\ErrorHandler;
use Keel\Core\RateLimiter;
use Keel\Core\Request;
use Keel\Core\Session;

/**
 * Road Battle: the setup page (/battle/new), the standalone game screen (/battle/{id}) and the
 * JSON the game screens call. The driving view starts and plays its game through the same JSON.
 *
 * A drive's game sends the server how far along the route it is (progress_m) and nothing else
 * about where it is; a standalone game is placed by the town the user typed. Another user's
 * game is a 404 everywhere.
 */
class BattleController extends Controller
{
    public const PLACE_MAX = 120;
    public const NAME_MAX = 40;
    public const ALIASES_MAX = 5;

    /** GET /battle/new */
    public function create(Request $request): void
    {
        $userId = (int) Auth::id();
        $this->view('battle.new', [
            'title' => 'Road Battle · Waypoint',
            'old' => [],
            'errors' => [],
            'needsSpeechNotice' => !self::speechAcknowledged($userId),
            'recent' => Game::recentForUser($userId, 5),
            'typedBox' => self::devTypedBox(),
        ]);
    }

    /** POST /battle: a standalone game, from the setup form. */
    public function store(Request $request): void
    {
        $userId = (int) Auth::id();
        $errors = [];
        $input = $this->gameInput($request, $errors);
        $place = trim((string) $request->input('place', ''));
        $placed = null;

        if ($place === '' || mb_strlen($place) > self::PLACE_MAX) {
            $errors['place'] = 'Say where you are: a town and state, like Park City, Utah.';
        } elseif ($errors === []) {
            Session::release();
            $placed = (new LocationContextBuilder())->forPlace($place);

            if ($placed === null) {
                $errors['place'] = 'Waypoint couldn\'t find that town. Try a town and state, like Park City, Utah.';
            }
        }

        if ($errors !== []) {
            http_response_code(422);
            $this->view('battle.new', [
                'title' => 'Road Battle · Waypoint',
                'old' => $request->all(),
                'errors' => $errors,
                'needsSpeechNotice' => !self::speechAcknowledged($userId),
                'recent' => Game::recentForUser($userId, 5),
                'typedBox' => self::devTypedBox(),
            ]);
            return;
        }

        self::acknowledgeSpeech($userId);
        $id = (new GameService())->create($userId, $input['attributes'] + [
            'navigation_session_id' => null,
            'place_label' => $placed['label'],
            'context' => $placed['context']->toArray(),
        ], $input['players']);

        $this->redirect('/battle/' . $id);
    }

    /** GET /battle/{id}: the standalone game screen, or the summary once it has ended. */
    public function show(Request $request, string $id): void
    {
        $userId = (int) Auth::id();
        $game = $this->gameOr404($id, $userId, json: false);
        $service = new GameService();

        $this->view('battle.show', [
            'title' => 'Road Battle · Waypoint',
            'game' => $game,
            'state' => $service->state($game, $userId),
            'summary' => $game['status'] === Game::FINISHED ? $service->summary($game, $userId) : null,
            'needsSpeechNotice' => !self::speechAcknowledged($userId),
            'typedBox' => self::devTypedBox(),
            'listenSeconds' => self::listenSeconds($userId),
            'pausedListenSeconds' => self::pausedListenSeconds(),
        ]);
    }

    /** POST /settings/speech-notice: the speech-service notice was read. */
    public function acknowledge(Request $request): void
    {
        self::acknowledgeSpeech((int) Auth::id());

        if ($request->wantsJson()) {
            $this->json(['acknowledged' => true]);
        }

        $back = (string) $request->input('return', '/battle/new');
        $this->redirect(str_starts_with($back, '/battle/') ? $back : '/battle/new');
    }

    /**
     * POST /api/battle: a game during a drive, from the driving view.
     * {"navigation_session_id": 12, "players": [{"name", "nicknames", "age_group"}],
     *  "round_limit": "10"|"20"|"endless", "theme": "history"|...|"mixed", "speech_notice": true}
     */
    public function storeJson(Request $request): never
    {
        $userId = (int) Auth::id();
        $errors = [];
        $input = $this->gameInput($request, $errors);
        $sessionId = $request->input('navigation_session_id');
        $session = filter_var($sessionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            ? NavigationSession::findForUser((int) $sessionId, $userId)
            : null;

        if ($sessionId !== null && $session === null) {
            $this->json(['error' => 'This drive wasn\'t found.'], 404);
        }

        if ($session !== null && $session['status'] !== NavigationSession::ACTIVE) {
            $errors['navigation_session_id'] = 'This drive has ended.';
        }

        if ($session === null) {
            $errors['navigation_session_id'] = 'Start a game during a drive here, or from Road Battle\'s own page.';
        }

        if (!self::speechAcknowledged($userId) && !filter_var($request->input('speech_notice'), FILTER_VALIDATE_BOOL)) {
            $errors['speech_notice'] = 'Confirm you\'ve read how speech recognition works.';
        }

        if ($errors !== []) {
            $this->json(['error' => 'Check the game setup.', 'errors' => $errors], 422);
        }

        self::acknowledgeSpeech($userId);
        $service = new GameService();
        $id = $service->create($userId, $input['attributes'] + ['navigation_session_id' => (int) $session['id']], $input['players']);

        $this->json($service->state(Game::findForUser($id, $userId), $userId), 201);
    }

    /** GET /api/battle/{id} */
    public function state(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $game = $this->gameOr404($id, $userId);
        $service = new GameService();

        $this->json($service->state($game, $userId) + ['summary' => $game['status'] === Game::FINISHED ? $service->summary($game, $userId) : null]);
    }

    /**
     * POST /api/battle/{id}/rounds {"progress_m": 12345}
     *
     * The round to ask next. progress_m (a drive's game only) is the one thing the browser
     * says about where it is: anything else, a position say, is refused.
     */
    public function nextRound(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $extra = array_diff(array_keys($request->all()), ['progress_m']);

        if ($extra !== []) {
            $this->json(['error' => 'Send only progress_m.', 'errors' => ['body' => 'Only progress_m is accepted.']], 422);
        }

        if (!RateLimiter::attempt('battle|user:' . $userId, max(1, (int) Env::get('TRIVIA_RATE_LIMIT_PER_MINUTE', 30)), 1)) {
            $this->json(['error' => 'Too many Road Battle requests. Please wait a minute.'], 429);
        }

        $game = $this->playableOr409($id, $userId);
        $progress = $request->input('progress_m');

        if ($progress !== null && (!is_numeric($progress) || (float) $progress < 0 || (float) $progress > NavigationService::MAX_DISTANCE_DRIVEN_M)) {
            $this->json(['error' => 'progress_m must be metres along the route.'], 422);
        }

        Session::release();
        $result = (new GameService())->nextRound($game, $userId, $progress === null ? null : (float) $progress);

        if (isset($result['error'])) {
            $this->json($result, 503);
        }

        if (!empty($result['finished'])) {
            $this->json(['finished' => true, 'summary' => (new GameService())->summary(Game::findForUser($game['id'], $userId), $userId)]);
        }

        $this->json($result, 201);
    }

    /**
     * POST /api/battle/{id}/rounds/{round}/resolve
     * {"callouts": [{"player_id": 3, "answer": "lake superior"}], "transcript": "...", "final": true}
     */
    public function resolve(Request $request, string $id, string $round): never
    {
        $userId = (int) Auth::id();
        $game = $this->playableOr409($id, $userId);
        $row = $this->roundOr404($round, $game, $userId);
        $callouts = $request->input('callouts', []);
        $transcript = $request->input('transcript', '');

        if (!is_array($callouts) || !array_is_list($callouts) || count($callouts) > 40 || !is_string($transcript) || mb_strlen($transcript) > 4000) {
            $this->json(['error' => 'Check the callouts.', 'errors' => ['callouts' => 'callouts must be a list of {player_id, answer}.']], 422);
        }

        foreach ($callouts as $callout) {
            if (!is_array($callout) || filter_var($callout['player_id'] ?? null, FILTER_VALIDATE_INT) === false || !is_string($callout['answer'] ?? null) || mb_strlen($callout['answer']) > 200) {
                $this->json(['error' => 'Check the callouts.', 'errors' => ['callouts' => 'Each callout is {player_id, answer}.']], 422);
            }
        }

        Session::release();
        $this->json((new GameService())->resolve($game, $row, $userId, $callouts, $transcript, filter_var($request->input('final', false), FILTER_VALIDATE_BOOL)));
    }

    /** POST /api/battle/{id}/rounds/{round}/skip */
    public function skip(Request $request, string $id, string $round): never
    {
        $this->closeRound($id, $round, Game::SKIPPED);
    }

    /** POST /api/battle/{id}/rounds/{round}/interrupt: a turn prompt cut in; asked again next. */
    public function interrupt(Request $request, string $id, string $round): never
    {
        $this->closeRound($id, $round, Game::INTERRUPTED);
    }

    /** POST /api/battle/{id}/pause */
    public function pause(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $game = $this->playableOr409($id, $userId);
        Game::setStatus($game['id'], $userId, Game::PAUSED);
        $this->json((new GameService())->state(Game::findForUser($game['id'], $userId), $userId));
    }

    /** POST /api/battle/{id}/resume */
    public function resume(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $game = $this->playableOr409($id, $userId);
        Game::setStatus($game['id'], $userId, Game::ACTIVE);
        $this->json((new GameService())->state(Game::findForUser($game['id'], $userId), $userId));
    }

    /** POST /api/battle/{id}/end: ends the game; transcripts are deleted. Answers the summary. */
    public function end(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $game = $this->gameOr404($id, $userId);
        $this->json(['summary' => (new GameService())->finish($game, $userId)]);
    }

    /** POST /api/battle/{id}/dispute: the last answered question. */
    public function dispute(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $game = $this->playableOr409($id, $userId);
        $result = (new GameService())->dispute($game, $userId);
        $this->json($result, $result['ok'] ? 200 : 409);
    }

    public static function speechAcknowledged(int $userId): bool
    {
        return (User::find($userId)['speech_notice_ack_at'] ?? null) !== null;
    }

    public static function acknowledgeSpeech(int $userId): void
    {
        Database::connection()
            ->prepare('UPDATE users SET speech_notice_ack_at = COALESCE(speech_notice_ack_at, NOW()) WHERE id = ?')
            ->execute([$userId]);
    }

    /** The typed callout box for everyone: development only (Passenger mode has its own). */
    public static function devTypedBox(): bool
    {
        return Env::get('APP_ENV') !== 'production';
    }

    /**
     * How long the game listens for answers: the user's choice (8, 12 or 16 s, on /vehicles),
     * else TRIVIA_LISTEN_SECONDS (12).
     */
    public static function listenSeconds(?int $userId = null): int
    {
        $default = max(5, min(30, (int) Env::get('TRIVIA_LISTEN_SECONDS', 12)));

        return $userId === null ? $default : User::listenSeconds(User::find($userId), $default);
    }

    /** How long a paused game listens for "resume game" before the microphone goes off. */
    public static function pausedListenSeconds(): int
    {
        return max(10, min(600, (int) Env::get('TRIVIA_PAUSED_LISTEN_SECONDS', 120)));
    }

    private function closeRound(string $id, string $round, string $outcome): never
    {
        $userId = (int) Auth::id();
        $game = $this->playableOr409($id, $userId);
        $row = $this->roundOr404($round, $game, $userId);
        $this->json((new GameService())->close($game, $row, $userId, $outcome));
    }

    /**
     * Players, round limit and theme from the form or JSON, checked.
     *
     * @return array{attributes: array, players: list<array>}
     */
    private function gameInput(Request $request, array &$errors): array
    {
        $rawPlayers = $request->input('players', []);
        $players = [];
        $names = [];

        foreach (is_array($rawPlayers) ? array_values($rawPlayers) : [] as $index => $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($raw['name'] ?? '')));

            if ($name === '') {
                continue;
            }

            $key = mb_strtolower($name, 'UTF-8');

            if (mb_strlen($name) > self::NAME_MAX) {
                $errors["players.{$index}.name"] = 'Keep names under ' . self::NAME_MAX . ' characters.';
            } elseif (isset($names[$key])) {
                $errors["players.{$index}.name"] = 'Two players can\'t share a name: add an initial.';
            }

            $names[$key] = true;
            $aliases = array_values(array_unique(array_filter(array_map(
                static fn (string $alias): string => trim((string) preg_replace('/\s+/u', ' ', $alias)),
                is_array($raw['nicknames'] ?? null) ? array_map('strval', $raw['nicknames']) : explode(',', (string) ($raw['nicknames'] ?? '')),
            ), static fn (string $alias): bool => $alias !== '' && mb_strtolower($alias, 'UTF-8') !== $key)));

            if (count($aliases) > self::ALIASES_MAX || array_filter($aliases, static fn (string $alias): bool => mb_strlen($alias) > self::NAME_MAX) !== []) {
                $errors["players.{$index}.nicknames"] = 'Up to ' . self::ALIASES_MAX . ' nicknames, separated by commas.';
            }

            $age = (string) ($raw['age_group'] ?? 'adult');

            if (!in_array($age, ['kid', 'teen', 'adult'], true)) {
                $errors["players.{$index}.age_group"] = 'Choose kid, teen or adult.';
            }

            $players[] = ['name' => $name, 'aliases' => array_slice($aliases, 0, self::ALIASES_MAX), 'age_group' => $age];
        }

        if ($players === []) {
            $errors['players'] = 'Add at least one player.';
        } elseif (count($players) > GameService::MAX_PLAYERS) {
            $errors['players'] = 'Up to ' . GameService::MAX_PLAYERS . ' players.';
        }

        $limit = (string) $request->input('round_limit', '10');
        $roundLimit = match ($limit) {
            '10' => 10,
            '20' => 20,
            'endless' => null,
            default => false,
        };

        if ($roundLimit === false) {
            $errors['round_limit'] = 'Choose 10, 20 or endless.';
        }

        $themeInput = (string) $request->input('theme', 'mixed');
        $theme = $themeInput === 'mixed' || $themeInput === '' ? null : $themeInput;

        if ($theme !== null && !in_array($theme, Game::THEMES, true)) {
            $errors['theme'] = 'Choose a theme from the list.';
        }

        return [
            'attributes' => ['round_limit' => $roundLimit === false ? 10 : $roundLimit, 'theme' => $theme],
            'players' => $players,
        ];
    }

    private function gameOr404(string $id, int $userId, bool $json = true): array
    {
        $game = ctype_digit($id) ? Game::findForUser((int) $id, $userId) : null;

        if ($game === null) {
            if ($json) {
                $this->json(['error' => 'This game wasn\'t found.', 'reason' => 'not_found'], 404);
            }

            ErrorHandler::render(404);
        }

        return $game;
    }

    private function playableOr409(string $id, int $userId): array
    {
        $game = $this->gameOr404($id, $userId);

        if ($game['status'] === Game::FINISHED) {
            $this->json(['error' => 'This game has ended.', 'reason' => 'finished'], 409);
        }

        return $game;
    }

    private function roundOr404(string $round, array $game, int $userId): array
    {
        $row = ctype_digit($round) ? Game::round((int) $round, $game['id'], $userId) : null;

        if ($row === null) {
            $this->json(['error' => 'This round wasn\'t found.', 'reason' => 'not_found'], 404);
        }

        return $row;
    }
}
