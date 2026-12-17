<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\Game;
use Keel\App\Models\TriviaQuestion;
use Keel\App\Models\TriviaUsage;
use Keel\App\Services\Trivia\FakeTriviaProvider;
use Keel\App\Services\Trivia\LocationContext;
use Keel\App\Services\Trivia\TriviaBrief;
use Keel\App\Services\Trivia\TriviaQuestionValidator;
use Keel\App\Services\Trivia\TriviaService;
use Keel\Core\Database;
use Tests\TestCase;

/**
 * Picking and writing questions with the fake writer: the bank first (never a question the
 * user has had), then a validated batch, within the daily cap.
 */
class TriviaServiceTest extends TestCase
{
    private FakeTriviaProvider $fake;
    private TriviaService $service;
    private int $userId;
    private int $gameId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeTriviaProvider();
        $this->service = new TriviaService($this->fake);
        $this->userId = (int) $this->createUser()['id'];
        $this->gameId = (int) Game::create($this->userId, ['round_limit' => 10], [['name' => 'Emily', 'aliases' => [], 'age_group' => 'adult']]);
    }

    protected function tearDown(): void
    {
        $_ENV['TRIVIA_DAILY_QUESTION_LIMIT'] = $_SERVER['TRIVIA_DAILY_QUESTION_LIMIT'] = '200';

        parent::tearDown();
    }

    private static function context(): LocationContext
    {
        return new LocationContext(LocationContext::DRIVE, 'Park City', 'Summit County', 'Utah', [
            ['ref' => 'osm:relation22', 'name' => 'Jordanelle Reservoir', 'kind' => 'reservoir', 'ahead_m' => 16000.0],
        ], ['name' => 'Heber City', 'ahead_m' => 24000.0]);
    }

    private static function item(array $overrides = []): array
    {
        return $overrides + [
            'question' => 'Which state is home to the Great Salt Lake?',
            'answer' => 'Utah',
            'accepted_answers' => ['UT'],
            'fact' => 'The Great Salt Lake is the largest saltwater lake in the Western Hemisphere.',
            'category' => 'geography',
            'difficulty' => 'medium',
            'confidence' => 0.95,
            'anchor' => ['type' => 'state', 'name' => 'Utah'],
        ];
    }

    private static function stored(array $overrides = []): int
    {
        return TriviaQuestion::create($overrides + [
            'region_key' => 'general',
            'anchor_type' => 'general',
            'anchor_ref' => null,
            'category' => 'science',
            'difficulty' => 'medium',
            'age_group' => 'adult',
            'question' => 'Question ' . bin2hex(random_bytes(4)) . '?',
            'answer' => 'Answer',
            'accepted_answers' => [],
            'fact' => 'A fact.',
            'confidence' => 0.9,
            'model' => 'test',
        ]);
    }

    private function askedInAnEarlierGame(int $questionId): void
    {
        $earlier = (int) Game::create($this->userId, ['round_limit' => 10], [['name' => 'Emily', 'aliases' => [], 'age_group' => 'adult']]);
        Game::createRound($earlier, $this->userId, ['trivia_question_id' => $questionId, 'round_number' => 1]);
    }

    public function testReusePicksAnUnusedActiveQuestionFirst(): void
    {
        $seen = self::stored(['question' => 'Seen before?']);
        $this->askedInAnEarlierGame($seen);
        $flagged = self::stored(['question' => 'Flagged?']);
        Database::connection()->exec("UPDATE trivia_questions SET status = 'flagged' WHERE id = {$flagged}");
        self::stored(['question' => 'Unsure?', 'confidence' => 0.7]);
        self::stored(['question' => 'Too hard?', 'difficulty' => 'hard']);
        self::stored(['question' => 'For kids?', 'age_group' => 'kid']);
        $often = self::stored(['question' => 'Asked a lot?']);
        Database::connection()->exec("UPDATE trivia_questions SET times_used = 9 WHERE id = {$often}");
        $fresh = self::stored(['question' => 'Fresh?']);

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertSame($fresh, $picked['id'], 'Unused by this user, active, sure, right level, least used.');
        self::assertSame('bank', $this->service->lastPick['source']);
        self::assertSame([], $this->fake->briefs, 'Nothing is written while the bank has one.');
    }

    public function testAQuestionAskedThisGameIsNeverPickedAgain(): void
    {
        $only = self::stored();
        Game::createRound($this->gameId, $this->userId, ['trivia_question_id' => $only, 'round_number' => 1]);
        $this->fake->queue('{"questions": []}');

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertNull($picked);
    }

    public function testWithNothingNewLeftAnEarlierGamesQuestionIsUsed(): void
    {
        $seen = self::stored();
        $this->askedInAnEarlierGame($seen);
        $this->fake->queue('{"questions": []}');

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertSame($seen, $picked['id']);
        self::assertSame('repeat', $this->service->lastPick['source']);
    }

    public function testABatchIsWrittenWhenTheBankHasNothingAndBadItemsAreDropped(): void
    {
        $long = 'Which of the many beautiful and historic mountain towns in this part of the state, famous for skiing and an old silver mine and a film festival, hosted several events of the 2002 Winter Olympic Games?';
        self::assertGreaterThan(30, TriviaQuestionValidator::words($long));

        $this->fake->queue((string) json_encode(['questions' => [
            self::item(),
            self::item(['question' => 'Who was Utah\'s first governor?', 'confidence' => 0.6]),
            self::item(['question' => $long]),
            self::item(['question' => 'When did the Civil War happen?', 'answer' => '1861-1865']),
            self::item(['question' => 'What is the best ski resort in Utah?', 'answer' => 'Alta']),
            ['question' => 'Missing everything else?'],
            'not an object',
            self::item(['question' => 'Which reservoir is coming up?', 'answer' => 'Jordanelle', 'anchor' => ['type' => 'landmark', 'name' => 'Jordanelle Reservoir']]),
        ]]));

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::LOCATION, 'medium', 'adult', null, self::context()));

        self::assertNotNull($picked);
        self::assertSame('generated', $this->service->lastPick['source']);
        self::assertSame(2, $this->service->lastPick['generated']);
        self::assertCount(6, $this->service->lastPick['dropped']);
        self::assertSame(2, (int) Database::connection()->query('SELECT COUNT(*) FROM trivia_questions')->fetchColumn());

        $landmark = Database::connection()->query("SELECT * FROM trivia_questions WHERE answer = 'Jordanelle'")->fetch();
        self::assertSame('landmark', $landmark['anchor_type']);
        self::assertSame('osm:relation22', $landmark['anchor_ref']);
        self::assertSame('utah:summit-county', $landmark['region_key']);

        $state = Database::connection()->query("SELECT * FROM trivia_questions WHERE answer = 'Utah'")->fetch();
        self::assertSame(['place', 'utah'], [$state['anchor_type'], $state['region_key']]);
        self::assertSame('fake-trivia', $state['model']);

        $brief = $this->fake->briefs[0]['brief'];
        self::assertSame(5, $this->fake->briefs[0]['count']);
        self::assertSame(TriviaBrief::LOCATION, $brief->kind);
    }

    public function testMalformedJsonStoresNothing(): void
    {
        $this->fake->queue('Sure! Here are some questions: [oops');

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertNull($picked);
        self::assertSame(['malformed: not a JSON list of questions'], $this->service->lastPick['dropped']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM trivia_questions')->fetchColumn());
    }

    public function testAFencedJsonAnswerIsStillRead(): void
    {
        $this->fake->queue("```json\n" . json_encode(['questions' => [self::item(['anchor' => ['type' => 'general', 'name' => '']])]]) . "\n```");

        self::assertNotNull($this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult')));
    }

    public function testALandmarkTheContextDoesNotListBecomesACountyQuestion(): void
    {
        $this->fake->queue((string) json_encode(['questions' => [self::item(['anchor' => ['type' => 'landmark', 'name' => 'Somewhere Else']])]]));

        $this->service->generate($this->userId, new TriviaBrief(TriviaBrief::LOCATION, 'medium', 'adult', null, self::context()));

        $row = Database::connection()->query('SELECT * FROM trivia_questions')->fetch();
        self::assertSame(['place', 'utah:summit-county', 'Summit County'], [$row['anchor_type'], $row['region_key'], $row['anchor_ref']]);
    }

    public function testGenerationStopsAtTheDailyCap(): void
    {
        $_ENV['TRIVIA_DAILY_QUESTION_LIMIT'] = $_SERVER['TRIVIA_DAILY_QUESTION_LIMIT'] = '10';
        $brief = new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult');

        $this->service->generate($this->userId, $brief);
        $this->service->generate($this->userId, $brief);
        $third = $this->service->generate($this->userId, $brief);

        self::assertSame([], $third);
        self::assertTrue($this->service->lastPick['capped']);
        self::assertCount(2, $this->fake->briefs, 'The writer is not asked past the cap.');
        self::assertSame(10, TriviaUsage::today($this->userId));

        // Another user has their own allowance.
        $other = (int) $this->createUser()['id'];
        self::assertNotSame([], $this->service->generate($other, $brief));
    }

    public function testTheSameQuestionWrittenForAnotherLevelIsStoredForThatLevel(): void
    {
        $item = (string) json_encode(['questions' => [self::item(['anchor' => ['type' => 'general', 'name' => ''], 'difficulty' => 'medium'])]]);
        $this->fake->queue($item, $item);

        $teen = $this->service->generate($this->userId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'teen'));
        $adult = $this->service->generate($this->userId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertNotSame($teen, $adult);
        self::assertSame(['teen', 'adult'], [TriviaQuestion::find($teen[0])['age_group'], TriviaQuestion::find($adult[0])['age_group']]);
    }

    public function testGenerationIsThrottledSoARetryLoopCantSpendTheDay(): void
    {
        $brief = new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult');

        foreach ([1, 2, 3, 4] as $n) {
            $this->service->generate($this->userId, $brief);
        }

        self::assertTrue($this->service->lastPick['throttled']);
        self::assertCount(3, $this->fake->briefs, 'Three batches a minute.');
        self::assertSame(15, TriviaUsage::today($this->userId), 'The throttled call claimed nothing.');
    }

    public function testWithNothingAtTheRightLevelAnyLevelBeatsNoQuestion(): void
    {
        $kids = self::stored(['difficulty' => 'easy', 'age_group' => 'kid']);
        $this->fake->writesNothing = true;

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'hard', 'adult'));

        self::assertSame($kids, $picked['id']);
        self::assertSame('any_level', $this->service->lastPick['source']);
    }

    public function testReuseWidensFromNearbyToCountyToStateToGeneralBeforeWriting(): void
    {
        $this->fake->writesNothing = true;
        $brief = new TriviaBrief(TriviaBrief::LOCATION, 'medium', 'adult', null, self::context());
        $pick = fn (): ?array => $this->service->pick($this->userId, $this->gameId, $brief);
        $ask = fn (array $question) => Game::createRound($this->gameId, $this->userId, ['trivia_question_id' => $question['id'], 'round_number' => 1]);

        // A landmark question about somewhere else in the county (not one of the nearest landmarks).
        $county = self::stored(['region_key' => 'utah:summit-county', 'anchor_type' => 'landmark', 'anchor_ref' => 'osm:way999', 'question' => 'Which resort is far up the canyon?']);
        // Another county, same state.
        $state = self::stored(['region_key' => 'utah:wasatch-county', 'anchor_type' => 'town', 'anchor_ref' => 'Midway', 'question' => 'Which town has the crater?']);
        $general = self::stored(['question' => 'How many legs does a spider have?']);
        // Somewhere else entirely: never picked for Utah.
        self::stored(['region_key' => 'colorado:boulder-county', 'anchor_type' => 'town', 'anchor_ref' => 'Boulder', 'question' => 'Which city has the Flatirons?']);

        foreach ([[$county, 'county'], [$state, 'state'], [$general, 'general']] as [$expected, $tier]) {
            $question = $pick();
            self::assertSame($expected, $question['id'], $tier);
            self::assertSame($tier, $this->service->lastPick['tier']);
            self::assertSame('bank', $this->service->lastPick['source']);
            $ask($question);
        }

        self::assertSame([], $this->fake->briefs, 'Nothing was written while the bank had something.');

        // Nothing unused left in Utah, nothing general: now a batch is written.
        self::assertNull($pick());
        self::assertCount(1, $this->fake->briefs);
        self::assertSame(TriviaBrief::LOCATION, $this->fake->briefs[0]['brief']->kind);
    }

    public function testNearbyQuestionsComeBeforeTheRestOfTheCounty(): void
    {
        $this->fake->writesNothing = true;
        self::stored(['region_key' => 'utah:summit-county', 'anchor_type' => 'landmark', 'anchor_ref' => 'osm:way999', 'question' => 'Far landmark?']);
        $near = self::stored(['region_key' => 'utah:summit-county', 'anchor_type' => 'landmark', 'anchor_ref' => 'osm:relation22', 'question' => 'Jordanelle?']);

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::LOCATION, 'medium', 'adult', null, self::context()));

        self::assertSame($near, $picked['id']);
        self::assertSame('nearby', $this->service->lastPick['tier']);
    }

    public function testTheWriterIsToldWhatNotToRepeat(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            self::stored(['region_key' => $i % 2 ? 'utah:summit-county' : 'utah', 'anchor_type' => 'place', 'question' => "Question number {$i} is about a long list of words that goes well past the fourteen word cut off?"]);
        }

        self::stored(['region_key' => 'nevada', 'anchor_type' => 'place', 'question' => 'Not this region?']);
        $this->service->generate($this->userId, new TriviaBrief(TriviaBrief::LOCATION, 'medium', 'adult', null, self::context()));
        $avoid = $this->fake->briefs[0]['brief']->avoid;

        self::assertCount(30, $avoid, 'Up to 30.');
        self::assertStringEndsWith('…', $avoid[0], 'Shortened.');
        self::assertSame([], array_filter($avoid, static fn (string $s): bool => str_contains($s, 'Not this region')));

        $prompt = \Keel\App\Services\Trivia\ClaudeTriviaProvider::prompt($this->fake->briefs[0]['brief'], 5);
        self::assertStringContainsString('Do not repeat these topics:', $prompt);
        self::assertStringContainsString('- ' . $avoid[0], $prompt);
    }

    public function testARewordedRepeatOfAStoredQuestionIsRejectedAndLogged(): void
    {
        $sundance = self::stored([
            'region_key' => 'utah:summit-county',
            'anchor_type' => 'town',
            'anchor_ref' => 'Park City',
            'question' => 'Which famous independent film festival, long championed by Robert Redford, has been held in Park City every winter for decades?',
            'answer' => 'Sundance Film Festival',
            'accepted_answers' => ['Sundance', 'Sundance Festival'],
        ]);
        $this->fake->queue((string) json_encode(['questions' => [
            self::item([
                'question' => 'Which famous independent film festival, founded with help from Robert Redford, has filled Park City with movie fans every January for decades?',
                'answer' => 'Sundance',
                'anchor' => ['type' => 'town', 'name' => 'Park City'],
            ]),
            // Same answer, different topic: kept.
            self::item(['question' => 'Robert Redford played which outlaw, the name a Park City festival later borrowed?', 'answer' => 'Sundance', 'anchor' => ['type' => 'town', 'name' => 'Park City']]),
            // Different answer, alike wording: kept.
            self::item(['question' => 'Which famous ski resort, long championed by skiers, has been open in Park City every winter for decades?', 'answer' => 'Park City Mountain', 'anchor' => ['type' => 'town', 'name' => 'Park City']]),
        ]]));
        $log = tempnam(sys_get_temp_dir(), 'rb-log');
        $previous = ini_set('error_log', $log);

        try {
            $ids = $this->service->generate($this->userId, new TriviaBrief(TriviaBrief::LOCATION, 'medium', 'adult', null, self::context()));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertCount(2, $ids);
        self::assertSame($sundance, $this->service->lastPick['duplicates'][0]['repeats']);
        self::assertStringContainsString("repeats #{$sundance}", (string) file_get_contents($log));
        self::assertSame(3, (int) Database::connection()->query('SELECT COUNT(*) FROM trivia_questions')->fetchColumn());
        @unlink($log);
    }

    public function testTimeSensitiveQuestionsNeedAFutureExpiry(): void
    {
        $general = ['anchor' => ['type' => 'general', 'name' => '']];
        $this->fake->queue((string) json_encode(['questions' => [
            self::item($general + ['question' => 'Who is the current mayor, with no date?', 'answer' => 'Someone', 'time_sensitive' => true, 'expires_at' => null]),
            self::item($general + ['question' => 'Who holds the record, already expired?', 'answer' => 'Someone Else', 'time_sensitive' => true, 'expires_at' => '2020-01-01']),
            self::item($general + ['question' => 'Who holds the title, bad date?', 'answer' => 'A Third', 'time_sensitive' => true, 'expires_at' => '2030-02-30']),
            self::item($general + ['question' => 'Which team won the title this season?', 'answer' => 'A Team', 'time_sensitive' => true, 'expires_at' => '2030-06-01']),
            self::item($general + ['question' => 'How many legs does an insect have?', 'answer' => 'Six', 'time_sensitive' => false, 'expires_at' => null]),
        ]]));

        $ids = $this->service->generate($this->userId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertCount(2, $ids);
        self::assertCount(3, array_filter($this->service->lastPick['dropped'], static fn (string $reason): bool => str_contains($reason, 'time-sensitive with no future expires_at')));
        $kept = TriviaQuestion::find($ids[0]);
        self::assertTrue($kept['time_sensitive']);
        self::assertSame('2030-06-01', $kept['expires_at']);
        self::assertFalse(TriviaQuestion::find($ids[1])['time_sensitive']);
        self::assertNull(TriviaQuestion::find($ids[1])['expires_at']);
    }

    public function testAnExpiredQuestionIsNeverPicked(): void
    {
        $this->fake->writesNothing = true;
        $expired = self::stored(['question' => 'Who is the champion?']);
        Database::connection()->exec("UPDATE trivia_questions SET time_sensitive = 1, expires_at = UTC_DATE() WHERE id = {$expired}");
        $this->askedInAnEarlierGame(self::stored(['question' => 'Something seen before?']));

        $picked = $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));

        self::assertNotSame($expired, $picked['id'] ?? null, 'Not even as a last resort.');

        // Expiring tomorrow: still asked today.
        Database::connection()->exec("UPDATE trivia_questions SET expires_at = UTC_DATE() + INTERVAL 1 DAY WHERE id = {$expired}");
        self::assertSame($expired, $this->service->pick($this->userId, $this->gameId, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'))['id']);
    }

    public function testTheJudgeIsAskedOnceAndATimeoutIsNotRemembered(): void
    {
        $this->fake->judgeWith(['abe lincoln' => true, 'honest abe' => null]);
        $question = ['question' => 'Who?', 'answer' => 'Abraham Lincoln', 'accepted_answers' => []];

        self::assertTrue($this->service->judge($this->userId, $question, 'abe lincoln', 'k1'));
        self::assertTrue($this->service->judge($this->userId, $question, 'abe lincoln', 'k1'));
        self::assertNull($this->service->judge($this->userId, $question, 'honest abe', 'k2'));
        self::assertNull($this->service->judge($this->userId, $question, 'honest abe', 'k2'));
        self::assertCount(3, $this->fake->judged, 'Cached once decided; a timeout is asked again.');
    }
}
