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
 * Zmena umiestnenia v troch krokoch:
 *  1. naskenujte tovar alebo regál, odkiaľ sa berie,
 *  2. ťuknite na zásobu a zadajte množstvo,
 *  3. naskenujte cieľový regál.
 */
public class MoveActivity extends BaseActivity {

    private LinearLayout out;
    private TextView step;
    private int si;          // vybraná zásoba
    private double qty;
    private String what = "";
    private String lastQuery = "";

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setTitles("Zmena umiestnenia", prefs.warehouseLabel());
        step = Ui.text(this, "", 19, Color.WHITE, true);
        step.setPadding(dp(14), dp(12), dp(14), dp(12));
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.bottomMargin = dp(10);
        body.addView(step, lp);
        addScanField(body, "Naskenujte kód");
        out = new LinearLayout(this);
        out.setOrientation(LinearLayout.VERTICAL);
        body.addView(out);
        Button reset = Ui.secondary(this, "Začať odznova");
        reset.setOnClickListener(v -> reset());
        bottom.addView(reset);
        reset();
    }

    private void reset() {
        si = 0;
        qty = 0;
        what = "";
        out.removeAllViews();
        paint();
    }

    private void paint() {
        if (si == 0) {
            step.setText("1 · Naskenujte tovar alebo regál, odkiaľ beriete");
            step.setBackground(Ui.round(this, Ui.INK, 12, 0));
        } else {
            step.setText("2 · Naskenujte CIEĽOVÝ regál pre " + Ui.qty(qty) + " × " + what);
            step.setBackground(Ui.round(this, Ui.BACK, 12, 0));
        }
    }

    @Override
    protected void onScan(String code) {
        if (si > 0) {
            post("move", Api.o("si", si, "to", code, "qty", qty), r -> {
                if (failed(r)) {
                    return;
                }
                msgOk(r.optString("message"));
                String q = lastQuery;
                reset();
                if (!q.isEmpty()) {
                    find(q, false);
                }
            });
            return;
        }
        find(code, true);
    }

    private void find(String code, boolean sound) {
        get("move_find", Api.o("code", code), r -> {
            out.removeAllViews();
            if (failed(r)) {
                return;
            }
            lastQuery = code;
            if (sound) {
                beep("ok");
            }
            out.addView(Ui.text(this, r.optString("title"), 21, Ui.INK, true));
            out.addView(section("Ťuknite na zásobu, ktorú presúvate"));
            JSONArray rows = r.optJSONArray("rows");
            for (int i = 0; rows != null && i < rows.length(); i++) {
                JSONObject x = rows.optJSONObject(i);
                LinearLayout card = Ui.card(this, Color.WHITE, Ui.LINE);
                LinearLayout row = new LinearLayout(this);
                row.setOrientation(LinearLayout.HORIZONTAL);
                LinearLayout left = new LinearLayout(this);
                left.setOrientation(LinearLayout.VERTICAL);
                left.addView(Ui.text(this, "Regál " + x.optString("loc"), 19, Ui.INK, true));
                left.addView(Ui.text(this, x.optString("code") + " – " + x.optString("name")
                        + (x.optString("batch").isEmpty() ? "" : " · šarža " + x.optString("batch")), 15, Ui.MUTED, false));
                row.addView(left, new LinearLayout.LayoutParams(0, -2, 1));
                TextView q = Ui.text(this, Ui.qty(x.optDouble("qty")) + " " + x.optString("unit"), 20, Ui.INK, true);
                q.setGravity(Gravity.END);
                row.addView(q);
                card.addView(row);
                double free = x.optDouble("free");
                double bl = x.optDouble("blocked", 0), rs = x.optDouble("reserved", 0);
                if (free < x.optDouble("qty") - 0.0005) {
                    card.addView(Ui.text(this, "voľné " + Ui.qty(free)
                            + (bl > 0 ? " · blokované " + Ui.qty(bl) : "")
                            + (rs > 0 ? " · odložené " + Ui.qty(rs) : ""), 14, bl > 0 ? Ui.BAD : Ui.BACK, true));
                }
                card.setOnClickListener(v -> QtyDialog.show(this, x.optString("code") + " – koľko presúvate?",
                        x.optString("name") + "\nZ regálu: " + x.optString("loc") + "\nNa regáli: " + Ui.qty(x.optDouble("qty"))
                                + " " + x.optString("unit") + "\nVoľné: " + Ui.qty(free) + " " + x.optString("unit")
                                + (bl > 0 ? "\nBlokované: " + Ui.qty(bl) + " – presunúť sa nedá" : ""),
                        free, free, "Všetko voľné", q2 -> {
                            if (q2 <= 0) {
                                msgWarn("Zadajte množstvo väčšie ako 0.");
                                return;
                            }
                            si = x.optInt("si");
                            qty = q2;
                            what = x.optString("code");
                            paint();
                            focusScan();
                            msgInfo("Teraz naskenujte cieľový regál.");
                        }));
                out.addView(card);
            }
        });
    }

    @Override
    protected String expectKind() {
        return what.isEmpty() ? "any" : "location";
    }

    @Override
    protected void lookupScope(JSONObject q) {
        try {
            q.put("ctx", "stock");
        } catch (Exception ignored) {
        }
    }
}
