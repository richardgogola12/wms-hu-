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
        if (running || baseUrl == null || baseUrl.isEmpty()) {
            return;         // bez adresy servera nie je kde sa pýtať
        }
        running = true;
        new Thread(() -> {
            int code = 0;
            String url = "", ver = "", notes = "";
            String err = "";
            try {
                JSONObject j = fetch(baseUrl + "app.php", new Prefs(a));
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
                    download(a, fc, fu, fv, fn);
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
        c.setRequestProperty("User-Agent", "WMSAPP-Android");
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

    private static JSONObject fetch(String u, Prefs prefs) throws Exception {
        HttpURLConnection c = (HttpURLConnection) new URL(u).openConnection();
        Tls.apply(c, prefs);     // vlastný server s potvrdeným certifikátom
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

    /* ---------- ponuka inštalácie: nedá sa zavrieť, vráti sa, kým sa nová verzia nenainštaluje ---------- */

    private static AlertDialog shown;
    private static Activity shownIn;

    /** Volá každá obrazovka pri zobrazení: ak je stiahnutá novšia verzia, ponúkne ju znova. */
    static void showPending(Activity a) {
        Prefs p = new Prefs(a);
        long id = p.updId();
        if (id <= 0) {
            return;
        }
        if (p.updCode() <= BuildConfig.VERSION_CODE) {
            p.updClear();          // už nainštalované
            return;
        }
        DownloadManager dm = (DownloadManager) a.getSystemService(Context.DOWNLOAD_SERVICE);
        int st = status(dm, id);
        if (st == DownloadManager.STATUS_RUNNING || st == DownloadManager.STATUS_PENDING
                || st == DownloadManager.STATUS_PAUSED) {
            return;                // ešte sa sťahuje – ponúkne sa po dokončení
        }
        Uri apk = st == DownloadManager.STATUS_SUCCESSFUL ? dm.getUriForDownloadedFile(id) : null;
        if (apk == null) {
            p.updClear();          // súbor zmizol alebo sťahovanie zlyhalo – stiahne sa pri ďalšej kontrole
            p.lastUpdateCheck(0);
            return;
        }
        if (shown != null && shown.isShowing() && shownIn == a) {
            return;
        }
        if (Build.VERSION.SDK_INT >= 26 && !a.getPackageManager().canRequestPackageInstalls()) {
            askPermission(a);
            return;
        }
        Intent install = new Intent(Intent.ACTION_VIEW)
                .setDataAndType(apk, "application/vnd.android.package-archive")
                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
        String notes = p.updNotes();
        shown = new AlertDialog.Builder(a)
                .setTitle("Nová verzia skenera " + p.updVer())
                .setMessage((notes.isEmpty() ? "" : notes + "\n\n")
                        + "Máte verziu " + BuildConfig.VERSION_NAME + ". Aktualizácia je už stiahnutá, "
                        + "inštalácia trvá pár sekúnd a prihlásenie zostane.\n\n"
                        + "Kým ju nenainštalujete, táto ponuka sa bude vracať.")
                .setCancelable(false)
                .setPositiveButton("Inštalovať", (d, w) -> {
                    try {
                        a.startActivity(install);
                    } catch (RuntimeException e) {
                        Toast.makeText(a, "Inštaláciu sa nepodarilo otvoriť.", Toast.LENGTH_LONG).show();
                    }
                })
                .create();
        shown.setCanceledOnTouchOutside(false);
        shownIn = a;
        shown.show();
    }

    /** Obrazovka odchádza – ponuka sa ukáže na ďalšej. */
    static void hide(Activity a) {
        if (shown != null && shownIn == a) {
            try {
                shown.dismiss();
            } catch (RuntimeException ignored) {
            }
            shown = null;
            shownIn = null;
        }
    }

    private static void askPermission(Activity a) {
        shown = new AlertDialog.Builder(a)
                .setTitle("Povoľte aktualizácie skenera")
                .setMessage("Nová verzia je stiahnutá. Na ďalšej obrazovke zapnite „Povoliť z tohto zdroja“ "
                        + "a vráťte sa späť – inštalácia sa ponúkne hneď.")
                .setCancelable(false)
                .setPositiveButton("Otvoriť nastavenia", (d, w) -> {
                    try {
                        a.startActivity(new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                                Uri.parse("package:" + a.getPackageName())));
                    } catch (RuntimeException e) {
                        a.startActivity(new Intent(Settings.ACTION_SECURITY_SETTINGS));
                    }
                })
                .create();
        shown.setCanceledOnTouchOutside(false);
        shownIn = a;
        shown.show();
    }

    private static int status(DownloadManager dm, long id) {
        try (android.database.Cursor c = dm.query(new DownloadManager.Query().setFilterById(id))) {
            if (c != null && c.moveToFirst()) {
                return c.getInt(c.getColumnIndexOrThrow(DownloadManager.COLUMN_STATUS));
            }
        } catch (RuntimeException ignored) {
        }
        return 0;
    }

    private static void download(Activity a, int code, String url, String ver, String notes) {
        Prefs p = new Prefs(a);
        DownloadManager dm = (DownloadManager) a.getSystemService(Context.DOWNLOAD_SERVICE);
        if (p.updId() > 0 && p.updCode() == code) {
            int st = status(dm, p.updId());
            if (st == DownloadManager.STATUS_SUCCESSFUL) {
                showPending(a);
                return;
            }
            if (st == DownloadManager.STATUS_RUNNING || st == DownloadManager.STATUS_PENDING
                    || st == DownloadManager.STATUS_PAUSED) {
                return;
            }
        }
        DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url))
                .setTitle("WMS Skener " + ver)
                .setDescription("Sťahuje sa aktualizácia")
                .setMimeType("application/vnd.android.package-archive")
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE)
                .setDestinationInExternalFilesDir(a, Environment.DIRECTORY_DOWNLOADS, "wms-skener-" + code + ".apk");
        long id = dm.enqueue(r);
        p.updSet(id, code, ver, notes == null ? "" : notes);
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
                Activity cur = current;
                if (cur != null && !cur.isFinishing()) {
                    showPending(cur);
                }
            }
        };
        IntentFilter f = new IntentFilter(DownloadManager.ACTION_DOWNLOAD_COMPLETE);
        if (Build.VERSION.SDK_INT >= 33) {
            a.getApplicationContext().registerReceiver(done, f, Context.RECEIVER_EXPORTED);
        } else {
            a.getApplicationContext().registerReceiver(done, f);
        }
    }

    /** Obrazovka, ktorá je práve navrchu (nastavuje BaseActivity / Nastavenia). */
    static Activity current;
}
