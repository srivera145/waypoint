<?php

namespace Keel\App\Controllers;

use Keel\App\Models\TriviaQuestion;
use Keel\Core\Activity;
use Keel\Core\Controller;
use Keel\Core\ErrorHandler;
use Keel\Core\Request;

/**
 * /admin/trivia: reviewing Road Battle's shared question bank (super admins only; the route
 * group's RequireSuperAdminMiddleware sends anyone else to the dashboard). Lists flagged,
 * time-sensitive and retired questions with their disputes; a reviewer can retire,
 * reactivate, or correct the answer, the accepted answers and the fact.
 */
class TriviaAdminController extends Controller
{
    /** ?status= is looked up here, never echoed, so a link cannot put words on the page. */
    private const STATUS_MESSAGES = [
        'retired' => 'Question retired. It won\'t be asked again.',
        'reactivated' => 'Question reactivated. Its disputes were cleared.',
        'updated' => 'Question updated.',
    ];

    public const ANSWER_MAX = 120;
    public const FACT_MAX = 400;

    /** GET /admin/trivia */
    public function index(Request $request): void
    {
        $questions = TriviaQuestion::forReview();

        $this->view('admin.trivia.index', [
            'title' => 'Trivia review · Waypoint',
            'flagged' => array_values(array_filter($questions, static fn (array $q): bool => $q['status'] === TriviaQuestion::FLAGGED)),
            'timeSensitive' => array_values(array_filter($questions, static fn (array $q): bool => $q['time_sensitive'] && $q['status'] !== TriviaQuestion::FLAGGED)),
            'retired' => array_values(array_filter($questions, static fn (array $q): bool => $q['status'] === TriviaQuestion::RETIRED && !$q['time_sensitive'])),
            'status' => self::STATUS_MESSAGES[(string) $request->input('status', '')] ?? null,
        ]);
    }

    /** GET /admin/trivia/{id}/edit */
    public function edit(Request $request, string $id): void
    {
        $question = $this->questionOr404($id);
        $this->renderEdit($question, [
            'answer' => $question['answer'],
            'accepted_answers' => implode("\n", $question['accepted_answers']),
            'fact' => $question['fact'],
        ], []);
    }

    /** POST /admin/trivia/{id}/update: answer, accepted answers (one per line), fact. */
    public function update(Request $request, string $id): void
    {
        $question = $this->questionOr404($id);
        $answer = trim((string) preg_replace('/\s+/u', ' ', (string) $request->input('answer', '')));
        $fact = trim((string) preg_replace('/\s+/u', ' ', (string) $request->input('fact', '')));
        $acceptedInput = (string) $request->input('accepted_answers', '');
        $accepted = array_values(array_unique(array_filter(array_map(
            static fn (string $line): string => trim((string) preg_replace('/\s+/u', ' ', $line)),
            preg_split('/\R/u', $acceptedInput) ?: [],
        ), static fn (string $line): bool => $line !== '')));
        $errors = [];

        if ($answer === '' || mb_strlen($answer) > self::ANSWER_MAX) {
            $errors['answer'] = 'Give the answer, at most ' . self::ANSWER_MAX . ' characters.';
        }

        if (count($accepted) > 10 || array_filter($accepted, static fn (string $a): bool => mb_strlen($a) > 60) !== []) {
            $errors['accepted_answers'] = 'Up to 10 other answers, one per line, at most 60 characters each.';
        }

        if ($fact === '' || mb_strlen($fact) > self::FACT_MAX) {
            $errors['fact'] = 'Give the fact, at most ' . self::FACT_MAX . ' characters.';
        }

        if ($errors !== []) {
            http_response_code(422);
            $this->renderEdit($question, ['answer' => $answer, 'accepted_answers' => $acceptedInput, 'fact' => $fact], $errors);
            return;
        }

        TriviaQuestion::updateContent($question['id'], $answer, $accepted, $fact);
        Activity::log('trivia.updated', 'TriviaQuestion', $question['id'], []);
        $this->redirect('/admin/trivia?status=updated');
    }

    /** POST /admin/trivia/{id}/retire */
    public function retire(Request $request, string $id): void
    {
        $question = $this->questionOr404($id);
        TriviaQuestion::setStatus($question['id'], TriviaQuestion::RETIRED);
        Activity::log('trivia.retired', 'TriviaQuestion', $question['id'], []);
        $this->redirect('/admin/trivia?status=retired');
    }

    /** POST /admin/trivia/{id}/reactivate: active again, disputes cleared. */
    public function reactivate(Request $request, string $id): void
    {
        $question = $this->questionOr404($id);
        TriviaQuestion::setStatus($question['id'], TriviaQuestion::ACTIVE);
        Activity::log('trivia.reactivated', 'TriviaQuestion', $question['id'], []);
        $this->redirect('/admin/trivia?status=reactivated');
    }

    private function renderEdit(array $question, array $values, array $errors): void
    {
        $this->view('admin.trivia.edit', [
            'title' => 'Edit question · Waypoint',
            'question' => $question,
            'values' => $values,
            'errors' => $errors,
        ]);
    }

    private function questionOr404(string $id): array
    {
        $question = ctype_digit($id) ? TriviaQuestion::find((int) $id) : null;

        if ($question === null) {
            ErrorHandler::render(404);
        }

        return $question;
    }
}
