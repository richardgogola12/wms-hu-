package eu.rgogola.wms.scanner;

import android.graphics.Color;
import android.view.Gravity;
import android.view.KeyEvent;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONObject;

/**
 * Číselná klávesnica na 4-miestny PIN do skenera. Po 4. číslici sa PIN
 * odošle sám; error() ukáže chybu a vymaže číslice. Funguje aj fyzická
 * klávesnica terminálu (číslice, Delete, Enter). Systémová klávesnica sa
 * neotvára.
 */
final class PinPad {

    interface OnPin {
        void pin(String pin, PinPad pad);
    }

    private final Sheet sh;
    private final TextView dots;
    private final TextView err;
    private final OnPin cb;
    private String val = "";
    private boolean sending;

    private PinPad(android.app.Activity a, String title, String sub, boolean cancelable, Runnable onCancel, OnPin cb) {
        this.cb = cb;
        sh = new Sheet(a).title(title).sub(sub).cancelable(cancelable);
        LinearLayout box = new LinearLayout(a);
        box.setOrientation(LinearLayout.VERTICAL);
        dots = Ui.text(a, "", 40, Ui.INK, true);
        dots.setGravity(Gravity.CENTER);
        dots.setLetterSpacing(0.3f);
        box.addView(dots);
        err = Ui.text(a, "", 16, Ui.BAD, true);
        err.setGravity(Gravity.CENTER);
        err.setMinHeight(Ui.dp(a, 24));
        box.addView(err);
        String[] keys = {"1", "2", "3", "4", "5", "6", "7", "8", "9", "del", "0", "ok"};
        LinearLayout row = null;
        for (int i = 0; i < keys.length; i++) {
            if (i % 3 == 0) {
                row = new LinearLayout(a);
                row.setOrientation(LinearLayout.HORIZONTAL);
                box.addView(row);
            }
            final String k = keys[i];
            boolean fn = "del".equals(k) || "ok".equals(k);
            Button b = Ui.button(a, "del".equals(k) ? "⌫" : "ok".equals(k) ? "✓" : k,
                    fn ? Color.parseColor("#F3F5F7") : Color.WHITE, Ui.INK);
            b.setTextSize(28);
            b.setOnClickListener(v -> press(k));
            LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(0, Ui.dp(a, 68), 1);
            lp.topMargin = Ui.dp(a, 8);
            if (i % 3 != 0) {
                lp.leftMargin = Ui.dp(a, 8);
            }
            row.addView(b, lp);
        }
        sh.add(box);
        if (cancelable) {
            sh.secondary("Zrušiť", onCancel);
        }
        sh.dialog().setOnKeyListener((d, code, ev) -> {
            if (ev.getAction() != KeyEvent.ACTION_DOWN) {
                return code >= KeyEvent.KEYCODE_0 && code <= KeyEvent.KEYCODE_9;
            }
            if (code >= KeyEvent.KEYCODE_0 && code <= KeyEvent.KEYCODE_9) {
                press(String.valueOf(code - KeyEvent.KEYCODE_0));
                return true;
            }
            if (code >= KeyEvent.KEYCODE_NUMPAD_0 && code <= KeyEvent.KEYCODE_NUMPAD_9) {
                press(String.valueOf(code - KeyEvent.KEYCODE_NUMPAD_0));
                return true;
            }
            if (code == KeyEvent.KEYCODE_DEL) {
                press("del");
                return true;
            }
            if (code == KeyEvent.KEYCODE_ENTER || code == KeyEvent.KEYCODE_NUMPAD_ENTER) {
                press("ok");
                return true;
            }
            return false;
        });
        draw();
    }

    static PinPad show(android.app.Activity a, String title, String sub, boolean cancelable, Runnable onCancel, OnPin cb) {
        PinPad p = new PinPad(a, title, sub, cancelable, onCancel, cb);
        p.sh.show();
        return p;
    }

    private void draw() {
        StringBuilder s = new StringBuilder();
        for (int i = 0; i < 4; i++) {
            s.append(i < val.length() ? "●" : "○");
        }
        dots.setText(s);
    }

    private void press(String k) {
        if (sending) {
            return;
        }
        if ("del".equals(k)) {
            if (!val.isEmpty()) {
                val = val.substring(0, val.length() - 1);
            }
            draw();
            return;
        }
        if ("ok".equals(k)) {
            if (val.length() == 4) {
                send();
            }
            return;
        }
        if (val.length() >= 4) {
            return;
        }
        err.setText("");
        val += k;
        draw();
        if (val.length() == 4) {
            dots.postDelayed(this::send, 120);
        }
    }

    private void send() {
        if (sending || val.length() != 4) {
            return;
        }
        sending = true;
        cb.pin(val, this);
    }

    void error(String t) {
        sending = false;
        val = "";
        draw();
        err.setText(t == null ? "" : t);
    }

    void close() {
        sh.close();
    }

    /* ---------------- zmena PINu (spoločná pre prihlásenie a Nastavenia) ---------------- */

    /** Nový PIN dvakrát a uloženie na serveri. old = súčasný PIN, alebo "" (opýta sa). */
    static void change(android.app.Activity a, Api api, String old, boolean forced, Runnable done) {
        if (old == null || old.isEmpty()) {
            show(a, "Súčasný PIN", "Zadajte PIN, ktorým sa teraz prihlasujete.", true, null, (p, pad) -> {
                pad.close();
                askNew(a, api, p, forced, done);
            });
        } else {
            askNew(a, api, old, forced, done);
        }
    }

    private static void askNew(android.app.Activity a, Api api, String old, boolean forced, Runnable done) {
        String sub = forced ? "Prihlásili ste sa predvoleným PINom – zvoľte si vlastný." : "Zadajte nový 4-miestny PIN.";
        show(a, "Nový PIN", sub, !forced, null, (p1, pad) -> {
            if ("1111".equals(p1)) {
                pad.error("PIN 1111 je predvolený – zvoľte iný.");
                return;
            }
            pad.close();
            show(a, "Zopakujte nový PIN", "Pre istotu ešte raz.", !forced, null, (p2, pad2) -> {
                if (!p2.equals(p1)) {
                    pad2.close();
                    Ui.toast(a, "PINy sa nezhodujú – zadajte znova.");
                    askNew(a, api, old, forced, done);
                    return;
                }
                api.post("pin_set", Api.o("old", old, "new", p1), r -> {
                    if (!r.optBoolean("ok")) {
                        String e = r.optString("error", "PIN sa nepodarilo zmeniť.");
                        pad2.close();
                        Ui.toast(a, e);
                        if (e.contains("nesedí")) {
                            change(a, api, "", forced, done);
                        } else {
                            askNew(a, api, old, forced, done);
                        }
                        return;
                    }
                    pad2.close();
                    Ui.toast(a, "PIN je zmenený.");
                    if (done != null) {
                        done.run();
                    }
                });
            });
        });
    }

    static boolean has(JSONObject o) {
        return o != null && o.optBoolean("pin");
    }
}
