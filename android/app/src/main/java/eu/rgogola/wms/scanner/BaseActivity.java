package eu.rgogola.wms.scanner;

import android.app.AlertDialog;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.graphics.Color;
import android.media.AudioManager;
import android.media.ToneGenerator;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.text.TextUtils;
import android.view.Gravity;
import android.view.KeyEvent;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowManager;
import android.view.inputmethod.EditorInfo;
import android.view.inputmethod.InputMethodManager;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.ImageButton;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.ScrollView;
import android.widget.TextView;


import org.json.JSONObject;

import java.util.HashSet;
import java.util.Set;

/**
 * Spoločný základ obrazoviek: hlavička, pole na sken, hlásenie dole,
 * príjem kódov z čítačky (klávesnica aj systémové správy), kamera,
 * pípanie a vibrovanie, spracovanie chýb zo servera.
 */
abstract class BaseActivity extends androidx.activity.ComponentActivity {

    protected Prefs prefs;
    protected Api api;
    private boolean pinAsked;

    /** Predvolený PIN 1111 – hneď vynútená zmena (bez nej server v skeneri nič nedovolí). */
    protected void forcePinChange() {
        if (pinAsked) {
            return;
        }
        pinAsked = true;
        PinPad.change(this, api, "1111", true, () -> {
            pinAsked = false;
            recreate();
        });
    }
    protected LinearLayout body;       // obsah obrazovky (v ScrollView)
    protected LinearLayout bottom;     // tlačidlá dole pri palci
    protected EditText scan;           // pole na kód (ak ho obrazovka má)
    private TextView title;
    private TextView subtitle;
    private TextView message;
    private ProgressBar busy;
    private ToneGenerator tones;
    private String lastCode = "";
    private long lastCodeAt;
    private int running;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private FrameLayout layer;
    private CameraBubble bubble;

    private final BroadcastReceiver hw = new BroadcastReceiver() {
        @Override
        public void onReceive(Context context, Intent intent) {
            String code = ScanIntents.extract(intent, prefs.extra());
            if (code != null && !code.isEmpty()) {
                deliver(code);
            }
        }
    };

    /** Naskenovaný kód (z čítačky, klávesnice alebo kamery). */
    protected void onScan(String code) {
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        prefs = new Prefs(this);
        api = new Api(prefs);
        Log.init(this);
        Log.add("obrazovka " + getClass().getSimpleName().replace("Activity", ""));
        Ui.screen(this, prefs.fullScreen());

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(Ui.BG);
        root.setFitsSystemWindows(true);

        /* hlavička */
        LinearLayout head = new LinearLayout(this);
        head.setOrientation(LinearLayout.HORIZONTAL);
        head.setGravity(Gravity.CENTER_VERTICAL);
        head.setBackgroundColor(Ui.INK);
        head.setPadding(dp(6), dp(8), dp(14), dp(8));
        head.setMinimumHeight(dp(64));
        if (hasBack()) {
            TextView back = Ui.text(this, "←", 30, Color.WHITE, true);
            back.setGravity(Gravity.CENTER);
            back.setBackground(Ui.press(this, Ui.INK, 12, 0));
            back.setContentDescription("Späť");
            back.setOnClickListener(v -> onBackPressed());
            head.addView(back, new LinearLayout.LayoutParams(dp(56), dp(56)));
        } else {
            View sp = new View(this);
            head.addView(sp, new LinearLayout.LayoutParams(dp(8), 1));
        }
        LinearLayout tbox = new LinearLayout(this);
        tbox.setOrientation(LinearLayout.VERTICAL);
        title = Ui.text(this, "", 21, Color.WHITE, true);
        title.setSingleLine(true);
        title.setEllipsize(TextUtils.TruncateAt.END);
        subtitle = Ui.text(this, "", 14, Color.parseColor("#C9D5E2"), false);
        subtitle.setSingleLine(true);
        subtitle.setEllipsize(TextUtils.TruncateAt.END);
        tbox.addView(title);
        tbox.addView(subtitle);
        head.addView(tbox, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1));
        root.addView(head);

        busy = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        busy.setIndeterminate(true);
        busy.setVisibility(View.INVISIBLE);
        root.addView(busy, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(4)));

        ScrollView sv = new ScrollView(this);
        sv.setFillViewport(true);
        body = new LinearLayout(this);
        body.setOrientation(LinearLayout.VERTICAL);
        body.setPadding(dp(14), dp(12), dp(14), dp(16));
        sv.addView(body);
        root.addView(sv, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1));

        message = Ui.text(this, "", 18, Ui.INK, true);
        message.setPadding(dp(16), dp(12), dp(16), dp(12));
        message.setVisibility(View.GONE);
        message.setOnClickListener(v -> message.setVisibility(View.GONE));
        root.addView(message);

        bottom = new LinearLayout(this);
        bottom.setOrientation(LinearLayout.VERTICAL);
        bottom.setPadding(dp(14), 0, dp(14), dp(12));
        root.addView(bottom);

        /* vrstva nad obrazovkou – sem sa kreslí kamera v bubline */
        layer = new FrameLayout(this);
        layer.addView(root, match());
        setContentView(layer);
    }

    protected boolean hasBack() {
        return true;
    }

    protected void setTitles(String t, String sub) {
        title.setText(t);
        subtitle.setText(sub == null ? "" : sub);
        subtitle.setVisibility(sub == null || sub.isEmpty() ? View.GONE : View.VISIBLE);
    }

    protected int dp(float v) {
        return Ui.dp(this, v);
    }

    /* ---------------- pole na sken ---------------- */

    /** Pridá veľké pole na kód s tlačidlom kamery. */
    protected EditText addScanField(ViewGroup parent, String hint) {
        LinearLayout row = new LinearLayout(this);
        row.setOrientation(LinearLayout.HORIZONTAL);
        row.setGravity(Gravity.CENTER_VERTICAL);
        scan = Ui.field(this, hint, false);
        scan.setImeOptions(EditorInfo.IME_ACTION_DONE);
        scan.setShowSoftInputOnFocus(false);   // čítačka píše sama; klávesnica len na ťuknutie
        scan.setOnClickListener(v -> showKeyboard(scan));
        scan.setOnEditorActionListener((v, actionId, ev) -> {
            boolean enter = actionId == EditorInfo.IME_ACTION_DONE || actionId == EditorInfo.IME_ACTION_GO
                    || (ev != null && ev.getKeyCode() == KeyEvent.KEYCODE_ENTER && ev.getAction() == KeyEvent.ACTION_DOWN);
            if (enter) {
                String code = scan.getText().toString().trim();
                scan.setText("");
                if (!code.isEmpty()) {
                    deliver(code);
                }
                return true;
            }
            return false;
        });
        row.addView(scan, new LinearLayout.LayoutParams(0, dp(64), 1));
        if (prefs.manual()) {
            TextView man = Ui.text(this, "⌨", 28, Ui.INK, true);
            man.setGravity(Gravity.CENTER);
            man.setBackground(Ui.press(this, Color.WHITE, 14, Ui.LINE));
            man.setContentDescription("Zadať ručne");
            man.setOnClickListener(v -> ManualDialog.show(this, expectKind()));
            LinearLayout.LayoutParams mp = new LinearLayout.LayoutParams(dp(64), dp(64));
            mp.leftMargin = dp(8);
            row.addView(man, mp);
        }
        ImageButton cam = new ImageButton(this);
        cam.setImageResource(android.R.drawable.ic_menu_camera);
        cam.setColorFilter(Color.WHITE);
        cam.setBackground(Ui.press(this, Ui.INK, 14, 0));
        cam.setContentDescription("Kamera");
        cam.setOnClickListener(v -> {
            if (prefs.camMode() == 2) {
                ensureBubble();
                bubble.shot();          // jeden sken: kamera sa ukáže, prečíta kód a schová sa
                return;
            }
            if (bubble == null) {
                prefs.bubbleOn(true);
                ensureBubble();
            }
            bubble.setMinimized(false);
        });
        LinearLayout.LayoutParams cp = new LinearLayout.LayoutParams(dp(64), dp(64));
        cp.leftMargin = dp(8);
        row.addView(cam, cp);
        if ((prefs.bubbleOn() || prefs.camMode() == 2) && bubble == null) {
            ensureBubble();
        }
        LinearLayout.LayoutParams rp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT);
        rp.bottomMargin = dp(12);
        parent.addView(row, rp);
        return scan;
    }

    protected void focusScan() {
        if (scan != null) {
            scan.requestFocus();
        }
    }

    protected void showKeyboard(EditText e) {
        e.setShowSoftInputOnFocus(true);
        e.requestFocus();
        InputMethodManager im = (InputMethodManager) getSystemService(Context.INPUT_METHOD_SERVICE);
        if (im != null) {
            im.showSoftInput(e, InputMethodManager.SHOW_IMPLICIT);
        }
    }

    protected void hideKeyboard() {
        InputMethodManager im = (InputMethodManager) getSystemService(Context.INPUT_METHOD_SERVICE);
        View v = getCurrentFocus();
        if (im != null && v != null) {
            im.hideSoftInputFromWindow(v.getWindowToken(), 0);
        }
        if (scan != null) {
            scan.setShowSoftInputOnFocus(false);
        }
    }

    /** Čo obrazovka práve čaká: "product", "location" alebo "any" – podľa toho sa otvorí ručné hľadanie. */
    protected String expectKind() {
        return "any";
    }

    /** Kde sa má ručne hľadať (inventúra, doklad, zásoba) – obrazovka doplní parametre. */
    protected void lookupScope(JSONObject q) {
    }

    /** Kód vybraný v ručnom zadaní – spracuje sa ako naskenovaný, server si použitie zapíše. */
    void deliverManual(String code) {
        api.post("lookup_used", Api.o("code", code, "where", getClass().getSimpleName().replace("Activity", "")), r -> { });
        lastCode = "";
        deliver(code);
    }

    private void deliver(String code) {
        long now = System.currentTimeMillis();
        if (code.equals(lastCode) && now - lastCodeAt < 400) {
            return;   // niektoré čítačky pošlú ten istý kód dvakrát
        }
        lastCode = code;
        lastCodeAt = now;
        Log.add("[" + getClass().getSimpleName().replace("Activity", "") + "] sken " + code);
        if (running > 0) {
            beep("warn");
            msgWarn("Počkajte, predchádzajúci sken sa ešte spracúva.");
            return;
        }
        onScan(code);
    }

    /* ---------------- hlásenia a odozva ---------------- */

    protected void msgOk(String s) {
        show(s, Ui.OK_BG, Ui.OK);
        beep("ok");
    }

    protected void msgErr(String s) {
        Log.add("[" + getClass().getSimpleName().replace("Activity", "") + "] chyba: " + s);
        show(s, Ui.BAD_BG, Ui.BAD);
        beep("err");
    }

    protected void msgWarn(String s) {
        Log.add("[" + getClass().getSimpleName().replace("Activity", "") + "] upozornenie: " + s);
        show(s, Ui.WARN_BG, Ui.MARK_INK);
        beep("warn");
    }

    protected void msgInfo(String s) {
        show(s, Color.WHITE, Ui.INK);
    }

    protected void msgClear() {
        message.setVisibility(View.GONE);
    }

    private void show(String s, int bg, int fg) {
        message.setText(s);
        message.setBackgroundColor(bg);
        message.setTextColor(fg);
        message.setVisibility(View.VISIBLE);
    }

    /** Bublina s kamerou pre túto obrazovku (vytvorí sa raz). */
    private void ensureBubble() {
        if (bubble == null) {
            bubble = new CameraBubble(this, prefs, layer, this::deliver);
            if (getLifecycle().getCurrentState().isAtLeast(androidx.lifecycle.Lifecycle.State.RESUMED)) {
                bubble.onResume();
            }
        }
    }

    protected void beep(String type) {
        Sound.play(this, type);
    }

    /* ---------------- server ---------------- */

    protected void get(String action, JSONObject q, Api.Done ok) {
        start();
        api.get(action, q, r -> done(r, ok));
    }

    protected void post(String action, JSONObject body, Api.Done ok) {
        start();
        api.post(action, body, r -> done(r, ok));
    }

    private void start() {
        running++;
        busy.setVisibility(View.VISIBLE);
    }

    private void done(JSONObject r, Api.Done ok) {
        running = Math.max(0, running - 1);
        if (running == 0) {
            busy.setVisibility(View.INVISIBLE);
        }
        if (isFinishing()) {
            return;
        }
        String code = r.optString("code", "");
        if (!r.optBoolean("ok", false) && "auth".equals(code)) {
            loggedOut(r.optString("error", "Prihláste sa znova."));
            return;
        }
        /* predvolený PIN 1111 – server nič iné nedovolí, kým sa nezmení */
        if (!r.optBoolean("ok", false) && "pin_change".equals(code)) {
            forcePinChange();
            return;
        }
        /* licencia, zariadenie, sklad, právo – presný nadpis a text zo servera */
        if (!r.optBoolean("ok", false) && ("device".equals(code) || "license".equals(code)
                || "warehouse".equals(code) || "right".equals(code))) {
            String title = r.optString("title", "");
            if (title.isEmpty()) {
                title = "license".equals(code) ? "Licencia" : "right".equals(code) ? "Nemáte povolenie" : "Skener nemá prístup";
            }
            Sheet sh = new Sheet(this).title(title).text(r.optString("error"));
            if ("device".equals(code) || "warehouse".equals(code)) {
                sh.secondary("Zavrieť", null)
                  .primary("Zmeniť sklad", () -> startActivity(new Intent(this, WarehouseActivity.class)));
            } else {
                sh.primary("Rozumiem", null);
            }
            sh.show();
            msgErr(r.optString("error"));
            beep("err");
            return;
        }
        ok.result(r);
    }

    /** Server prihlásenie ukončil (odhlásil správca, zmena hesla, obsadená licencia) – späť na prihlásenie. */
    private void loggedOut(String msg) {
        prefs.token("");
        Intent i = new Intent(this, LoginActivity.class);
        i.putExtra("msg", msg);
        i.addFlags(Intent.FLAG_ACTIVITY_CLEAR_TASK | Intent.FLAG_ACTIVITY_NEW_TASK);
        startActivity(i);
        finish();
    }

    /** Spracuje chybu odpovede (hlásenie dole). Vráti true, ak bola chyba. */
    protected boolean failed(JSONObject r) {
        if (r.optBoolean("ok", false)) {
            return false;
        }
        msgErr(r.optString("error", "Nastala chyba."));
        if ("notfound".equals(r.optString("code"))
                && (r.optBoolean("new_product") || r.optBoolean("new_location"))) {
            CreateDialog.offer(this, r);
        }
        return true;
    }

    protected void confirm(String text, String yes, Runnable onYes) {
        boolean bad = yes.matches("(?i).*(vynul|zruš|odhlás|vymaž|zavrieť).*");
        Sheet s = new Sheet(this).text(text).secondary("Späť", null);
        if (bad) {
            s.danger(yes, onYes);
        } else {
            s.primary(yes, onYes);
        }
        s.show();
    }

    /* ---------------- životný cyklus ---------------- */

    private static final int BEAT_MS = 5_000;
    private static boolean beating;

    /** Znamenie „aplikácia je otvorená" každých 5 sekúnd: drží miesto v licencii a zároveň
        sa skener hneď dozvie, že ho správca odhlásil. Po zatvorení sa miesto uvoľní. */
    private final Runnable pinger = new Runnable() {
        @Override
        public void run() {
            if (prefs != null && !prefs.token().isEmpty() && api != null && !beating) {
                final String tok = prefs.token();
                beating = true;                    // pri výpadku siete sa požiadavky nehromadia
                api.get("ping", null, r -> {
                    beating = false;
                    if (!r.optBoolean("ok") && "auth".equals(r.optString("code"))
                            && tok.equals(prefs.token()) && !isFinishing()) {
                        loggedOut(r.optString("error", "Prihláste sa znova."));
                    }
                });
            }
            ui.postDelayed(this, BEAT_MS);
        }
    };

    @Override
    protected void onResume() {
        super.onResume();
        if (prefs.keepScreenOn()) {
            getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        } else {
            getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        }
        IntentFilter f = new IntentFilter();
        Set<String> seen = new HashSet<>();
        for (String a : prefs.actions().split("[,;\\s]+")) {
            if (!a.isEmpty() && seen.add(a)) {
                f.addAction(a);
            }
        }
        if (Build.VERSION.SDK_INT >= 33) {
            registerReceiver(hw, f, Context.RECEIVER_EXPORTED);
        } else {
            registerReceiver(hw, f);
        }
        ui.postDelayed(this::focusScan, 150);
        ui.removeCallbacks(pinger);
        ui.postDelayed(pinger, 300);
        AppUpdater.current = this;
        AppUpdater.showPending(this);
        if (bubble != null) {
            bubble.onResume();
        }
    }

    @Override
    public void onWindowFocusChanged(boolean has) {
        super.onWindowFocusChanged(has);
        if (has && prefs != null) {
            Ui.screen(this, prefs.fullScreen());
        }
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] perms, int[] res) {
        super.onRequestPermissionsResult(code, perms, res);
        if (code == CameraBubble.REQ_CAMERA && bubble != null) {
            bubble.onPermission();
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        ui.removeCallbacks(pinger);
        AppUpdater.hide(this);
        if (AppUpdater.current == this) {
            AppUpdater.current = null;
        }
        if (bubble != null) {
            bubble.onPause();
        }
        try {
            unregisterReceiver(hw);
        } catch (IllegalArgumentException ignored) {
        }
    }

    /** Zhasnutý displej nie je koniec práce – skladník o miesto v licencii nepríde (30 minút). */
    @Override
    protected void onStop() {
        super.onStop();
        android.os.PowerManager pm = (android.os.PowerManager) getSystemService(Context.POWER_SERVICE);
        if (pm != null && !pm.isInteractive() && !isFinishing() && !prefs.token().isEmpty()) {
            api.get("sleep", null, r -> { });
        }
    }

    @Override
    protected void onDestroy() {
        if (bubble != null) {
            bubble.destroy();
        }
        super.onDestroy();
    }

    /** Čítačky v režime klávesnice: Enter mimo poľa = odoslanie toho, čo je v poli. */
    @Override
    public boolean dispatchKeyEvent(KeyEvent e) {
        /* hardvérová spúšť skenera (nastavuje sa v Nastaveniach) */
        int trig = prefs != null ? prefs.triggerKey() : 0;
        if (trig != 0 && e.getKeyCode() == trig && scan != null) {
            if (e.getAction() == KeyEvent.ACTION_DOWN && e.getRepeatCount() == 0) {
                ensureBubble();
                beep("trigger");
                bubble.triggerDown();
            } else if (e.getAction() == KeyEvent.ACTION_UP && bubble != null) {
                bubble.triggerUp();
            }
            return true;               // tlačidlo nemení hlasitosť ani nič iné
        }
        if (scan != null && e.getAction() == KeyEvent.ACTION_DOWN && getCurrentFocus() != scan
                && e.getUnicodeChar() > 0 && !(getCurrentFocus() instanceof EditText)) {
            scan.requestFocus();
        }
        return super.dispatchKeyEvent(e);
    }

    /** Pomocník: vodorovný riadok s dvoma tlačidlami. */
    protected LinearLayout pair(View a, View b) {
        LinearLayout row = new LinearLayout(this);
        row.setOrientation(LinearLayout.HORIZONTAL);
        LinearLayout.LayoutParams pa = new LinearLayout.LayoutParams(0, dp(68), 1);
        pa.rightMargin = dp(5);
        LinearLayout.LayoutParams pb = new LinearLayout.LayoutParams(0, dp(68), 1);
        pb.leftMargin = dp(5);
        row.addView(a, pa);
        row.addView(b, pb);
        LinearLayout.LayoutParams rp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT);
        rp.topMargin = dp(10);
        row.setLayoutParams(rp);
        return row;
    }

    protected TextView section(String s) {
        TextView t = Ui.text(this, s, 15, Ui.MUTED, true);
        t.setPadding(dp(2), dp(10), 0, dp(6));
        return t;
    }

    protected TextView empty(String s) {
        TextView t = Ui.text(this, s, 17, Ui.MUTED, false);
        t.setPadding(dp(4), dp(18), dp(4), dp(18));
        t.setGravity(Gravity.CENTER);
        return t;
    }

    static FrameLayout.LayoutParams match() {
        return new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT);
    }
}
