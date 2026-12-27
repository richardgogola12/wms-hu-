package eu.rgogola.wms.scanner;

import android.app.Dialog;
import android.content.Context;
import android.graphics.Color;
import android.graphics.drawable.ColorDrawable;
import android.graphics.drawable.GradientDrawable;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.Window;
import android.view.WindowManager;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

/**
 * Okno skenera – panel, ktorý sa vysunie zdola (pri palci).
 *
 * Hlavička s názvom a podnadpisom, obsah (karta s údajmi, zadanie,
 * ponuka akcií) a dole veľké tlačidlá na celú šírku. Nahrádza bežné
 * systémové okná s malými tlačidlami písanými veľkými písmenami.
 */
final class Sheet {

    interface Click {
        void run(Sheet s);
    }

    private final Context c;
    private final Dialog d;
    private final LinearLayout body;
    private final LinearLayout foot;
    private final TextView title;
    private final TextView sub;

    Sheet(Context c) {
        this.c = c;
        d = new Dialog(c);
        d.requestWindowFeature(Window.FEATURE_NO_TITLE);
        Ui.noAutofill(d.getWindow());

        LinearLayout root = new LinearLayout(c);
        root.setOrientation(LinearLayout.VERTICAL);
        GradientDrawable bg = new GradientDrawable();
        bg.setColor(Color.WHITE);
        float r = dp(24);
        bg.setCornerRadii(new float[]{r, r, r, r, 0, 0, 0, 0});
        root.setBackground(bg);
        root.setPadding(dp(18), dp(8), dp(18), dp(14));

        View handle = new View(c);
        handle.setBackground(Ui.round(c, Ui.LINE, 3, 0));
        LinearLayout.LayoutParams hp = new LinearLayout.LayoutParams(dp(44), dp(5));
        hp.gravity = Gravity.CENTER_HORIZONTAL;
        hp.bottomMargin = dp(12);
        root.addView(handle, hp);

        title = Ui.text(c, "", 22, Ui.INK, true);
        sub = Ui.text(c, "", 16, Ui.MUTED, false);
        sub.setPadding(0, dp(2), 0, 0);
        root.addView(title);
        root.addView(sub);
        title.setVisibility(View.GONE);
        sub.setVisibility(View.GONE);

        ScrollView sv = new ScrollView(c);
        sv.setFillViewport(false);
        body = new LinearLayout(c);
        body.setOrientation(LinearLayout.VERTICAL);
        body.setPadding(0, dp(12), 0, dp(4));
        sv.addView(body);
        root.addView(sv, new LinearLayout.LayoutParams(-1, ViewGroup.LayoutParams.WRAP_CONTENT, 1));

        foot = new LinearLayout(c);
        foot.setOrientation(LinearLayout.HORIZONTAL);
        foot.setPadding(0, dp(10), 0, 0);
        root.addView(foot);

        d.setContentView(root);
        Window w = d.getWindow();
        if (w != null) {
            w.setBackgroundDrawable(new ColorDrawable(Color.TRANSPARENT));
            w.setGravity(Gravity.BOTTOM);
            w.setLayout(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
            w.setWindowAnimations(android.R.style.Animation_InputMethod);
            w.setDimAmount(0.45f);
            w.addFlags(WindowManager.LayoutParams.FLAG_DIM_BEHIND);
            w.setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE);
        }
    }

    private int dp(float v) {
        return Ui.dp(c, v);
    }

    Dialog dialog() {
        return d;
    }

    Sheet title(String t) {
        title.setText(t);
        title.setVisibility(t == null || t.isEmpty() ? View.GONE : View.VISIBLE);
        return this;
    }

    Sheet sub(String s) {
        sub.setText(s);
        sub.setVisibility(s == null || s.isEmpty() ? View.GONE : View.VISIBLE);
        return this;
    }

    Sheet cancelable(boolean b) {
        d.setCancelable(b);
        d.setCanceledOnTouchOutside(b);
        return this;
    }

    Sheet add(View v) {
        body.addView(v);
        return this;
    }

    Sheet text(String s) {
        TextView t = Ui.text(c, s, 18, Ui.INK, false);
        t.setLineSpacing(0, 1.15f);
        t.setPadding(0, 0, 0, dp(6));
        body.addView(t);
        return this;
    }

    /**
     * Karta s údajmi. Riadok „Názov: hodnota" sa ukáže ako dvojica
     * (názov vľavo, hodnota tučne vpravo), ostatné riadky ako text.
     */
    Sheet info(String lines) {
        if (lines == null || lines.trim().isEmpty()) {
            return this;
        }
        body.addView(infoCard(c, lines));
        return this;
    }

    static LinearLayout infoCard(Context c, String lines) {
        LinearLayout card = new LinearLayout(c);
        card.setOrientation(LinearLayout.VERTICAL);
        card.setBackground(Ui.round(c, Ui.BG, 14, 0));
        int p = Ui.dp(c, 14);
        card.setPadding(p, Ui.dp(c, 10), p, Ui.dp(c, 10));
        boolean first = true;
        for (String line : lines.split("\n")) {
            String l = line.trim();
            if (l.isEmpty()) {
                continue;
            }
            int k = l.indexOf(": ");
            if (k > 0 && k < 28) {
                LinearLayout row = new LinearLayout(c);
                row.setOrientation(LinearLayout.HORIZONTAL);
                row.setPadding(0, Ui.dp(c, 3), 0, Ui.dp(c, 3));
                TextView a = Ui.text(c, l.substring(0, k), 16, Ui.MUTED, false);
                TextView b = Ui.text(c, l.substring(k + 2), 17, Ui.INK, true);
                b.setGravity(Gravity.END);
                row.addView(a, new LinearLayout.LayoutParams(0, -2, 1));
                row.addView(b, new LinearLayout.LayoutParams(-2, -2));
                card.addView(row);
            } else {
                TextView t = Ui.text(c, l, first ? 18 : 16, first ? Ui.INK : Ui.MUTED, first);
                t.setPadding(0, Ui.dp(c, 2), 0, Ui.dp(c, 4));
                card.addView(t);
            }
            first = false;
        }
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.bottomMargin = Ui.dp(c, 12);
        card.setLayoutParams(lp);
        return card;
    }

    /** Riadok ponuky – veľká ikona, názov a vysvetlenie. */
    Sheet action(String icon, String label, String desc, int color, Runnable r) {
        LinearLayout row = new LinearLayout(c);
        row.setOrientation(LinearLayout.HORIZONTAL);
        row.setGravity(Gravity.CENTER_VERTICAL);
        row.setPadding(dp(12), dp(12), dp(12), dp(12));
        row.setBackground(Ui.press(c, Color.WHITE, 16, Ui.LINE));
        TextView ic = Ui.text(c, icon, 22, color, true);
        ic.setGravity(Gravity.CENTER);
        GradientDrawable circle = new GradientDrawable();
        circle.setShape(GradientDrawable.OVAL);
        circle.setColor((color & 0x00FFFFFF) | 0x1F000000);
        ic.setBackground(circle);
        row.addView(ic, new LinearLayout.LayoutParams(dp(48), dp(48)));
        LinearLayout tx = new LinearLayout(c);
        tx.setOrientation(LinearLayout.VERTICAL);
        tx.setPadding(dp(14), 0, 0, 0);
        tx.addView(Ui.text(c, label, 19, color == Ui.BAD ? Ui.BAD : Ui.INK, true));
        if (desc != null && !desc.isEmpty()) {
            tx.addView(Ui.text(c, desc, 15, Ui.MUTED, false));
        }
        row.addView(tx, new LinearLayout.LayoutParams(0, -2, 1));
        row.addView(Ui.text(c, "›", 28, Ui.LINE, true));
        row.setOnClickListener(v -> {
            d.dismiss();
            r.run();
        });
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-1, -2);
        lp.bottomMargin = dp(8);
        body.addView(row, lp);
        return this;
    }

    /** Vedľajšie tlačidlo (vľavo, obrys). Zavrie okno, potom spustí akciu. */
    Sheet secondary(String label, Runnable r) {
        Button b = Ui.button(c, label, Color.WHITE, Ui.INK);
        b.setBackground(Ui.press(c, Color.WHITE, 16, Ui.LINE));
        b.setTextSize(18);
        b.setOnClickListener(v -> {
            d.dismiss();
            if (r != null) {
                r.run();
            }
        });
        addFoot(b);
        return this;
    }

    /** Hlavné tlačidlo (vpravo, plné). Okno nechá otvorené – zavrie ho akcia cez close(). */
    Sheet primary(String label, int color, Click r) {
        Button b = Ui.button(c, label, color, Color.WHITE);
        b.setTextSize(19);
        b.setOnClickListener(v -> r.run(this));
        addFoot(b);
        return this;
    }

    /** Hlavné tlačidlo, ktoré okno hneď zavrie. */
    Sheet primary(String label, Runnable r) {
        return primary(label, Ui.INK, s -> {
            s.close();
            if (r != null) {
                r.run();
            }
        });
    }

    Sheet danger(String label, Runnable r) {
        return primary(label, Ui.BAD, s -> {
            s.close();
            r.run();
        });
    }

    private void addFoot(Button b) {
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(0, dp(62), 1);
        if (foot.getChildCount() > 0) {
            lp.leftMargin = dp(10);
        }
        foot.addView(b, lp);
    }

    Sheet onDismiss(Runnable r) {
        d.setOnDismissListener(x -> r.run());
        return this;
    }

    void close() {
        try {
            d.dismiss();
        } catch (RuntimeException ignored) {
        }
    }

    Sheet show() {
        if (foot.getChildCount() == 0) {
            foot.setVisibility(View.GONE);
        }
        d.show();
        return this;
    }

    void keyboard() {
        Window w = d.getWindow();
        if (w != null) {
            w.setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_STATE_VISIBLE
                    | WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE);
        }
    }
}
