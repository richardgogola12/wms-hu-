package eu.rgogola.wms.scanner;

import android.graphics.Color;
import android.os.Bundle;
import android.view.Gravity;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Inventúra: vyberte bežiacu inventúru, naskenujte regál, potom každý
 * tovar na ňom a zadajte napočítané množstvo. Tovar, ktorý na regáli
 * podľa systému nemá byť, sa zapíše ako nález. Pri slepej inventúre
 * sa systémový stav neukazuje.
 */
public class InvActivity extends BaseActivity {

    private int invId;
    private boolean blind;
    private String invName = "";
    private int locId;
    private String loc = "";
    private LinearLayout out;
    private TextView locBar;
    private Button modeBtn;
    private boolean lastRecount;
    /* postup tovar → množstvo → regál */
    private int pProd;
    private String pCode = "";
    private String pUnit = "";
    private double pQty;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setTitles("Inventúra", prefs.warehouseLabel());
        out = new LinearLayout(this);
        out.setOrientation(LinearLayout.VERTICAL);
        listInventories();
    }

    private void listInventories() {
        body.removeAllViews();
        scan = null;
        body.addView(out);
        get("inv_list", null, r -> {
            out.removeAllViews();
            if (failed(r)) {
                return;
            }
            JSONArray l = r.optJSONArray("inventories");
            if (l == null || l.length() == 0) {
                out.addView(empty("Na tomto sklade práve nebeží žiadna inventúra."));
                return;
            }
            out.addView(section("Vyberte inventúru"));
            for (int i = 0; i < l.length(); i++) {
                JSONObject x = l.optJSONObject(i);
                LinearLayout card = Ui.card(this, Color.WHITE, Ui.LINE);
                card.setMinimumHeight(dp(80));
                card.addView(Ui.text(this, x.optString("number"), 22, Ui.INK, true));
                card.addView(Ui.text(this, x.optString("name") + (x.optBoolean("blind") ? " · slepá" : ""), 16, Ui.MUTED, false));
                card.setOnClickListener(v -> open(x.optInt("id")));
                out.addView(card);
            }
        });
    }

    private void open(int id) {
        post("inv_open", Api.o("inv_id", id), r -> {
            if (failed(r)) {
                return;
            }
            JSONObject inv = r.optJSONObject("inv");
            invId = inv.optInt("id");
            blind = inv.optBoolean("blind");
            invName = inv.optString("number");
            setTitles("Inventúra " + invName, inv.optInt("counted") + " z " + inv.optInt("items") + " spočítaných"
                    + (blind ? " · slepá" : ""));
            body.removeAllViews();
            locBar = Ui.text(this, "", 19, Ui.MARK_INK, true);
            locBar.setPadding(dp(14), dp(12), dp(14), dp(12));
            LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
            lp.bottomMargin = dp(10);
            body.addView(locBar, lp);
            modeBtn = Ui.secondary(this, "");
            modeBtn.setTextSize(16);
            modeBtn.setOnClickListener(v -> {
                prefs.invMode(prefs.invMode() == 0 ? 1 : 0);
                pProd = 0;
                paintLoc();
            });
            LinearLayout.LayoutParams mp = new LinearLayout.LayoutParams(-1, dp(56));
            mp.bottomMargin = dp(10);
            body.addView(modeBtn, mp);
            int rc = inv.optInt("recount");
            if (rc > 0) {
                Button rb = Ui.button(this, "Prepočítanie rozdielov (" + rc + ")", Ui.BACK, Color.WHITE);
                rb.setOnClickListener(v -> startActivity(new android.content.Intent(this, RecountActivity.class)
                        .putExtra("inv_id", invId).putExtra("name", "Inventúra " + invName)));
                LinearLayout.LayoutParams rp = new LinearLayout.LayoutParams(-1, dp(64));
                rp.bottomMargin = dp(10);
                body.addView(rb, rp);
            }
            addScanField(body, "Naskenujte kód");
            out.removeAllViews();
            body.addView(out);
            paintLoc();
            bottom.removeAllViews();
            Button other = Ui.secondary(this, "Iná inventúra");
            other.setOnClickListener(v -> {
                invId = 0;
                locId = 0;
                loc = "";
                bottom.removeAllViews();
                setTitles("Inventúra", prefs.warehouseLabel());
                listInventories();
            });
            Button fix = Ui.primary(this, "Spočítané – oprava");
            fix.setOnClickListener(v -> startActivity(new android.content.Intent(this, InvCountedActivity.class)
                    .putExtra("inv_id", invId).putExtra("name", "Inventúra " + invName)));
            bottom.addView(pair(fix, other));
            focusScan();
        });
    }

    private void paintLoc() {
        boolean flow = prefs.invMode() == 1;
        if (modeBtn != null) {
            modeBtn.setText(flow ? "Postup: tovar → počet → regál  ·  zmeniť" : "Postup: regál → tovar  ·  zmeniť");
        }
        if (flow) {
            if (pProd == 0) {
                locBar.setText("1 · Naskenujte tovar");
                locBar.setBackground(Ui.round(this, Ui.INK, 12, 0));
                locBar.setTextColor(Color.WHITE);
            } else {
                locBar.setText("2 · Naskenujte regál pre " + Ui.qty(pQty) + " " + pUnit + " × " + pCode + "   ✕");
                locBar.setBackground(Ui.round(this, Ui.BACK, 12, 0));
                locBar.setTextColor(Color.WHITE);
            }
            locBar.setOnClickListener(v -> {
                pProd = 0;
                paintLoc();
            });
            return;
        }
        locBar.setOnClickListener(null);
        if (locId == 0) {
            locBar.setText("1 · Naskenujte regál");
            locBar.setBackground(Ui.round(this, Ui.BACK, 12, 0));
            locBar.setTextColor(Color.WHITE);
        } else {
            locBar.setText("Regál " + loc + " · naskenujte tovar");
            locBar.setBackground(Ui.round(this, Ui.MARK, 12, 0));
            locBar.setTextColor(Ui.MARK_INK);
        }
    }

    /** Postup tovar → množstvo → regál. */
    private void flowScan(String code) {
        if (pProd == 0) {
            post("inv_product", Api.o("code", code, "inv_id", invId), r -> {
                if (failed(r)) {
                    return;
                }
                beep("ok");
                int pid = r.optInt("product_id");
                String c = r.optString("code"), unit = r.optString("unit");
                double pack = r.optDouble("pack", 0);
                QtyDialog.show(this, c + " – koľko kusov?", r.optString("name"), pack > 0 ? pack : 1, 0, null, q -> {
                    if (q <= 0) {
                        msgWarn("Zadajte množstvo väčšie ako 0.");
                        return;
                    }
                    pProd = pid;
                    pCode = c;
                    pUnit = unit;
                    pQty = q;
                    paintLoc();
                    focusScan();
                    msgInfo("Teraz naskenujte regál, kde tovar leží.");
                });
            });
            return;
        }
        post("inv_put", Api.o("inv_id", invId, "product_id", pProd, "loc", code, "qty", pQty,
                "token", Api.scanToken()), r -> {
            if (failed(r)) {
                return;
            }
            msgOk(r.optString("message"));
            pProd = 0;
            paintLoc();
        });
    }

    @Override
    protected void onScan(String code) {
        if (invId == 0) {
            msgWarn("Najprv vyberte inventúru.");
            return;
        }
        if (prefs.invMode() == 1) {
            flowScan(code);
            return;
        }
        post("inv_scan", Api.o("inv_id", invId, "location_id", locId, "code", code), this::handle);
    }

    private void handle(JSONObject r) {
        if (failed(r)) {
            return;
        }
        String kind = r.optString("kind");
        if ("location".equals(kind)) {
            locId = r.optInt("location_id");
            loc = r.optString("loc");
            paintLoc();
            beep("ok");
            msgClear();
            items(r.optJSONArray("items"));
            return;
        }
        if ("packed".equals(kind)) {
            msgOk(r.optString("message"));
            items(r.optJSONArray("items"));
            return;
        }
        beep("ok");
        lastRecount = r.optBoolean("recount");
        ask(r.optInt("item_id"), r.optInt("product_id"), r.optString("code"), r.optString("name"),
                r.optString("unit"), r.isNull("system_qty") ? -1 : r.optDouble("system_qty"),
                r.optBoolean("counted") ? r.optDouble("counted_qty") : -1, "extra".equals(kind));
    }

    private void items(JSONArray l) {
        out.removeAllViews();
        if (l == null || l.length() == 0) {
            out.addView(empty("Na regáli " + loc + " podľa systému nič nie je.\nNaskenujte tovar, ktorý tu nájdete."));
            return;
        }
        int done = 0;
        for (int i = 0; i < l.length(); i++) {
            if (l.optJSONObject(i).optBoolean("counted")) {
                done++;
            }
        }
        out.addView(section("Na regáli: " + done + " z " + l.length() + " spočítaných"));
        for (int i = 0; i < l.length(); i++) {
            JSONObject x = l.optJSONObject(i);
            boolean c = x.optBoolean("counted");
            boolean rcx = x.optBoolean("recount");
            LinearLayout card = Ui.card(this, rcx ? Ui.WARN_BG : (c ? Ui.OK_BG : Color.WHITE), c ? Ui.OK : Ui.LINE);
            LinearLayout row = new LinearLayout(this);
            row.setOrientation(LinearLayout.HORIZONTAL);
            LinearLayout left = new LinearLayout(this);
            left.setOrientation(LinearLayout.VERTICAL);
            left.addView(Ui.text(this, x.optString("code"), 19, Ui.INK, true));
            left.addView(Ui.text(this, x.optString("name"), 15, Ui.MUTED, false));
            row.addView(left, new LinearLayout.LayoutParams(0, -2, 1));
            String right = c ? Ui.qty(x.optDouble("counted_qty")) : "—";
            if (!blind && !x.isNull("system_qty")) {
                right = right + " / " + Ui.qty(x.optDouble("system_qty"));
            }
            TextView q = Ui.text(this, rcx ? "prepočítať" : right + " " + x.optString("unit"), 20,
                    rcx ? Ui.BACK : (c ? Ui.OK : Ui.INK), true);
            q.setGravity(Gravity.END);
            row.addView(q);
            card.addView(row);
            card.setOnClickListener(v -> {
                lastRecount = rcx;
                ask(x.optInt("item_id"), 0, x.optString("code"), x.optString("name"),
                    x.optString("unit"), x.isNull("system_qty") ? -1 : x.optDouble("system_qty"),
                    c ? x.optDouble("counted_qty") : -1, false);
            });
            out.addView(card);
        }
    }

    private void ask(int itemId, int productId, String code, String name, String unit, double sys, double counted,
                     boolean extra) {
        StringBuilder info = new StringBuilder(name);
        info.append("\nRegál: ").append(loc);
        if (extra) {
            info.append("\nPodľa systému tu tento tovar nemá byť – zapíše sa ako nález.");
        }
        if (!blind && sys >= 0) {
            info.append("\nPodľa systému: ").append(Ui.qty(sys)).append(' ').append(unit);
        }
        if (lastRecount) {
            info.append("\nPrepočítanie rozdielu – spočítajte znova, bez ohľadu na prvý počet.");
        }
        if (counted >= 0) {
            info.append("\nUž zapísané: ").append(Ui.qty(counted)).append(" (prepíše sa)");
        }
        QtyDialog.show(this, code + " – koľko je na regáli?", info.toString(), counted >= 0 ? counted : 0, 0, null,
                q -> {
                    if (extra && q <= 0) {
                        msgWarn("Pri náleze zadajte množstvo väčšie ako 0.");
                        return;
                    }
                    post("inv_count", Api.o("inv_id", invId, "item_id", itemId, "product_id", productId,
                            "location_id", locId, "qty", q, "token", Api.scanToken()), r -> {
                        if (failed(r)) {
                            return;
                        }
                        msgOk(code + ": " + r.optString("message"));
                        refresh();
                    });
                });
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (invId > 0 && locId > 0) {
            refresh();   /* po oprave v zozname spočítaného */
        }
    }

    /** Znova načíta zoznam na aktuálnom regáli. */
    private void refresh() {
        if (locId == 0) {
            return;
        }
        post("inv_scan", Api.o("inv_id", invId, "location_id", locId, "code", loc), r -> {
            if (r.optBoolean("ok") && "location".equals(r.optString("kind"))) {
                items(r.optJSONArray("items"));
            }
        });
    }

    @Override
    protected String expectKind() {
        if (invId == 0) {
            return "any";
        }
        if (prefs.invMode() == 1) {
            return pProd > 0 ? "location" : "product";
        }
        return locId == 0 ? "location" : "product";
    }

    @Override
    protected void lookupScope(JSONObject q) {
        if (invId == 0) {
            return;
        }
        try {
            q.put("ctx", "inv");
            q.put("ctx_id", invId);
            q.put("loc_id", prefs.invMode() == 0 ? locId : 0);
        } catch (Exception ignored) {
        }
    }
}
