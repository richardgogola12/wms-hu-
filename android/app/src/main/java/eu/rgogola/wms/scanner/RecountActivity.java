package eu.rgogola.wms.scanner;

import android.graphics.Color;
import android.os.Bundle;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Prepočítanie rozdielov: položky inventúry, ktoré vedúci poslal na druhý
 * počet. Prvý počet sa neukazuje, aby druhý nebol ovplyvnený. Ak to vedúci
 * nastavil, prepočíta ich iný človek, než ktorý počítal prvýkrát.
 */
public class RecountActivity extends BaseActivity {

    private int invId;
    private int locId;
    private String loc = "";
    private TextView bar;
    private LinearLayout out;
    private JSONArray rows = new JSONArray();

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        invId = getIntent().getIntExtra("inv_id", 0);
        setTitles("Prepočítanie rozdielov", getIntent().getStringExtra("name"));
        bar = Ui.text(this, "", 19, Color.WHITE, true);
        bar.setPadding(dp(14), dp(12), dp(14), dp(12));
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.bottomMargin = dp(10);
        body.addView(bar, lp);
        addScanField(body, "Naskenujte regál alebo tovar");
        out = new LinearLayout(this);
        out.setOrientation(LinearLayout.VERTICAL);
        body.addView(out);
        Button all = Ui.secondary(this, "Všetky regály");
        all.setOnClickListener(v -> {
            locId = 0;
            loc = "";
            load();
        });
        bottom.addView(all);
    }

    @Override
    protected void onResume() {
        super.onResume();
        load();
    }

    private void load() {
        if (locId > 0) {
            bar.setText("Regál " + loc + " · naskenujte tovar alebo ťuknite naň");
            bar.setBackground(Ui.round(this, Ui.MARK, 12, 0));
            bar.setTextColor(Ui.MARK_INK);
        } else {
            bar.setText("Naskenujte regál alebo ťuknite na položku");
            bar.setBackground(Ui.round(this, Ui.BACK, 12, 0));
            bar.setTextColor(Color.WHITE);
        }
        get("inv_recount", Api.o("inv_id", invId, "location_id", locId), r -> {
            out.removeAllViews();
            if (failed(r)) {
                return;
            }
            rows = r.optJSONArray("rows");
            if (rows == null) {
                rows = new JSONArray();
            }
            if (rows.length() == 0) {
                out.addView(empty(locId > 0 ? "Na regáli " + loc + " nič nečaká na prepočítanie."
                        : "Všetko je prepočítané (" + r.optInt("done") + " položiek). Vedúci môže inventúru uzavrieť."));
                return;
            }
            out.addView(section(rows.length() + " čaká · " + r.optInt("done") + " prepočítaných"
                    + (r.optBoolean("other") ? " · prepočítava iný človek než prvý počet" : "")));
            String last = null;
            for (int i = 0; i < rows.length(); i++) {
                JSONObject x = rows.optJSONObject(i);
                if (locId == 0 && !x.optString("loc").equals(last)) {
                    last = x.optString("loc");
                    out.addView(section("Regál " + (last.isEmpty() ? "—" : last)));
                }
                boolean blocked = x.optBoolean("blocked");
                LinearLayout card = Ui.card(this, blocked ? Color.WHITE : Ui.WARN_BG, Ui.LINE);
                if (blocked) {
                    card.setAlpha(0.55f);
                }
                LinearLayout row = new LinearLayout(this);
                row.setOrientation(LinearLayout.HORIZONTAL);
                LinearLayout left = new LinearLayout(this);
                left.setOrientation(LinearLayout.VERTICAL);
                left.addView(Ui.text(this, x.optString("code"), 19, Ui.INK, true));
                left.addView(Ui.text(this, x.optString("name"), 15, Ui.MUTED, false));
                if (blocked) {
                    left.addView(Ui.text(this, "Počítali ste vy – prepočíta iný skladník", 14, Ui.BACK, true));
                }
                row.addView(left, new LinearLayout.LayoutParams(0, -2, 1));
                row.addView(Ui.text(this, "prepočítať", 18, Ui.BACK, true));
                card.addView(row);
                card.setOnClickListener(v -> ask(x));
                out.addView(card);
            }
        });
    }

    private void ask(JSONObject x) {
        if (x.optBoolean("blocked")) {
            msgWarn("Tento rozdiel ste počítali vy – prepočítať ho musí iný skladník.");
            return;
        }
        String info = x.optString("name") + "\nRegál: " + (x.optString("loc").isEmpty() ? "—" : x.optString("loc"))
                + "\nPrepočítanie rozdielu – spočítajte znova, bez ohľadu na prvý počet.";
        QtyDialog.show(this, x.optString("code") + " – koľko je na regáli?", info, 0, 0, null, q ->
                post("inv_count", Api.o("inv_id", invId, "item_id", x.optInt("item_id"), "qty", q,
                        "token", Api.scanToken()), r -> {
                    if (failed(r)) {
                        return;
                    }
                    msgOk(x.optString("code") + " prepočítané: " + Ui.qty(q) + " " + x.optString("unit"));
                    load();
                }));
    }

    @Override
    protected void onScan(String code) {
        post("inv_scan", Api.o("inv_id", invId, "location_id", locId, "code", code), r -> {
            if (failed(r)) {
                return;
            }
            if ("location".equals(r.optString("kind"))) {
                beep("ok");
                locId = r.optInt("location_id");
                loc = r.optString("loc");
                msgClear();
                load();
                return;
            }
            for (int i = 0; i < rows.length(); i++) {
                JSONObject x = rows.optJSONObject(i);
                if (x.optInt("item_id") == r.optInt("item_id")) {
                    beep("ok");
                    ask(x);
                    return;
                }
            }
            msgWarn(r.optString("code") + " na tomto regáli nečaká na prepočítanie.");
        });
    }

    @Override
    protected String expectKind() {
        return locId > 0 ? "product" : "location";
    }

    @Override
    protected void lookupScope(JSONObject q) {
        try {
            q.put("ctx", "inv");
            q.put("ctx_id", invId);
            q.put("loc_id", locId);
        } catch (Exception ignored) {
        }
    }
}
