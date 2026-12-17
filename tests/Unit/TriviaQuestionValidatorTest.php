<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Trivia\TriviaBrief;
use Keel\App\Services\Trivia\TriviaQuestionValidator;
use PHPUnit\Framework\TestCase;

/** Accepted answers the question itself gives away are dropped. */
class TriviaQuestionValidatorTest extends TestCase
{
    private const JELLO = [
        'question' => 'Which wobbly gelatin dessert did Utah lawmakers name the official state snack in 2001?',
        'answer' => 'Jell-O',
        'accepted_answers' => ['Jell-O', 'Jello', 'Jelly', 'Gelatin'],
        'fact' => 'Utahns have long been known for eating more lime Jell-O per person than almost anywhere else.',
        'category' => 'food',
        'difficulty' => 'medium',
        'confidence' => 0.95,
        'time_sensitive' => false,
        'expires_at' => null,
        'anchor' => ['type' => 'general', 'name' => ''],
    ];

    public function testGelatinIsDroppedForTheJellOQuestionAndJelloIsKept(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'rb-validator');
        $previous = ini_set('error_log', $log);

        try {
            $row = TriviaQuestionValidator::item(self::JELLO, new TriviaBrief(TriviaBrief::GENERAL, 'medium', 'adult'));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertIsArray($row, 'The question is kept.');
        self::assertNotContains('Gelatin', $row['accepted_answers']);
        self::assertContains('Jello', $row['accepted_answers']);
        self::assertContains('Jell-O', $row['accepted_answers']);
        self::assertStringContainsString('dropped accepted answer "Gelatin"', (string) file_get_contents($log));
        @unlink($log);
    }

    public function testWhatCountsAsBeingInTheQuestion(): void
    {
        $question = 'Which famous independent film festival, long championed by Robert Redford, is held in Park City?';

        // Case, punctuation and articles don't matter; a phrase must appear as a phrase.
        self::assertSame(
            ['film festival', 'The Festival', 'Robert Redford'],
            TriviaQuestionValidator::acceptedInQuestion($question, 'Sundance Film Festival', ['Sundance', 'film festival', 'The Festival', 'Sundance Festival', 'Robert Redford', 'Redford Festival']),
        );

        // The main answer itself is never dropped, even when the question names it; a shorter
        // form of it that the question also says is.
        self::assertSame(['Summit'], TriviaQuestionValidator::acceptedInQuestion('Park City lies in which Utah county, Summit County or Wasatch?', 'Summit County', ['Summit County', 'Summit']));

        // Numbers are compared as numbers: "sixteen" is the "16" in the question.
        self::assertSame(['sixteen'], TriviaQuestionValidator::acceptedInQuestion('Which of these has 16 sides?', 'Hexadecagon', ['sixteen', 'hexadecagon']));
    }
}
