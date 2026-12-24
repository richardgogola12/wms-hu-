package eu.rgogola.wms.scanner;

import android.content.Intent;
import android.os.Bundle;
import android.widget.Button;
import android.widget.LinearLayout;

import org.json.JSONArray;
import org.json.JSONObject;

/** Výber firmy a skladu, na ktorom skener pracuje. */
public class WarehouseActivity extends BaseActivity {

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setTitles("Zmena skladu", prefs.warehouseLabel());
        Button set = Ui.secondary(this, "Nastavenia aplikácie");
        set.setOnClickListener(v -> startActivity(new Intent(this, SettingsActivity.class)));
        bottom.addView(set);
    }

    @Override
    protected void onResume() {
        super.onResume();
        load();
    }

    private void load() {
        get("me", null, r -> {
            body.removeAllViews();
            if (failed(r)) {
                return;
            }
            JSONArray cs = r.optJSONArray("companies");
            if (cs != null && cs.length() > 1) {
                body.addView(section("Spoločnosť"));
                for (int i = 0; i < cs.length(); i++) {
                    JSONObject c = cs.optJSONObject(i);
                    boolean on = c.optInt("id") == r.optInt("company_id");
                    LinearLayout card = Ui.card(this, on ? Ui.MARK : android.graphics.Color.WHITE, Ui.LINE);
                    card.addView(Ui.text(this, c.optString("name"), 20, Ui.INK, true));
                    card.setOnClickListener(v -> {
                        prefs.companyId(c.optInt("id"));
                        prefs.warehouseId(0);
                        load();
                    });
                    body.addView(card);
                }
            }
            body.addView(section("Sklad"));
            JSONArray ws = r.optJSONArray("warehouses");
            if (ws == null || ws.length() == 0) {
                body.addView(empty("Nemáte pridelený žiadny sklad."));
                return;
            }
            for (int i = 0; i < ws.length(); i++) {
                JSONObject w = ws.optJSONObject(i);
                boolean on = w.optInt("id") == r.optInt("warehouse_id");
                LinearLayout card = Ui.card(this, on ? Ui.MARK : android.graphics.Color.WHITE, Ui.LINE);
                card.setMinimumHeight(dp(76));
                card.addView(Ui.text(this, w.optString("code"), 22, Ui.INK, true));
                card.addView(Ui.text(this, w.optString("name"), 16, Ui.MUTED, false));
                card.setOnClickListener(v -> {
                    prefs.warehouseId(w.optInt("id"));
                    prefs.warehouseLabel(w.optString("code") + " " + w.optString("name"));
                    get("me", null, r2 -> {
                        String dev = r2.optString("device_error", "");
                        if (!dev.isEmpty()) {
                            msgErr(dev);
                            return;
                        }
                        msgOk("Sklad " + w.optString("code"));
                        finish();
                    });
                });
                body.addView(card);
            }
        });
    }
}
