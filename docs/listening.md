# Listening: Road Battle answers and Ask

Speech recognition is used for Road Battle's answers and for Ask ("what's ahead?", "next rest
area?", "tell me more", "that's wrong", Overnight's commands). Since 2026-12-15:

- **What was heard is shown**, large, for a few seconds (the driving view and the standalone game
  page), with why it didn't count when it didn't: "No player's name heard", "Not sure that was
  heard right", "Couldn't make out the words", "Not a question Waypoint knows". Read-only, so it
  is shown while moving too.
- **"Didn't catch that, say it again"**, once a round, when the recognizer isn't sure (confidence
  under 0.5, where it gives one), heard speech it couldn't make out (`no-match`), or nobody's name
  is in what was said. The microphone stops while it is said, and the window gets back that time
  plus 5 seconds.
- **The listening window** is a setting on `/vehicles`: 8, 12 (default, `TRIVIA_LISTEN_SECONDS`)
  or 16 seconds (`users.listen_seconds`).
- **Outcomes are counted**, never the words or audio: each answer window and each Ask is heard,
  low_confidence or not_heard, sent every couple of minutes as counts with the platform (app or
  browser) and microphone (`POST /api/speech/outcomes`, table `speech_outcomes`, no user).

## In the Android app

`@capgo/capacitor-speech-recognition` (8.6.0 installed; 9.0.1, the latest on 2026-12-15, needs
Capacitor 9) neither lowers music while listening nor picks a Bluetooth microphone, and it
returns no confidence scores. So `WaypointShellPlugin.listening({ on, preferBluetooth })` does
the first two while the microphone is on (`native-bridge.js` `nativeListening`, called by
`SpeechListener`'s `onActive`):

- transient "may duck" audio focus (`USAGE_ASSISTANT`): music is lowered, not paused;
- a connected Bluetooth headset or car hands-free microphone (`setCommunicationDevice` with a
  `TYPE_BLUETOOTH_SCO` or `TYPE_BLE_HEADSET` device on Android 12+, Bluetooth SCO before),
  falling back to the phone's. It answers which one it picked, and that goes with the counts.
  Both are undone when listening stops, or after 3 minutes if the page never says.

Needs `MODIFY_AUDIO_SETTINGS` (a normal permission, never asked for). In the app, a result has
no confidence (`null`, "not said", never "sure"), so "say it again" comes from `no-match` and
missing names there.
