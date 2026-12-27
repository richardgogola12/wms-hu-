package eu.rgogola.wms.scanner;

import android.content.Intent;
import android.graphics.Color;
import android.os.Bundle;
import android.view.Gravity;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Zoznam dokladov na vybavenie (Príjem = príjemky a vratky od odberateľov,
 * Výdaj = výdajky a vratky dodávateľom). Naskenovaním čísla dokladu
 * z vytlačenej zostavy sa doklad otvorí rovno.
 */
public class TasksActivity extends BaseActivity {

    private String group;   // PR / VY / PP
    private String type;    // PR, VO, VY, VD
    private LinearLayout list;
    private LinearLayout chips;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        group = getIntent().getStringExtra("type");
        if (!"VY".equals(group) && !"PP".equals(group)) {
            group = "PR";
        }
        type = group;
        setTitles("PR".equals(group) ? "Príjem" : "PP".equals(group) ? "Prevod" : "Výdaj", prefs.warehouseLabel());
        addScanField(body, "Naskenujte číslo dokladu");
        chips = new LinearLayout(this);
        chips.setOrientation(LinearLayout.HORIZONTAL);
        body.addView(chips);
        list = new LinearLayout(this);
        list.setOrientation(LinearLayout.VERTICAL);
        body.addView(list);
        buildChips();
    }

    private void buildChips() {
        chips.removeAllViews();
        if ("PP".equals(group)) {
            return;         // prevod má len prevodky – bez prepínača
        }
        String[][] opts = "PR".equals(group)
                ? new String[][]{{"PR", "Príjemky"}, {"VO", "Vratky od odberateľov"}}
                : new String[][]{{"VY", "Výdajky"}, {"VD", "Vratky dodávateľom"}};
        for (String[] o : opts) {
            boolean on = o[0].equals(type);
            Button c = Ui.button(this, o[1], on ? Ui.INK : Color.WHITE, on ? Color.WHITE : Ui.INK);
            c.setTextSize(16);
            c.setOnClickListener(v -> {
                type = o[0];
                buildChips();
                load();
            });
            LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(0, dp(56), 1);
            lp.setMargins(dp(3), 0, dp(3), dp(10));
            chips.addView(c, lp);
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        load();
    }

    private void load() {
        get("tasks", Api.o("t", type), r -> {
            list.removeAllViews();
            if (failed(r)) {
                return;
            }
            JSONArray ts = r.optJSONArray("tasks");
            if (ts == null || ts.length() == 0) {
                list.addView(empty("Nič nečaká na vybavenie."));
                return;
            }
            for (int i = 0; i < ts.length(); i++) {
                JSONObject t = ts.optJSONObject(i);
                String busy = t.optString("busy", "");
                LinearLayout card = Ui.card(this, Color.WHITE, busy.isEmpty() ? Ui.LINE : Ui.BACK);
                LinearLayout top = new LinearLayout(this);
                top.setOrientation(LinearLayout.HORIZONTAL);
                TextView num = Ui.text(this, t.optString("number"), 22, Ui.INK, true);
                top.addView(num, new LinearLayout.LayoutParams(0, -2, 1));
                TextView pr = Ui.text(this, t.optInt("progress") + " %", 20,
                        t.optInt("progress") >= 100 ? Ui.OK : Ui.INK, true);
                pr.setGravity(Gravity.END);
                top.addView(pr);
                card.addView(top);
                String sub = t.optString("date") + (t.optString("partner").isEmpty() ? "" : " · " + t.optString("partner"))
                        + " · " + t.optInt("items") + " pol.";
                card.addView(Ui.text(this, sub, 16, Ui.MUTED, false));
                if (!busy.isEmpty()) {
                    card.addView(Ui.text(this, "Vybavuje " + busy, 16, Ui.BACK, true));
                }
                int id = t.optInt("id");
                card.setOnClickListener(v -> openTask(id));
                list.addView(card);
            }
        });
    }

    private void openTask(int id) {
        startActivity(new Intent(this, TaskActivity.class).putExtra("id", id));
    }

    @Override
    protected void onScan(String code) {
        /* číslo dokladu – nájde sa v zozname */
        get("tasks", Api.o("t", type), r -> {
            JSONArray ts = r.optJSONArray("tasks");
            if (ts != null) {
                for (int i = 0; i < ts.length(); i++) {
                    JSONObject t = ts.optJSONObject(i);
                    if (code.equalsIgnoreCase(t.optString("number"))) {
                        beep("ok");
                        openTask(t.optInt("id"));
                        return;
                    }
                }
            }
            msgErr("Doklad " + code + " medzi otvorenými nie je.");
        });
    }
}
