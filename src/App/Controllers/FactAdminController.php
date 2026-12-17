<?php

namespace Keel\App\Controllers;

use Keel\App\Models\PlaceFact;
use Keel\App\Services\Trivia\TriviaQuestionValidator;
use Keel\Core\Activity;
use Keel\Core\Controller;
use Keel\Core\ErrorHandler;
use Keel\Core\Request;

/**
 * /admin/facts: Discovery's shared fun facts, for super admins (the route group's
 * RequireSuperAdminMiddleware sends anyone else to the dashboard). Lists them (flagged first),
 * filters by status, and lets a reviewer edit the text, retire a fact or reactivate it (its
 * flags cleared).
 */
class FactAdminController extends Controller
{
    /** ?status= is looked up here, never echoed, so a link cannot put words on the page. */
    private const STATUS_MESSAGES = [
        'retired' => 'Fact retired. It won\'t be said again.',
        'reactivated' => 'Fact reactivated. Its flags were cleared.',
        'updated' => 'Fact updated.',
    ];

    public const FILTERS = ['' => 'All', 'flagged' => 'Flagged', 'active' => 'Active', 'time_sensitive' => 'Time-sensitive', 'retired' => 'Retired'];

    private const PER_PAGE = 50;

    /** GET /admin/facts?q=&filter=&page= */
    public function index(Request $request): void
    {
        $query = trim(mb_substr((string) $request->input('q', ''), 0, 100));
        $filter = (string) $request->input('filter', '');
        $filter = isset(self::FILTERS[$filter]) ? $filter : '';
        $page = max(1, (int) $request->input('page', 1));
        $result = PlaceFact::search($query, $filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        $this->view('admin.facts.index', [
            'title' => 'Fun facts · Waypoint',
            'facts' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'query' => $query,
            'filter' => $filter,
            'counts' => PlaceFact::statusCounts(),
            'status' => self::STATUS_MESSAGES[(string) $request->input('status', '')] ?? null,
        ]);
    }

    /** GET /admin/facts/{id}/edit */
    public function edit(Request $request, string $id): void
    {
        $fact = $this->factOr404($id);
        $this->renderEdit($fact, [
            'fact' => $fact['fact'],
            'category' => $fact['category'],
            'time_sensitive' => $fact['time_sensitive'],
            'expires_at' => (string) ($fact['expires_at'] ?? ''),
        ], []);
    }

    /** POST /admin/facts/{id}/update: the text, its category, and whether and when it expires. */
    public function update(Request $request, string $id): void
    {
        $fact = $this->factOr404($id);
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $request->input('fact', '')));
        $category = (string) $request->input('category', '');
        $timeSensitive = (string) $request->input('time_sensitive', '') === '1';
        $expires = trim((string) $request->input('expires_at', ''));
        $errors = [];

        if ($text === '' || TriviaQuestionValidator::words($text) > PlaceFact::MAX_WORDS || mb_strlen($text) > 400) {
            $errors['fact'] = 'Write the fact in at most ' . PlaceFact::MAX_WORDS . ' words.';
        } elseif (str_contains($text, '?') || preg_match('/[()\[\]{}<>]|https?:/i', $text)) {
            $errors['fact'] = 'It is read aloud: no questions, brackets or links.';
        }

        if (!in_array($category, PlaceFact::CATEGORIES, true)) {
            $errors['category'] = 'Choose a category.';
        }

        $expiresAt = null;

        if ($timeSensitive) {
            $expiresAt = TriviaQuestionValidator::futureDate($expires);

            if ($expiresAt === null) {
                $errors['expires_at'] = 'A time-sensitive fact needs an expiry date after today (YYYY-MM-DD).';
            }
        }

        if ($errors !== []) {
            http_response_code(422);
            $this->renderEdit($fact, ['fact' => $text, 'category' => $category, 'time_sensitive' => $timeSensitive, 'expires_at' => $expires], $errors);
            return;
        }

        if (!preg_match('/[.!]$/', $text)) {
            $text .= '.';
        }

        PlaceFact::updateContent($fact['id'], $text, $category, $timeSensitive, $expiresAt);
        Activity::log('fact.updated', 'PlaceFact', $fact['id'], []);
        $this->redirect('/admin/facts?status=updated');
    }

    /** POST /admin/facts/{id}/retire */
    public function retire(Request $request, string $id): void
    {
        $fact = $this->factOr404($id);
        PlaceFact::setStatus($fact['id'], PlaceFact::RETIRED);
        Activity::log('fact.retired', 'PlaceFact', $fact['id'], []);
        $this->redirect('/admin/facts?status=retired');
    }

    /** POST /admin/facts/{id}/reactivate: active again, flags cleared. */
    public function reactivate(Request $request, string $id): void
    {
        $fact = $this->factOr404($id);
        PlaceFact::setStatus($fact['id'], PlaceFact::ACTIVE);
        Activity::log('fact.reactivated', 'PlaceFact', $fact['id'], []);
        $this->redirect('/admin/facts?status=reactivated');
    }

    private function renderEdit(array $fact, array $values, array $errors): void
    {
        $this->view('admin.facts.edit', [
            'title' => 'Edit fact · Waypoint',
            'fact' => $fact,
            'values' => $values,
            'errors' => $errors,
        ]);
    }

    private function factOr404(string $id): array
    {
        $fact = ctype_digit($id) ? PlaceFact::find((int) $id) : null;

        if ($fact === null) {
            ErrorHandler::render(404);
        }

        return $fact;
    }
}
