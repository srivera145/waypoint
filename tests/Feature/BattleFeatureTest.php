<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\Game;
use Keel\App\Models\TriviaQuestion;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Services\Geocoding\GeocodingProviders;
use Keel\App\Services\Geocoding\PlaceResult;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\App\Services\Trivia\FakeTriviaProvider;
use Keel\App\Services\Trivia\GameService;
use Keel\App\Services\Trivia\TriviaProviders;
use Keel\Core\Database;
use Tests\Support\FakeGeocodingProvider;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeRoutingProvider;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;
use Tests\TestCase;

/**
 * Road Battle through the app: setup, rounds, the rules the server applies to callouts,
 * scoring and streaks, targeted questions, disputes, interruptions and the end of a game.
 */
class BattleFeatureTest extends TestCase
{
    private FakeTriviaProvider $trivia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trivia = new FakeTriviaProvider();
        // Rounds come from the questions each test puts in the bank, unless a test lets it write.
        $this->trivia->writesNothing = true;
        TriviaProviders::useForTesting($this->trivia);
        GeocodingProviders::useForTesting(new FakeGeocodingProvider([
            new PlaceResult('Park City', 'Summit County, Utah', 40.6461, -111.498, town: 'Park City', county: 'Summit County', state: 'Utah'),
        ]));
        LookAheadProviders::useForTesting(new FakeWeatherProvider(), new FakeTrafficProvider(), (new FakePlaceSource())->add('landmark', 40.70, -111.60, ['natural' => 'water', 'water' => 'reservoir'], 'Jordanelle Reservoir'));
    }

    protected function tearDown(): void
    {
        GeocodingProviders::useForTesting(null);

        parent::tearDown();
    }

    private function headers(): array
    {
        return ['X-CSRF-Token' => $this->csrfToken()];
    }

    private static function players(array $names = ['Emily', 'Santos', 'Alex', 'Mia']): array
    {
        return array_map(static fn (string $name): array => ['name' => $name, 'nicknames' => '', 'age_group' => 'adult'], $names);
    }

    /** A question in the bank every round can use: general, medium, for adults. */
    private static function bank(string $answer = 'Lake Superior', array $overrides = []): int
    {
        return TriviaQuestion::create($overrides + [
            'region_key' => 'general',
            'anchor_type' => 'general',
            'anchor_ref' => null,
            'category' => 'geography',
            'difficulty' => 'medium',
            'age_group' => 'adult',
            'question' => 'Which Great Lake is the largest, number ' . bin2hex(random_bytes(3)) . '?',
            'answer' => $answer,
            'accepted_answers' => [],
            'fact' => 'It holds about ten percent of the world\'s fresh surface water.',
            'confidence' => 0.95,
            'model' => 'test',
        ]);
    }

    /** @return array{0: array, 1: array} the user and the game's state */
    private function standaloneGame(array $names = ['Emily', 'Santos', 'Alex', 'Mia'], string $rounds = '10'): array
    {
        $user = $this->actingAs();
        $response = $this->post('/battle', [
            '_csrf' => $this->csrfToken(),
            'place' => 'Park City',
            'players' => self::players($names),
            'round_limit' => $rounds,
            'theme' => 'mixed',
            'speech_notice' => '1',
        ]);

        self::assertSame(302, $response->status, $response->body);
        $id = (int) Database::connection()->query('SELECT MAX(id) FROM games')->fetchColumn();
        $state = $this->getJson("/api/battle/{$id}")->json();

        return [$user, $state];
    }

    private function nextRound(int $gameId, array $body = []): array
    {
        $response = $this->postJson("/api/battle/{$gameId}/rounds", $body, $this->headers());
        self::assertContains($response->status, [200, 201], $response->body);

        return $response->json();
    }

    private function resolve(int $gameId, int $roundId, array $callouts, bool $final = true): array
    {
        $response = $this->postJson("/api/battle/{$gameId}/rounds/{$roundId}/resolve", ['callouts' => $callouts, 'transcript' => 'what was heard', 'final' => $final], $this->headers());
        self::assertSame(200, $response->status, $response->body);

        return $response->json();
    }

    private static function player(array $state, string $name): array
    {
        foreach ($state['players'] as $player) {
            if ($player['name'] === $name) {
                return $player;
            }
        }

        self::fail("No player {$name}");
    }

    public function testTheSetupPageAsksOnceAboutTheSpeechService(): void
    {
        $user = $this->actingAs();

        $page = $this->get('/battle/new');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-speech-notice', $page->body);
        self::assertStringContainsString("Google's speech service", html_entity_decode($page->body, ENT_QUOTES));
        self::assertStringContainsString('data-mic-test', $page->body);

        $this->post('/settings/speech-notice', ['_csrf' => $this->csrfToken()]);
        self::assertNotNull(User::find((int) $user['id'])['speech_notice_ack_at']);
        self::assertStringNotContainsString('data-speech-notice', $this->get('/battle/new')->body);
    }

    public function testAStandaloneGameIsPlacedByTheTownTypedWithNoCoordinatesKept(): void
    {
        [$user, $state] = $this->standaloneGame();
        $game = Game::findForUser($state['game']['id'], (int) $user['id']);

        self::assertSame('Park City, Utah', $game['place_label']);
        self::assertSame('setup', $game['status']);
        self::assertSame(['Emily', 'Santos', 'Alex', 'Mia'], array_column($state['players'], 'name'));
        self::assertSame('Summit County', $game['context']['county']);
        self::assertNotNull(User::find((int) $user['id'])['speech_notice_ack_at'], 'The notice was acknowledged with the form.');

        $stored = (string) Database::connection()->query('SELECT context_json FROM games')->fetchColumn();
        self::assertStringNotContainsString('40.64', $stored, 'No coordinates in the game.');
        self::assertStringNotContainsString('lat', $stored);

        $page = $this->get('/battle/' . $state['game']['id']);
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-battle=', $page->body);
        self::assertStringContainsString('data-rb-scores', $page->body);
    }

    public function testSetupIsChecked(): void
    {
        $this->actingAs();

        $response = $this->post('/battle', ['_csrf' => $this->csrfToken(), 'place' => 'Nowhere At All', 'players' => [['name' => '', 'nicknames' => '']], 'round_limit' => '7']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('Add at least one player.', $response->body);
        self::assertStringContainsString('Choose 10, 20 or endless.', $response->body);

        $response = $this->post('/battle', ['_csrf' => $this->csrfToken(), 'place' => 'Nowhere At All', 'players' => self::players(['Emily']), 'round_limit' => '10', 'speech_notice' => '1']);
        self::assertSame(422, $response->status);
        self::assertStringContainsString('couldn', html_entity_decode($response->body, ENT_QUOTES));

        $response = $this->post('/battle', ['_csrf' => $this->csrfToken(), 'place' => 'Park City', 'players' => self::players(['Emily', 'emily']), 'round_limit' => '10']);
        self::assertStringContainsString('can&#039;t share a name', $response->body);
    }

    public function testAnotherUsersGameIsNotFound(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        $this->actingAs();

        self::assertSame(404, $this->get("/battle/{$id}")->status);
        self::assertSame(404, $this->getJson("/api/battle/{$id}")->status);
        self::assertSame(404, $this->postJson("/api/battle/{$id}/rounds", [], $this->headers())->status);
        self::assertSame(404, $this->postJson("/api/battle/{$id}/end", [], $this->headers())->status);
    }

    public function testRoundsTakeOnlyProgressNeverAPosition(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];

        $response = $this->postJson("/api/battle/{$id}/rounds", ['lat' => 40.6, 'lng' => -111.5], $this->headers());

        self::assertSame(422, $response->status);
        self::assertSame('Send only progress_m.', $response->json()['error']);
    }

    public function testTheFirstCorrectCalloutWinsAndAWrongOneLocksThatPlayerOut(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        self::bank();
        $round = $this->nextRound($id)['round'];
        $santos = self::player($state, 'Santos')['id'];
        $emily = self::player($state, 'Emily')['id'];

        // Santos is wrong first; his second try doesn't count, even though it's right.
        $result = $this->resolve($id, $round['id'], [
            ['player_id' => $santos, 'answer' => 'lake michigan'],
            ['player_id' => $santos, 'answer' => 'lake superior'],
            ['player_id' => $emily, 'answer' => 'superior'],
        ]);

        self::assertTrue($result['resolved']);
        self::assertSame('correct', $result['outcome']);
        self::assertSame($emily, $result['winner_player_id']);
        self::assertSame(150, $result['points'], 'Medium: 150.');
        self::assertSame(150, self::player($result, 'Emily')['score']);
        self::assertSame(0, self::player($result, 'Santos')['score']);

        $row = Game::round($round['id'], $id, (int) Game::findForUser($id, (int) $_SESSION['user_id'])['user_id']);
        self::assertSame('what was heard', $row['transcript']);

        // Retrying the same request answers the same result and changes nothing.
        $again = $this->resolve($id, $round['id'], [['player_id' => $santos, 'answer' => 'lake superior']]);
        self::assertSame($emily, $again['winner_player_id']);
        self::assertSame(150, self::player($again, 'Emily')['score']);
    }

    public function testWithNoWinnerYetTheRoundStaysOpenUntilTheWindowCloses(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        self::bank();
        $round = $this->nextRound($id)['round'];
        $santos = self::player($state, 'Santos')['id'];

        $open = $this->resolve($id, $round['id'], [['player_id' => $santos, 'answer' => 'lake erie']], false);
        self::assertFalse($open['resolved']);
        self::assertSame([$santos], $open['locked']);

        $closed = $this->resolve($id, $round['id'], [['player_id' => $santos, 'answer' => 'lake erie']], true);
        self::assertTrue($closed['resolved']);
        self::assertSame('no_answer', $closed['outcome']);
    }

    public function testAnUncertainAnswerGoesToTheJudge(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        self::bank('Abraham Lincoln');
        $round = $this->nextRound($id)['round'];
        $this->trivia->judgeWith(['abe lincoln' => true]);

        $result = $this->resolve($id, $round['id'], [['player_id' => self::player($state, 'Mia')['id'], 'answer' => 'abe lincoln']]);

        self::assertSame('correct', $result['outcome']);
        self::assertSame('judge', $result['judged'][0]['by']);
        self::assertCount(1, $this->trivia->judged);
    }

    public function testAJudgeTimeoutCountsAsWrongAndADisputeAwardsThePoints(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        self::bank('Abraham Lincoln');
        $round = $this->nextRound($id)['round'];
        $mia = self::player($state, 'Mia')['id'];
        $this->trivia->judgeWith(['abe lincoln' => null]);

        $result = $this->resolve($id, $round['id'], [['player_id' => $mia, 'answer' => 'abe lincoln']]);
        self::assertSame('no_answer', $result['outcome']);
        self::assertSame($mia, $result['timeout_player_id']);
        self::assertSame('timeout', $result['judged'][0]['by']);

        $dispute = $this->postJson("/api/battle/{$id}/dispute", [], $this->headers())->json();
        self::assertSame('awarded', $dispute['kind']);
        self::assertSame(150, self::player($dispute, 'Mia')['score']);
        self::assertSame(0, TriviaQuestion::find($round === [] ? 0 : (int) Database::connection()->query('SELECT trivia_question_id FROM game_rounds')->fetchColumn())['flag_count'], 'Not the question\'s fault.');
    }

    public function testScoringAndStreaks(): void
    {
        self::assertSame(100, GameService::points('easy', 1));
        self::assertSame(150, GameService::points('medium', 3));
        self::assertSame(200, GameService::points('medium', 4));
        self::assertSame(250, GameService::points('medium', 5));
        self::assertSame(400, GameService::points('hard', 7));
        self::assertSame(400, GameService::points('hard', 12), 'The bonus stops at +200.');

        [, $state] = $this->standaloneGame(['Emily', 'Santos'], 'endless');
        $id = $state['game']['id'];
        $emily = self::player($state, 'Emily')['id'];
        $santos = self::player($state, 'Santos')['id'];
        $scores = [];

        foreach ([$emily, $emily, $emily, $emily, $santos] as $winner) {
            self::bank();
            $round = $this->nextRound($id)['round'];
            $result = $this->resolve($id, $round['id'], [['player_id' => $winner, 'answer' => 'lake superior']]);
            $scores[] = [self::player($result, 'Emily')['streak'], self::player($result, 'Emily')['score']];
        }

        self::assertSame([[1, 150], [2, 300], [3, 450], [4, 650], [0, 650]], $scores, 'The 4th in a row earns +50; Santos winning ends the streak.');
        self::assertSame(4, self::player($result, 'Emily')['best_streak']);
    }

    public function testFiveInARowEarnsAHardQuestionOnlyThatPlayerCanWin(): void
    {
        [$user, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        $alex = self::player($state, 'Alex')['id'];
        $emily = self::player($state, 'Emily')['id'];

        for ($i = 0; $i < 5; $i++) {
            self::bank();
            $round = $this->nextRound($id)['round'];
            $this->resolve($id, $round['id'], [['player_id' => $alex, 'answer' => 'lake superior']]);
        }

        self::bank('Kings Peak', ['difficulty' => 'hard', 'question' => 'What is the highest peak in Utah?']);
        $next = $this->nextRound($id)['round'];

        self::assertSame($alex, $next['target_player_id']);
        self::assertSame('hard', $next['difficulty']);
        self::assertStringContainsString("Alex has five in a row. This one's for Alex, hard question.", $next['intro']);

        $result = $this->resolve($id, $next['id'], [
            ['player_id' => $emily, 'answer' => 'kings peak'],
            ['player_id' => $alex, 'answer' => 'kings peak'],
        ]);

        self::assertSame($alex, $result['winner_player_id'], 'Emily answered first, but only Alex counts.');
        self::assertSame(350, $result['points'], 'Hard 200, plus 150 for the 6th in a row.');
        self::assertSame(0, self::player($result, 'Emily')['score']);
        self::assertSame((int) $user['id'], (int) Game::findForUser($id, (int) $user['id'])['user_id']);
    }

    public function testUntargetedQuestionsUseTheYoungestPlayersLevel(): void
    {
        $this->trivia->writesNothing = false;
        $user = $this->actingAs();
        $this->post('/battle', [
            '_csrf' => $this->csrfToken(),
            'place' => 'Park City',
            'players' => [['name' => 'Dad', 'age_group' => 'adult'], ['name' => 'Ana', 'age_group' => 'kid']],
            'round_limit' => '10',
            'speech_notice' => '1',
        ]);
        $id = (int) Database::connection()->query('SELECT MAX(id) FROM games')->fetchColumn();

        $round = $this->nextRound($id)['round'];

        self::assertSame('easy', $round['difficulty']);
        self::assertSame('kid', $this->trivia->briefs[0]['brief']->ageGroup);
        self::assertSame('location', $this->trivia->briefs[0]['brief']->kind, 'Round 1 is a location round.');
        self::assertSame('Summit County', $this->trivia->briefs[0]['brief']->context->county);
        self::assertNotNull(Game::findForUser($id, (int) $user['id']));
    }

    public function testAnInterruptedRoundIsAskedAgainWithTheSameQuestion(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        self::bank();
        self::bank('Lake Huron');
        $first = $this->nextRound($id)['round'];

        $this->postJson("/api/battle/{$id}/rounds/{$first['id']}/interrupt", [], $this->headers());
        $again = $this->nextRound($id);

        self::assertTrue($again['repeat']);
        self::assertNotSame($first['id'], $again['round']['id']);
        self::assertSame($first['question'], $again['round']['question']);
        self::assertSame($first['number'], $again['round']['number']);
    }

    public function testASkippedRoundGetsANewQuestionWithTheSameNumber(): void
    {
        [, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        self::bank();
        self::bank('Lake Huron');
        $first = $this->nextRound($id)['round'];

        $this->postJson("/api/battle/{$id}/rounds/{$first['id']}/skip", [], $this->headers());
        $next = $this->nextRound($id)['round'];

        self::assertNotSame($first['question'], $next['question']);
        self::assertSame(1, $next['number']);
    }

    public function testADisputeFlagsTheQuestionAndTakesThePointsBack(): void
    {
        [$user, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        $question = self::bank();
        $round = $this->nextRound($id)['round'];
        $this->resolve($id, $round['id'], [['player_id' => self::player($state, 'Emily')['id'], 'answer' => 'lake superior']]);

        $dispute = $this->postJson("/api/battle/{$id}/dispute", [], $this->headers());
        self::assertSame(200, $dispute->status);
        self::assertSame('flagged', $dispute->json()['kind']);
        self::assertSame(0, self::player($dispute->json(), 'Emily')['score']);
        self::assertSame(0, self::player($dispute->json(), 'Emily')['streak']);
        self::assertStringContainsString("Emily's 150 points are taken back", $dispute->json()['message']);
        self::assertSame(1, TriviaQuestion::find($question)['flag_count']);

        self::assertSame(409, $this->postJson("/api/battle/{$id}/dispute", [], $this->headers())->status, 'Once per round.');

        // Two more users dispute it: three disputes take it out of use.
        foreach ([1, 2] as $n) {
            [, $other] = $this->standaloneGame();
            $this->nextRound($other['game']['id']);
            $openRound = (int) Database::connection()->query("SELECT MAX(id) FROM game_rounds")->fetchColumn();
            self::assertSame($question, (int) Database::connection()->query("SELECT trivia_question_id FROM game_rounds WHERE id = {$openRound}")->fetchColumn(), "user {$n} got it too");
            $this->resolve($other['game']['id'], $openRound, []);
            $this->postJson("/api/battle/{$other['game']['id']}/dispute", [], $this->headers());
        }

        $flagged = TriviaQuestion::find($question);
        self::assertSame(3, $flagged['flag_count']);
        self::assertSame('flagged', $flagged['status']);

        // Nobody is asked it again.
        [, $fresh] = $this->standaloneGame();
        self::bank('Lake Huron');
        $next = $this->nextRound($fresh['game']['id'])['round'];
        self::assertNotSame($flagged['question'], $next['question']);
        self::assertNotNull(Game::findForUser($id, (int) $user['id']));
    }

    public function testOneUserDisputingTheSameQuestionTwiceCountsOnce(): void
    {
        [$user] = $this->standaloneGame(['Emily']);
        $question = self::bank();

        foreach ([1, 2] as $n) {
            $id = (int) Game::create((int) $user['id'], ['round_limit' => 10], [['name' => 'Emily', 'aliases' => [], 'age_group' => 'adult']]);
            $round = Game::createRound($id, (int) $user['id'], ['trivia_question_id' => $question, 'round_number' => 1]);
            $this->resolve($id, $round, []);
            $this->postJson("/api/battle/{$id}/dispute", [], $this->headers());
        }

        self::assertSame(1, TriviaQuestion::find($question)['flag_count']);
    }

    public function testEndingAGameDeletesTranscriptsAndKeepsTheResults(): void
    {
        [$user, $state] = $this->standaloneGame(['Emily', 'Santos'], '10');
        $id = $state['game']['id'];
        $emily = self::player($state, 'Emily')['id'];

        foreach ([1, 2, 3] as $n) {
            self::bank();
            $round = $this->nextRound($id)['round'];
            $this->resolve($id, $round['id'], [['player_id' => $emily, 'answer' => 'lake superior']]);
        }

        self::bank();
        $this->nextRound($id); // Left open: it closes as skipped.
        self::assertSame(3, (int) Database::connection()->query("SELECT COUNT(*) FROM game_rounds WHERE transcript IS NOT NULL")->fetchColumn());

        $summary = $this->postJson("/api/battle/{$id}/end", [], $this->headers())->json()['summary'];

        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM game_rounds WHERE transcript IS NOT NULL')->fetchColumn());
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM game_rounds WHERE outcome IS NULL')->fetchColumn());
        self::assertSame('finished', Game::findForUser($id, (int) $user['id'])['status']);
        self::assertSame('Emily', $summary['winners'][0]['name']);
        self::assertSame(450, $summary['winners'][0]['score']);
        self::assertSame(['player_id' => $emily, 'name' => 'Emily', 'streak' => 3], $summary['best_streak']);
        self::assertCount(3, $summary['facts'], 'Three questions, three facts.');
        self::assertSame(3, $summary['game']['rounds_played']);

        $page = $this->get("/battle/{$id}");
        self::assertStringContainsString('Emily wins!', $page->body);
        self::assertStringContainsString('Things you learned', $page->body);
        self::assertSame(409, $this->postJson("/api/battle/{$id}/rounds", [], $this->headers())->status);
    }

    public function testTheRoundLimitEndsTheGame(): void
    {
        [, $state] = $this->standaloneGame(['Emily'], '10');
        $id = $state['game']['id'];
        $emily = self::player($state, 'Emily')['id'];

        for ($i = 0; $i < 10; $i++) {
            self::bank();
            $round = $this->nextRound($id)['round'];
            $result = $this->resolve($id, $round['id'], [['player_id' => $emily, 'answer' => 'nope']]);
        }

        self::assertTrue($result['game_over']);
        $finished = $this->nextRound($id);
        self::assertTrue($finished['finished']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM game_rounds WHERE transcript IS NOT NULL')->fetchColumn());
    }

    public function testStartingAnotherGameEndsTheLastOne(): void
    {
        [$user, $first] = $this->standaloneGame();
        self::bank();
        $round = $this->nextRound($first['game']['id'])['round'];
        $this->resolve($first['game']['id'], $round['id'], []);

        $this->post('/battle', ['_csrf' => $this->csrfToken(), 'place' => 'Park City', 'players' => self::players(['Emily']), 'round_limit' => '10']);

        self::assertSame('finished', Game::findForUser($first['game']['id'], (int) $user['id'])['status']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM game_rounds WHERE transcript IS NOT NULL')->fetchColumn());
    }

    /* --- On a drive --------------------------------------------------------------- */

    /** @return array{0: int, 1: int} user id, drive id */
    private function drive(): array
    {
        $fake = new FakeRoutingProvider();
        $fake->addRoute(2157, 53300, static fn (float $d): float => 1300 + min($d, 15000) * 0.06, ['hasHighway' => true]);
        RoutingProviders::useForTesting($fake);

        $user = $this->actingAs();
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'Mine', 'type' => 'car', 'length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500], true);
        $plan = $this->postJson('/api/routes', [
            'origin' => ['lat' => 40.7608, 'lng' => -111.891],
            'destination' => ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'],
            'vehicle_id' => $vehicleId,
        ], $this->headers())->json();
        $option = $plan['options'][0];
        $start = $this->postJson('/api/navigation/start', [
            'origin' => ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'],
            'destination' => ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'],
            'vehicle_id' => $vehicleId,
            'label' => $option['label'],
            'polyline' => $option['polyline'],
        ], $this->headers());
        self::assertSame(201, $start->status, $start->body);

        return [(int) $user['id'], (int) $start->json()['session']['id']];
    }

    public function testADriveGameTakesItsPlaceFromProgressAlone(): void
    {
        $this->trivia->writesNothing = false;
        [$userId, $sessionId] = $this->drive();
        $created = $this->postJson('/api/battle', ['navigation_session_id' => $sessionId, 'players' => self::players(['Emily', 'Santos']), 'round_limit' => '20', 'theme' => 'nature', 'speech_notice' => true], $this->headers());

        self::assertSame(201, $created->status, $created->body);
        $id = $created->json()['game']['id'];
        self::assertSame($sessionId, $created->json()['game']['navigation_session_id']);
        self::assertSame(20, $created->json()['game']['round_limit']);

        // 5 miles in: the reservoir (about 14 miles on, 1 mile off the line) is in reach.
        $round = $this->nextRound($id, ['progress_m' => 8000])['round'];
        $brief = $this->trivia->briefs[0]['brief'];

        self::assertSame('location', $brief->kind);
        self::assertSame('nature', $brief->category, 'Themed.');
        self::assertSame('Park City', $brief->context->town);
        self::assertSame('Utah', $brief->context->state);
        self::assertSame('Jordanelle Reservoir', $brief->context->landmarks[0]['name']);
        self::assertGreaterThan(0, $brief->context->landmarks[0]['ahead_m']);
        self::assertStringContainsString("You're about", $round['intro'], 'A question about something ahead says how far it is.');
        self::assertStringContainsString('miles from Jordanelle Reservoir', $round['intro']);

        $page = $this->get("/navigate/{$sessionId}");
        self::assertStringContainsString('data-battle-open', $page->body);
        self::assertStringContainsString('&quot;battle&quot;', $page->body);
        self::assertStringContainsString('data-rb-pause', $page->body);

        // Ending the drive ends the game.
        $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'completed', 'distance_driven_m' => 1000], $this->headers());
        self::assertSame('finished', Game::findForUser($id, $userId)['status']);
    }

    public function testBothGameScreensGetThePausedListeningLimit(): void
    {
        [, $sessionId] = $this->drive();
        self::assertStringContainsString('"paused_listen_seconds":120', html_entity_decode($this->get("/navigate/{$sessionId}")->body, ENT_QUOTES), 'The driving view: two minutes by default.');

        // A standalone game (another user: the helper signs one in).
        [, $state] = $this->standaloneGame();
        $standalone = fn (): string => html_entity_decode($this->get('/battle/' . $state['game']['id'])->body, ENT_QUOTES);

        self::assertStringContainsString('"paused_listen_seconds":120', $standalone(), 'Two minutes by default.');

        $_ENV['TRIVIA_PAUSED_LISTEN_SECONDS'] = $_SERVER['TRIVIA_PAUSED_LISTEN_SECONDS'] = '45';

        try {
            self::assertStringContainsString('"paused_listen_seconds":45', $standalone());
        } finally {
            unset($_ENV['TRIVIA_PAUSED_LISTEN_SECONDS'], $_SERVER['TRIVIA_PAUSED_LISTEN_SECONDS']);
        }
    }

    public function testEndingTheGameWhileTheNextRoundIsBeingWrittenStoresAndCountsNothing(): void
    {
        [$user, $state] = $this->standaloneGame();
        $id = $state['game']['id'];
        $userId = (int) $user['id'];
        $this->trivia->writesNothing = false;
        $usageBefore = \Keel\App\Models\TriviaUsage::today($userId);

        // The batch is "being written" when the end request comes in.
        $this->trivia->whileWriting = static function () use ($id, $userId): void {
            (new GameService())->finish(Game::findForUser($id, $userId), $userId);
        };

        $response = $this->postJson("/api/battle/{$id}/rounds", [], $this->headers());

        self::assertSame(200, $response->status, $response->body);
        self::assertTrue($response->json()['finished']);
        self::assertCount(1, $this->trivia->briefs, 'The writer was asked...');
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM trivia_questions')->fetchColumn(), '...but nothing it wrote was kept.');
        self::assertSame($usageBefore, \Keel\App\Models\TriviaUsage::today($userId), 'And it is not counted.');
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM game_rounds')->fetchColumn(), 'No round.');
    }

    public function testNoRoundIsAddedToAGameThatHasEnded(): void
    {
        [$user, $state] = $this->standaloneGame();
        $question = self::bank();
        Game::finish($state['game']['id'], (int) $user['id']);

        self::assertNull(Game::createRound($state['game']['id'], (int) $user['id'], ['trivia_question_id' => $question, 'round_number' => 1]));
    }

    public function testAStandaloneGameUsesTheCountysLandmarkQuestionsBeforeWritingAny(): void
    {
        // In Summit County but not among the game's nearest landmarks (only Jordanelle is).
        $eccles = TriviaQuestion::create([
            'region_key' => 'utah:summit-county', 'anchor_type' => 'landmark', 'anchor_ref' => 'osm:node9341861691',
            'category' => 'sports', 'difficulty' => 'medium', 'age_group' => 'adult',
            'question' => 'The Eccles Olympic museum celebrates the 2002 Winter Olympics, hosted by which Utah city?',
            'answer' => 'Salt Lake City', 'accepted_answers' => ['SLC'], 'fact' => 'A fact.', 'confidence' => 0.92, 'model' => 'test',
        ]);
        [, $state] = $this->standaloneGame(['Emily', 'Santos']);

        $round = $this->nextRound($state['game']['id']);

        self::assertTrue($round['round']['location'], 'Round 1 is a location round.');
        self::assertSame('county', $round['tier']);
        self::assertSame('bank', $round['source']);
        self::assertStringContainsString('Eccles', $round['round']['question']);
        self::assertSame([], $this->trivia->briefs, 'Nothing was written.');
        self::assertNotNull(TriviaQuestion::find($eccles));
    }

    public function testADriveGameNeedsTheUsersActiveDrive(): void
    {
        [, $sessionId] = $this->drive();
        $this->actingAs();

        $response = $this->postJson('/api/battle', ['navigation_session_id' => $sessionId, 'players' => self::players(['Emily']), 'speech_notice' => true], $this->headers());

        self::assertSame(404, $response->status);
    }

    public function testASetupWithoutTheSpeechNoticeIsRefusedUntilAcknowledged(): void
    {
        [, $sessionId] = $this->drive();

        $response = $this->postJson('/api/battle', ['navigation_session_id' => $sessionId, 'players' => self::players(['Emily'])], $this->headers());

        self::assertSame(422, $response->status);
        self::assertArrayHasKey('speech_notice', $response->json()['errors']);
    }
}
