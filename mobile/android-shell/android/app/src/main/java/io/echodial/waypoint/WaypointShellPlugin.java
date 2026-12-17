package io.echodial.waypoint;

import android.Manifest;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.location.LocationManager;
import android.media.AudioAttributes;
import android.media.AudioDeviceInfo;
import android.media.AudioFocusRequest;
import android.media.AudioManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.PowerManager;
import android.provider.Settings;
import android.speech.RecognitionSupport;
import android.speech.RecognitionSupportCallback;
import android.speech.RecognizerIntent;
import android.speech.SpeechRecognizer;
import android.speech.tts.TextToSpeech;
import android.speech.tts.UtteranceProgressListener;
import android.webkit.CookieManager;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.WebView;

import androidx.core.app.NotificationManagerCompat;
import androidx.core.content.ContextCompat;
import androidx.core.location.LocationManagerCompat;

import com.equimaps.capacitor_background_geolocation.WatcherReset;
import com.getcapacitor.JSObject;
import com.getcapacitor.Logger;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.WebViewListener;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;

import java.util.ArrayList;
import java.util.HashSet;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;

/**
 * What the Waypoint shell adds to the site beyond the third-party plugins (public_html/js/
 * native-bridge.js is its only caller):
 *
 *  - speak / stopSpeaking: Android text-to-speech as navigation guidance. Each utterance holds
 *    transient audio focus that lets music duck (not pause) while it is said, released shortly
 *    after the last one ends. One utterance at a time; a new one cuts off the one in progress,
 *    because the queue and its priorities live in the page (nav-voice.js). speak resolves once,
 *    with how it ended: spoken, interrupted, error or unavailable.
 *  - location and notification permission states and requests, with "precise" and the phone's
 *    own location switch reported apart, so the page can say exactly what is off.
 *  - openSettings: the app's settings page, its notification settings, or the location switch.
 *  - onDeviceSpeech: whether speech in a language is turned into text on the phone itself (its
 *    on-device model installed), so Road Battle's notice can say so truthfully.
 *  - listening: while the page's speech recognition listens (Road Battle answers, Ask), holds
 *    transient "may duck" audio focus so music is lowered, and routes the microphone to a
 *    connected Bluetooth headset or car hands-free (setCommunicationDevice on Android 12+,
 *    Bluetooth SCO before), falling back to the phone's microphone. The speech recognition
 *    plugin (@capgo/capacitor-speech-recognition) does neither itself. Resolves which microphone
 *    was chosen: bluetooth or phone.
 *  - setDriving: holds a partial wake lock while a drive is active, so GPS fixes, reroutes and
 *    prompts keep being processed with the screen off. It also remembers the drive's location
 *    watcher: if the page navigates away or reloads (or its renderer dies) without stopping it,
 *    the watcher is removed here, so location is never collected with no drive on screen.
 */
@CapacitorPlugin(
    name = "WaypointShell",
    permissions = {
        @Permission(strings = { Manifest.permission.ACCESS_COARSE_LOCATION, Manifest.permission.ACCESS_FINE_LOCATION }, alias = WaypointShellPlugin.LOCATION),
        @Permission(strings = { Manifest.permission.POST_NOTIFICATIONS }, alias = WaypointShellPlugin.NOTIFICATIONS),
    }
)
public class WaypointShellPlugin extends Plugin {

    static final String LOCATION = "location";
    static final String NOTIFICATIONS = "notifications";

    private static final String TAG = "WaypointShell";

    /** How long audio focus is kept after an utterance, so back-to-back prompts don't un-duck music between them. */
    private static final long FOCUS_HOLD_MS = 700;

    /** A wake lock is never held longer than this, even if the page never says the drive ended. */
    private static final long WAKE_LOCK_MAX_MS = 12L * 60 * 60 * 1000;

    private static final AudioAttributes GUIDANCE = new AudioAttributes.Builder()
        .setUsage(AudioAttributes.USAGE_ASSISTANCE_NAVIGATION_GUIDANCE)
        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
        .build();

    private final Handler main = new Handler(Looper.getMainLooper());

    // --- Speech (all of it on the main thread) ---------------------------------------------

    private TextToSpeech tts;
    /** 0 starting, 1 ready, -1 no speech engine. */
    private int ttsState = 0;
    private final List<Runnable> whenTtsReady = new ArrayList<>();
    private final Map<String, PluginCall> utterances = new LinkedHashMap<>();
    private int utteranceCounter = 0;
    private AudioManager audioManager;
    private AudioFocusRequest focusRequest;
    private boolean focusHeld = false;
    private final AudioManager.OnAudioFocusChangeListener focusListener = (change) -> {};
    private final Runnable releaseFocus = this::abandonFocus;

    // --- Listening (main thread) ------------------------------------------------------------

    private AudioFocusRequest listenFocusRequest;
    private boolean listenFocusHeld = false;
    /** The microphone was routed to Bluetooth for this listen (cleared when it ends). */
    private boolean bluetoothRouted = false;
    private boolean scoStarted = false;
    /** A listen that never ends (the page went away) gives the microphone back after this long. */
    private static final long LISTEN_MAX_MS = 3L * 60 * 1000;
    private final Runnable endListening = this::stopListening;

    private static final AudioAttributes LISTENING = new AudioAttributes.Builder()
        .setUsage(AudioAttributes.USAGE_ASSISTANT)
        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
        .build();

    // --- Driving -----------------------------------------------------------------------

    private PowerManager.WakeLock wakeLock;
    private final Set<String> watcherIds = new HashSet<>();
    private WebViewListener pageListener;

    @Override
    public void load() {
        super.load();

        audioManager = (AudioManager) getContext().getSystemService(Context.AUDIO_SERVICE);
        main.post(this::startTts);
    }

    /**
     * The page listener goes in here, once, not in load(): Capacitor builds the bridge (which
     * loads the plugins) and then replaces its list of WebView listeners, so one added in load()
     * is dropped and never called. Capacitor's own SystemBars plugin waits for onStart the same way.
     */
    @Override
    protected void handleOnStart() {
        super.handleOnStart();

        if (pageListener != null) {
            return;
        }

        pageListener = new WebViewListener() {
                @Override
                public void onPageLoaded(WebView webView) {
                    // A sign-in kept "remembered" is a cookie: write it to disk now, not at the
                    // WebView's next batch, so Android ending the app doesn't lose it.
                    CookieManager.getInstance().flush();
                }

                @Override
                public void onPageStarted(WebView webView) {
                    // Any page load ends the page's drive, whether it stopped it or not.
                    endDrive("page changed");
                    stopSpeakingNow();
                }

                @Override
                public boolean onRenderProcessGone(WebView webView, RenderProcessGoneDetail detail) {
                    // The page and everything it ran are gone: stop location, then start over
                    // with a fresh WebView rather than letting the app crash.
                    Logger.warn(TAG, "WebView renderer gone (crashed: " + (detail != null && detail.didCrash()) + ")");
                    endDrive("renderer gone");
                    stopSpeakingNow();
                    if (getActivity() != null) {
                        getActivity().recreate();
                    }
                    return true;
                }
            };
        bridge.addWebViewListener(pageListener);
    }

    @Override
    protected void handleOnPause() {
        // Leaving the app (for Settings, say, before a Force stop): cookies go to disk first.
        CookieManager.getInstance().flush();
        super.handleOnPause();
    }

    @Override
    protected void handleOnDestroy() {
        endDrive("app closed");
        main.removeCallbacksAndMessages(null);
        stopListening();
        abandonFocus();
        if (tts != null) {
            tts.shutdown();
            tts = null;
        }
        super.handleOnDestroy();
    }

    /* ------------------------------------------------------------------------------------ */
    /* Speech                                                                               */
    /* ------------------------------------------------------------------------------------ */

    private void startTts() {
        tts = new TextToSpeech(getContext(), (status) -> main.post(() -> {
            ttsState = status == TextToSpeech.SUCCESS ? 1 : -1;

            if (ttsState == 1 && tts != null) {
                tts.setAudioAttributes(GUIDANCE);
            } else {
                Logger.warn(TAG, "No text-to-speech engine (status " + status + ")");
            }

            List<Runnable> waiting = new ArrayList<>(whenTtsReady);
            whenTtsReady.clear();
            waiting.forEach(Runnable::run);
        }));

        tts.setOnUtteranceProgressListener(
            new UtteranceProgressListener() {
                @Override
                public void onStart(String utteranceId) {}

                @Override
                public void onDone(String utteranceId) {
                    main.post(() -> finishUtterance(utteranceId, "spoken"));
                }

                @Override
                @SuppressWarnings("deprecation")
                public void onError(String utteranceId) {
                    main.post(() -> finishUtterance(utteranceId, "error"));
                }

                @Override
                public void onError(String utteranceId, int errorCode) {
                    main.post(() -> finishUtterance(utteranceId, "error"));
                }

                @Override
                public void onStop(String utteranceId, boolean interrupted) {
                    main.post(() -> finishUtterance(utteranceId, "interrupted"));
                }
            }
        );
    }

    /** {available: boolean}: false only once the phone has said it has no speech engine. */
    @PluginMethod
    public void speechStatus(PluginCall call) {
        main.post(() -> {
            if (ttsState == 0) {
                whenTtsReady.add(() -> call.resolve(new JSObject().put("available", ttsState == 1)));
            } else {
                call.resolve(new JSObject().put("available", ttsState == 1));
            }
        });
    }

    /** {text, lang?: 'en-US', rate?: 1} → {outcome}. Cuts off whatever is being said. */
    @PluginMethod
    public void speak(PluginCall call) {
        String text = call.getString("text", "");
        String lang = call.getString("lang", "en-US");
        float rate = call.getFloat("rate", 1f);

        main.post(() -> {
            if (ttsState == 0) {
                whenTtsReady.add(() -> say(call, text, lang, rate));
            } else {
                say(call, text, lang, rate);
            }
        });
    }

    private void say(PluginCall call, String text, String lang, float rate) {
        if (ttsState != 1 || tts == null) {
            call.resolve(outcome("unavailable"));
            return;
        }

        // QUEUE_FLUSH below stops what is being said; settle its call now (onStop may not come).
        settleAll("interrupted");

        if (text == null || text.trim().isEmpty()) {
            call.resolve(outcome("spoken"));
            scheduleFocusRelease();
            return;
        }

        main.removeCallbacks(releaseFocus);
        requestFocus();

        Locale locale = Locale.forLanguageTag(lang);
        if (tts.isLanguageAvailable(locale) >= TextToSpeech.LANG_AVAILABLE) {
            tts.setLanguage(locale);
        }
        tts.setSpeechRate(rate > 0 ? rate : 1f);

        String id = "wp-" + (++utteranceCounter);
        utterances.put(id, call);

        Bundle params = new Bundle();
        params.putFloat(TextToSpeech.Engine.KEY_PARAM_VOLUME, 1f);

        if (tts.speak(text, TextToSpeech.QUEUE_FLUSH, params, id) != TextToSpeech.SUCCESS) {
            finishUtterance(id, "error");
        }
    }

    /** Stops speaking at once; a pending speak resolves "interrupted". */
    @PluginMethod
    public void stopSpeaking(PluginCall call) {
        main.post(() -> {
            stopSpeakingNow();
            call.resolve();
        });
    }

    private void stopSpeakingNow() {
        if (tts != null && ttsState == 1) {
            tts.stop();
        }
        settleAll("interrupted");
        scheduleFocusRelease();
    }

    private void finishUtterance(String id, String how) {
        PluginCall call = utterances.remove(id);

        if (call != null) {
            call.resolve(outcome(how));
        }

        if (utterances.isEmpty()) {
            scheduleFocusRelease();
        }
    }

    private void settleAll(String how) {
        List<PluginCall> calls = new ArrayList<>(utterances.values());
        utterances.clear();
        calls.forEach((pending) -> pending.resolve(outcome(how)));
    }

    private static JSObject outcome(String how) {
        return new JSObject().put("outcome", how);
    }

    private void scheduleFocusRelease() {
        main.removeCallbacks(releaseFocus);
        main.postDelayed(releaseFocus, FOCUS_HOLD_MS);
    }

    @SuppressWarnings("deprecation")
    private void requestFocus() {
        if (focusHeld || audioManager == null) {
            return;
        }

        int result;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            if (focusRequest == null) {
                focusRequest = new AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK)
                    .setAudioAttributes(GUIDANCE)
                    .setWillPauseWhenDucked(false)
                    .setOnAudioFocusChangeListener(focusListener, main)
                    .build();
            }
            result = audioManager.requestAudioFocus(focusRequest);
        } else {
            result = audioManager.requestAudioFocus(focusListener, AudioManager.STREAM_MUSIC, AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK);
        }

        // Refused (a phone call, say): the prompt is still said, as other navigation apps do.
        focusHeld = result == AudioManager.AUDIOFOCUS_REQUEST_GRANTED;
    }

    @SuppressWarnings("deprecation")
    private void abandonFocus() {
        if (!focusHeld || audioManager == null) {
            return;
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            audioManager.abandonAudioFocusRequest(focusRequest);
        } else {
            audioManager.abandonAudioFocus(focusListener);
        }
        focusHeld = false;
    }

    /* ------------------------------------------------------------------------------------ */
    /* Listening                                                                            */
    /* ------------------------------------------------------------------------------------ */

    /**
     * {on: boolean, preferBluetooth: boolean} -> {microphone: 'bluetooth'|'phone', ducking: boolean}.
     * On: music ducks and, given preferBluetooth, a connected Bluetooth microphone takes over.
     * Off: both are undone.
     */
    @PluginMethod
    public void listening(PluginCall call) {
        boolean on = Boolean.TRUE.equals(call.getBoolean("on", false));
        boolean preferBluetooth = Boolean.TRUE.equals(call.getBoolean("preferBluetooth", true));

        main.post(() -> {
            if (audioManager == null) {
                audioManager = (AudioManager) getContext().getSystemService(Context.AUDIO_SERVICE);
            }

            if (!on || audioManager == null) {
                stopListening();
                call.resolve(new JSObject().put("microphone", "phone").put("ducking", false));
                return;
            }

            requestListenFocus();
            String microphone = preferBluetooth && routeToBluetooth() ? "bluetooth" : "phone";
            main.removeCallbacks(endListening);
            main.postDelayed(endListening, LISTEN_MAX_MS);
            call.resolve(new JSObject().put("microphone", microphone).put("ducking", listenFocusHeld));
        });
    }

    private void stopListening() {
        main.removeCallbacks(endListening);
        clearBluetoothRoute();
        abandonListenFocus();
    }

    @SuppressWarnings("deprecation")
    private void requestListenFocus() {
        if (listenFocusHeld || audioManager == null) {
            return;
        }

        int result;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            if (listenFocusRequest == null) {
                listenFocusRequest = new AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK)
                    .setAudioAttributes(LISTENING)
                    .setWillPauseWhenDucked(false)
                    .setOnAudioFocusChangeListener(focusListener, main)
                    .build();
            }
            result = audioManager.requestAudioFocus(listenFocusRequest);
        } else {
            result = audioManager.requestAudioFocus(focusListener, AudioManager.STREAM_MUSIC, AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK);
        }

        listenFocusHeld = result == AudioManager.AUDIOFOCUS_REQUEST_GRANTED;
    }

    @SuppressWarnings("deprecation")
    private void abandonListenFocus() {
        if (!listenFocusHeld || audioManager == null) {
            return;
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            audioManager.abandonAudioFocusRequest(listenFocusRequest);
        } else {
            audioManager.abandonAudioFocus(focusListener);
        }
        listenFocusHeld = false;
    }

    /** True when a connected Bluetooth microphone now takes the recording. */
    @SuppressWarnings("deprecation")
    private boolean routeToBluetooth() {
        if (bluetoothRouted) {
            return true;
        }

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                for (AudioDeviceInfo device : audioManager.getAvailableCommunicationDevices()) {
                    int type = device.getType();
                    if (type == AudioDeviceInfo.TYPE_BLUETOOTH_SCO || type == AudioDeviceInfo.TYPE_BLE_HEADSET) {
                        bluetoothRouted = audioManager.setCommunicationDevice(device);
                        return bluetoothRouted;
                    }
                }
                return false;
            }

            boolean hasHeadset = false;
            for (AudioDeviceInfo device : audioManager.getDevices(AudioManager.GET_DEVICES_INPUTS)) {
                if (device.getType() == AudioDeviceInfo.TYPE_BLUETOOTH_SCO) {
                    hasHeadset = true;
                }
            }
            if (!hasHeadset || !audioManager.isBluetoothScoAvailableOffCall()) {
                return false;
            }
            audioManager.startBluetoothSco();
            audioManager.setBluetoothScoOn(true);
            scoStarted = true;
            bluetoothRouted = true;
            return true;
        } catch (RuntimeException exception) {
            Logger.warn(TAG, "Bluetooth microphone not available: " + exception.getMessage());
            return false;
        }
    }

    @SuppressWarnings("deprecation")
    private void clearBluetoothRoute() {
        if (!bluetoothRouted || audioManager == null) {
            return;
        }

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                audioManager.clearCommunicationDevice();
            } else if (scoStarted) {
                audioManager.setBluetoothScoOn(false);
                audioManager.stopBluetoothSco();
            }
        } catch (RuntimeException exception) {
            Logger.warn(TAG, "Could not release the Bluetooth microphone: " + exception.getMessage());
        }

        scoStarted = false;
        bluetoothRouted = false;
    }

    /* ------------------------------------------------------------------------------------ */
    /* Permissions                                                                          */
    /* ------------------------------------------------------------------------------------ */

    /**
     * {location: 'granted'|'prompt'|'prompt-with-rationale'|'denied', precise: boolean,
     *  servicesEnabled: boolean}. 'granted' with precise false is "Approximate" only.
     */
    @PluginMethod
    public void locationStatus(PluginCall call) {
        call.resolve(locationState());
    }

    /** Shows the system's location prompt (unless Android won't ask again), then locationStatus. */
    @PluginMethod
    public void requestLocation(PluginCall call) {
        if (granted(Manifest.permission.ACCESS_FINE_LOCATION)) {
            call.resolve(locationState());
            return;
        }
        requestPermissionForAlias(LOCATION, call, "afterLocationRequest");
    }

    @PermissionCallback
    private void afterLocationRequest(PluginCall call) {
        call.resolve(locationState());
    }

    private JSObject locationState() {
        boolean fine = granted(Manifest.permission.ACCESS_FINE_LOCATION);
        boolean coarse = granted(Manifest.permission.ACCESS_COARSE_LOCATION);
        String state = fine || coarse ? "granted" : getPermissionState(LOCATION).toString();
        LocationManager manager = (LocationManager) getContext().getSystemService(Context.LOCATION_SERVICE);

        return new JSObject()
            .put("location", state)
            .put("precise", fine)
            .put("servicesEnabled", manager != null && LocationManagerCompat.isLocationEnabled(manager));
    }

    /** {notifications: 'granted'|'prompt'|'prompt-with-rationale'|'denied'}. */
    @PluginMethod
    public void notificationStatus(PluginCall call) {
        call.resolve(notificationState());
    }

    @PluginMethod
    public void requestNotifications(PluginCall call) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU || granted(Manifest.permission.POST_NOTIFICATIONS)) {
            call.resolve(notificationState());
            return;
        }
        requestPermissionForAlias(NOTIFICATIONS, call, "afterNotificationRequest");
    }

    @PermissionCallback
    private void afterNotificationRequest(PluginCall call) {
        call.resolve(notificationState());
    }

    private JSObject notificationState() {
        boolean enabled = NotificationManagerCompat.from(getContext()).areNotificationsEnabled();
        String state;

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
            // No runtime permission before Android 13: only the app's notification switch.
            state = enabled ? "granted" : "denied";
        } else if (granted(Manifest.permission.POST_NOTIFICATIONS)) {
            state = enabled ? "granted" : "denied";
        } else {
            PermissionState permission = getPermissionState(NOTIFICATIONS);
            state = permission == null ? "prompt" : permission.toString();
        }

        return new JSObject().put("notifications", state);
    }

    private boolean granted(String permission) {
        return ContextCompat.checkSelfPermission(getContext(), permission) == PackageManager.PERMISSION_GRANTED;
    }

    /** {kind: 'app'|'notifications'|'location'}: opens that settings screen. */
    @PluginMethod
    public void openSettings(PluginCall call) {
        String kind = call.getString("kind", "app");
        String packageName = getContext().getPackageName();
        Intent intent;

        if ("location".equals(kind)) {
            intent = new Intent(Settings.ACTION_LOCATION_SOURCE_SETTINGS);
        } else if ("notifications".equals(kind) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            intent = new Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName);
        } else {
            intent = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null));
        }

        intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);

        try {
            getContext().startActivity(intent);
            call.resolve();
        } catch (Exception exception) {
            // Some phones lack a screen: the app's own settings page always exists.
            Intent fallback = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null));
            fallback.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            getContext().startActivity(fallback);
            call.resolve();
        }
    }

    /* ------------------------------------------------------------------------------------ */
    /* Driving                                                                              */
    /* ------------------------------------------------------------------------------------ */

    /**
     * {active: true, watcher: '<BackgroundGeolocation watcher id>'} when a drive starts;
     * {active: false} when it ends (the page removes its watcher itself, too).
     */
    @PluginMethod
    public void setDriving(PluginCall call) {
        boolean active = Boolean.TRUE.equals(call.getBoolean("active", false));
        String watcher = call.getString("watcher");

        main.post(() -> {
            if (active) {
                if (watcher != null && !watcher.isEmpty()) {
                    watcherIds.add(watcher);
                }
                holdWakeLock();
            } else {
                endDrive(null);
            }
            call.resolve(new JSObject().put("driving", active));
        });
    }

    private void holdWakeLock() {
        if (wakeLock == null) {
            PowerManager power = (PowerManager) getContext().getSystemService(Context.POWER_SERVICE);
            wakeLock = power.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "waypoint:navigation");
            wakeLock.setReferenceCounted(false);
        }
        if (!wakeLock.isHeld()) {
            wakeLock.acquire(WAKE_LOCK_MAX_MS);
        }
    }

    /** Removes any watcher the page left running and lets the CPU sleep. */
    private void endDrive(String reason) {
        if (!watcherIds.isEmpty()) {
            if (reason != null) {
                Logger.info(TAG, "Stopping location left running by the page (" + reason + ")");
            }
            WatcherReset.remove(getContext(), new HashSet<>(watcherIds));
            watcherIds.clear();
        }

        if (wakeLock != null && wakeLock.isHeld()) {
            wakeLock.release();
        }
    }

    /* ------------------------------------------------------------------------------------ */
    /* Speech recognition                                                                   */
    /* ------------------------------------------------------------------------------------ */

    /**
     * {language: 'en-US'} → {installed: boolean}: whether this phone can turn speech in that
     * language into text on the phone itself right now (its on-device model is installed), so
     * Road Battle can say the audio never leaves the phone. Android 13+ only; false before.
     */
    @PluginMethod
    public void onDeviceSpeech(PluginCall call) {
        String language = call.getString("language", "en-US");

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU || !SpeechRecognizer.isOnDeviceRecognitionAvailable(getContext())) {
            call.resolve(new JSObject().put("installed", false));
            return;
        }

        main.post(() -> {
            final SpeechRecognizer recognizer;
            try {
                recognizer = SpeechRecognizer.createOnDeviceSpeechRecognizer(getContext());
            } catch (Exception exception) {
                call.resolve(new JSObject().put("installed", false));
                return;
            }

            final boolean[] settled = { false };
            Runnable timeout = () -> {
                if (!settled[0]) {
                    settled[0] = true;
                    recognizer.destroy();
                    call.resolve(new JSObject().put("installed", false));
                }
            };
            main.postDelayed(timeout, 3000);

            Intent intent = new Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH)
                .putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
                .putExtra(RecognizerIntent.EXTRA_LANGUAGE, language);

            recognizer.checkRecognitionSupport(
                intent,
                ContextCompat.getMainExecutor(getContext()),
                new RecognitionSupportCallback() {
                    @Override
                    public void onSupportResult(RecognitionSupport support) {
                        if (settled[0]) {
                            return;
                        }
                        settled[0] = true;
                        main.removeCallbacks(timeout);
                        recognizer.destroy();
                        call.resolve(new JSObject().put("installed", hasLanguage(support.getInstalledOnDeviceLanguages(), language)));
                    }

                    @Override
                    public void onError(int error) {
                        if (settled[0]) {
                            return;
                        }
                        settled[0] = true;
                        main.removeCallbacks(timeout);
                        recognizer.destroy();
                        call.resolve(new JSObject().put("installed", false));
                    }
                }
            );
        });
    }

    private static boolean hasLanguage(List<String> languages, String wanted) {
        for (String language : languages) {
            if (language.equalsIgnoreCase(wanted) || language.replace('_', '-').equalsIgnoreCase(wanted)) {
                return true;
            }
        }
        return false;
    }

    /** {version, build, sdk}: shown in the app's About line and sent with nothing. */
    @PluginMethod
    public void info(PluginCall call) {
        call.resolve(
            new JSObject()
                .put("version", BuildConfig.VERSION_NAME)
                .put("build", BuildConfig.VERSION_CODE)
                .put("sdk", Build.VERSION.SDK_INT)
        );
    }
}
