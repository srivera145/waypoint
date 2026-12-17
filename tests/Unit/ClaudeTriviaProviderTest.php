<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\AiService;
use Keel\App\Services\Trivia\ClaudeTriviaProvider;
use Keel\App\Services\Trivia\TriviaBrief;
use PHPUnit\Framework\TestCase;

/**
 * The real provider with a stand-in client: what it asks for, and what it makes of the answer.
 * No request leaves the machine.
 */
class ClaudeTriviaProviderTest extends TestCase
{
    private const KEYS = ['TRIVIA_FALLBACKS', 'TRIVIA_JUDGE_EFFORT', 'TRIVIA_MODEL', 'TRIVIA_GENERATION_MODEL', 'TRIVIA_JUDGE_MODEL', 'TRIVIA_JUDGE_FALLBACKS', 'TRIVIA_GENERATION_FALLBACKS'];

    private static function set(string $key, string $value): void
    {
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    /** The provider under test, logging nowhere. */
    private static function provider(AiService $client): ClaudeTriviaProvider
    {
        return new ClaudeTriviaProvider($client, '');
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
        }

        parent::tearDown();
    }

    /** An AiService that records each call and answers with $reply, or throws it. */
    private static function client(string|\Throwable $reply): AiService
    {
        return new class ($reply) extends AiService {
            public array $calls = [];

            public function __construct(private string|\Throwable $reply)
            {
            }

            public function completeStructured(string $prompt, array $schema, array $options = []): string
            {
                $this->calls[] = ['prompt' => $prompt, 'schema' => $schema, 'options' => $options];

                if ($this->reply instanceof \Throwable) {
                    throw $this->reply;
                }

                return $this->reply;
            }
        };
    }

    private const QUESTION = ['question' => 'Which river was dammed to make Jordanelle Reservoir?', 'answer' => 'Provo River', 'accepted_answers' => ['Provo']];

    public function testAJudgeThatTimesOutGivesNoVerdict(): void
    {
        $client = self::client(new \RuntimeException('Anthropic request failed or timed out.'));

        self::assertNull((new ClaudeTriviaProvider($client, ''))->judge(self::QUESTION, 'provost', 4.0));
        self::assertSame(4.0, $client->calls[0]['options']['timeout'], 'The caller\'s timeout is the request\'s.');
    }

    public function testTheJudgesAnswer(): void
    {
        self::assertTrue((self::provider(self::client('{"correct": true}')))->judge(self::QUESTION, 'the provo', 4.0));
        self::assertFalse((self::provider(self::client('{"correct": false}')))->judge(self::QUESTION, 'provost', 4.0));
        self::assertNull((self::provider(self::client('yes')))->judge(self::QUESTION, 'provost', 4.0), 'Not JSON: no verdict.');
    }

    public function testWhatTheJudgeAsksFor(): void
    {
        $client = self::client('{"correct": true}');
        (new ClaudeTriviaProvider($client, ''))->judge(self::QUESTION, 'the provo', 2.5);
        $call = $client->calls[0];

        self::assertStringContainsString('Provo River', $call['prompt']);
        self::assertStringContainsString('the provo', $call['prompt']);
        self::assertSame(['correct'], $call['schema']['required']);
        self::assertFalse($call['schema']['additionalProperties']);
        self::assertSame('low', $call['options']['effort']);
        self::assertSame('claude-haiku-5-5', $call['options']['model'], 'Haiku judges unless set otherwise.');
        self::assertFalse($call['options']['fallbacks'], 'Haiku has no server-side fallback.');
    }

    public function testWhatQuestionWritingAsksFor(): void
    {
        $client = self::client('{"questions": []}');
        $provider = new ClaudeTriviaProvider($client, '');
        $provider->generate(new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'), 5);
        $call = $client->calls[0];

        self::assertSame($provider->model(), $call['options']['model']);
        self::assertNotSame('', $call['options']['system']);
        self::assertStringContainsString('Every accepted answer must name the same thing as the answer', $call['options']['system']);
        self::assertStringContainsString('a word or phrase that', $call['options']['system']);
        self::assertTrue($call['options']['fallbacks']);
        self::assertStringContainsString('Write 5 trivia questions.', $call['prompt']);

        // Structured outputs need every object closed.
        $closed = static function (array $schema) use (&$closed): bool {
            if (($schema['type'] ?? null) === 'object' && ($schema['additionalProperties'] ?? null) !== false) {
                return false;
            }

            foreach (array_merge(array_values($schema['properties'] ?? []), isset($schema['items']) ? [$schema['items']] : []) as $child) {
                if (is_array($child) && !$closed($child)) {
                    return false;
                }
            }

            return true;
        };
        self::assertTrue($closed($call['schema']));
    }

    public function testRefusalFallbacksCanBeTurnedOff(): void
    {
        $_ENV['TRIVIA_FALLBACKS'] = $_SERVER['TRIVIA_FALLBACKS'] = 'false';
        $client = self::client('{"questions": []}');
        (new ClaudeTriviaProvider($client, ''))->generate(new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'), 5);

        self::assertFalse($client->calls[0]['options']['fallbacks']);
    }

    public function testWritingAndJudgingHaveTheirOwnModels(): void
    {
        $writes = self::client('{"questions": []}');
        $judges = self::client('{"correct": true}');
        self::provider($writes)->generate(new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'), 5);
        self::provider($judges)->judge(self::QUESTION, 'provo', 4.0);

        self::assertSame('claude-opus-5-5', $writes->calls[0]['options']['model']);
        self::assertSame('claude-haiku-5-5', $judges->calls[0]['options']['model']);

        // The older TRIVIA_MODEL still works; TRIVIA_GENERATION_MODEL wins over it.
        self::set('TRIVIA_MODEL', 'claude-sonnet-5-5');
        self::assertSame('claude-sonnet-5-5', self::provider($writes)->model());
        self::set('TRIVIA_GENERATION_MODEL', 'claude-opus-5-5');
        self::assertSame('claude-opus-5-5', self::provider($writes)->model());
    }

    public function testFallbacksAreNeverSentToHaiku(): void
    {
        self::set('TRIVIA_JUDGE_FALLBACKS', 'true');
        $haiku = self::client('{"correct": true}');
        self::provider($haiku)->judge(self::QUESTION, 'provo', 4.0);
        self::assertFalse($haiku->calls[0]['options']['fallbacks'], 'Not even when asked for.');

        // A judge on Opus can have them, when they're turned on.
        self::set('TRIVIA_JUDGE_MODEL', 'claude-opus-5-5');
        $opus = self::client('{"correct": true}');
        self::provider($opus)->judge(self::QUESTION, 'provo', 4.0);
        self::assertTrue($opus->calls[0]['options']['fallbacks']);

        self::assertFalse(ClaudeTriviaProvider::fallbacks('claude-haiku-5-5', [], true));
        self::assertTrue(ClaudeTriviaProvider::fallbacks('claude-opus-5-5', ['TRIVIA_GENERATION_FALLBACKS'], true));
    }

    public function testThePromptCarriesTheDateTheRulesForChangingFactsAndWhatNotToRepeat(): void
    {
        $brief = (new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'))->withAvoid(['Which festival is held in Park City every winter…']);
        $prompt = ClaudeTriviaProvider::prompt($brief, 5, '2026-11-20');

        self::assertStringContainsString('Today is 2026-11-20.', $prompt);
        self::assertStringContainsString("Do not repeat these topics:\n- Which festival is held in Park City every winter…", $prompt);

        $item = ClaudeTriviaProvider::schema()['properties']['questions']['items'];
        self::assertContains('time_sensitive', $item['required']);
        self::assertContains('expires_at', $item['required']);
        self::assertSame(['type' => 'boolean'], $item['properties']['time_sensitive']);
    }

    public function testEveryCallIsLoggedWithoutItsContent(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'rb-calls');
        (new ClaudeTriviaProvider(self::client('{"questions": []}'), $log))->generate(new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'), 5);
        (new ClaudeTriviaProvider(self::client(new \RuntimeException('Anthropic request failed or timed out.')), $log))->judge(self::QUESTION, 'provost', 4.0);

        $lines = array_map(static fn (string $line): array => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES));
        @unlink($log);

        self::assertCount(2, $lines);
        self::assertSame(['generate', 'claude-opus-5-5', 'ok'], [$lines[0]['call'], $lines[0]['model'], $lines[0]['outcome']]);
        self::assertSame(['judge', 'claude-haiku-5-5', 'error: Anthropic request failed or timed out.'], [$lines[1]['call'], $lines[1]['model'], $lines[1]['outcome']]);
        self::assertIsInt($lines[0]['ms']);
        self::assertArrayNotHasKey('prompt', $lines[0]);
        self::assertStringNotContainsString('Provo', json_encode($lines[1]));
    }
}
