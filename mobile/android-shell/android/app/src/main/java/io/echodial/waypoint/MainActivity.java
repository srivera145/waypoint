package io.echodial.waypoint;

import android.net.Uri;
import android.os.Bundle;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebView;

import com.getcapacitor.Bridge;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.BridgeWebViewClient;

import java.io.IOException;

/**
 * The Waypoint app: one WebView showing the Waypoint site (server.url in capacitor.config.js).
 *
 * Folding and unfolding never restart this activity (configChanges in the manifest), so the page,
 * and a drive in progress, carry straight on at the new size.
 */
public class MainActivity extends BridgeActivity {

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        registerPlugin(WaypointShellPlugin.class);
        super.onCreate(savedInstanceState);
        bridge.setWebViewClient(new ShellWebViewClient(bridge));
    }

    /**
     * Shows the app's own offline page (www/offline.html) when the site can't be reached at all,
     * and the site's own page for every HTTP status: a 404 "drive not found" is Waypoint's to say.
     * (Capacitor's client would show the offline page for both. No WebViewListener in this app
     * uses the two error callbacks it would otherwise pass on.)
     */
    static class ShellWebViewClient extends BridgeWebViewClient {

        private final Bridge bridge;

        ShellWebViewClient(Bridge bridge) {
            super(bridge);
            this.bridge = bridge;
        }

        @Override
        public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
            String offline = bridge.getErrorUrl();

            if (offline == null || !request.isForMainFrame()) {
                super.onReceivedError(view, request, error);
                return;
            }

            if (!isOfflinePage(request.getUrl(), offline)) {
                view.loadUrl(offline + "#u=" + Uri.encode(request.getUrl().toString()));
            }
        }

        /**
         * Serves www/offline.html here: Capacitor's local server matches the error page's URL
         * exactly, fragment included, so the page with the failed address in #u= never matched.
         */
        @Override
        public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
            String offline = bridge.getErrorUrl();

            if (offline != null && isOfflinePage(request.getUrl(), offline)) {
                try {
                    return new WebResourceResponse("text/html", "utf-8", view.getContext().getAssets().open("public/offline.html"));
                } catch (IOException exception) {
                    return null;
                }
            }

            return super.shouldInterceptRequest(view, request);
        }

        private static boolean isOfflinePage(Uri url, String offline) {
            return url.buildUpon().clearQuery().fragment(null).build().toString().equals(offline);
        }

        @Override
        public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse errorResponse) {
            // The site's own error page stays on screen.
        }
    }
}
