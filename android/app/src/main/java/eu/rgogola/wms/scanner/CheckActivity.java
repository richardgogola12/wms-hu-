package eu.rgogola.wms.scanner;

import android.graphics.Color;
import android.os.Bundle;
import android.view.Gravity;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/** Kontrola: naskenujte regál (čo na ňom je) alebo tovar (kde všade je). */
public class CheckActivity extends BaseActivity {

    private LinearLayout out;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setTitles("Kontrola", prefs.warehouseLabel());
        addScanField(body, "Naskenujte regál alebo tovar");
        out = new LinearLayout(this);
        out.setOrientation(LinearLayout.VERTICAL);
        body.addView(out);
        out.addView(empty("Naskenujte regál – ukáže sa, čo na ňom leží.\nNaskenujte tovar – ukáže sa, kde všade je."));
    }

    @Override
    protected void onScan(String code) {
        get("check", Api.o("code", code), r -> {
            out.removeAllViews();
            if (failed(r)) {
                return;
            }
            beep("ok");
            msgClear();
            out.addView(Ui.text(this, r.optString("title"), 22, Ui.INK, true));
            if (!r.optString("total").isEmpty()) {
                out.addView(Ui.text(this, "Spolu " + r.optString("total"), 17, Ui.MUTED, true));
            }
            JSONArray rows = r.optJSONArray("rows");
            if (rows == null || rows.length() == 0) {
                out.addView(empty("Nič tu nie je."));
                return;
            }
            out.addView(section(rows.length() + (rows.length() == 1 ? " záznam" : " záznamov")));
            for (int i = 0; i < rows.length(); i++) {
                JSONObject x = rows.optJSONObject(i);
                LinearLayout card = Ui.card(this, Color.WHITE, Ui.LINE);
                LinearLayout row = new LinearLayout(this);
                row.setOrientation(LinearLayout.HORIZONTAL);
                LinearLayout left = new LinearLayout(this);
                left.setOrientation(LinearLayout.VERTICAL);
                left.addView(Ui.text(this, x.optString("title"), 19, Ui.INK, true));
                if (!x.optString("sub").trim().isEmpty()) {
                    left.addView(Ui.text(this, x.optString("sub").trim(), 15, Ui.MUTED, false));
                }
                row.addView(left, new LinearLayout.LayoutParams(0, -2, 1));
                TextView q = Ui.text(this, x.optString("qty"), 21, Ui.INK, true);
                q.setGravity(Gravity.END);
                row.addView(q);
                card.addView(row);
                out.addView(card);
            }
        });
    }

    @Override
    protected void lookupScope(JSONObject q) {
        try {
            q.put("ctx", "stock");
        } catch (Exception ignored) {
        }
    }
}
