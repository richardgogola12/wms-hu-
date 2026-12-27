package eu.rgogola.wms.scanner;

import android.content.Context;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.graphics.drawable.RippleDrawable;
import android.content.res.ColorStateList;
import android.text.InputType;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;

/**
 * Veľké ovládacie prvky pre prácu v sklade – jednou rukou, v rukaviciach.
 * Celá aplikácia je kreslená kódom, bez XML rozložení.
 */
final class Ui {

    static final int INK = Color.parseColor("#16324F");
    static final int INK2 = Color.parseColor("#24496F");
    static final int MARK = Color.parseColor("#F3C316");
    static final int MARK_INK = Color.parseColor("#2A2200");
    static final int BG = Color.parseColor("#F2F4F6");
    static final int LINE = Color.parseColor("#D6DCE2");
    static final int MUTED = Color.parseColor("#5F6F7F");
    static final int OK = Color.parseColor("#1D7A46");
    static final int OK_BG = Color.parseColor("#E6F4EA");
    static final int BAD = Color.parseColor("#B42318");
    static final int BAD_BG = Color.parseColor("#FDECEA");
    static final int WARN_BG = Color.parseColor("#FFF4D6");
    static final int TILE = Color.parseColor("#FFFFFF");
    static final int BACK = Color.parseColor("#E8690B");

    private Ui() {
    }

    static int dp(Context c, float v) {
        return Math.round(v * c.getResources().getDisplayMetrics().density);
    }

    static GradientDrawable round(Context c, int color, float radiusDp, int strokeColor) {
        GradientDrawable g = new GradientDrawable();
        g.setColor(color);
        g.setCornerRadius(dp(c, radiusDp));
        if (strokeColor != 0) {
            g.setStroke(dp(c, 1.5f), strokeColor);
        }
        return g;
    }

    static RippleDrawable press(Context c, int color, float radiusDp, int strokeColor) {
        return new RippleDrawable(ColorStateList.valueOf(Color.parseColor("#33000000")),
                round(c, color, radiusDp, strokeColor), null);
    }

    static TextView text(Context c, String s, float sp, int color, boolean bold) {
        TextView t = new TextView(c);
        t.setText(s);
        t.setTextSize(TypedValue.COMPLEX_UNIT_SP, sp);
        t.setTextColor(color);
        if (bold) {
            t.setTypeface(Typeface.DEFAULT_BOLD);
        }
        return t;
    }

    /** Veľké tlačidlo cez celú šírku. */
    static Button button(Context c, String s, int bg, int fg) {
        Button b = new Button(c);
        b.setText(s);
        b.setAllCaps(false);
        b.setTextSize(TypedValue.COMPLEX_UNIT_SP, 20);
        b.setTypeface(Typeface.DEFAULT_BOLD);
        b.setTextColor(fg);
        b.setBackground(press(c, bg, 16, bg == Color.WHITE ? LINE : 0));
        b.setStateListAnimator(null);
        b.setMinHeight(dp(c, 68));
        b.setPadding(dp(c, 12), 0, dp(c, 12), 0);
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(c, 68));
        lp.topMargin = dp(c, 10);
        b.setLayoutParams(lp);
        return b;
    }

    static Button primary(Context c, String s) {
        return button(c, s, INK, Color.WHITE);
    }

    static Button secondary(Context c, String s) {
        return button(c, s, Color.WHITE, INK);
    }

    /** Dlaždica menu: číslo (klávesová skratka) a názov. */
    static View tile(Context c, int num, String label, String sub, boolean accent) {
        LinearLayout t = new LinearLayout(c);
        t.setOrientation(LinearLayout.VERTICAL);
        t.setGravity(Gravity.CENTER);
        t.setPadding(dp(c, 8), dp(c, 12), dp(c, 8), dp(c, 12));
        t.setBackground(press(c, accent ? BACK : TILE, 18, accent ? 0 : LINE));
        t.setClickable(true);
        t.setFocusable(true);
        TextView n = text(c, String.valueOf(num), 22, accent ? Color.WHITE : INK, true);
        n.setGravity(Gravity.CENTER);
        n.setBackground(round(c, accent ? Color.parseColor("#33FFFFFF") : MARK, 22, 0));
        LinearLayout.LayoutParams np = new LinearLayout.LayoutParams(dp(c, 44), dp(c, 44));
        np.bottomMargin = dp(c, 10);
        t.addView(n, np);
        TextView l = text(c, label, 21, accent ? Color.WHITE : INK, true);
        l.setGravity(Gravity.CENTER);
        t.addView(l);
        if (sub != null && !sub.isEmpty()) {
            TextView s2 = text(c, sub, 14, accent ? Color.WHITE : MUTED, false);
            s2.setGravity(Gravity.CENTER);
            t.addView(s2);
        }
        return t;
    }

    /** Veľké pole na kód / číslo. */
    static EditText field(Context c, String hint, boolean numeric) {
        EditText e = new EditText(c);
        noAutofill(e);
        e.setHint(hint);
        e.setTextSize(TypedValue.COMPLEX_UNIT_SP, numeric ? 30 : 21);
        e.setSingleLine(true);
        e.setTextColor(INK);
        e.setHintTextColor(Color.parseColor("#8A96A3"));
        e.setPadding(dp(c, 14), 0, dp(c, 14), 0);
        e.setMinHeight(dp(c, 64));
        e.setBackground(round(c, Color.WHITE, 14, INK));
        if (numeric) {
            e.setInputType(InputType.TYPE_CLASS_NUMBER | InputType.TYPE_NUMBER_FLAG_DECIMAL);
            e.setGravity(Gravity.CENTER);
        } else {
            /* nie VISIBLE_PASSWORD – také pole považuje Android za heslo a ponúka správcu hesiel */
            e.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS);
        }
        return e;
    }

    /** Karta v zozname (riadok dokladu, doklad, zásoba). */
    static LinearLayout card(Context c, int bg, int stroke) {
        LinearLayout l = new LinearLayout(c);
        l.setOrientation(LinearLayout.VERTICAL);
        l.setPadding(dp(c, 14), dp(c, 12), dp(c, 14), dp(c, 12));
        l.setBackground(press(c, bg, 14, stroke));
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT);
        lp.bottomMargin = dp(c, 8);
        l.setLayoutParams(lp);
        return l;
    }

    static String qty(double v) {
        if (Math.abs(v - Math.rint(v)) < 0.0005) {
            return String.valueOf((long) Math.rint(v));
        }
        String s = String.format(java.util.Locale.ROOT, "%.3f", v);
        while (s.endsWith("0")) {
            s = s.substring(0, s.length() - 1);
        }
        return s.replace('.', ',');
    }

    static void toast(Context c, String s) {
        android.widget.Toast.makeText(c, s, android.widget.Toast.LENGTH_LONG).show();
    }

    static double parse(String s) {
        try {
            return Double.parseDouble(s.trim().replace(',', '.').replace(" ", ""));
        } catch (Exception e) {
            return -1;
        }
    }

    /** Na výšku vždy; celá obrazovka podľa nastavenia (pruhy sa ukážu potiahnutím od okraja). */
    /**
     * Vypne ponuky správcu hesiel / automatického vypĺňania (Google Password
     * Manager a pod.) pre pole aj všetko pod ním. Návrhy klávesnice ostávajú.
     */
    static void noAutofill(android.view.View v) {
        if (v != null && android.os.Build.VERSION.SDK_INT >= 26) {
            v.setImportantForAutofill(android.view.View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS);
            if (v instanceof android.widget.TextView) {
                ((android.widget.TextView) v).setAutofillHints((String[]) null);
            }
            if (android.os.Build.VERSION.SDK_INT >= 34) {
                v.setIsCredential(false);
            }
        }
    }

    static void noAutofill(android.view.Window w) {
        if (w == null) {
            return;
        }
        android.view.View d = w.getDecorView();
        noAutofill(d);
        if (android.os.Build.VERSION.SDK_INT >= 26) {
            /* poistka: pri každom presune kurzora do poľa sa prípadná ponuka hneď zruší */
            d.getViewTreeObserver().addOnGlobalFocusChangeListener((oldV, newV) -> {
                if (newV instanceof android.widget.EditText) {
                    noAutofill(newV);
                    android.view.autofill.AutofillManager m =
                            newV.getContext().getSystemService(android.view.autofill.AutofillManager.class);
                    if (m != null) {
                        m.cancel();
                    }
                }
            });
        }
    }

    static void screen(android.app.Activity a, boolean full) {
        a.setRequestedOrientation(android.content.pm.ActivityInfo.SCREEN_ORIENTATION_PORTRAIT);
        android.view.Window w = a.getWindow();
        noAutofill(w);
        androidx.core.view.WindowInsetsControllerCompat c =
                androidx.core.view.WindowCompat.getInsetsController(w, w.getDecorView());
        if (full) {
            c.setSystemBarsBehavior(androidx.core.view.WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE);
            c.hide(androidx.core.view.WindowInsetsCompat.Type.systemBars());
        } else {
            c.show(androidx.core.view.WindowInsetsCompat.Type.systemBars());
        }
    }
}
