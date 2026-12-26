package eu.rgogola.wms.scanner;

import android.graphics.Color;
import android.os.Handler;
import android.os.Looper;
import android.widget.Button;
import android.widget.EditText;
import android.widget.HorizontalScrollView;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.text.Editable;
import android.text.TextWatcher;
import android.widget.TextView;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Neznámy kód: s právom scan.product_new / scan.location_new sa dá
 * priamo zo skenera založiť skladová karta alebo regál. Po založení sa
 * kód načíta znova, takže skenovanie pokračuje bez prerušenia.
 */
final class CreateDialog {

    private CreateDialog() {
    }

    static void offer(BaseActivity a, JSONObject r) {
        String code = r.optString("scanned");
        Sheet s = new Sheet(a).title("Kód " + code + " nepoznám").sub("Čo je to za kód?");
        if (r.optBoolean("new_location")) {
            s.action("▦", "Založiť regál", "nová lokácia na tomto sklade", Ui.INK, () -> location(a, code));
        }
        if (r.optBoolean("new_product")) {
            s.action("＋", "Založiť skladovú kartu", "nový tovar – kód, názov, jednotka", Ui.INK, () -> product(a, r));
        }
        s.secondary("Zrušiť", null).show();
    }

    private static EditText field(BaseActivity a, LinearLayout box, String label, String value, String hint) {
        box.addView(Ui.text(a, label, 15, Ui.MUTED, true));
        EditText e = Ui.field(a, hint, false);
        e.setText(value);
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.topMargin = Ui.dp(a, 4);
        lp.bottomMargin = Ui.dp(a, 12);
        box.addView(e, lp);
        return e;
    }

    private static void rescan(BaseActivity a, String code) {
        new Handler(Looper.getMainLooper()).postDelayed(() -> {
            if (!a.isFinishing()) {
                a.onScan(code);
            }
        }, 150);
    }

    static void product(BaseActivity a, JSONObject r) {
        String scanned = r.optString("scanned");
        LinearLayout box = new LinearLayout(a);
        box.setOrientation(LinearLayout.VERTICAL);
        EditText code = field(a, box, "Kód tovaru", scanned, "Kód");
        EditText name = field(a, box, "Názov", "", "napr. Kliešte kombinované 180 mm");
        box.addView(Ui.text(a, "Merná jednotka", 15, Ui.MUTED, true));

        JSONArray units = r.optJSONArray("units");
        int n = units == null ? 0 : units.length();
        final int[] unit = {n > 0 ? units.optJSONObject(0).optInt("id") : 0};
        LinearLayout chips = new LinearLayout(a);
        chips.setOrientation(LinearLayout.HORIZONTAL);
        chips.setPadding(0, Ui.dp(a, 8), 0, Ui.dp(a, 8));
        Button[] bs = new Button[n];
        Runnable paint = () -> {
            for (int i = 0; i < n; i++) {
                boolean on = units.optJSONObject(i).optInt("id") == unit[0];
                bs[i].setBackground(Ui.press(a, on ? Ui.MARK : Color.WHITE, 23, on ? Ui.MARK : Ui.LINE));
                bs[i].setTextColor(on ? Ui.MARK_INK : Ui.INK);
            }
        };
        for (int i = 0; i < n; i++) {
            JSONObject u = units.optJSONObject(i);
            Button b = Ui.button(a, u.optString("code"), Color.WHITE, Ui.INK);
            b.setTextSize(17);
            b.setAllCaps(false);
            b.setPadding(Ui.dp(a, 16), 0, Ui.dp(a, 16), 0);
            b.setOnClickListener(v -> {
                unit[0] = u.optInt("id");
                paint.run();
            });
            LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-2, Ui.dp(a, 46));
            lp.rightMargin = Ui.dp(a, 8);
            chips.addView(b, lp);
            bs[i] = b;
        }
        paint.run();
        HorizontalScrollView hs = new HorizontalScrollView(a);
        hs.setHorizontalScrollBarEnabled(false);
        hs.addView(chips);
        box.addView(hs);

        final int[] cat = {0};
        JSONArray cats = r.optJSONArray("categories");
        if (cats != null && cats.length() > 0) {
            box.addView(Ui.text(a, "Kategória", 15, Ui.MUTED, true));
            Button cb = Ui.button(a, "Bez kategórie ›", Color.WHITE, Ui.INK);
            cb.setAllCaps(false);
            cb.setTextSize(19);
            cb.setGravity(android.view.Gravity.CENTER_VERTICAL | android.view.Gravity.START);
            cb.setPadding(Ui.dp(a, 14), 0, Ui.dp(a, 14), 0);
            cb.setBackground(Ui.press(a, Color.WHITE, 14, Ui.INK));
            cb.setOnClickListener(v -> pickCategory(a, cats, cat[0], (id, nm) -> {
                cat[0] = id;
                cb.setText(nm + " ›");
            }));
            LinearLayout.LayoutParams cl = new LinearLayout.LayoutParams(-1, Ui.dp(a, 62));
            cl.topMargin = Ui.dp(a, 4);
            cl.bottomMargin = Ui.dp(a, 8);
            box.addView(cb, cl);
        }

        TextView info = Ui.text(a, "Naskenovaný kód " + scanned + " sa uloží na kartu, aby sa dal znova načítať. "
                + "Cenu, DPH a ďalšie údaje doplní kancelária.", 15, Ui.MUTED, false);
        info.setPadding(0, Ui.dp(a, 8), 0, 0);
        box.addView(info);

        Sheet d = new Sheet(a).title("Nová skladová karta");
        d.add(box);
        d.secondary("Zrušiť", null);
        d.primary("Založiť kartu", Ui.INK, sh -> {
            String c = code.getText().toString().trim();
            String nm = name.getText().toString().trim();
            if (c.isEmpty()) {
                code.requestFocus();
                return;
            }
            if (nm.isEmpty()) {
                name.requestFocus();
                return;
            }
            a.post("new_product", Api.o("code", c, "name", nm, "unit_id", unit[0], "category_id", cat[0], "scanned", scanned), x -> {
                if (a.failed(x)) {
                    return;
                }
                sh.close();
                a.msgOk(x.optString("message"));
                rescan(a, scanned);
            });
        });
        d.show();
        d.keyboard();
        name.requestFocus();
    }

    interface Picked {
        void done(int id, String name);
    }

    /** Výber kategórie – zoznam s hľadaním (pri dlhom zozname). */
    private static void pickCategory(BaseActivity a, JSONArray cats, int current, Picked cb) {
        LinearLayout box = new LinearLayout(a);
        box.setOrientation(LinearLayout.VERTICAL);
        EditText q = Ui.field(a, "Hľadať kategóriu…", false);
        if (cats.length() > 8) {
            box.addView(q, new LinearLayout.LayoutParams(-1, Ui.dp(a, 58)));
        }
        LinearLayout list = new LinearLayout(a);
        list.setOrientation(LinearLayout.VERTICAL);
        ScrollView sv = new ScrollView(a);
        sv.addView(list);
        LinearLayout.LayoutParams sp = new LinearLayout.LayoutParams(-1, Ui.dp(a, 360));
        sp.topMargin = Ui.dp(a, 8);
        box.addView(sv, sp);
        Sheet d = new Sheet(a).title("Kategória");
        d.add(box);
        d.secondary("Zrušiť", null);
        Runnable paint = () -> {
            String t = q.getText().toString().trim().toLowerCase();
            list.removeAllViews();
            if (t.isEmpty()) {
                list.addView(row(a, "Bez kategórie", current == 0, () -> {
                    d.close();
                    cb.done(0, "Bez kategórie");
                }));
            }
            for (int i = 0; i < cats.length(); i++) {
                JSONObject c = cats.optJSONObject(i);
                String nm = c.optString("name");
                if (!t.isEmpty() && !nm.toLowerCase().contains(t)) {
                    continue;
                }
                int id = c.optInt("id");
                list.addView(row(a, nm, id == current, () -> {
                    d.close();
                    cb.done(id, nm);
                }));
            }
        };
        q.addTextChangedListener(new TextWatcher() {
            @Override
            public void beforeTextChanged(CharSequence s, int st, int c, int af) {
            }

            @Override
            public void onTextChanged(CharSequence s, int st, int b, int c) {
            }

            @Override
            public void afterTextChanged(Editable e) {
                paint.run();
            }
        });
        paint.run();
        d.show();
    }

    private static TextView row(BaseActivity a, String text, boolean on, Runnable r) {
        TextView t = Ui.text(a, text, 18, Ui.INK, on);
        t.setPadding(Ui.dp(a, 14), Ui.dp(a, 14), Ui.dp(a, 14), Ui.dp(a, 14));
        t.setBackground(Ui.press(a, on ? Color.parseColor("#EEF3F8") : Color.WHITE, 12, on ? Ui.INK : Ui.LINE));
        t.setOnClickListener(v -> r.run());
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.bottomMargin = Ui.dp(a, 6);
        t.setLayoutParams(lp);
        return t;
    }

    static void location(BaseActivity a, String code0) {
        LinearLayout box = new LinearLayout(a);
        box.setOrientation(LinearLayout.VERTICAL);
        EditText code = field(a, box, "Kód regálu", code0, "Kód");
        EditText name = field(a, box, "Názov (nepovinné)", "", "napr. Regál A, 1. polica");
        Sheet d = new Sheet(a).title("Nový regál").sub("Na sklade, ktorý máte vybraný.");
        d.add(box);
        d.secondary("Zrušiť", null);
        d.primary("Založiť regál", Ui.INK, sh -> {
            String c = code.getText().toString().trim();
            if (c.isEmpty()) {
                code.requestFocus();
                return;
            }
            a.post("new_location", Api.o("code", c, "name", name.getText().toString().trim()), x -> {
                if (a.failed(x)) {
                    return;
                }
                sh.close();
                a.msgOk(x.optString("message"));
                rescan(a, c);
            });
        });
        d.show();
        d.keyboard();
        name.requestFocus();
    }
}
