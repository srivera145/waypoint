<?php

declare(strict_types=1);

/**
 * One real Road Battle generation call, to check the questions by eye: a batch of 5 location
 * questions for Summit County, Utah, around Park City, with the landmarks the places table has
 * there. Prints each question with its answer, accepted answers, fact and confidence, and
 * what validation dropped, with the model, tokens, time and an estimated cost. No user's
 * allowance is used. Nothing is stored unless --store is given: then the questions that pass
 * validation go into the shared bank, as a game's batch would.
 *
 *   php scripts/trivia_sample.php [--difficulty=medium] [--age=adult] [--category=history] [--store]
 *
 * Needs ANTHROPIC_API_KEY in .env. Uses TRIVIA_MODEL (default claude-opus-5-5).
 */

use Keel\App\Models\Place;
use Keel\App\Models\TriviaQuestion;
use Keel\App\Services\AiService;
use Keel\App\Services\Places\PlaceImporter;
use Keel\App\Services\Trivia\ClaudeTriviaProvider;
use Keel\App\Services\Trivia\LocationContext;
use Keel\App\Services\Trivia\TriviaBrief;
use Keel\App\Services\Trivia\TriviaQuestionValidator;
use Keel\App\Services\Trivia\TriviaService;
use Keel\Core\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

Env::load(dirname(__DIR__));
$options = getopt('', ['difficulty:', 'age:', 'category:', 'store']);

// Park City's landmarks: the places table, within about 8 miles of Main Street.
$landmarks = [];
foreach (Place::inBox([-111.65, 40.55, -111.35, 40.75], [Place::LANDMARK]) as $place) {
    $landmarks[] = [
        'ref' => 'osm:' . $place['osm_type'] . $place['osm_id'],
        'name' => (string) $place['name'],
        'kind' => PlaceImporter::landmarkKind($place['tags']) ?? 'landmark',
        'ahead_m' => null,
    ];
}

// The best-known kinds first, and a dozen at most, as a game would send.
$rank = ['museum' => 0, 'reservoir' => 1, 'lake' => 1, 'monument' => 2, 'memorial' => 2, 'peak' => 3, 'viewpoint' => 4, 'attraction' => 5];
usort($landmarks, static fn (array $a, array $b): int => ($rank[$a['kind']] ?? 9) <=> ($rank[$b['kind']] ?? 9));
$landmarks = array_slice($landmarks, 0, 12);

$context = new LocationContext(LocationContext::PLACE, 'Park City', 'Summit County', 'Utah', $landmarks);
$brief = new TriviaBrief(
    TriviaBrief::LOCATION,
    (string) ($options['difficulty'] ?? 'medium'),
    (string) ($options['age'] ?? 'adult'),
    isset($options['category']) ? (string) $options['category'] : null,
    $context,
);
// As a game would: the questions already stored for the region, not to be repeated.
$brief = $brief->withAvoid(TriviaQuestion::summaries($brief->regions(), TriviaService::AVOID_LIMIT));

$ai = new AiService();
$provider = new ClaudeTriviaProvider($ai);
fwrite(STDOUT, 'Model asked for: ' . $provider->model() . "\n");
fwrite(STDOUT, 'Context sent: ' . json_encode($context->forPrompt(), JSON_UNESCAPED_UNICODE) . "\n");
fwrite(STDOUT, 'Told not to repeat (' . count($brief->avoid) . "):\n" . implode("\n", array_map(static fn (string $s): string => '  - ' . $s, $brief->avoid)) . "\n\n");

try {
    $started = microtime(true);
    $raw = $provider->generate($brief, 5);
    $seconds = microtime(true) - $started;
} catch (\Throwable $exception) {
    fwrite(STDERR, 'Generation failed: ' . $exception->getMessage() . "\n");
    exit(1);
}

// Per million tokens, input and output (thinking is billed as output). Check before relying on it.
const PRICES = ['claude-opus-5-5' => [4.00, 20.00], 'claude-sonnet-5-5' => [2.00, 10.00], 'claude-haiku-5-5' => [0.10, 0.50]];
$usage = $ai->lastUsage() ?? [];
$model = $ai->lastModel() ?? $provider->model();
$in = (int) ($usage['input_tokens'] ?? 0);
$out = (int) ($usage['output_tokens'] ?? 0);
$price = PRICES[$model] ?? null;
$cost = $price === null ? null : ($in * $price[0] + $out * $price[1]) / 1e6;

$result = TriviaQuestionValidator::batch($raw, $brief);
$kept = count($result['questions']);
fwrite(STDOUT, sprintf("Model that answered: %s\nTokens: %d in, %d out\nLatency: %.1f s\n", $model, $in, $out, $seconds));
fwrite(STDOUT, $cost === null ? "Cost: no price on file for this model\n" : sprintf("Cost: \$%.4f for the batch, \$%.4f per kept question\n", $cost, $kept > 0 ? $cost / $kept : $cost));
fwrite(STDOUT, 'Usage as sent: ' . json_encode($usage) . "\n");
fwrite(STDOUT, sprintf("%d kept, %d dropped\n\n", $kept, count($result['dropped'])));

foreach ($result['questions'] as $i => $question) {
    fwrite(STDOUT, sprintf(
        "%d. [%s, %s, %s, confidence %.2f, %s%s%s]\n   Q: %s\n   A: %s%s\n   Fact: %s\n\n",
        $i + 1,
        $question['category'],
        $question['difficulty'],
        $question['anchor_type'],
        $question['confidence'],
        $question['region_key'],
        $question['anchor_ref'] !== null ? ' / ' . $question['anchor_ref'] : '',
        $question['time_sensitive'] ? ', time-sensitive until ' . $question['expires_at'] : ', not time-sensitive',
        $question['question'],
        $question['answer'],
        $question['accepted_answers'] === [] ? '' : '  (also: ' . implode('; ', $question['accepted_answers']) . ')',
        $question['fact'],
    ));
}

foreach ($result['dropped'] as $reason) {
    fwrite(STDOUT, "Dropped {$reason}\n");
}

// The same repeat check a game makes before storing (TriviaService::generate).
$repeats = 0;

foreach ($result['questions'] as $i => $question) {
    foreach (TriviaQuestion::activeInRegion($question['region_key'], $question['difficulty'], $question['age_group']) as $existing) {
        if (TriviaQuestionValidator::duplicates($question, $existing)) {
            $repeats++;
            fwrite(STDOUT, sprintf("Question %d repeats stored #%d (overlap %.2f)\n", $i + 1, $existing['id'], TriviaQuestionValidator::wordOverlap($question['question'], $existing['question'])));
        }
    }
}

fwrite(STDOUT, "Repeats of stored questions: {$repeats}\n");

// What the model returned, as it returned it (its own anchor included).
$decoded = json_decode($raw, true);
fwrite(STDOUT, "\nRaw output:\n" . (is_array($decoded) ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $raw) . "\n");

if (isset($options['store'])) {
    $ids = array_map(static fn (array $question): int => TriviaQuestion::create($question + ['model' => $model]), $result['questions']);
    fwrite(STDOUT, "\nStored in the bank as trivia_questions " . implode(', ', $ids) . "\n");
}
