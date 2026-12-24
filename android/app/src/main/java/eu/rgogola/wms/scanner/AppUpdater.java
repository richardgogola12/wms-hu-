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

    /** @param manual true = hlásiť aj „máte najnovšiu verziu" a chyby */
    static void check(Activity a, String baseUrl, boolean manual) {
        new Thread(() -> {
            try {
                JSONObject j = fetch(baseUrl + "app.php");
                int code = j.optInt("code", 0);
                String url = j.optString("url", "");
                String ver = j.optString("version", "");
                String notes = j.optString("notes", "");
                a.runOnUiThread(() -> {
                    if (a.isFinishing()) {
                        return;
                    }
                    if (code > BuildConfig.VERSION_CODE && url.startsWith("https://")) {
                        new AlertDialog.Builder(a)
                                .setTitle("Nová verzia skenera " + ver)
                                .setMessage((notes.isEmpty() ? "" : notes + "\n\n")
                                        + "Máte verziu " + BuildConfig.VERSION_NAME + ". Aktualizácia trvá pár sekúnd.")
                                .setPositiveButton("Aktualizovať", (d, w) -> download(a, url, ver))
                                .setNegativeButton("Neskôr", null)
                                .show();
                    } else if (manual) {
                        Toast.makeText(a, code == 0 ? "Na serveri zatiaľ nie je žiadna verzia aplikácie."
                                : "Máte najnovšiu verziu " + BuildConfig.VERSION_NAME + ".", Toast.LENGTH_LONG).show();
                    }
                });
            } catch (Exception e) {
                if (manual) {
                    a.runOnUiThread(() -> Toast.makeText(a, "Aktualizáciu sa nepodarilo overiť: " + e.getMessage(),
                            Toast.LENGTH_LONG).show());
                }
            }
        }).start();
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

    private static void download(Activity a, String url, String ver) {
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
        Toast.makeText(a, "Sťahuje sa aktualizácia…", Toast.LENGTH_SHORT).show();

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
                ctx.startActivity(install);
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
