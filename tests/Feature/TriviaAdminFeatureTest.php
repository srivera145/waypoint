<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\TriviaQuestion;
use Keel\Core\Database;
use Tests\TestCase;

/** /admin/trivia: super admins only; retire, reactivate and edit. */
class TriviaAdminFeatureTest extends TestCase
{
    private static function question(array $overrides = []): int
    {
        return TriviaQuestion::create($overrides + [
            'region_key' => 'utah:summit-county',
            'anchor_type' => 'town',
            'anchor_ref' => 'Park City',
            'category' => 'pop_culture',
            'difficulty' => 'medium',
            'age_group' => 'adult',
            'question' => 'Which film festival is held in Park City ' . bin2hex(random_bytes(3)) . '?',
            'answer' => 'Sundance Film Festival',
            'accepted_answers' => ['Sundance'],
            'fact' => 'It moves to Boulder in 2027.',
            'confidence' => 0.93,
            'model' => 'test',
        ]);
    }

    private function admin(): array
    {
        return $this->actingAs(['is_super_admin' => 1]);
    }

    public function testOnlySuperAdminsSeeIt(): void
    {
        $this->actingAs();

        $page = $this->get('/admin/trivia');
        self::assertSame(302, $page->status);
        self::assertSame('/dashboard', $page->headers['Location'] ?? null);
        self::assertSame(302, $this->get('/admin/trivia/1/edit')->status);

        $id = self::question();
        $retire = $this->post("/admin/trivia/{$id}/retire", ['_csrf' => $this->csrfToken()]);
        self::assertSame(302, $retire->status);
        self::assertSame('active', TriviaQuestion::find($id)['status'], 'Nothing changed.');
    }

    public function testItListsFlaggedTimeSensitiveAndRetiredQuestionsWithTheirDisputes(): void
    {
        $flagged = self::question(['question' => 'Flagged question?']);
        Database::connection()->exec("UPDATE trivia_questions SET status = 'flagged', flag_count = 3 WHERE id = {$flagged}");
        $timed = self::question(['question' => 'Time-sensitive question?', 'time_sensitive' => true, 'expires_at' => '2027-01-01']);
        $retired = self::question(['question' => 'Retired question?']);
        Database::connection()->exec("UPDATE trivia_questions SET status = 'retired' WHERE id = {$retired}");
        self::question(['question' => 'An ordinary active question?']);
        $this->admin();

        $page = $this->get('/admin/trivia');

        self::assertSame(200, $page->status);
        foreach (['Flagged question?', 'Time-sensitive question?', 'Retired question?'] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        self::assertStringNotContainsString('An ordinary active question?', $page->body);
        self::assertStringContainsString('3 disputes', $page->body);
        self::assertStringContainsString('Expires 2027-01-01', $page->body);
    }

    public function testRetireAndReactivate(): void
    {
        $id = self::question(['time_sensitive' => true, 'expires_at' => '2027-01-01']);
        Database::connection()->exec("UPDATE trivia_questions SET status = 'flagged', flag_count = 3 WHERE id = {$id}");
        $this->admin();

        $retire = $this->post("/admin/trivia/{$id}/retire", ['_csrf' => $this->csrfToken()]);
        self::assertSame('/admin/trivia?status=retired', $retire->headers['Location'] ?? null);
        self::assertSame('retired', TriviaQuestion::find($id)['status']);

        $this->post("/admin/trivia/{$id}/reactivate", ['_csrf' => $this->csrfToken()]);
        $question = TriviaQuestion::find($id);
        self::assertSame('active', $question['status']);
        self::assertSame(0, $question['flag_count'], 'Its disputes are cleared.');

        self::assertSame(419, $this->post("/admin/trivia/{$id}/retire")->status, 'CSRF is required.');
        self::assertSame(404, $this->post('/admin/trivia/99999/retire', ['_csrf' => $this->csrfToken()])->status);
    }

    public function testEditingTheAnswerAcceptedAnswersAndFact(): void
    {
        $id = self::question();
        $this->admin();

        self::assertStringContainsString('Sundance Film Festival', $this->get("/admin/trivia/{$id}/edit")->body);

        $saved = $this->post("/admin/trivia/{$id}/update", [
            '_csrf' => $this->csrfToken(),
            'answer' => '  Sundance  Film Festival ',
            'accepted_answers' => "Sundance\r\n\r\nThe Sundance\nSundance",
            'fact' => 'It moves to Boulder, Colorado, for 2027.',
        ]);

        self::assertSame('/admin/trivia?status=updated', $saved->headers['Location'] ?? null);
        $question = TriviaQuestion::find($id);
        self::assertSame('Sundance Film Festival', $question['answer']);
        self::assertSame(['Sundance', 'The Sundance'], $question['accepted_answers']);
        self::assertSame('It moves to Boulder, Colorado, for 2027.', $question['fact']);

        $invalid = $this->post("/admin/trivia/{$id}/update", ['_csrf' => $this->csrfToken(), 'answer' => '', 'accepted_answers' => '', 'fact' => '']);
        self::assertSame(422, $invalid->status);
        self::assertStringContainsString('Nothing was saved.', $invalid->body);
        self::assertSame('Sundance Film Festival', TriviaQuestion::find($id)['answer']);
    }
}
