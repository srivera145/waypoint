# Road Battle

A hands-free trivia game for everyone in the car, hosted by Waypoint's voice. Waypoint reads a
question, listens for about 12 seconds, and the first player to call out their name and the
right answer ("Emily, Lake Superior!") wins the round. Questions are about where the car is and
what is coming up on the route, mixed with general ones. Navigation always comes first.

## Where to play

- **On a drive**: the star button on the driving view (`/navigate/{id}`) opens the setup sheet.
  It only opens when stopped or in Passenger mode. The scoreboard then sits at the top of the
  bottom bar. While moving, its only control is Pause; everything else is voice.
- **Without navigation**: `/battle/new` (also on the dashboard). The user types a town ("Park
  City, Utah"). Waypoint can't tell whether the phone is moving here, so the page says that
  whoever taps or types should be a passenger.

## How a round runs

announce → read the question → listen → judge → say who won and the score → read the fact →
a few seconds listening for commands → the next round.

- **Answers.** `public_html/js/rb-callouts.js` splits what was heard at each player's name or
  nickname, matched by sound ("Emilee" is Emily). The order spoken is the order in the text.
  The first right answer wins. A wrong answer locks that player out for the round. With one
  player, an answer without a name is theirs. With more, Waypoint says "Say your name first."
- **Judging.** `AnswerMatcher` (PHP) and `rb-match.js` (the same rules, in the browser) ignore
  case, punctuation, "the/a/an" and words like "lake" or "mount". They hear numbers either way
  ("16" = "sixteen", "nineteen eighty four" = 1984) and accept near misses, with more leeway
  for longer answers. `tests/fixtures/answer-matcher.json` holds the cases both must agree on.
  The answer said among other words is certain only when the rest is filler ("silver, I
  think"). Anything else ("salt lick" for Salt Lake City, "Uinta Wasatch") is uncertain, as is
  a place word the answer doesn't have ("Salt Lake County" for Salt Lake City).
  When the match is close but not certain, the server asks Claude yes or no, waiting at most
  `TRIVIA_JUDGE_TIMEOUT_S`. If there's no answer in time, the answer counts as wrong, and a
  dispute awards the points.
- **Scoring.** easy 100, medium 150, hard 200, plus 50 for each answer in a row past the third,
  up to +200.
- **Adaptive.** Each age group has a level (kid easy, teen and adult medium). Ordinary
  questions use the youngest player's. A player with 5 in a row (then 10, 15...) gets a hard
  question that only they can win: "Alex has five in a row. This one's for Alex, hard
  question."
- **Voice commands**, from anyone: pause game, resume game, repeat, skip, score, end game,
  dispute. The typed box takes them too.
- **Pausing.** "Pause game" or the Pause button. While paused, the microphone listens for
  "resume game" for at most `TRIVIA_PAUSED_LISTEN_SECONDS` (default 120). Then it goes off,
  Waypoint says "Game paused. Tap Resume when you're ready.", and the game stays paused. On
  the driving view, Resume is a tap only when stopped or in Passenger mode. Pause is a tap at
  any time.

## Navigation always wins

`public_html/js/rb-host.js` runs the game and speaks only on `NavVoice`'s lowest channel,
`game`.

- A question never starts while guidance is being said or waits to be. It also never starts
  when a turn prompt is due within 45 seconds at the current speed (`secondsToNextPrompt`,
  which allows for the speed reading being 10% off).
- Any turn prompt cuts off what the game is saying and drops what it has queued. If that
  happens while a question is read or answered, the round is marked `interrupted` and the same
  question is asked again once the way is clear.
- Look Ahead alerts wait while a round is in play and are said after the result. A road
  closure is the exception: it cuts in like a turn prompt.
- The microphone is never on while Waypoint speaks.

## Questions

`TriviaService` picks, in order:

1. a question from the shared bank (`trivia_questions`): active, not expired, confidence 0.8
   or more, the round's difficulty and age group, and never asked to this user before. A
   location round looks, in order:
   - near: a landmark at hand, this town or the next, a county or state question;
   - anywhere in the county (`region_key`), such as a landmark that isn't one of the nearest;
   - anywhere in the state;
   - general questions.

   With a theme, all of that in the theme's category first, then in any.
2. otherwise a new batch of 5, written by Claude, validated and stored, then step 1 again;
3. otherwise one asked in an earlier game, then one at any level, rather than none.

About 3 rounds in 5 are about the place. With a theme, 3 in 4 are in its category. The wider
reuse in step 1 means a round may get a general question while the bank has nothing local
left. A batch is only written when nothing at all is unused.

**Location, without coordinates from the browser.** During a drive the browser sends
`progress_m` (metres along the route) and nothing else. Any other field is refused. The server
finds the point on the drive's own route and reverse geocodes it with Photon for the town,
county and state. It takes landmarks within 5 miles of the next 30 miles of route from the
`places` table (`docs/places-import.md`) and looks every 5 miles ahead for the next town.
A question about something coming up starts with "You're about 20 miles from Park City."
Spoken distances are always in miles. A standalone game is placed by the typed town alone.
`region_key` is the state and county (`utah:summit-county`), or the state alone.

**Writing questions** (`ClaudeTriviaProvider`, through Keel's `AiService`, on the server only):
the model gets the names (town, county, state, road, next town, landmarks and their kinds) and
the difficulty, age group and category wanted. It returns JSON through structured outputs.
`TriviaQuestionValidator` checks every item again and drops:

- anything malformed;
- confidence under 0.8;
- a question over 30 words, or one that isn't a question;
- an answer over 5 words, or a date range;
- an opinion question.

- a time-sensitive question without a future `expires_at`.

A landmark the model names that isn't in the list becomes a county question.

**Two models.** Writing needs the facts right: `TRIVIA_GENERATION_MODEL`, default
`claude-opus-5-5`, medium effort, about 20 s a batch. Judging needs speed:
`TRIVIA_JUDGE_MODEL`, default `claude-haiku-5-5`, low effort, `TRIVIA_JUDGE_TIMEOUT_S` (4 s).
Each has its own effort, max tokens, timeout and fallbacks settings (`.env.example`); the
older `TRIVIA_MODEL`/`TRIVIA_EFFORT`/`TRIVIA_MAX_TOKENS`/`TRIVIA_FALLBACKS` still apply to
writing when the new names are unset. Haiku has no server-side refusal fallback, and the API
docs say not to send the parameter to it, so it never is. A refusal from the judge counts as
no verdict: the answer is wrong and can be disputed.

**No repeats.** The writer is told up to 30 of the region's stored questions (shortened) with
"Do not repeat these topics." Then, before anything is stored, a new question is dropped (and
logged) when an active question in the same region, at the same difficulty and age group,
has the same answer and wording that overlaps 60% or more. Overlap is the share of the shorter
question's topic words (lowercase, punctuation and filler words gone) that the other also
has. The same question written for another age group is kept: that's how each level gets its
own copy.

**Questions that go out of date.** The writer sets `time_sensitive` and an `expires_at` (the
first day it may no longer be true) for anything about current events, office holders,
records, rankings or upcoming plans. A time-sensitive question with no future expiry is never
stored. From its expiry day a question is never picked. Once a day `RetireExpiredTriviaJob`
sets those to `retired`. Keel's queue has no scheduler, so the job queues its own next run
(03:00 UTC). Start it once with `php scripts/schedule_trivia_jobs.php`, and keep a worker
running (`php database/queue-work.php`, or `--once` from cron). The Sundance questions are
marked to expire on 2027-01-01, when the festival leaves Park City.

**Ending a game cancels its next round.** The browser fetches the next round while the last
one is announced. Ending the game aborts that request. On the server, a batch that was being
written when the game ended is thrown away unstored, its 5 questions are given back to the
day's allowance, and no round is added to a finished game. Anthropic still bills a call that
had already started.

**Every Claude call is logged**, one JSON line each, to `TRIVIA_CALL_LOG` (default
`storage/logs/trivia-calls.log`): when, generate or judge, the model, the model that
answered, milliseconds, tokens and the outcome. Never the prompt, the answer or a key.

**Limits.** At most `TRIVIA_DAILY_QUESTION_LIMIT` questions are generated per user per day
(default 200), counted in batches, so a free tier can be capped later. Generation is also
limited to `TRIVIA_GENERATION_PER_MINUTE` batches a minute, so a game retrying after a failure
can't spend the allowance in a loop. When a game runs out, it says so and pauses.

**Questions can be wrong.** Nothing is presented as verified: setup says so, the game says so
at the start, and the summary says the facts are worth double-checking. "Dispute" takes back
the last answered question's points and adds a flag (once per user per question). At 3 flags
the question's status becomes `flagged` and it is never asked again. `retired` is for a person
reviewing flagged questions.

**Reviewing the bank: `/admin/trivia`** (super admins, `users.is_super_admin`; anyone else is
sent to the dashboard). It lists flagged, time-sensitive and retired questions with their
dispute counts and expiry dates. A reviewer can retire a question, reactivate one (its
disputes are cleared, so it takes 3 new ones to flag it again), or correct its answer, other
accepted answers and fact. Each change is in the activity log.

## Privacy

- On Chrome, speech recognition audio goes to Google's speech service, not the device. Setup
  says this once and records the acknowledgement (`users.speech_notice_ack_at`).
- Waypoint keeps only the recognized text of each round (`game_rounds.transcript`). It deletes
  it when the game ends: from the game, at the round limit, when the drive ends, or when
  another game starts. Audio is never stored.
- `trivia_questions` is shared and holds no user data. Who was asked what is in `game_rounds`,
  through `games.user_id`. Every game, player and round query is scoped to the owner.
- The API key never reaches the browser.

## Without speech recognition

If the browser has none (Firefox, for one), or the microphone is refused, answers are typed in
the same panel, with the same parser and matcher. The game says why. While moving, the typed
box is only in Passenger mode. In development (`APP_ENV` not `production`) the typed box is
always there, as a test tool.

## Config

See the Road Battle block in `.env.example`. `TRIVIA_PROVIDER=fake` plays with simple
built-in questions and no API key. The test suites use it.

## Checking it

- `vendor/bin/phpunit` (TriviaServiceTest, BattleFeatureTest, AnswerMatcherTest,
  PlaceImporterTest) and `node --test "tests/js/*.test.mjs"` (rb-match, rb-callouts, nav-voice,
  rb-host). rb-host's drive test runs a 4-player game over the real Salt Lake City to Park
  City route (`tests/js/fixtures/slc-park-city.json`) at 45, 55 and 65 mph, with a fake speech
  engine.
- `php scripts/trivia_sample.php` makes one real generation call for Summit County with Park
  City's landmarks and prints the questions, so they can be checked by eye. It needs
  `ANTHROPIC_API_KEY`.
