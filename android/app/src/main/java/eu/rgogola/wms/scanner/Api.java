package eu.rgogola.wms.scanner;

import android.os.Build;
import android.os.Handler;
import android.os.Looper;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.Iterator;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Spojenie so serverom (…/scan/api.php). Každá požiadavka beží mimo
 * hlavného vlákna, výsledok príde späť do obrazovky.
 */
final class Api {

    interface Done {
        void result(JSONObject r);
    }

    private static final ExecutorService POOL = Executors.newFixedThreadPool(2);
    private static final Handler MAIN = new Handler(Looper.getMainLooper());

    private final Prefs prefs;

    Api(Prefs prefs) {
        this.prefs = prefs;
    }

    static String userAgent(Prefs p) {
        String model = (Build.MANUFACTURER + " " + Build.MODEL).replaceAll("[;()]", " ").trim();
        return "Mozilla/5.0 (Linux; Android " + Build.VERSION.RELEASE + ") WMSAPP/" + BuildConfig.VERSION_NAME
                + " (dev:" + p.deviceId() + "; model:" + model + ")";
    }

    void get(String action, JSONObject query, Done done) {
        call("GET", action, query, null, done);
    }

    void post(String action, JSONObject body, Done done) {
        call("POST", action, null, body, done);
    }

    private void call(String method, String action, JSONObject query, JSONObject body, Done done) {
        final String base = prefs.url();
        final String token = prefs.token();
        final int cid = prefs.companyId();
        final int wid = prefs.warehouseId();
        final long t0 = System.currentTimeMillis();
        String safe0 = ("login".equals(action) || "pin_set".equals(action)) ? "" : String.valueOf(body != null ? body : (query != null ? query : ""));
        final String safe = safe0.length() > 120 ? safe0.substring(0, 120) : safe0;
        POOL.execute(() -> {
            JSONObject res;
            HttpURLConnection c = null;
            try {
                StringBuilder u = new StringBuilder(base).append("api.php?a=").append(enc(action));
                if (query != null) {
                    for (Iterator<String> it = query.keys(); it.hasNext(); ) {
                        String k = it.next();
                        u.append('&').append(enc(k)).append('=').append(enc(String.valueOf(query.opt(k))));
                    }
                }
                c = (HttpURLConnection) new URL(u.toString()).openConnection();
                Tls.apply(c, prefs);           // server s potvrdeným vlastným certifikátom
                c.setConnectTimeout(12000);
                c.setReadTimeout(25000);
                c.setRequestMethod(method);
                c.setRequestProperty("Accept", "application/json");
                c.setRequestProperty("User-Agent", userAgent(prefs));
                c.setRequestProperty("X-Beat", "5");      // znamenie každých 5 s – server nemusí čakať dlhšie
                if (!token.isEmpty()) {
                    c.setRequestProperty("Authorization", "Bearer " + token);
                    c.setRequestProperty("X-Auth-Token", token);
                }
                if (cid > 0) {
                    c.setRequestProperty("X-Company", String.valueOf(cid));
                }
                if (wid > 0) {
                    c.setRequestProperty("X-Warehouse", String.valueOf(wid));
                }
                if (body != null) {
                    byte[] data = body.toString().getBytes(StandardCharsets.UTF_8);
                    c.setDoOutput(true);
                    c.setRequestProperty("Content-Type", "application/json; charset=utf-8");
                    c.setFixedLengthStreamingMode(data.length);
                    try (OutputStream os = c.getOutputStream()) {
                        os.write(data);
                    }
                }
                int code = c.getResponseCode();
                InputStream is = code >= 400 ? c.getErrorStream() : c.getInputStream();
                String txt = read(is);
                try {
                    res = new JSONObject(txt);
                } catch (Exception e) {
                    res = fail(code == 503 ? "Prebieha aktualizácia systému. Skúste to o chvíľu."
                            : "Server odpovedal neočakávane (" + code + "). Skontrolujte adresu v Nastaveniach.", "server");
                }
                if (code == 401) {
                    res.put("ok", false);
                    res.put("code", "auth");
                }
            } catch (java.net.UnknownHostException | java.net.ConnectException | java.net.SocketTimeoutException e) {
                res = fail("Server je nedostupný. Skontrolujte Wi-Fi alebo mobilné dáta.", "offline");
            } catch (Exception e) {
                if (Tls.isCertError(e)) {
                    res = fail("Server používa certifikát, ktorému telefón neverí (vlastný certifikát servera v sklade).", "cert");
                } else {
                    res = fail("Spojenie zlyhalo: " + e.getMessage(), "offline");
                }
            } finally {
                if (c != null) {
                    c.disconnect();
                }
            }
            final JSONObject out = res;
            if (!("ping".equals(action) && out.optBoolean("ok"))) Log.add(action + " " + safe + " → " + (out.optBoolean("ok") ? "OK"
                    : out.optString("code", "chyba") + ": " + out.optString("error")) + " ("
                    + (System.currentTimeMillis() - t0) + " ms)");
            MAIN.post(() -> done.result(out));
        });
    }

    static JSONObject fail(String msg, String code) {
        JSONObject j = new JSONObject();
        try {
            j.put("ok", false);
            j.put("error", msg);
            j.put("code", code);
        } catch (Exception ignored) {
        }
        return j;
    }

    private static String read(InputStream is) throws Exception {
        if (is == null) {
            return "";
        }
        try (BufferedReader r = new BufferedReader(new InputStreamReader(is, StandardCharsets.UTF_8))) {
            StringBuilder sb = new StringBuilder();
            String line;
            while ((line = r.readLine()) != null) {
                sb.append(line);
                if (sb.length() > 16 * 1024 * 1024) {      // nečakane veľká odpoveď – nečítať ďalej
                    throw new java.io.IOException("Odpoveď servera je príliš veľká.");
                }
            }
            return sb.toString();
        }
    }

    private static String enc(String s) {
        try {
            return URLEncoder.encode(s, "UTF-8");
        } catch (Exception e) {
            return s;
        }
    }

    /** Jednoduché zloženie JSON: Api.o("id", 5, "code", "A-01"). */
    static JSONObject o(Object... kv) {
        JSONObject j = new JSONObject();
        try {
            for (int i = 0; i + 1 < kv.length; i += 2) {
                j.put(String.valueOf(kv[i]), kv[i + 1]);
            }
        } catch (Exception ignored) {
        }
        return j;
    }

    /** Jednorazový token skenu – server podľa neho nezapočíta opakovaný sken dvakrát. */
    static String scanToken() {
        String h = Long.toHexString(Double.doubleToLongBits(Math.random()) ^ System.nanoTime());
        while (h.length() < 16) {
            h = "0" + h;
        }
        return h.substring(h.length() - 16);
    }
}
