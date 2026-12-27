package eu.rgogola.wms.scanner;

import android.content.Context;
import android.graphics.Color;
import android.text.InputType;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.inputmethod.EditorInfo;
import android.widget.Button;
import android.widget.EditText;
import android.widget.HorizontalScrollView;
import android.widget.LinearLayout;

/**
 * Zadanie množstva – panel zdola: karta s údajmi o tovare, veľké číslo,
 * okrúhle −/+ a rýchle voľby (zvyšok, +5, +10), dole Zrušiť / Potvrdiť.
 */
final class QtyDialog {

    interface Ok {
        void qty(double q);
    }

    private QtyDialog() {
    }

    static void show(Context c, String title, String info, double initial, double all, String allLabel, Ok ok) {
        Sheet s = new Sheet(c);
        /* „SKR-10 – koľko je na regáli?" → nadpis + otázka pod ním */
        int k = title.indexOf(" – ");
        if (k > 0) {
            s.title(title.substring(0, k)).sub(capital(title.substring(k + 3)));
        } else {
            s.title(title);
        }
        s.info(info);

        LinearLayout row = new LinearLayout(c);
        row.setOrientation(LinearLayout.HORIZONTAL);
        row.setGravity(Gravity.CENTER_VERTICAL);
        EditText e = new EditText(c);
        Ui.noAutofill(e);
        e.setInputType(InputType.TYPE_CLASS_NUMBER | InputType.TYPE_NUMBER_FLAG_DECIMAL);
        e.setTextSize(TypedValue.COMPLEX_UNIT_SP, 40);
        e.setTypeface(android.graphics.Typeface.DEFAULT_BOLD);
        e.setTextColor(Ui.INK);
        e.setHint("0");
        e.setGravity(Gravity.CENTER);
        e.setBackground(Ui.round(c, Color.WHITE, 18, Ui.INK));
        e.setText(initial > 0 ? Ui.qty(initial) : "");
        e.setSelectAllOnFocus(true);
        e.setImeOptions(EditorInfo.IME_ACTION_DONE);
        Button minus = round(c, "−");
        Button plus = round(c, "+");
        row.addView(minus, new LinearLayout.LayoutParams(Ui.dp(c, 68), Ui.dp(c, 68)));
        LinearLayout.LayoutParams ep = new LinearLayout.LayoutParams(0, Ui.dp(c, 80), 1);
        ep.leftMargin = Ui.dp(c, 10);
        ep.rightMargin = Ui.dp(c, 10);
        row.addView(e, ep);
        row.addView(plus, new LinearLayout.LayoutParams(Ui.dp(c, 68), Ui.dp(c, 68)));
        s.add(row);
        minus.setOnClickListener(v -> step(e, -1));
        plus.setOnClickListener(v -> step(e, 1));

        /* rýchle voľby */
        LinearLayout chips = new LinearLayout(c);
        chips.setOrientation(LinearLayout.HORIZONTAL);
        chips.setPadding(0, Ui.dp(c, 12), 0, Ui.dp(c, 2));
        if (all > 0) {
            chips.addView(chip(c, (allLabel == null ? "Všetko" : allLabel) + " " + Ui.qty(all), true,
                    () -> e.setText(Ui.qty(all))));
        }
        chips.addView(chip(c, "+5", false, () -> step(e, 5)));
        chips.addView(chip(c, "+10", false, () -> step(e, 10)));
        chips.addView(chip(c, "Vymazať", false, () -> e.setText("")));
        HorizontalScrollView hs = new HorizontalScrollView(c);
        hs.setHorizontalScrollBarEnabled(false);
        hs.addView(chips);
        s.add(hs);

        s.secondary("Zrušiť", null);
        s.primary("Potvrdiť", Ui.INK, sh -> {
            double q = Ui.parse(e.getText().toString());
            if (q < 0) {
                e.setError("Zadajte číslo");
                return;
            }
            sh.close();
            ok.qty(q);
        });
        e.setOnEditorActionListener((v, a, ev) -> {
            double q = Ui.parse(e.getText().toString());
            if (q < 0) {
                e.setError("Zadajte číslo");
                return true;
            }
            s.close();
            ok.qty(q);
            return true;
        });
        s.keyboard();
        s.show();
        e.requestFocus();
    }

    private static void step(EditText e, double by) {
        double q = Math.max(0, Ui.parse(e.getText().toString()));
        e.setText(Ui.qty(Math.max(0, q + by)));
        e.setSelection(e.getText().length());
    }

    private static Button round(Context c, String t) {
        Button b = Ui.button(c, t, Ui.BG, Ui.INK);
        b.setTextSize(32);
        b.setPadding(0, 0, 0, 0);
        android.graphics.drawable.GradientDrawable g = new android.graphics.drawable.GradientDrawable();
        g.setShape(android.graphics.drawable.GradientDrawable.OVAL);
        g.setColor(Ui.BG);
        g.setStroke(Ui.dp(c, 1.5f), Ui.LINE);
        b.setBackground(new android.graphics.drawable.RippleDrawable(
                android.content.res.ColorStateList.valueOf(0x33000000), g, null));
        return b;
    }

    private static Button chip(Context c, String t, boolean strong, Runnable r) {
        Button b = Ui.button(c, t, strong ? Ui.MARK : Color.WHITE, strong ? Ui.MARK_INK : Ui.INK);
        b.setTextSize(16);
        b.setAllCaps(false);
        b.setPadding(Ui.dp(c, 16), 0, Ui.dp(c, 16), 0);
        b.setBackground(Ui.press(c, strong ? Ui.MARK : Color.WHITE, 22, strong ? 0 : Ui.LINE));
        b.setOnClickListener(v -> r.run());
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-2, Ui.dp(c, 46));
        lp.rightMargin = Ui.dp(c, 8);
        b.setLayoutParams(lp);
        return b;
    }

    private static String capital(String s) {
        return s.isEmpty() ? s : Character.toUpperCase(s.charAt(0)) + s.substring(1);
    }
}
