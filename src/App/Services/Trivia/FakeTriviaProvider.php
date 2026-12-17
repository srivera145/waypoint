<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Services\Discovery\FactBrief;

/**
 * A stand-in question writer and judge, selected by TRIVIA_PROVIDER=fake: for the test suites,
 * and for playing in development without an API key. Nothing is contacted.
 *
 * Tests queue the raw text each generate() call returns (queue()) and the judge's answers
 * (judgeWith()); they can read what was asked (briefs, judged). With nothing queued it writes
 * plain questions from the location context and a fixed set of general ones, all true.
 */
class FakeTriviaProvider implements TriviaProvider
{
    public const NAME = 'fake';

    /** @var list<string> raw responses for the next generate() calls */
    private array $responses = [];

    /** @var list<array{brief: TriviaBrief, count: int}> */
    public array $briefs = [];

    /** @var list<array{question: string, heard: string, timeout: float}> */
    public array $judged = [];

    /** @var array<string, ?bool> normalized heard text => verdict; null = times out */
    private array $judgements = [];

    private ?bool $judgeDefault = false;

    private int $serial = 0;

    /** True: every batch comes back empty, so rounds are served from the bank alone. */
    public bool $writesNothing = false;

    /** @var list<string> raw responses for the next generateFacts() calls */
    private array $factResponses = [];

    /** @var list<FactBrief> what generateFacts() was asked */
    public array $factBriefs = [];

    /** Called while a batch is "being written": a test can end the game then. */
    public ?\Closure $whileWriting = null;

    /**
     * @param bool $varied start each batch at a random place in the pool, so a game in
     *   development (a new provider each request) doesn't get the same batch every time.
     *   Tests leave it off and get the same batches in the same order.
     */
    public function __construct(bool $varied = false)
    {
        $this->serial = $varied ? random_int(0, 1000) : 0;
    }

    public function model(): string
    {
        return 'fake-trivia';
    }

    public function queue(string ...$responses): self
    {
        array_push($this->responses, ...$responses);

        return $this;
    }

    /** @param array<string, ?bool> $verdicts heard text => true, false, or null (times out) */
    public function judgeWith(array $verdicts, ?bool $default = false): self
    {
        foreach ($verdicts as $heard => $verdict) {
            $this->judgements[self::key((string) $heard)] = $verdict;
        }

        $this->judgeDefault = $default;

        return $this;
    }

    public function generate(TriviaBrief $brief, int $count): string
    {
        $this->briefs[] = ['brief' => $brief, 'count' => $count];

        if ($this->whileWriting !== null) {
            ($this->whileWriting)($brief);
        }

        if ($this->responses !== []) {
            return array_shift($this->responses);
        }

        if ($this->writesNothing) {
            return '{"questions": []}';
        }

        return (string) json_encode(['questions' => $this->write($brief, $count)], JSON_UNESCAPED_UNICODE);
    }

    public function queueFacts(string ...$responses): self
    {
        array_push($this->factResponses, ...$responses);

        return $this;
    }

    /**
     * With nothing queued: plain facts that are true of any place, built from its name and
     * kind ("El Paso is a town in El Paso County, Texas."), one per category asked.
     */
    public function generateFacts(FactBrief $brief): string
    {
        $this->factBriefs[] = $brief;

        if ($this->factResponses !== []) {
            return array_shift($this->factResponses);
        }

        $facts = [];
        $lines = [
            'state' => ['%s is one of the fifty United States.', 'Every road sign you pass here was put up by %s or a town in it.', 'You are now driving in %s.'],
            'town' => ['%s is a place you can find on the map.', 'You are now passing through %s.', 'People live and work in %s.'],
            'landmark' => ['%s is a named place on the map.', '%s is close to the road you are on.', 'You are passing near %s.'],
        ];

        foreach ($brief->places as $place) {
            $pool = $lines[$place['kind']] ?? $lines['landmark'];

            for ($i = 0; $i < min($brief->perPlace, count($pool)); $i++) {
                $facts[] = [
                    'place_ref' => $place['ref'],
                    'fact' => sprintf($pool[$i], $place['name']),
                    'category' => 'geography',
                    'confidence' => 0.95,
                    'time_sensitive' => false,
                    'expires_at' => null,
                ];
            }
        }

        return (string) json_encode(['facts' => $facts], JSON_UNESCAPED_UNICODE);
    }

    public function judge(array $question, string $heard, float $timeoutS): ?bool
    {
        $this->judged[] = ['question' => (string) $question['question'], 'heard' => $heard, 'timeout' => $timeoutS];
        $key = self::key($heard);

        return array_key_exists($key, $this->judgements) ? $this->judgements[$key] : $this->judgeDefault;
    }

    private static function key(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
    }

    /** Questions that are true whatever the place: built from the names in the context. */
    private function write(TriviaBrief $brief, int $count): array
    {
        $context = $brief->context;
        $pool = [];

        if ($brief->kind === TriviaBrief::LOCATION && $context !== null && $context->state !== null) {
            foreach ($context->landmarks as $landmark) {
                $pool[] = $this->item("{$landmark['name']} is coming up. What kind of landmark is it?", $landmark['kind'], [$landmark['kind'] . 's'], "{$landmark['name']} is a {$landmark['kind']} in {$context->state}.", 'geography', 'landmark', $landmark['name'], $brief);
            }

            if ($context->town !== null) {
                $pool[] = $this->item("In which state is the town of {$context->town}?", $context->state, [], "{$context->town} is in {$context->state}.", 'geography', 'town', $context->town, $brief);
            }

            if ($context->county !== null) {
                $pool[] = $this->item("You are driving through a county right now. What is it called?", $context->county, [preg_replace('/ County$/', '', $context->county)], "This stretch of road is in {$context->county}, {$context->state}.", 'geography', 'county', $context->county, $brief);
            }

            if ($context->nextTown !== null) {
                $pool[] = $this->item("What is the next town on this route?", $context->nextTown['name'], [], "{$context->nextTown['name']} is the next town ahead.", 'geography', 'town', $context->nextTown['name'], $brief);
            }
        }

        foreach (self::GENERAL as [$question, $answer, $accepted, $fact, $category]) {
            $pool[] = $this->item($question, $answer, $accepted, $fact, $category, 'general', '', $brief);
        }

        // Each batch starts further into the pool, so batches differ.
        $offset = ($this->serial++ * $count) % max(1, count($pool));
        $pool = array_merge(array_slice($pool, $offset), array_slice($pool, 0, $offset));

        if ($brief->category !== null) {
            usort($pool, static fn (array $a, array $b): int => ($b['category'] === $brief->category) <=> ($a['category'] === $brief->category));
        }

        if ($brief->kind === TriviaBrief::LOCATION) {
            usort($pool, static fn (array $a, array $b): int => ($a['anchor']['type'] === 'general') <=> ($b['anchor']['type'] === 'general'));
        }

        return array_slice($pool, 0, $count);
    }

    private function item(string $question, string $answer, array $accepted, string $fact, string $category, string $anchor, string $name, TriviaBrief $brief): array
    {
        return [
            'question' => $question,
            'answer' => $answer,
            'accepted_answers' => $accepted,
            'fact' => $fact,
            'category' => $brief->category ?? $category,
            'difficulty' => $brief->difficulty,
            'confidence' => 0.95,
            'time_sensitive' => false,
            'expires_at' => null,
            'anchor' => ['type' => $anchor, 'name' => $name],
        ];
    }

    private const GENERAL = [
        ['How many legs does a spider have?', '8', ['eight'], 'Spiders are arachnids, not insects, which have six legs.', 'nature'],
        ['What is the largest planet in our solar system?', 'Jupiter', [], 'Jupiter is more than twice as massive as all the other planets together.', 'science'],
        ['What gas do plants take in from the air to make food?', 'Carbon dioxide', ['CO2', 'C O 2'], 'Plants use sunlight to turn carbon dioxide and water into sugar.', 'science'],
        ['How many players are on a soccer team on the field?', '11', ['eleven'], 'That includes the goalkeeper.', 'sports'],
        ['What is the capital of France?', 'Paris', [], 'Paris has been the capital of France for most of the last thousand years.', 'geography'],
        ['Which ocean is the largest?', 'Pacific Ocean', ['Pacific'], 'The Pacific covers about a third of the Earth\'s surface.', 'geography'],
        ['What is frozen water called?', 'Ice', [], 'Water freezes at 32 degrees Fahrenheit.', 'science'],
        ['How many sides does a hexagon have?', '6', ['six'], 'Honeybees build their combs from hexagons.', 'science'],
        ['What fruit is dried to make a raisin?', 'Grape', ['grapes'], 'It takes about four pounds of grapes to make one pound of raisins.', 'food'],
        ['In which sport would you score a touchdown?', 'American football', ['football'], 'A touchdown is worth six points.', 'sports'],
        ['What is the closest star to Earth?', 'The Sun', ['Sun'], 'Sunlight takes about eight minutes to reach Earth.', 'science'],
        ['Which animal is known as the king of the jungle?', 'Lion', ['lions'], 'Lions actually live mostly on grassland, not in jungles.', 'nature'],
        ['How many continents are there?', '7', ['seven'], 'Asia is the largest of the seven.', 'geography'],
        ['Who was the first president of the United States?', 'George Washington', ['Washington'], 'Washington took office in 1789.', 'history'],
        ['What is the main ingredient in guacamole?', 'Avocado', ['avocados'], 'Guacamole comes from Mexico.', 'food'],
        ['How many minutes are in an hour?', '60', ['sixty'], 'The 60-minute hour comes from ancient Babylonian counting.', 'science'],
        ['What color do you get by mixing blue and yellow paint?', 'Green', [], 'Blue and yellow are two of the three traditional primary paint colors.', 'science'],
        ['Which bird is the symbol of the United States?', 'Bald eagle', ['eagle'], 'The bald eagle was chosen as the national bird in 1782.', 'history'],
    ];
}
