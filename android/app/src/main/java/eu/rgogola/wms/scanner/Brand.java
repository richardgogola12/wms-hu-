package eu.rgogola.wms.scanner;

import android.app.Activity;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.os.Handler;
import android.os.Looper;
import android.widget.ImageView;

import org.json.JSONObject;

import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;

/**
 * Názov a logo inštalácie. Aplikácia je jedna pre všetkých zákazníkov –
 * po pripojení k serveru si vezme jeho názov a logo (nastavuje ich
 * správca v systéme). Logo sa uloží do vyrovnávacej pamäte telefónu.
 */
final class Brand {

    private Brand() {
    }

    /** Uloží značku z odpovede servera (login, me, brand). */
    static void apply(Prefs prefs, JSONObject r) {
        JSONObject b = r == null ? null : r.optJSONObject("brand");
        if (b != null && !b.optString("name").isEmpty()) {
            prefs.brand(b.optString("name"), b.optString("logo"));
        }
    }

    /** Nastaví logo do obrázka; bez vlastného loga ostane ikona aplikácie. */
    static void logo(Activity a, Prefs prefs, ImageView view) {
        String rel = prefs.brandLogo();
        if (rel.isEmpty() || prefs.url().isEmpty()) {
            view.setImageResource(R.mipmap.ic_launcher);
            return;
        }
        File f = new File(a.getCacheDir(), "brand-" + Integer.toHexString(rel.hashCode()) + ".img");
        if (f.isFile()) {
            Bitmap bm = decodeSmall(f.getAbsolutePath());
            if (bm != null) {
                view.setImageBitmap(bm);
                return;
            }
        }
        view.setImageResource(R.mipmap.ic_launcher);
        new Thread(() -> {
            HttpURLConnection c = null;
            try {
                URL base = new URL(prefs.url());
                URL u = new URL(base, rel);
                /* logo len z vlastného servera a len cez https */
                if (!"https".equalsIgnoreCase(u.getProtocol()) || !u.getHost().equalsIgnoreCase(base.getHost())) {
                    return;
                }
                c = (HttpURLConnection) u.openConnection();
                Tls.apply(c, prefs);
                c.setInstanceFollowRedirects(false);
                c.setConnectTimeout(5000);
                c.setReadTimeout(8000);
                if (c.getResponseCode() != 200) {
                    return;
                }
                File tmp = new File(a.getCacheDir(), "brand.tmp");
                try (InputStream in = c.getInputStream(); FileOutputStream out = new FileOutputStream(tmp)) {
                    byte[] buf = new byte[8192];
                    int n;
                    long total = 0;
                    while ((n = in.read(buf)) > 0) {
                        out.write(buf, 0, n);
                        total += n;
                        if (total > 600 * 1024) {
                            return;
                        }
                    }
                }
                Bitmap bm = decodeSmall(tmp.getAbsolutePath());
                if (bm == null) {      // SVG a iné formáty Android sám nezobrazí – ostane ikona
                    tmp.delete();
                    return;
                }
                tmp.renameTo(f);
                new Handler(Looper.getMainLooper()).post(() -> {
                    if (!a.isFinishing()) {
                        view.setImageBitmap(bm);
                    }
                });
            } catch (Exception ignored) {
                // bez loga to funguje tiež
            } finally {
                if (c != null) {
                    c.disconnect();
                }
            }
        }).start();
    }

    /** Načíta obrázok zmenšený na najviac ~512 px – obrovský obrázok zo servera nezhodí aplikáciu (pamäť). */
    private static Bitmap decodeSmall(String path) {
        BitmapFactory.Options o = new BitmapFactory.Options();
        o.inJustDecodeBounds = true;
        BitmapFactory.decodeFile(path, o);
        if (o.outWidth <= 0 || o.outHeight <= 0 || (long) o.outWidth * o.outHeight > 40_000_000L) {
            return null;
        }
        int s = 1;
        while (o.outWidth / s > 512 || o.outHeight / s > 512) {
            s *= 2;
        }
        BitmapFactory.Options d = new BitmapFactory.Options();
        d.inSampleSize = s;
        return BitmapFactory.decodeFile(path, d);
    }
}
