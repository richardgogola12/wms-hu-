package eu.rgogola.wms.scanner;

import android.app.AlertDialog;
import android.graphics.Color;
import android.os.Bundle;
import android.text.Editable;
import android.text.TextWatcher;
import android.view.Gravity;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Oprava inventúry: zoznam všetkého, čo je už spočítané (najnovšie
 * hore). Ťuknutím sa množstvo prepíše, tlačidlom sa spočítanie zruší
 * (napr. omylom naskenovaný tovar). Dá sa hľadať a obmedziť na seba.
 */
public class InvCountedActivity extends BaseActivity {

    private int invId;
    private boolean mine = true;
    private EditText search;
    private LinearLayout out;
    private Button mineBtn;
    private final android.os.Handler h = new android.os.Handler(android.os.Looper.getMainLooper());
    private Runnable pending;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        invId = getIntent().getIntExtra("inv_id", 0);
        setTitles("Spočítané – oprava", getIntent().getStringExtra("name"));
        search = Ui.field(this, "Hľadať kód, názov alebo regál", false);
        search.setShowSoftInputOnFocus(true);
        body.addView(search, new LinearLayout.LayoutParams(-1, dp(64)));
        search.addTextChangedListener(new TextWatcher() {
            @Override
            public void beforeTextChanged(CharSequence s, int a, int b2, int c) {
            }

            @Override
            public void onTextChanged(CharSequence s, int a, int b2, int c) {
            }

            @Override
            public void afterTextChanged(Editable e) {
                if (pending != null) {
                    h.removeCallbacks(pending);
                }
                pending = InvCountedActivity.this::load;
                h.postDelayed(pending, 350);
            }
        });
        mineBtn = Ui.secondary(this, "");
        mineBtn.setOnClickListener(v -> {
            mine = !mine;
            load();
        });
        body.addView(mineBtn);
        out = new LinearLayout(this);
        out.setOrientation(LinearLayout.VERTICAL);
        LinearLayout.LayoutParams op = new LinearLayout.LayoutParams(-1, -2);
        op.topMargin = dp(10);
        body.addView(out, op);
    }

    @Override
    protected void onResume() {
        super.onResume();
        load();
    }

    /** Naskenovaný kód = hľadanie. */
    @Override
    protected void onScan(String code) {
        search.setText(code);
    }

    private void load() {
        mineBtn.setText(mine ? "Zobrazené: len moje  ·  ukázať všetky" : "Zobrazené: všetky  ·  ukázať len moje");
        get("inv_counted", Api.o("inv_id", invId, "q", search.getText().toString().trim(), "mine", mine ? 1 : 0), r -> {
            out.removeAllViews();
            if (failed(r)) {
                return;
            }
            JSONArray rows = r.optJSONArray("rows");
            if (rows == null || rows.length() == 0) {
                out.addView(empty("Nič spočítané" + (mine ? " vami" : "") + "."));
                return;
            }
            out.addView(section(rows.length() + " záznamov · ťuknutím opravíte"));
            for (int i = 0; i < rows.length(); i++) {
                JSONObject x = rows.optJSONObject(i);
                LinearLayout card = Ui.card(this, Color.WHITE, Ui.LINE);
                LinearLayout row = new LinearLayout(this);
                row.setOrientation(LinearLayout.HORIZONTAL);
                LinearLayout left = new LinearLayout(this);
                left.setOrientation(LinearLayout.VERTICAL);
                left.addView(Ui.text(this, x.optString("code") + " · regál " + x.optString("loc"), 18, Ui.INK, true));
                left.addView(Ui.text(this, x.optString("name"), 15, Ui.MUTED, false));
                left.addView(Ui.text(this, x.optString("who") + " · " + x.optString("at"), 13, Ui.MUTED, false));
                row.addView(left, new LinearLayout.LayoutParams(0, -2, 1));
                String q = Ui.qty(x.optDouble("counted_qty"));
                if (!x.isNull("system_qty")) {
                    q = q + " / " + Ui.qty(x.optDouble("system_qty"));
                }
                TextView qt = Ui.text(this, q + " " + x.optString("unit"), 20, Ui.OK, true);
                qt.setGravity(Gravity.END);
                row.addView(qt);
                card.addView(row);
                card.setOnClickListener(v -> edit(x));
                out.addView(card);
            }
        });
    }

    private void edit(JSONObject x) {
        String u = x.optString("unit");
        String info = "Regál: " + x.optString("loc")
                + (x.isNull("system_qty") ? "" : "\nPodľa systému: " + Ui.qty(x.optDouble("system_qty")) + " " + u)
                + "\nZapísané: " + Ui.qty(x.optDouble("counted_qty")) + " " + u
                + (x.optString("who").isEmpty() ? "" : "\nPočítal: " + x.optString("who"));
        new Sheet(this)
                .title(x.optString("code"))
                .sub(x.optString("name"))
                .info(info)
                .action("✎", "Opraviť množstvo", "prepíše zapísaný počet", Ui.INK, () ->
                        QtyDialog.show(this, x.optString("code") + " – správne množstvo", x.optString("name") + "\n" + info,
                                x.optDouble("counted_qty"), 0, null, q ->
                                        post("inv_count", Api.o("inv_id", invId, "item_id", x.optInt("item_id"),
                                                "qty", q, "token", Api.scanToken()), r -> {
                                            if (!failed(r)) {
                                                msgOk(x.optString("code") + " opravené na " + Ui.qty(q));
                                                load();
                                            }
                                        })))
                .action("↺", "Zrušiť spočítanie", "položka bude znova nespočítaná", Ui.BAD, () ->
                        confirm("Zrušiť spočítanie " + x.optString("code") + " na regáli " + x.optString("loc")
                                + "? Položka bude znova nespočítaná.", "Zrušiť spočítanie", () ->
                                post("inv_uncount", Api.o("inv_id", invId, "item_id", x.optInt("item_id")), r -> {
                                    if (!failed(r)) {
                                        msgOk(r.optString("message"));
                                        load();
                                    }
                                })))
                .secondary("Zavrieť", null)
                .show();
    }
}
