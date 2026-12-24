package eu.rgogola.wms.scanner;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.net.Uri;
import android.os.Build;
import android.os.Environment;
import android.provider.Settings;
import android.widget.Toast;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

/**
 * SAMOČINNÁ AKTUALIZÁCIA
 *
 * Server (…/scan/app.php) povie, ktorá verzia je najnovšia a kde je jej
 * inštalačný súbor. Keď je novšia ako táto, aplikácia ponúkne
 * aktualizáciu, stiahne súbor a otvorí inštaláciu. Android sa pri prvej
 * aktualizácii opýta na povolenie „Inštalovať neznáme aplikácie".
 */
final class AppUpdater {

    private AppUpdater() {
    }

    /** GitHub – zdroj vydaní, keď server neodpovedá (napr. ešte nie je aktualizovaný). */
    private static final String RELEASES = "https://api.github.com/repos/richardgogola12/wms-hu-/releases?per_page=10";

    private static boolean running;

    /**
     * Zistí najnovšiu verziu (server, inak GitHub). Novšiu rovno stiahne
     * a potom ponúkne inštaláciu – Android vyžaduje jedno ťuknutie.
     * @param manual true = hlásiť aj „máte najnovšiu verziu" a chyby
     */
    static void check(Activity a, String baseUrl, boolean manual) {
        if (running) {
            return;
        }
        running = true;
        new Thread(() -> {
            int code = 0;
            String url = "", ver = "", notes = "";
            String err = "";
            try {
                JSONObject j = fetch(baseUrl + "app.php");
                code = j.optInt("code", 0);
                url = j.optString("url", "");
                ver = j.optString("version", "");
                notes = j.optString("notes", "");
            } catch (Exception e) {
                err = e.getMessage();
            }
            if (code == 0) {
                try {
                    org.json.JSONArray list = new org.json.JSONArray(fetchText(RELEASES));
                    for (int i = 0; i < list.length(); i++) {
                        JSONObject r = list.getJSONObject(i);
                        String tag = r.optString("tag_name");
                        if (r.optBoolean("draft") || !tag.matches("android-v\\d+")) {
                            continue;
                        }
                        int c = Integer.parseInt(tag.substring(9));
                        org.json.JSONArray as = r.optJSONArray("assets");
                        for (int k = 0; as != null && k < as.length(); k++) {
                            JSONObject asset = as.getJSONObject(k);
                            if (asset.optString("name").endsWith(".apk") && c > code) {
                                code = c;
                                url = asset.optString("browser_download_url");
                                ver = r.optString("name").replaceAll("[^0-9.]", "");
                                notes = r.optString("body");
                            }
                        }
                    }
                } catch (Exception e) {
                    if (err.isEmpty()) {
                        err = e.getMessage();
                    }
                }
            }
            final int fc = code;
            final String fu = url, fv = ver, fn = notes, fe = err;
            a.runOnUiThread(() -> {
                running = false;
                if (a.isFinishing()) {
                    return;
                }
                if (fc > BuildConfig.VERSION_CODE && fu.startsWith("https://")) {
                    download(a, fu, fv, fn);
                } else if (manual) {
                    Toast.makeText(a, fc == 0 ? "Aktualizáciu sa nepodarilo overiť" + (fe.isEmpty() ? "." : ": " + fe)
                            : "Máte najnovšiu verziu " + BuildConfig.VERSION_NAME + ".", Toast.LENGTH_LONG).show();
                }
            });
        }).start();
    }

    private static String fetchText(String u) throws Exception {
        HttpURLConnection c = (HttpURLConnection) new URL(u).openConnection();
        c.setConnectTimeout(10000);
        c.setReadTimeout(15000);
        c.setRequestProperty("Accept", "application/vnd.github+json");
        c.setRequestProperty("User-Agent", "RGAWMS-Android");
        try (BufferedReader r = new BufferedReader(new InputStreamReader(c.getInputStream(), StandardCharsets.UTF_8))) {
            StringBuilder sb = new StringBuilder();
            String line;
            while ((line = r.readLine()) != null) {
                sb.append(line);
            }
            return sb.toString();
        } finally {
            c.disconnect();
        }
    }

    private static JSONObject fetch(String u) throws Exception {
        HttpURLConnection c = (HttpURLConnection) new URL(u).openConnection();
        c.setConnectTimeout(10000);
        c.setReadTimeout(15000);
        c.setRequestProperty("Accept", "application/json");
        try (BufferedReader r = new BufferedReader(new InputStreamReader(c.getInputStream(), StandardCharsets.UTF_8))) {
            StringBuilder sb = new StringBuilder();
            String line;
            while ((line = r.readLine()) != null) {
                sb.append(line);
            }
            return new JSONObject(sb.toString());
        } finally {
            c.disconnect();
        }
    }

    private static void download(Activity a, String url, String ver, String notes) {
        /* Android 8+: aplikácia musí mať povolené inštalovať aplikácie. */
        if (Build.VERSION.SDK_INT >= 26 && !a.getPackageManager().canRequestPackageInstalls()) {
            new AlertDialog.Builder(a)
                    .setTitle("Povoľte aktualizácie")
                    .setMessage("Na ďalšej obrazovke zapnite „Povoliť z tohto zdroja“, vráťte sa späť "
                            + "a aktualizácia sa ponúkne znova.")
                    .setPositiveButton("Otvoriť nastavenia", (d, w) -> {
                        new Prefs(a).lastUpdateCheck(0);
                        a.startActivity(new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                                Uri.parse("package:" + a.getPackageName())));
                    })
                    .setNegativeButton("Zrušiť", null)
                    .show();
            return;
        }
        DownloadManager dm = (DownloadManager) a.getSystemService(Context.DOWNLOAD_SERVICE);
        DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url))
                .setTitle("RGA WMS Skener " + ver)
                .setDescription("Sťahuje sa aktualizácia")
                .setMimeType("application/vnd.android.package-archive")
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE)
                .setDestinationInExternalFilesDir(a, Environment.DIRECTORY_DOWNLOADS, "rga-wms-skener-" + ver + ".apk");
        long id = dm.enqueue(r);
        Toast.makeText(a, "Sťahuje sa nová verzia skenera " + ver + "…", Toast.LENGTH_SHORT).show();

        BroadcastReceiver done = new BroadcastReceiver() {
            @Override
            public void onReceive(Context ctx, Intent intent) {
                if (intent.getLongExtra(DownloadManager.EXTRA_DOWNLOAD_ID, -1) != id) {
                    return;
                }
                try {
                    ctx.unregisterReceiver(this);
                } catch (IllegalArgumentException ignored) {
                }
                Uri apk = dm.getUriForDownloadedFile(id);
                if (apk == null) {
                    Toast.makeText(ctx, "Aktualizáciu sa nepodarilo stiahnuť.", Toast.LENGTH_LONG).show();
                    return;
                }
                Intent install = new Intent(Intent.ACTION_VIEW)
                        .setDataAndType(apk, "application/vnd.android.package-archive")
                        .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
                if (a.isFinishing()) {
                    ctx.startActivity(install);
                    return;
                }
                new AlertDialog.Builder(a)
                        .setTitle("Aktualizácia " + ver + " je pripravená")
                        .setMessage((notes == null || notes.isEmpty() ? "" : notes + "\n\n")
                                + "Máte verziu " + BuildConfig.VERSION_NAME + ". Inštalácia trvá pár sekúnd, "
                                + "prihlásenie zostane.")
                        .setPositiveButton("Inštalovať", (d, w) -> ctx.startActivity(install))
                        .setNegativeButton("Neskôr", null)
                        .show();
            }
        };
        IntentFilter f = new IntentFilter(DownloadManager.ACTION_DOWNLOAD_COMPLETE);
        if (Build.VERSION.SDK_INT >= 33) {
            a.getApplicationContext().registerReceiver(done, f, Context.RECEIVER_EXPORTED);
        } else {
            a.getApplicationContext().registerReceiver(done, f);
        }
    }
}
