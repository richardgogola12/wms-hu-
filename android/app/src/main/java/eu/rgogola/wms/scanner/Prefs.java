package eu.rgogola.wms.scanner;

import android.content.Context;
import android.content.SharedPreferences;

import java.util.UUID;

/** Nastavenia aplikácie uložené v zariadení. */
final class Prefs {

    /** Predvolená adresa – žiadna: aplikácia je jedna pre všetkých zákazníkov,
        adresu servera zadá správca pri prvom spustení (Nastavenia). */
    static final String DEFAULT_URL = "";

    /** Systémové správy čítačiek, ktoré aplikácia počúva bez nastavovania. */
    static final String DEFAULT_ACTIONS =
            "eu.rgogola.wms.SCAN,"                       // vlastný profil (napr. Zebra DataWedge)
          + "com.symbol.datawedge.api.RESULT_ACTION,"
          + "android.intent.ACTION_DECODE_DATA,"         // Urovo
          + "scan.rcv.message,"                          // Urovo staršie, Chainway
          + "nlscan.action.SCANNER_RESULT,"              // Newland
          + "com.honeywell.decode.intent.action.EDIT_DATA,"
          + "com.android.server.scannerservice.broadcast," // iData, Seuic
          + "com.scanner.broadcast,"
          + "com.sunmi.scanner.ACTION_DATA_CODE_RECEIVED";

    private final SharedPreferences p;

    Prefs(Context c) {
        p = c.getSharedPreferences("rga", Context.MODE_PRIVATE);
    }

    /* značka inštalácie (názov a logo) – posiela ju server */
    String brandName() {
        String n = p.getString("brandName", "");
        return n.isEmpty() ? "WMS" : n;
    }

    /** Spôsob prihlásenia podľa servera: "pin" (predvolené) alebo "password". */
    String loginMode() {
        return p.getString("loginMode", "pin");
    }

    void loginMode(String m) {
        p.edit().putString("loginMode", "password".equals(m) ? "password" : "pin").apply();
    }

    String brandLogo() {
        return p.getString("brandLogo", "");
    }

    void brand(String name, String logo) {
        p.edit().putString("brandName", name == null ? "" : name).putString("brandLogo", logo == null ? "" : logo).apply();
    }

    String url() {
        return p.getString("url", DEFAULT_URL);
    }

    void url(String v) {
        String n = normalize(v);
        /* iný server = nové prihlásenie; token jedného servera sa nikdy nepošle inému */
        if (!n.equals(url())) {
            token("");
        }
        p.edit().putString("url", n).apply();
    }

    String actions() {
        return p.getString("actions", DEFAULT_ACTIONS);
    }

    void actions(String v) {
        p.edit().putString("actions", v.trim().isEmpty() ? DEFAULT_ACTIONS : v.trim()).apply();
    }

    /** Vlastný názov údaja s kódom (prázdne = skúsia sa známe). */
    String extra() {
        return p.getString("extra", "");
    }

    void extra(String v) {
        p.edit().putString("extra", v.trim()).apply();
    }

    boolean keepScreenOn() {
        return p.getBoolean("screen", true);
    }

    void keepScreenOn(boolean v) {
        p.edit().putBoolean("screen", v).apply();
    }

    /* ---------- prihlásenie a pracovný kontext ---------- */

    /** Pripnutý certifikát servera (SHA-256) – server s vlastným certifikátom, ktorý obsluha potvrdila. */
    String certPin(String hostPort) {
        return p.getString("pin_" + hostPort, "");
    }

    void certPin(String hostPort, String sha256) {
        p.edit().putString("pin_" + hostPort, sha256 == null ? "" : sha256).apply();
    }

    /* token je zašifrovaný kľúčom v Android Keystore (TokenVault) */
    private String tokenCache = null;

    String token() {
        if (tokenCache == null) {
            String raw = p.getString("token", "");
            tokenCache = TokenVault.open(raw);
            if (!tokenCache.isEmpty() && !raw.startsWith("k1:")) {
                token(tokenCache);          // starý nezašifrovaný token sa hneď prešifruje
            }
        }
        return tokenCache;
    }

    void token(String v) {
        tokenCache = v == null ? "" : v;
        p.edit().putString("token", TokenVault.seal(tokenCache)).apply();
    }

    String userName() {
        return p.getString("uname", "");
    }

    void userName(String v) {
        p.edit().putString("uname", v == null ? "" : v).apply();
    }

    String lastLogin() {
        return p.getString("login", "");
    }

    void lastLogin(String v) {
        p.edit().putString("login", v == null ? "" : v).apply();
    }

    int companyId() {
        return p.getInt("cid", 0);
    }

    void companyId(int v) {
        p.edit().putInt("cid", v).apply();
    }

    int warehouseId() {
        return p.getInt("wid", 0);
    }

    void warehouseId(int v) {
        p.edit().putInt("wid", v).apply();
    }

    String warehouseLabel() {
        return p.getString("wlabel", "");
    }

    void warehouseLabel(String v) {
        p.edit().putString("wlabel", v == null ? "" : v).apply();
    }

    /* ---------- kamera v bubline ---------- */

    boolean bubbleOn() {
        return p.getBoolean("bOn", true);
    }

    void bubbleOn(boolean v) {
        p.edit().putBoolean("bOn", v).apply();
    }

    boolean bubbleMin() {
        return p.getBoolean("bMin", false);
    }

    void bubbleMin(boolean v) {
        p.edit().putBoolean("bMin", v).apply();
    }

    /**
     * Režim kamery: 0 = bublina stále a číta stále,
     * 1 = bublina stále, číta len pri stlačení spúšte,
     * 2 = kamera sa ukáže len na stlačenie spúšte.
     * 3 = bublina stále, číta len kým je spúšť držaná.
     */
    int camMode() {
        return p.getInt("camMode", 0);
    }

    void camMode(int v) {
        p.edit().putInt("camMode", v).apply();
    }

    /** Hardvérové tlačidlo ako spúšť skenera (kód klávesu Androidu), 0 = žiadne. */
    int triggerKey() {
        return p.getInt("trigKey", 0);
    }

    void triggerKey(int code) {
        p.edit().putInt("trigKey", code).apply();
    }

    /* zvuky a vibrácie */
    boolean soundOn() {
        return p.getBoolean("sndOn", true);
    }

    void soundOn(boolean v) {
        p.edit().putBoolean("sndOn", v).apply();
    }

    int soundVol() {
        return p.getInt("sndVol", 90);
    }

    void soundVol(int v) {
        p.edit().putInt("sndVol", Math.max(10, Math.min(100, v))).apply();
    }

    boolean vibrateOn() {
        return p.getBoolean("vibOn", true);
    }

    void vibrateOn(boolean v) {
        p.edit().putBoolean("vibOn", v).apply();
    }

    /** Krátky zvuk pri stlačení spúšte. */
    boolean triggerClick() {
        return p.getBoolean("trigClick", true);
    }

    void triggerClick(boolean v) {
        p.edit().putBoolean("trigClick", v).apply();
    }

    boolean torch() {
        return p.getBoolean("torch", false);
    }

    void torch(boolean v) {
        p.edit().putBoolean("torch", v).apply();
    }

    /** Poloha a veľkosť bubliny v pixeloch (-1 = predvolené). */
    int[] bubbleRect() {
        return new int[]{p.getInt("bX", -1), p.getInt("bY", -1), p.getInt("bW", -1), p.getInt("bH", -1)};
    }

    void bubbleRect(int x, int y, int w, int h) {
        p.edit().putInt("bX", x).putInt("bY", y).putInt("bW", w).putInt("bH", h).apply();
    }

    /** Priehľadnosť bubliny s kamerou v percentách (30–100). */
    int bubbleAlpha() {
        return p.getInt("bAlpha", 100);
    }

    void bubbleAlpha(int v) {
        p.edit().putInt("bAlpha", Math.max(30, Math.min(100, v))).apply();
    }

    /** Celá obrazovka – bez stavového riadku a navigačnej lišty. */
    boolean fullScreen() {
        return p.getBoolean("full", true);
    }

    void fullScreen(boolean v) {
        p.edit().putBoolean("full", v).apply();
    }

    /** Smie používateľ zadať kód ručne (nastavuje správca v systéme). */
    boolean manual() {
        return p.getBoolean("manual", true);
    }

    void manual(boolean v) {
        p.edit().putBoolean("manual", v).apply();
    }

    /** Postup inventúry: 0 = regál → tovar, 1 = tovar → množstvo → regál. */
    int invMode() {
        return p.getInt("invMode", 0);
    }

    void invMode(int v) {
        p.edit().putInt("invMode", v).apply();
    }

    /** Posledný text v ručnom hľadaní – zvlášť pre Tovar, Regál a Všetko. */
    String manualText(String kind) {
        return p.getString("manTxt_" + kind, "");
    }

    void manualText(String kind, String text) {
        p.edit().putString("manTxt_" + kind, text).apply();
    }

    /* stiahnutá aktualizácia, ktorá čaká na inštaláciu */
    long updId() {
        return p.getLong("updId", 0);
    }

    int updCode() {
        return p.getInt("updCode", 0);
    }

    String updVer() {
        return p.getString("updVer", "");
    }

    String updNotes() {
        return p.getString("updNotes", "");
    }

    void updSet(long id, int code, String ver, String notes) {
        p.edit().putLong("updId", id).putInt("updCode", code).putString("updVer", ver)
                .putString("updNotes", notes).apply();
    }

    void updClear() {
        p.edit().remove("updId").remove("updCode").remove("updVer").remove("updNotes").apply();
    }

    long lastUpdateCheck() {
        return p.getLong("upd", 0);
    }

    void lastUpdateCheck(long t) {
        p.edit().putLong("upd", t).apply();
    }

    /** Trvalý identifikátor zariadenia – podľa neho server počíta skenery na sklade. */
    String deviceId() {
        String id = p.getString("dev", null);
        if (id == null || !id.matches("[a-f0-9]{32}")) {
            id = UUID.randomUUID().toString().replace("-", "");
            p.edit().putString("dev", id).apply();
        }
        return id;
    }

    /** Doplní https:// a koncovú lomku. */
    static String normalize(String v) {
        String u = v == null ? "" : v.trim();
        if (u.isEmpty()) {
            return DEFAULT_URL;
        }
        if (!u.startsWith("https://") && !u.startsWith("http://")) {
            u = "https://" + u;
        }
        if (u.endsWith("index.php")) {
            u = u.substring(0, u.length() - "index.php".length());
        }
        if (!u.endsWith("/")) {
            u = u + "/";
        }
        /* zadaná len adresa systému (…/wms/) – skener je vždy v priečinku scan */
        if (!u.endsWith("/scan/")) {
            u = u + "scan/";
        }
        return u;
    }
}
