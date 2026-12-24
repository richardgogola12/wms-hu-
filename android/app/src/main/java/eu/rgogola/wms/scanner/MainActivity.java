package eu.rgogola.wms.scanner;

import android.Manifest;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.pm.PackageManager;
import android.graphics.Bitmap;
import android.media.AudioManager;
import android.media.ToneGenerator;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.view.KeyEvent;
import android.view.View;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.PermissionRequest;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.ProgressBar;

import org.json.JSONObject;

import java.util.HashSet;
import java.util.Set;

/**
 * RGA WMS Skener – terminál skladu ako aplikácia.
 *
 * Obrazovky terminálu poskytuje server (…/wms/scan/), aplikácia k nim
 * pridáva to, čo prehliadač nevie: príjem kódov z hardvérovej čítačky
 * cez systémové správy, pípanie a vibrovanie, trvalý identifikátor
 * zariadenia (limit skenerov na sklade), zapnutú obrazovku a samočinnú
 * aktualizáciu.
 */
public class MainActivity extends Activity {

    private static final int REQ_CAMERA = 7;

    private WebView web;
    private ProgressBar bar;
    private Prefs prefs;
    private PermissionRequest pendingPermission;
    private ToneGenerator tones;
    private String lastCode = "";
    private long lastCodeAt = 0;
    private boolean offline = false;

    /** Kódy z čítačky prichádzajú ako systémové správy. */
    private final BroadcastReceiver scanReceiver = new BroadcastReceiver() {
        @Override
        public void onReceive(Context context, Intent intent) {
            String code = ScanIntents.extract(intent, prefs.extra());
            if (code == null || code.isEmpty()) {
                return;
            }
            /* niektoré čítačky pošlú ten istý kód dvoma správami naraz */
            long now = System.currentTimeMillis();
            if (code.equals(lastCode) && now - lastCodeAt < 400) {
                return;
            }
            lastCode = code;
            lastCodeAt = now;
            web.evaluateJavascript("window.rgaScan&&window.rgaScan(" + JSONObject.quote(code) + ")", null);
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        prefs = new Prefs(this);

        FrameLayout root = new FrameLayout(this);
        web = new WebView(this);
        bar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        bar.setIndeterminate(true);
        bar.setVisibility(View.GONE);
        root.addView(web, new FrameLayout.LayoutParams(-1, -1));
        FrameLayout.LayoutParams bp = new FrameLayout.LayoutParams(-1, dp(4));
        root.addView(bar, bp);
        root.setFitsSystemWindows(true);
        setContentView(root);

        try {
            tones = new ToneGenerator(AudioManager.STREAM_MUSIC, 90);
        } catch (RuntimeException e) {
            tones = null;
        }

        setupWeb();
        if (savedInstanceState != null) {
            web.restoreState(savedInstanceState);
        } else {
            web.loadUrl(prefs.url());
        }
    }

    private void setupWeb() {
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setBuiltInZoomControls(false);
        s.setSupportZoom(false);
        s.setTextZoom(100);
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        /* Server podľa tohto rozpozná aplikáciu a zariadenie. */
        s.setUserAgentString(s.getUserAgentString() + " RGAWMS/" + BuildConfig.VERSION_NAME
                + " (dev:" + prefs.deviceId() + "; model:" + (Build.MANUFACTURER + " " + Build.MODEL)
                .replaceAll("[;()]", " ").trim() + ")");
        CookieManager.getInstance().setAcceptCookie(true);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, false);

        web.addJavascriptInterface(new Bridge(), "RGANative");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri u = request.getUrl();
                Uri base = Uri.parse(prefs.url());
                /* Mimo servera (napr. stránka GitHubu so súborom) – do prehliadača. */
                if (u.getHost() != null && !u.getHost().equalsIgnoreCase(base.getHost())) {
                    try {
                        startActivity(new Intent(Intent.ACTION_VIEW, u));
                    } catch (Exception ignored) {
                    }
                    return true;
                }
                return false;
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                bar.setVisibility(View.VISIBLE);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                bar.setVisibility(View.GONE);
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    showOffline(String.valueOf(error.getDescription()));
                }
            }
        });

        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(PermissionRequest request) {
                /* Kamera na čítanie kódov – len pre vlastný server. */
                Uri base = Uri.parse(prefs.url());
                if (request.getOrigin() == null || base.getHost() == null
                        || !base.getHost().equalsIgnoreCase(request.getOrigin().getHost())) {
                    request.deny();
                    return;
                }
                boolean wantsCamera = false;
                for (String r : request.getResources()) {
                    if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(r)) {
                        wantsCamera = true;
                    }
                }
                if (!wantsCamera) {
                    request.deny();
                    return;
                }
                if (checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) {
                    request.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
                } else {
                    pendingPermission = request;
                    requestPermissions(new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
                }
            }
        });
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] perms, int[] results) {
        super.onRequestPermissionsResult(code, perms, results);
        if (code == REQ_CAMERA && pendingPermission != null) {
            if (results.length > 0 && results[0] == PackageManager.PERMISSION_GRANTED) {
                pendingPermission.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
            } else {
                pendingPermission.deny();
            }
            pendingPermission = null;
        }
    }

    /** Bez siete – jednoduchá obrazovka s tlačidlom Skúsiť znova. */
    private void showOffline(String why) {
        offline = true;
        String html = "<html><head><meta name='viewport' content='width=device-width,initial-scale=1'>"
                + "<style>body{font-family:sans-serif;margin:0;padding:32px 20px;text-align:center;color:#16324f}"
                + "h1{font-size:24px}p{font-size:18px;color:#5f6f7f;line-height:1.45}"
                + "button{display:block;width:100%;height:64px;margin:14px 0;border:0;border-radius:16px;"
                + "font-size:20px;font-weight:bold}.a{background:#16324f;color:#fff}.b{background:#e6ebf0;color:#16324f}"
                + "</style></head><body><h1>Server je nedostupný</h1>"
                + "<p>Skontrolujte Wi-Fi alebo mobilné dáta.<br><small>" + escape(why) + "</small></p>"
                + "<button class='a' onclick='RGANative.retry()'>Skúsiť znova</button>"
                + "<button class='b' onclick='RGANative.openSettings()'>Nastavenia</button></body></html>";
        web.loadDataWithBaseURL(null, html, "text/html", "utf-8", null);
    }

    private static String escape(String s) {
        return s == null ? "" : s.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;");
    }

    /** Volania z webu (scan.js). */
    private class Bridge {
        @JavascriptInterface
        public void feedback(String type) {
            runOnUiThread(() -> beep(type));
        }

        @JavascriptInterface
        public void openSettings() {
            runOnUiThread(() -> startActivity(new Intent(MainActivity.this, SettingsActivity.class)));
        }

        @JavascriptInterface
        public void retry() {
            runOnUiThread(() -> {
                offline = false;
                web.loadUrl(prefs.url());
            });
        }

        @JavascriptInterface
        public String appVersion() {
            return BuildConfig.VERSION_NAME;
        }
    }

    private void beep(String type) {
        Vibrator v = (Vibrator) getSystemService(Context.VIBRATOR_SERVICE);
        long[] pattern;
        int tone;
        int ms;
        switch (type == null ? "" : type) {
            case "err":
                pattern = new long[]{0, 90, 70, 180};
                tone = ToneGenerator.TONE_CDMA_ABBR_REORDER;
                ms = 400;
                break;
            case "warn":
                pattern = new long[]{0, 50, 50, 50};
                tone = ToneGenerator.TONE_PROP_BEEP2;
                ms = 180;
                break;
            default:
                pattern = new long[]{0, 45};
                tone = ToneGenerator.TONE_PROP_BEEP;
                ms = 90;
        }
        if (tones != null) {
            try {
                tones.startTone(tone, ms);
            } catch (RuntimeException ignored) {
            }
        }
        if (v != null && v.hasVibrator()) {
            if (Build.VERSION.SDK_INT >= 26) {
                v.vibrate(VibrationEffect.createWaveform(pattern, -1));
            } else {
                v.vibrate(pattern, -1);
            }
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (prefs.keepScreenOn()) {
            getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        } else {
            getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        }
        /* Adresa sa mohla zmeniť v Nastaveniach. */
        String cur = web.getUrl();
        Uri base = Uri.parse(prefs.url());
        if (offline || cur == null || cur.startsWith("data:") || cur.equals("about:blank")
                || (Uri.parse(cur).getHost() != null && !Uri.parse(cur).getHost().equalsIgnoreCase(base.getHost()))) {
            offline = false;
            web.loadUrl(prefs.url());
        }

        Set<String> seen = new HashSet<>();
        IntentFilter f2 = new IntentFilter();
        for (String a : prefs.actions().split("[,;\\s]+")) {
            if (!a.isEmpty() && seen.add(a)) {
                f2.addAction(a);
            }
        }
        if (Build.VERSION.SDK_INT >= 33) {
            registerReceiver(scanReceiver, f2, Context.RECEIVER_EXPORTED);
        } else {
            registerReceiver(scanReceiver, f2);
        }

        if (System.currentTimeMillis() - prefs.lastUpdateCheck() > 60 * 60 * 1000L) {
            prefs.lastUpdateCheck(System.currentTimeMillis());
            AppUpdater.check(this, prefs.url(), false);
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        try {
            unregisterReceiver(scanReceiver);
        } catch (IllegalArgumentException ignored) {
        }
        CookieManager.getInstance().flush();
    }

    @Override
    protected void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);
        web.saveState(out);
    }

    @Override
    protected void onDestroy() {
        if (tones != null) {
            tones.release();
        }
        web.destroy();
        super.onDestroy();
    }

    @Override
    public boolean onKeyDown(int keyCode, KeyEvent event) {
        if (keyCode == KeyEvent.KEYCODE_BACK) {
            if (web.canGoBack() && !offline) {
                web.goBack();
            } else {
                new AlertDialog.Builder(this)
                        .setMessage("Zavrieť skener?")
                        .setPositiveButton("Zavrieť", (d, w) -> finish())
                        .setNegativeButton("Zostať", null)
                        .show();
            }
            return true;
        }
        /* Dlhé podržanie tlačidla Menu (ak ho skener má) otvorí Nastavenia. */
        if (keyCode == KeyEvent.KEYCODE_MENU) {
            startActivity(new Intent(this, SettingsActivity.class));
            return true;
        }
        return super.onKeyDown(keyCode, event);
    }

    private int dp(int v) {
        return Math.round(v * getResources().getDisplayMetrics().density);
    }

    static void post(Runnable r) {
        new Handler(Looper.getMainLooper()).post(r);
    }
}
