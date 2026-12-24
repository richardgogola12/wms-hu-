package eu.rgogola.wms.scanner;

import android.app.AlertDialog;
import android.content.Context;
import android.graphics.Color;
import android.view.Gravity;
import android.view.ViewGroup;
import android.view.WindowManager;
import android.view.inputmethod.EditorInfo;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;

/** Zadanie množstva – veľké číslo, tlačidlá −/+ a „všetko". */
final class QtyDialog {

    interface Ok {
        void qty(double q);
    }

    private QtyDialog() {
    }

    static void show(Context c, String title, String info, double initial, double all, String allLabel, Ok ok) {
        LinearLayout box = new LinearLayout(c);
        box.setOrientation(LinearLayout.VERTICAL);
        int p = Ui.dp(c, 18);
        box.setPadding(p, Ui.dp(c, 6), p, 0);
        if (info != null && !info.isEmpty()) {
            TextView t = Ui.text(c, info, 17, Ui.MUTED, false);
            t.setPadding(0, 0, 0, Ui.dp(c, 12));
            box.addView(t);
        }
        LinearLayout row = new LinearLayout(c);
        row.setOrientation(LinearLayout.HORIZONTAL);
        row.setGravity(Gravity.CENTER_VERTICAL);
        EditText e = Ui.field(c, "0", true);
        e.setText(initial > 0 ? Ui.qty(initial) : "");
        e.setSelectAllOnFocus(true);
        e.setImeOptions(EditorInfo.IME_ACTION_DONE);
        Button minus = Ui.button(c, "−", Color.WHITE, Ui.INK);
        Button plus = Ui.button(c, "+", Color.WHITE, Ui.INK);
        minus.setTextSize(30);
        plus.setTextSize(30);
        LinearLayout.LayoutParams bp = new LinearLayout.LayoutParams(Ui.dp(c, 72), Ui.dp(c, 68));
        LinearLayout.LayoutParams ep = new LinearLayout.LayoutParams(0, Ui.dp(c, 68), 1);
        ep.leftMargin = Ui.dp(c, 8);
        ep.rightMargin = Ui.dp(c, 8);
        row.addView(minus, bp);
        row.addView(e, ep);
        row.addView(plus, new LinearLayout.LayoutParams(Ui.dp(c, 72), Ui.dp(c, 68)));
        box.addView(row);
        minus.setOnClickListener(v -> {
            double q = Math.max(0, Ui.parse(e.getText().toString()) - 1);
            e.setText(Ui.qty(q));
        });
        plus.setOnClickListener(v -> {
            double q = Math.max(0, Ui.parse(e.getText().toString())) + 1;
            e.setText(Ui.qty(q));
        });
        if (all > 0) {
            Button b = Ui.secondary(c, (allLabel == null ? "Všetko" : allLabel) + " (" + Ui.qty(all) + ")");
            b.setOnClickListener(v -> e.setText(Ui.qty(all)));
            box.addView(b);
        }
        AlertDialog d = new AlertDialog.Builder(c)
                .setTitle(title)
                .setView(box)
                .setPositiveButton("Potvrdiť", null)
                .setNegativeButton("Zrušiť", null)
                .create();
        d.setOnShowListener(x -> {
            Button okBtn = d.getButton(AlertDialog.BUTTON_POSITIVE);
            okBtn.setTextSize(20);
            d.getButton(AlertDialog.BUTTON_NEGATIVE).setTextSize(18);
            okBtn.setOnClickListener(v -> {
                double q = Ui.parse(e.getText().toString());
                if (q < 0) {
                    e.setError("Zadajte číslo");
                    return;
                }
                d.dismiss();
                ok.qty(q);
            });
            e.requestFocus();
            if (d.getWindow() != null) {
                d.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_STATE_VISIBLE);
            }
        });
        e.setOnEditorActionListener((v, a, ev) -> {
            d.getButton(AlertDialog.BUTTON_POSITIVE).performClick();
            return true;
        });
        d.show();
        if (d.getWindow() != null) {
            d.getWindow().setLayout(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
        }
    }
}
