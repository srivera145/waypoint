<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Trivia\AnswerMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The PHP matcher against tests/fixtures/answer-matcher.json. tests/js/rb-match.test.mjs runs
 * the browser's copy against the same file, so the two give every case the same verdict.
 */
class AnswerMatcherTest extends TestCase
{
    public static function fixture(): array
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/answer-matcher.json'), true)['cases'];
        $named = [];

        foreach ($cases as $case) {
            $named["{$case['answer']} / \"{$case['heard']}\""] = [$case['answer'], $case['accepted'], $case['heard'], $case['verdict']];
        }

        return $named;
    }

    #[DataProvider('fixture')]
    public function testSharedFixture(string $answer, array $accepted, string $heard, string $verdict): void
    {
        self::assertSame($verdict, AnswerMatcher::match($answer, $accepted, $heard)['verdict']);
    }

    public function testTheRequiredCases(): void
    {
        self::assertSame('correct', AnswerMatcher::match('Lake Superior', [], 'superior')['verdict']);
        self::assertSame('correct', AnswerMatcher::match('16', [], 'sixteen')['verdict']);
        self::assertSame('correct', AnswerMatcher::match('Abraham Lincoln', [], 'Lincoln')['verdict']);
        self::assertSame('wrong', AnswerMatcher::match('Lake Superior', [], 'Lake Erie')['verdict']);
    }

    public function testNormalizing(): void
    {
        self::assertSame(['great', 'salt', 'lake'], AnswerMatcher::tokens('The Great Salt Lake!'));
        self::assertSame(['1984'], AnswerMatcher::tokens('nineteen eighty-four'));
        self::assertSame(['2024'], AnswerMatcher::tokens('two thousand and twenty four'));
        self::assertSame(['1805'], AnswerMatcher::tokens('eighteen oh five'));
        self::assertSame(['16'], AnswerMatcher::tokens('16th'));
        self::assertSame(['1000'], AnswerMatcher::tokens('1,000'));
        self::assertSame(['creme', 'brulee'], AnswerMatcher::tokens('Crème Brûlée'));
    }

    public function testTheThresholdGrowsWithTheAnswer(): void
    {
        self::assertSame(0, AnswerMatcher::threshold(3));
        self::assertSame(1, AnswerMatcher::threshold(5));
        self::assertSame(2, AnswerMatcher::threshold(8));
        self::assertSame(3, AnswerMatcher::threshold(12));
        self::assertSame(5, AnswerMatcher::threshold(20));
    }
}
