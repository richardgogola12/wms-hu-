package eu.rgogola.wms.scanner;

import android.app.Activity;
import android.app.AlertDialog;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.os.Bundle;
import android.text.InputType;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.ViewGroup;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.Switch;
import android.widget.TextView;
import android.widget.Toast;

/**
 * Nastavenia aplikácie – adresa servera, čítačka, obrazovka, aktualizácia.
 * Všetko veľké, aby sa dalo ovládať aj v rukaviciach.
 */
public class SettingsActivity extends Activity {

    private static final int INK = Color.parseColor("#16324F");
    private static final int MUTED = Color.parseColor("#5F6F7F");

    private Prefs prefs;
    private EditText url;
    private EditText actions;
    private EditText extra;
    private Switch screen;
    private Switch bubbleSw;
    private Switch fullSw;
    private android.widget.SeekBar alphaBar;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        prefs = new Prefs(this);
        Ui.screen(this, prefs.fullScreen());

        ScrollView sv = new ScrollView(this);
        sv.setFitsSystemWindows(true);
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        int pad = dp(20);
        box.setPadding(pad, pad, pad, dp(40));
        sv.addView(box);

        TextView h = text("Nastavenia skenera", 26, INK, true);
        box.addView(h);

        box.addView(label("Adresa servera (terminál)"));
        url = field(prefs.url(), InputType.TYPE_TEXT_VARIATION_URI);
        box.addView(url);
        box.addView(hint("Napríklad https://rgogola-wms.eu/wms/scan/"));

        box.addView(label("Čítačka – systémové správy"));
        actions = field(prefs.actions(), InputType.TYPE_TEXT_FLAG_MULTI_LINE);
        actions.setMinLines(3);
        actions.setTextSize(TypedValue.COMPLEX_UNIT_SP, 14);
        box.addView(actions);
        box.addView(hint("Čítačky v režime klávesnice fungujú bez nastavovania. Pri Zebra DataWedge nastavte "
                + "v profile odoslanie cez Intent (broadcast) s akciou eu.rgogola.wms.SCAN. "
                + "Viac akcií oddeľte čiarkou."));

        box.addView(label("Názov údaja s kódom (nepovinné)"));
        extra = field(prefs.extra(), InputType.TYPE_CLASS_TEXT);
        box.addView(extra);

        screen = new Switch(this);
        screen.setText("Obrazovka nezhasne, kým je skener otvorený");
        screen.setTextSize(TypedValue.COMPLEX_UNIT_SP, 18);
        screen.setChecked(prefs.keepScreenOn());
        screen.setPadding(0, dp(18), 0, dp(10));
        box.addView(screen);

        bubbleSw = new Switch(this);
        bubbleSw.setText("Kamera v bubline na obrazovkách so skenovaním");
        bubbleSw.setTextSize(TypedValue.COMPLEX_UNIT_SP, 18);
        bubbleSw.setChecked(prefs.bubbleOn());
        bubbleSw.setPadding(0, dp(10), 0, dp(10));
        box.addView(bubbleSw);

        TextView al = text("Priehľadnosť kamery: " + (100 - prefs.bubbleAlpha()) + " %", 18, INK, false);
        al.setPadding(0, dp(10), 0, 0);
        box.addView(al);
        alphaBar = new android.widget.SeekBar(this);
        alphaBar.setMax(70);
        alphaBar.setProgress(100 - prefs.bubbleAlpha());
        alphaBar.setPadding(dp(8), dp(14), dp(8), dp(14));
        alphaBar.setOnSeekBarChangeListener(new android.widget.SeekBar.OnSeekBarChangeListener() {
            @Override
            public void onProgressChanged(android.widget.SeekBar b, int v, boolean u) {
                al.setText("Priehľadnosť kamery: " + v + " %");
            }

            @Override
            public void onStartTrackingTouch(android.widget.SeekBar b) {
            }

            @Override
            public void onStopTrackingTouch(android.widget.SeekBar b) {
            }
        });
        box.addView(alphaBar);

        fullSw = new Switch(this);
        fullSw.setText("Celá obrazovka (skryť horný a dolný pruh)");
        fullSw.setTextSize(TypedValue.COMPLEX_UNIT_SP, 18);
        fullSw.setChecked(prefs.fullScreen());
        fullSw.setPadding(0, dp(10), 0, dp(10));
        box.addView(fullSw);

        box.addView(button("Uložiť", true, v -> save()));
        box.addView(button("Diagnostika a nahlásenie problému", false, v -> {
            if (prefs.token().isEmpty()) {
                android.widget.Toast.makeText(this, "Najprv sa prihláste.", android.widget.Toast.LENGTH_LONG).show();
                return;
            }
            startActivity(new android.content.Intent(this, DiagActivity.class));
        }));
        box.addView(button("Skontrolovať aktualizáciu", false, v -> {
            save(false);
            AppUpdater.check(this, prefs.url(), true);
        }));
        box.addView(button("Odhlásiť sa", false, v ->
                new AlertDialog.Builder(this)
                        .setMessage("Vymazať prihlásenie v tomto zariadení?")
                        .setPositiveButton("Vymazať", (d, w) -> {
                            prefs.token("");
                            Toast.makeText(this, "Ste odhlásený.", Toast.LENGTH_SHORT).show();
                            startActivity(new android.content.Intent(this, LoginActivity.class).addFlags(
                                    android.content.Intent.FLAG_ACTIVITY_CLEAR_TASK
                                    | android.content.Intent.FLAG_ACTIVITY_NEW_TASK));
                            finish();
                        })
                        .setNegativeButton("Zrušiť", null)
                        .show()));

        TextView info = text("Verzia " + BuildConfig.VERSION_NAME + "\nID zariadenia " + prefs.deviceId()
                + "\nPodľa ID správca vidí zariadenie v systéme (Sklad → Skenery).", 14, MUTED, false);
        info.setPadding(0, dp(24), 0, 0);
        box.addView(info);

        setContentView(sv);
    }

    private void save() {
        save(true);
    }

    private void save(boolean close) {
        prefs.url(url.getText().toString());
        prefs.actions(actions.getText().toString());
        prefs.extra(extra.getText().toString());
        prefs.keepScreenOn(screen.isChecked());
        prefs.bubbleOn(bubbleSw.isChecked());
        prefs.bubbleAlpha(100 - alphaBar.getProgress());
        prefs.fullScreen(fullSw.isChecked());
        if (bubbleSw.isChecked()) {
            prefs.bubbleMin(false);
        }
        if (close) {
            Toast.makeText(this, "Uložené", Toast.LENGTH_SHORT).show();
            finish();
        }
    }

    private TextView text(String s, int sp, int color, boolean bold) {
        TextView t = new TextView(this);
        t.setText(s);
        t.setTextSize(TypedValue.COMPLEX_UNIT_SP, sp);
        t.setTextColor(color);
        if (bold) {
            t.setTypeface(Typeface.DEFAULT_BOLD);
        }
        return t;
    }

    private TextView label(String s) {
        TextView t = text(s, 18, INK, true);
        t.setPadding(0, dp(20), 0, dp(6));
        return t;
    }

    private TextView hint(String s) {
        TextView t = text(s, 14, MUTED, false);
        t.setPadding(0, dp(6), 0, 0);
        return t;
    }

    private EditText field(String value, int type) {
        EditText e = new EditText(this);
        e.setText(value);
        e.setInputType(InputType.TYPE_CLASS_TEXT | type);
        e.setTextSize(TypedValue.COMPLEX_UNIT_SP, 18);
        e.setMinHeight(dp(56));
        e.setSingleLine((type & InputType.TYPE_TEXT_FLAG_MULTI_LINE) == 0);
        return e;
    }

    private Button button(String s, boolean primary, android.view.View.OnClickListener l) {
        Button btn = new Button(this);
        btn.setText(s);
        btn.setAllCaps(false);
        btn.setTextSize(TypedValue.COMPLEX_UNIT_SP, 19);
        btn.setTypeface(Typeface.DEFAULT_BOLD);
        btn.setTextColor(primary ? Color.WHITE : INK);
        GradientDrawable bg = new GradientDrawable();
        bg.setCornerRadius(dp(16));
        bg.setColor(primary ? INK : Color.parseColor("#E6EBF0"));
        btn.setBackground(bg);
        btn.setGravity(Gravity.CENTER);
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(64));
        lp.topMargin = dp(14);
        btn.setLayoutParams(lp);
        btn.setOnClickListener(l);
        return btn;
    }

    private int dp(int v) {
        return Math.round(v * getResources().getDisplayMetrics().density);
    }

    @Override
    public void onWindowFocusChanged(boolean has) {
        super.onWindowFocusChanged(has);
        if (has && prefs != null) {
            Ui.screen(this, prefs.fullScreen());
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        AppUpdater.current = this;
        AppUpdater.showPending(this);
    }

    @Override
    protected void onPause() {
        super.onPause();
        AppUpdater.hide(this);
        if (AppUpdater.current == this) {
            AppUpdater.current = null;
        }
    }
}
