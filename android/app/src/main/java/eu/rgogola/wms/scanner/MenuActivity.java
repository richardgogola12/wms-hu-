package eu.rgogola.wms.scanner;

import android.app.AlertDialog;
import android.content.Intent;
import android.os.Bundle;
import android.view.KeyEvent;
import android.view.View;
import android.widget.Button;
import android.widget.GridLayout;
import android.widget.TextView;

import org.json.JSONObject;

import java.util.ArrayList;
import java.util.List;

/**
 * Hlavné menu – veľké dlaždice. Ukážu sa len činnosti, ktoré obsluha
 * smie (nastavuje správca v systéme), Inventúra len keď nejaká beží.
 * Číslo na dlaždici je zároveň klávesová skratka na čítačke.
 */
public class MenuActivity extends BaseActivity {

    private GridLayout grid;
    private final List<Runnable> actions = new ArrayList<>();
    private TextView note;
    private long lastUpdCheck;

    @Override
    protected boolean hasBack() {
        return false;
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        if (prefs.token().isEmpty()) {
            startActivity(new Intent(this, LoginActivity.class));
            finish();
            return;
        }
        setTitles(prefs.brandName(), prefs.userName());
        note = Ui.text(this, "", 16, Ui.MUTED, false);
        body.addView(note);
        grid = new GridLayout(this);
        grid.setColumnCount(2);
        body.addView(grid);
        Button set = Ui.secondary(this, "Nastavenia a diagnostika");
        set.setTextSize(16);
        set.setOnClickListener(v -> startActivity(new Intent(this, SettingsActivity.class)));
        body.addView(set);
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (prefs.token().isEmpty()) {
            return;
        }
        load();
        if (System.currentTimeMillis() - lastUpdCheck > 60 * 60 * 1000L) {
            lastUpdCheck = System.currentTimeMillis();
            AppUpdater.check(this, prefs.url(), false);
        }
    }

    private void load() {
        get("me", null, r -> {
            if (failed(r)) {
                build(null);
                return;
            }
            JSONObject pin = r.optJSONObject("pin");
            if (pin != null && pin.optBoolean("default")) {
                forcePinChange();       // prihlásený ešte pred zavedením PINu – najprv vlastný PIN
            }
            prefs.companyId(r.optInt("company_id"));
            prefs.warehouseId(r.optInt("warehouse_id"));
            String wh = "";
            org.json.JSONArray ws = r.optJSONArray("warehouses");
            if (ws != null) {
                for (int i = 0; i < ws.length(); i++) {
                    JSONObject w = ws.optJSONObject(i);
                    if (w != null && w.optInt("id") == r.optInt("warehouse_id")) {
                        wh = w.optString("code") + " " + w.optString("name");
                    }
                }
            }
            prefs.warehouseLabel(wh);
            prefs.userName(r.optString("name"));
            JSONObject rts = r.optJSONObject("rights");
            prefs.manual(rts == null || rts.optBoolean("MAN", true));
            Brand.apply(prefs, r);
            setTitles(prefs.brandName(), r.optString("name") + (wh.isEmpty() ? "" : " · sklad " + wh));
            JSONObject pr = r.optJSONObject("problem");
            String dev = r.optString("device_error", "");
            if (pr != null) {
                String key = pr.optString("code") + pr.optString("text");
                msgErr(pr.optString("title") + ": " + pr.optString("text"));
                if (!key.equals(lastProblem)) {
                    lastProblem = key;
                    new Sheet(this).title(pr.optString("title")).text(pr.optString("text")).primary("Rozumiem", null).show();
                }
            } else if (!dev.isEmpty()) {
                msgErr(dev);
            } else {
                lastProblem = "";
                msgClear();
            }
            build(pr == null && dev.isEmpty() ? r : null);
        });
    }

    /** Zatvorenie aplikácie tlačidlom Späť z hlavnej obrazovky: miesto v licencii sa uvoľní hneď. */
    @Override
    public void onBackPressed() {
        close();
    }

    private void close() {
        if (!prefs.token().isEmpty()) {
            api.post("release", new JSONObject(), r -> { });
        }
        finish();
    }

    /** Naposledy ukázaný problém – aby sa okno neotváralo pri každom návrate do menu. */
    private String lastProblem = "";

    private void build(JSONObject me) {
        grid.removeAllViews();
        actions.clear();
        JSONObject rt = me == null ? new JSONObject() : me.optJSONObject("rights");
        if (rt == null) {
            rt = new JSONObject();
        }
        if (rt.optBoolean("PR")) {
            add("Príjem", "kontrola príjmu", false, () -> open(TasksActivity.class, "PR"));
        }
        if (rt.optBoolean("VY")) {
            add("Výdaj", "vychystávanie", false, () -> open(TasksActivity.class, "VY"));
        }
        if (rt.optBoolean("PP")) {
            add("Prevod", "prevodky", false, () -> open(TasksActivity.class, "PP"));
            add("Zmena umiestnenia", "presun tovaru", false, () -> open(MoveActivity.class, null));
        }
        if (rt.optBoolean("KO")) {
            add("Kontrola", "čo je kde", false, () -> open(CheckActivity.class, null));
        }
        if (rt.optBoolean("INV") && me != null && me.optBoolean("inv_running")) {
            add("Inventúra", "počítanie", false, () -> open(InvActivity.class, null));
        }
        add("Zmena skladu", prefs.warehouseLabel(), false, () -> open(WarehouseActivity.class, null));
        add("Odhlásenie", null, true, this::logout);
        int n = grid.getChildCount();
        note.setText(n <= 2 ? "" : "Vyberte činnosť – ťuknutím alebo číslom na čítačke.");
        note.setPadding(dp(2), 0, 0, dp(10));
    }

    private void add(String label, String sub, boolean accent, Runnable r) {
        int num = actions.size() + 1;
        actions.add(r);
        View t = Ui.tile(this, num, label, sub, accent);
        t.setOnClickListener(v -> r.run());
        GridLayout.LayoutParams lp = new GridLayout.LayoutParams(
                GridLayout.spec(GridLayout.UNDEFINED), GridLayout.spec(GridLayout.UNDEFINED, 1f));
        lp.width = 0;
        lp.height = dp(150);
        lp.setMargins(dp(5), dp(5), dp(5), dp(5));
        grid.addView(t, lp);
    }

    private void open(Class<?> c, String type) {
        Intent i = new Intent(this, c);
        if (type != null) {
            i.putExtra("type", type);
        }
        startActivity(i);
    }

    private void logout() {
        confirm("Odhlásiť sa zo skenera?", "Odhlásiť", () ->
                post("logout", new JSONObject(), r -> {
                    prefs.token("");
                    startActivity(new Intent(this, LoginActivity.class).addFlags(
                            Intent.FLAG_ACTIVITY_CLEAR_TASK | Intent.FLAG_ACTIVITY_NEW_TASK));
                    finish();
                }));
    }

    @Override
    public boolean onKeyDown(int keyCode, KeyEvent event) {
        if (keyCode >= KeyEvent.KEYCODE_1 && keyCode <= KeyEvent.KEYCODE_9) {
            int i = keyCode - KeyEvent.KEYCODE_1;
            if (i < actions.size()) {
                actions.get(i).run();
                return true;
            }
        }
        if (keyCode == KeyEvent.KEYCODE_MENU) {
            startActivity(new Intent(this, SettingsActivity.class));
            return true;
        }
        if (keyCode == KeyEvent.KEYCODE_BACK) {
            new Sheet(this)
                    .title("Zavrieť skener?")
                    .secondary("Zostať", null)
                    .danger("Zavrieť", this::close)
                    .show();
            return true;
        }
        return super.onKeyDown(keyCode, event);
    }
}
