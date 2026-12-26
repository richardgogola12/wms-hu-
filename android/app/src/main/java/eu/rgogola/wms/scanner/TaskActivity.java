package eu.rgogola.wms.scanner;

import android.app.AlertDialog;
import android.content.Intent;
import android.graphics.Color;
import android.os.Bundle;
import android.view.Gravity;
import android.view.View;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Vybavenie dokladu: skladník naskenuje regál (lokáciu), potom tovar
 * a potvrdí množstvo. Pri príjme sa tovar ukladá na naskenovaný regál,
 * pri výdaji sa berie z neho (inak z lokácie na riadku). Hotový doklad
 * ukončí tlačidlom dole – podľa práv sa rovno zrealizuje alebo odovzdá.
 */
public class TaskActivity extends BaseActivity {

    private int id;
    private JSONObject task;
    private int ctxLocId;
    private String ctxLoc = "";
    private int pendingItem;          // čaká na naskenovanie lokácie (príjem)
    private TextView locBar;
    private TextView next;
    private LinearLayout lines;
    private boolean force;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        id = getIntent().getIntExtra("id", 0);
        setTitles("Doklad", prefs.warehouseLabel());
        addScanField(body, "Naskenujte regál alebo tovar");
        locBar = Ui.text(this, "", 19, Ui.MARK_INK, true);
        locBar.setPadding(dp(14), dp(12), dp(14), dp(12));
        locBar.setBackground(Ui.round(this, Ui.MARK, 12, 0));
        locBar.setOnClickListener(v -> {
            ctxLocId = 0;
            ctxLoc = "";
            pendingItem = 0;
            paintLoc();
        });
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.bottomMargin = dp(10);
        body.addView(locBar, lp);
        next = Ui.text(this, "", 18, Color.WHITE, true);
        next.setPadding(dp(14), dp(12), dp(14), dp(12));
        next.setBackground(Ui.round(this, Ui.INK, 12, 0));
        next.setVisibility(View.GONE);
        LinearLayout.LayoutParams np = new LinearLayout.LayoutParams(-1, -2);
        np.bottomMargin = dp(10);
        body.addView(next, np);
        lines = new LinearLayout(this);
        lines.setOrientation(LinearLayout.VERTICAL);
        body.addView(lines);

        Button fin = Ui.button(this, "Ukončiť doklad", Ui.OK, Color.WHITE);
        fin.setOnClickListener(v -> finishTask(false));
        bottom.addView(fin);
        paintLoc();
        load();
    }

    private void load() {
        get("task", Api.o("id", id, "force", force ? 1 : 0), r -> {
            if ("busy".equals(r.optString("code"))) {
                new Sheet(this)
                        .title("Doklad práve vybavuje kolega")
                        .text(r.optString("error"))
                        .cancelable(false)
                        .secondary("Späť", this::finish)
                        .primary("Prevziať", () -> {
                            force = true;
                            load();
                        })
                        .show();
                return;
            }
            if (failed(r)) {
                return;
            }
            render(r.optJSONObject("task"));
        });
    }

    private boolean inbound() {
        return task != null && "in".equals(task.optString("dir"));
    }

    private void paintLoc() {
        if (ctxLoc.isEmpty()) {
            locBar.setText(pendingItem > 0 ? (inbound() ? "Naskenujte regál, kam tovar ukladáte"
                    : "Naskenujte regál, odkiaľ tovar beriete") : "Regál: nenaskenovaný");
            locBar.setBackground(Ui.round(this, pendingItem > 0 ? Ui.BACK : Color.parseColor("#E6EBF0"), 12, 0));
            locBar.setTextColor(pendingItem > 0 ? Color.WHITE : Ui.MUTED);
        } else {
            locBar.setText("Regál: " + ctxLoc + "   ✕");
            locBar.setBackground(Ui.round(this, Ui.MARK, 12, 0));
            locBar.setTextColor(Ui.MARK_INK);
        }
    }

    private void render(JSONObject t) {
        if (t == null) {
            return;
        }
        task = t;
        setTitles(t.optString("type_name") + " " + t.optString("number"),
                (t.optString("partner").isEmpty() ? "" : t.optString("partner") + " · ") + t.optInt("progress") + " % hotovo");
        lines.removeAllViews();
        JSONArray ls = t.optJSONArray("lines");
        if (ls == null || ls.length() == 0) {
            lines.addView(empty(t.optBoolean("can_add")
                    ? "Doklad je zatiaľ prázdny. Naskenujte tovar a zadajte množstvo – pridá sa na doklad."
                    : "Doklad nemá položky."));
            next.setVisibility(View.GONE);
            return;
        }
        /* trasa: prvý nevybavený riadok (server ich radí podľa poradia regálov) */
        JSONObject nx = null;
        for (int i = 0; i < ls.length() && nx == null; i++) {
            JSONObject l = ls.optJSONObject(i);
            if (l.optDouble("picked") < l.optDouble("qty") - 0.0005) {
                nx = l;
            }
        }
        if (nx != null) {
            JSONArray npl = nx.optJSONArray("plan");
            boolean hasPlan = npl != null && npl.length() > 0;
            String nl = hasPlan ? npl.optJSONObject(0).optString("loc")
                    : (nx.optString("loc").isEmpty() ? nx.optString("suggest") : nx.optString("loc"));
            next.setText("Ďalej: " + (nl.isEmpty() ? "" : "regál " + nl
                    + (nx.optString("loc").isEmpty() && !hasPlan ? " (návrh)" : "") + " · ")
                    + nx.optString("code") + (hasPlan ? " · vezmite " + Ui.qty(npl.optJSONObject(0).optDouble("qty"))
                    : " · zostáva " + Ui.qty(nx.optDouble("qty") - nx.optDouble("picked")))
                    + " " + nx.optString("unit"));
            next.setVisibility(View.VISIBLE);
        } else {
            next.setVisibility(View.GONE);
        }
        for (int i = 0; i < ls.length(); i++) {
            JSONObject l = ls.optJSONObject(i);
            double q = l.optDouble("qty"), p = l.optDouble("picked");
            boolean done = p >= q - 0.0005;
            boolean part = p > 0 && !done;
            LinearLayout card = Ui.card(this, done ? Ui.OK_BG : (part ? Ui.WARN_BG : Color.WHITE),
                    done ? Ui.OK : Ui.LINE);
            LinearLayout row = new LinearLayout(this);
            row.setOrientation(LinearLayout.HORIZONTAL);
            LinearLayout left = new LinearLayout(this);
            left.setOrientation(LinearLayout.VERTICAL);
            left.addView(Ui.text(this, l.optString("code"), 20, Ui.INK, true));
            left.addView(Ui.text(this, l.optString("name"), 16, Ui.INK, false));
            String where = l.optString("loc");
            if (!l.optString("target").isEmpty()) {
                where = where + " → " + l.optString("target");
            }
            if (!where.trim().isEmpty()) {
                left.addView(Ui.text(this, "Regál " + where.trim(), 16, Ui.MUTED, true));
            }
            JSONArray pl = l.optJSONArray("plan");
            if (!done && pl != null && pl.length() > 0) {
                StringBuilder sb = new StringBuilder("Vezmite: ");
                for (int k = 0; k < pl.length(); k++) {
                    JSONObject x = pl.optJSONObject(k);
                    sb.append(k > 0 ? " · " : "").append(x.optString("loc")).append(" → ")
                            .append(Ui.qty(x.optDouble("qty"))).append(" ").append(l.optString("unit"));
                }
                left.addView(Ui.text(this, sb.toString(), 16, Ui.BACK, true));
            } else if (where.trim().isEmpty() && !l.optString("suggest").isEmpty()) {
                left.addView(Ui.text(this, "Návrh: regál " + l.optString("suggest")
                        + (l.optString("suggest_why").isEmpty() ? "" : " · " + l.optString("suggest_why")), 16, Ui.BACK, true));
            }
            if (!done && l.optDouble("short", 0) > 0) {
                left.addView(Ui.text(this, "Na sklade chýba " + Ui.qty(l.optDouble("short")) + " " + l.optString("unit"),
                        15, Ui.BAD, true));
            }
            final boolean added = l.optBoolean("added");
            if (added) {
                left.addView(Ui.text(this, "＋ pridané skenerom", 14, Ui.MUTED, true));
            }
            row.addView(left, new LinearLayout.LayoutParams(0, -2, 1));
            TextView n = Ui.text(this, added ? Ui.qty(p) : Ui.qty(p) + " / " + Ui.qty(q), 22, done ? Ui.OK : Ui.INK, true);
            n.setGravity(Gravity.END | Gravity.CENTER_VERTICAL);
            row.addView(n, new LinearLayout.LayoutParams(-2, -1));
            card.addView(row);
            TextView unit = Ui.text(this, l.optString("unit"), 14, Ui.MUTED, false);
            unit.setGravity(Gravity.END);
            card.addView(unit);
            final int itemId = l.optInt("id");
            card.setOnClickListener(v -> {
                if (p > 0.0005) {
                    lineMenu(itemId);
                } else {
                    pickLine(itemId);
                }
            });
            card.setOnLongClickListener(v -> {
                lineMenu(itemId);
                return true;
            });
            lines.addView(card);
        }
    }

    private JSONObject line(int itemId) {
        JSONArray ls = task == null ? null : task.optJSONArray("lines");
        if (ls != null) {
            for (int i = 0; i < ls.length(); i++) {
                if (ls.optJSONObject(i).optInt("id") == itemId) {
                    return ls.optJSONObject(i);
                }
            }
        }
        return null;
    }

    @Override
    protected void onScan(String code) {
        post("task_scan", Api.o("id", id, "code", code, "location_id", ctxLocId), r -> {
            if (failed(r)) {
                return;
            }
            String kind = r.optString("kind");
            if ("document".equals(kind)) {
                beep("ok");
                post("task_leave", Api.o("id", id), x -> { });
                startActivity(new Intent(this, TaskActivity.class).putExtra("id", r.optInt("id")));
                finish();
                return;
            }
            if ("location".equals(kind)) {
                ctxLocId = r.optInt("location_id");
                ctxLoc = r.optString("loc");
                paintLoc();
                msgOk("Regál " + ctxLoc + " · " + r.optString("message"));
                if (pendingItem > 0) {
                    int it = pendingItem;
                    pendingItem = 0;
                    paintLoc();
                    pickLine(it);
                }
                return;
            }
            render(r.optJSONObject("task"));
            JSONArray ids = r.optJSONArray("item_ids");
            if (ids == null || ids.length() == 0) {
                msgWarn("Položka je už vybavená.");
                return;
            }
            /* viac riadkov s tým istým tovarom – prednosť má riadok na naskenovanom regáli */
            int itemId = ids.optInt(0);
            for (int i = 0; i < ids.length(); i++) {
                JSONObject l = line(ids.optInt(i));
                if (l != null && ctxLocId > 0 && l.optInt("location_id") == ctxLocId) {
                    itemId = ids.optInt(i);
                }
            }
            double pack = r.optDouble("pack", 0);
            if (pack > 0) {
                JSONObject l = line(itemId);
                double rem = l == null || l.optBoolean("added") ? pack : Math.max(0, l.optDouble("qty") - l.optDouble("picked"));
                send(itemId, Math.min(pack, rem));
                return;
            }
            beep("ok");
            pickLine(itemId);
        });
    }

    private void pickLine(int itemId) {
        JSONObject l = line(itemId);
        if (l == null) {
            return;
        }
        if (inbound() && ctxLocId == 0) {
            String lc = l.optString("loc");
            if (lc.isEmpty() || "-".equals(lc)) {
                pendingItem = itemId;
                paintLoc();
                msgWarn("Naskenujte regál, kam " + l.optString("code") + " ukladáte."
                        + (l.optString("suggest").isEmpty() ? "" : " Návrh: regál " + l.optString("suggest") + "."));
                return;
            }
        }
        JSONArray plan = l.optJSONArray("plan");
        if (!inbound() && ctxLocId == 0 && l.optInt("location_id") <= 0 && plan != null && plan.length() > 0
                && plan.optJSONObject(0).optInt("location_id") > 0) {
            JSONObject f = plan.optJSONObject(0);
            pendingItem = itemId;
            paintLoc();
            msgWarn("Naskenujte regál, odkiaľ " + l.optString("code") + " beriete. Návrh: " + f.optString("loc")
                    + " → " + Ui.qty(f.optDouble("qty")) + " " + l.optString("unit") + ".");
            return;
        }
        String where = ctxLocId > 0 ? ctxLoc : l.optString("loc");
        if (l.optBoolean("added")) {
            String info = l.optString("name") + "\n" + (inbound() ? "Ukladá sa na: " : "Berie sa z: ")
                    + (where.isEmpty() ? "—" : "regál " + where) + "\nUž na doklade: " + Ui.qty(l.optDouble("picked")) + " "
                    + l.optString("unit") + "\nTovar sa na doklad pridá.";
            QtyDialog.show(this, l.optString("code") + " – koľko " + (inbound() ? "ukladáte?" : "beriete?"), info, 1, 0,
                    "", q -> send(itemId, q));
            return;
        }
        double rem = Math.max(0, l.optDouble("qty") - l.optDouble("picked"));
        String info = l.optString("name") + "\n" + (inbound() ? "Ukladá sa na: " : "Berie sa z: ")
                + (where.isEmpty() ? "—" : "regál " + where) + "\nNa doklade: " + Ui.qty(l.optDouble("qty")) + " "
                + l.optString("unit") + "\nNaskenované: " + Ui.qty(l.optDouble("picked")) + " " + l.optString("unit")
                + "\nZostáva: " + Ui.qty(rem) + " " + l.optString("unit");
        double def = rem;
        JSONObject at = l.optJSONObject("at");
        if (!inbound() && at != null) {
            int lid = ctxLocId > 0 ? ctxLocId : l.optInt("location_id");
            double av = at.optDouble(String.valueOf(lid), 0);
            info += "\nNa regáli " + (where.isEmpty() ? "bez regálu" : where) + " je voľných: " + Ui.qty(av) + " "
                    + l.optString("unit");
            def = Math.min(rem, av);
            if (av < rem - 0.0005 && plan != null) {
                StringBuilder o = new StringBuilder();
                for (int k = 0; k < plan.length(); k++) {
                    JSONObject x = plan.optJSONObject(k);
                    if (x.optInt("location_id") != lid) {
                        o.append(o.length() > 0 ? ", " : "").append(x.optString("loc")).append(" ").append(Ui.qty(x.optDouble("qty")));
                    }
                }
                if (o.length() > 0) {
                    info += "\nZvyšok vezmite z: " + o;
                }
            }
        }
        QtyDialog.show(this, l.optString("code") + " – koľko " + (inbound() ? "ukladáte?" : "beriete?"), info, def, rem,
                "Zvyšok", q -> send(itemId, q));
    }

    /** Oprava naskenovaného na riadku: pridať, prepísať množstvo, vynulovať. */
    private void lineMenu(int itemId) {
        JSONObject l = line(itemId);
        if (l == null) {
            return;
        }
        double picked = l.optDouble("picked");
        String u = l.optString("unit");
        String loc = l.optString("loc");
        Sheet sh = new Sheet(this)
                .title(l.optString("code"))
                .sub(l.optString("name"))
                .info("Na doklade: " + Ui.qty(l.optDouble("qty")) + " " + u + "\nNaskenované: " + Ui.qty(picked) + " " + u
                        + (loc.isEmpty() ? "" : "\nRegál: " + loc))
                .action("+", "Pridať ďalšie kusy", "k naskenovaným " + Ui.qty(picked) + " " + u, Ui.OK,
                        () -> pickLine(itemId))
                .action("✎", "Opraviť množstvo", "prepíše naskenované číslo", Ui.INK, () -> {
                    String info = l.optString("name") + "\nNa doklade: " + Ui.qty(l.optDouble("qty")) + " " + u
                            + "\nTeraz naskenované: " + Ui.qty(picked) + " " + u;
                    QtyDialog.show(this, l.optString("code") + " – koľko je naozaj naskenované?", info, picked,
                            l.optBoolean("added") ? 0 : l.optDouble("qty"), "Celé množstvo", q -> send(itemId, q, "set"));
                });
        if (l.optBoolean("added")) {
            sh.action("✕", "Odobrať z dokladu", "riadok pridaný skenerom sa vymaže", Ui.BAD, () ->
                    confirm("Odobrať " + l.optString("code") + " z dokladu?", "Odobrať",
                            () -> post("task_reset", Api.o("id", id, "item_id", itemId), r -> {
                                if (!failed(r)) {
                                    render(r.optJSONObject("task"));
                                    msgInfo(l.optString("code") + " odobraté z dokladu.");
                                }
                            })));
        } else {
            sh.action("↺", "Vynulovať riadok", "naskenované na riadku sa zruší", Ui.BAD, () ->
                        confirm("Vynulovať naskenované množstvo na " + l.optString("code") + "?", "Vynulovať",
                                () -> post("task_reset", Api.o("id", id, "item_id", itemId), r -> {
                                    if (!failed(r)) {
                                        render(r.optJSONObject("task"));
                                        msgInfo("Riadok vynulovaný.");
                                    }
                                })));
        }
        sh.secondary("Zavrieť", null).show();
    }

    private void send(int itemId, double qty) {
        send(itemId, qty, "add");
    }

    private void send(int itemId, double qty, String mode) {
        JSONObject b = Api.o("id", id, "item_id", itemId, "qty", qty, "mode", mode, "token", Api.scanToken());
        if (ctxLocId > 0) {
            try {
                b.put("location_id", ctxLocId);
            } catch (Exception ignored) {
            }
        }
        post("task_pick", b, r -> {
            if ("needloc".equals(r.optString("code"))) {
                pendingItem = itemId;
                paintLoc();
                msgWarn(r.optString("error"));
                return;
            }
            if (failed(r)) {
                return;
            }
            render(r.optJSONObject("task"));
            if (r.optBoolean("warn")) {
                msgWarn(r.optString("message"));
            } else {
                msgOk(r.optString("message"));
            }
            if (task != null && task.optInt("progress") >= 100) {
                msgOk("Všetko naskenované – doklad môžete ukončiť.");
            }
        });
    }

    private void finishTask(boolean adjust) {
        finishTask(adjust, false);
    }

    private void finishTask(boolean adjust, boolean negOk) {
        post("task_finish", Api.o("id", id, "adjust", adjust ? 1 : 0, "neg_ok", negOk ? 1 : 0), r -> {
            if ("negconfirm".equals(r.optString("code"))) {
                new Sheet(this)
                        .title("⚠ Výdaj do mínusu")
                        .text(r.optString("error"))
                        .action("▶", "Späť ku skenovaniu", "doklad zostane otvorený", Ui.INK, () -> { })
                        .action("−", "Ukončiť aj do mínusu", "zásoba pôjde do mínusu – vyrovná ju príjem alebo inventúra",
                                Ui.BAD, () -> finishTask(adjust, true))
                        .show();
                beep("err");
                return;
            }
            if ("short".equals(r.optString("code"))) {
                new Sheet(this)
                        .title("Nie je všetko naskenované")
                        .text(r.optString("error"))
                        .action("▶", "Pokračovať v skenovaní", "doklad zostane otvorený", Ui.INK, () -> { })
                        .action("✓", "Ukončiť s naskenovaným", "množstvá na doklade sa prispôsobia skutočnosti",
                                Ui.OK, () -> finishTask(true, negOk))
                        .show();
                beep("warn");
                return;
            }
            if (failed(r)) {
                return;
            }
            beep("ok");
            new Sheet(this)
                    .title("✓ Hotovo")
                    .text(r.optString("message"))
                    .cancelable(false)
                    .primary("OK", this::finish)
                    .show();
        });
    }

    @Override
    public void onBackPressed() {
        post("task_leave", Api.o("id", id), r -> { });
        super.onBackPressed();
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (lines != null) {
            View v = lines;
            v.requestLayout();
        }
    }

    @Override
    protected String expectKind() {
        return pendingItem > 0 ? "location" : "product";
    }

    @Override
    protected void lookupScope(JSONObject q) {
        try {
            q.put("ctx", "task");
            q.put("ctx_id", id);
        } catch (Exception ignored) {
        }
    }
}
