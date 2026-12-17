# Discovery: fun facts about the places you drive through

While navigating, Waypoint says a short fact as the route crosses into a state ("Welcome to
Texas." and a fact), enters a city or town ("Now entering El Paso."), or passes a notable
landmark ("Coming up, Cristo Rey."). Facts are written by AI and are never presented as
verified: the first one of each drive says so, the card on screen says so, and "that's wrong"
flags one.

## Where the triggers come from

Worked out on the server from the drive's route; the browser only ever sends how far along it is
(`progress_m`), as for Look Ahead (`src/App/Services/Discovery/DiscoveryPlanner.php`):

- the route is reverse geocoded every kilometre (Photon, all at once), and each state line is
  narrowed down to about 60 m by halving the stretch either side of it;
- a town is entered where the geocoder's city (OpenStreetMap's boundaries; never a
  neighbourhood or district) changes, for two samples in a row; the town the drive starts in
  isn't "entered";
- landmarks are named museums, monuments, forts, battlefields, arches, waterfalls, hot springs,
  attractions, ruins and peaks within 3 miles (places table). Lakes, memorials and viewpoints are
  too many to be worth a fact.

Each trigger can be said anywhere in its window: a state for its first 30 miles, a town while
the route is in it, a landmark from half a mile before to a mile after. Towns entered within
4 minutes of each other keep the one the route is in longest; landmarks are kept 15 minutes
apart. The plan is kept with the drive (`navigation_sessions.discovery_json`), one per route.

## Facts

`place_facts`: place_ref (`state:texas`, `town:texas:el-paso`, `osm:way123`), region_key, the
place's name, category (history, geography, science, food, sports, pop_culture, nature), the
fact (40 words at most, written to be spoken), confidence, time_sensitive, expires_at,
flag_count, times_used, status, model. Shared by every user: stored facts are reused first.

Written by the same Claude setup as Road Battle's questions (`ClaudeTriviaProvider::generateFacts`:
TRIVIA_GENERATION_MODEL, effort, fallbacks, one line per call in `storage/logs/trivia-calls.log`,
call `facts`), three per place, up to six places a call, told what is already known about them.
`FactValidator` keeps only facts with confidence 0.8 or more, for a place that was asked about,
at most 40 words, not a question, no brackets or links, no opinion, not opening with "fun fact"
or "did you know", and a time-sensitive one only with an expiry after today. One worded like a
stored fact about the same place (60% word overlap) is dropped. Expired facts are never said, and
the daily RetireExpiredTriviaJob retires them.

Facts are made ready in the background: the driving view calls
`POST /api/navigation/{id}/discovery/prepare` at Go, after a reroute and every 30 miles, without
waiting. Each call writes at most one batch, for the places the drive could actually reach a fact
for in the next 90 minutes at the user's setting, so a short loss of signal costs nothing. Writing
is capped per user per day (`FACTS_DAILY_LIMIT`, 150 facts) and to `FACTS_GENERATION_PER_MINUTE`
batches a minute (2). `GET /api/navigation/{id}/discovery?progress_m=` gives the triggers from 3
miles behind to 100 miles ahead with the facts this user hasn't heard (`fact_plays`), every 5
minutes or 10 miles.

## Speaking

Through NavVoice's `discovery` channel, the lowest: any turn prompt or Look Ahead alert cuts a
fact off (it is tried once more later), and a fact never counts as guidance, so an alert never
waits for one. The driving view only starts one when nothing is being said, Ask isn't listening,
no Road Battle round is in play, and the next turn's prompt is at least 20 seconds away.

The setting on `/vehicles` (`users.fun_facts`): **Off**, **Occasional** (at most one every 20
minutes; the default) or **Regular** (one every 10). Road Battle's own facts count toward it, so
while a game runs its facts take the turns; facts resume once the game pauses or ends. A town that
comes up too soon after the last fact can still be said later while the route is in it.

Voice commands (tap Ask, or to the game's microphone): **"tell me more"** says another fact about
the last fact's place (or about where the car is), and **"that's wrong"** flags the last fact
said in the past 5 minutes. A flag counts once per user (`fact_flags`); three users retire the
fact, as three disputes take a trivia question out of play.

## Admin: `/admin/facts` (super admins)

Every fact, flagged first: filter by flagged, active, time-sensitive or retired, search by place
or text; edit the text, category and expiry; retire; reactivate (flags cleared).

## Files

- `database/migrations/042`-`045`: `navigation_sessions.discovery_json`, `place_facts`,
  `fact_flags` and `fact_plays`, `users.fun_facts`, `trivia_generation_usage.facts`
- `src/App/Services/Discovery/`: `DiscoveryPlanner`, `FactService`, `FactValidator`, `FactBrief`
- `src/App/Models/PlaceFact.php`; `src/App/Controllers/DiscoveryController.php`,
  `FactAdminController.php`, `views/admin/facts/`
- `public_html/js/discovery.js` (`tests/js/discovery.test.mjs`)
