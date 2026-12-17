<?php

namespace Keel\App\Controllers;

use Keel\App\Models\SpeechOutcome;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\RateLimiter;
use Keel\Core\Request;

/**
 * POST /api/speech/outcomes: how speech recognition went, as counts only, so how often it fails
 * can be seen. The body is
 *   {"platform": "app"|"browser", "microphone": "bluetooth"|"phone"|"unknown",
 *    "counts": [{"context": "game"|"ask", "outcome": "heard"|"low_confidence"|"not_heard", "count": 3}, ...]}
 * Nothing that was said is ever sent, and the rows don't say who sent them.
 */
class SpeechOutcomeController extends Controller
{
    /** At most this many listens in one report (a long drive's worth, sent every few minutes). */
    private const MAX_COUNT = 500;

    public function store(Request $request): never
    {
        $userId = (int) Auth::id();
        $platform = $request->input('platform');
        $microphone = $request->input('microphone');
        $counts = $request->input('counts');
        $error = static fn (string $message): array => ['error' => $message, 'errors' => ['counts' => $message]];

        if (!in_array($platform, SpeechOutcome::PLATFORMS, true) || !in_array($microphone, SpeechOutcome::MICROPHONES, true)) {
            $this->json($error('platform and microphone must be from the list.'), 422);
        }

        if (!is_array($counts) || !array_is_list($counts) || count($counts) > count(SpeechOutcome::CONTEXTS) * count(SpeechOutcome::OUTCOMES)) {
            $this->json($error('counts must be a short list.'), 422);
        }

        $rows = [];

        foreach ($counts as $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['context', 'outcome', 'count']) !== []
                || !in_array($row['context'] ?? null, SpeechOutcome::CONTEXTS, true)
                || !in_array($row['outcome'] ?? null, SpeechOutcome::OUTCOMES, true)
                || !is_int($row['count'] ?? null) || $row['count'] < 1 || $row['count'] > self::MAX_COUNT) {
                $this->json($error('Each count needs a context, an outcome and a number from 1 to ' . self::MAX_COUNT . ', and nothing else.'), 422);
            }

            $rows[] = $row;
        }

        if (!RateLimiter::attempt('speech-outcomes|user:' . $userId, 12, 1)) {
            $this->json(['error' => 'Too many reports. Please wait a minute.'], 429);
        }

        foreach ($rows as $row) {
            SpeechOutcome::add($row['context'], $row['outcome'], $platform, $microphone, $row['count']);
        }

        $this->json(['ok' => true]);
    }
}
