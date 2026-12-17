package com.equimaps.capacitor_background_geolocation;

import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.ServiceConnection;
import android.os.IBinder;

import com.getcapacitor.Logger;

import java.util.Set;

/**
 * Part of the Waypoint shell, not of @capacitor-community/background-geolocation: it sits in the
 * plugin's package only to reach its service's package-private binder methods.
 *
 * The plugin keeps a watcher (and its foreground service and notification) until the page calls
 * removeWatcher. When the page reloads or navigates away first, Capacitor drops the page's
 * callbacks but the service carries on tracking. WaypointShellPlugin calls this then, so location
 * is never collected with no drive on screen. Binding with flag 0 never starts the service.
 */
public final class WatcherReset {

    private WatcherReset() {}

    public static void remove(Context context, Set<String> watcherIds) {
        Context app = context.getApplicationContext();
        ServiceConnection connection = new ServiceConnection() {
            @Override
            public void onServiceConnected(ComponentName name, IBinder binder) {
                try {
                    if (binder instanceof BackgroundGeolocationService.LocalBinder) {
                        BackgroundGeolocationService.LocalBinder service = (BackgroundGeolocationService.LocalBinder) binder;
                        for (String id : watcherIds) {
                            service.removeWatcher(id);
                        }
                    }
                } catch (Exception exception) {
                    Logger.error("WaypointShell", "Couldn't remove a location watcher", exception);
                } finally {
                    app.unbindService(this);
                }
            }

            @Override
            public void onServiceDisconnected(ComponentName name) {}
        };

        try {
            if (!app.bindService(new Intent(app, BackgroundGeolocationService.class), connection, 0)) {
                app.unbindService(connection);
            }
        } catch (Exception exception) {
            Logger.error("WaypointShell", "Couldn't reach the location service", exception);
        }
    }
}
