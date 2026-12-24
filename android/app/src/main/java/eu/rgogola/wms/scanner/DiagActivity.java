package eu.rgogola.wms.scanner;

import android.app.AlertDialog;
import android.graphics.Color;
import android.os.Build;
import android.os.Bundle;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;

import org.json.JSONObject;

import java.util.ArrayList;
import java.util.Iterator;
import java.util.List;

/**
 * Diagnostika: skúška spojenia so serverom, čítačky a kamery, údaje
 * o zariadení a „Nahlásiť problém" – pošle popis a denník posledných
 * krokov správcovi (v systéme Sklad → Skenery).
 */
public class DiagActivity extends BaseActivity {

    private TextView net;
    private LinearLayout got;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setTitles("Diagnostika", "skúška skenera a spojenia");
        body.addView(section("Spojenie so serverom"));
        net = Ui.text(this, "", 16, Ui.INK, false);
        body.addView(net);
        Button again = Ui.secondary(this, "Skúsiť spojenie znova");
        again.setTextSize(16);
        again.setOnClickListener(v -> test());
        body.addView(again);
        body.addView(section("Skúška čítačky a kamery"));
        body.addView(Ui.text(this, "Naskenujte ľubovoľný kód čítačkou alebo kamerou. Ukáže sa presne to, čo skener prijal.",
                15, Ui.MUTED, false));
        addScanField(body, "Naskenujte skúšobný kód");
        got = Ui.card(this, Color.WHITE, Ui.LINE);
        got.addView(Ui.text(this, "Zatiaľ nič.", 17, Ui.MUTED, false));
        body.addView(got);
        body.addView(section("Zariadenie"));
        body.addView(Ui.text(this, info(), 15, Ui.MUTED, false));
        Button rep = Ui.primary(this, "Nahlásiť problém");
        rep.setOnClickListener(v -> report());
        bottom.addView(rep);
    }

    private String info() {
        return "Aplikácia " + BuildConfig.VERSION_NAME + " (" + BuildConfig.VERSION_CODE + ")"
                + "\n" + Build.MANUFACTURER + " " + Build.MODEL + " · Android " + Build.VERSION.RELEASE
                + " (API " + Build.VERSION.SDK_INT + ")"
                + "\nServer: " + prefs.url()
                + "\nKamera v bubline: " + (prefs.bubbleOn() ? "zapnutá" : "vypnutá")
                + "\nSystémové správy čítačky: " + prefs.actions()
                + "\nZáznamov v denníku: " + Log.count();
    }

    @Override
    protected void onResume() {
        super.onResume();
        test();
    }

    private void test() {
        net.setText("Skúšam…");
        net.setTextColor(Ui.INK);
        long t0 = System.currentTimeMillis();
        api.get("diag", null, r -> {
            long ms = System.currentTimeMillis() - t0;
            if (!r.optBoolean("ok")) {
                net.setText("✗ " + r.optString("error", "Server neodpovedá."));
                net.setTextColor(Ui.BAD);
                return;
            }
            List<String> rights = new ArrayList<>();
            JSONObject rt = r.optJSONObject("rights");
            if (rt != null) {
                for (Iterator<String> it = rt.keys(); it.hasNext(); ) {
                    String k = it.next();
                    if (rt.optBoolean(k)) {
                        rights.add(k);
                    }
                }
            }
            String dev = r.optString("device_error");
            net.setText("✓ Server odpovedá za " + ms + " ms" + (ms > 1500 ? " – pomalé spojenie" : "")
                    + "\n" + r.optString("system") + " · čas servera " + r.optString("server_time")
                    + "\nPrihlásený: " + r.optString("user")
                    + "\nSklad: " + (r.optString("warehouse").isEmpty() ? "—" : r.optString("warehouse"))
                    + "\nZariadenie: " + (r.optString("device").isEmpty() ? "nezaregistrované" : r.optString("device"))
                    + " · " + r.optString("device_id")
                    + "\nPovolené: " + (rights.isEmpty() ? "nič" : android.text.TextUtils.join(", ", rights))
                    + (dev.isEmpty() ? "" : "\n✗ " + dev));
            net.setTextColor(dev.isEmpty() ? Ui.OK : Ui.BAD);
        });
    }

    @Override
    protected void onScan(String code) {
        StringBuilder shown = new StringBuilder();
        for (char ch : code.toCharArray()) {
            if (ch < 32) {
                shown.append('<').append((int) ch).append('>');
            } else {
                shown.append(ch);
            }
        }
        got.removeAllViews();
        got.addView(Ui.text(this, shown.toString(), 22, Ui.INK, true));
        got.addView(Ui.text(this, code.length() + " znakov · prijaté "
                + new java.text.SimpleDateFormat("HH:mm:ss", java.util.Locale.ROOT).format(new java.util.Date()),
                15, Ui.MUTED, false));
        msgOk("Skener funguje – kód prijatý.");
    }

    private void report() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        int p = dp(18);
        box.setPadding(p, dp(4), p, 0);
        TextView t = Ui.text(this, "Opíšte, čo sa stalo a kedy. K hláseniu sa pripojí denník posledných krokov skenera (bez hesiel).",
                16, Ui.MUTED, false);
        t.setPadding(0, 0, 0, dp(10));
        box.addView(t);
        EditText e = new EditText(this);
        e.setMinLines(4);
        e.setTextSize(18);
        e.setHint("Napr. pri výdaji nejde naskenovať regál A-03…");
        e.setBackground(Ui.round(this, Color.WHITE, 14, Ui.INK));
        e.setPadding(dp(12), dp(10), dp(12), dp(10));
        e.setGravity(android.view.Gravity.TOP);
        box.addView(e);
        AlertDialog d = new AlertDialog.Builder(this)
                .setTitle("Nahlásiť problém")
                .setView(box)
                .setNegativeButton("Zrušiť", null)
                .setPositiveButton("Odoslať", null)
                .create();
        d.setOnShowListener(x -> d.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(v -> {
            String text = e.getText().toString().trim();
            if (text.isEmpty()) {
                e.setError("Napíšte, čo sa stalo");
                return;
            }
            d.dismiss();
            hideKeyboard();
            post("report", Api.o("text", text, "info", info(), "log", Log.text()), r -> {
                if (!failed(r)) {
                    msgOk(r.optString("message"));
                }
            });
        }));
        d.show();
        e.requestFocus();
    }
}
