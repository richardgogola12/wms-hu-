package eu.rgogola.wms.scanner;

import android.graphics.Color;
import android.os.Handler;
import android.os.Looper;
import android.text.Editable;
import android.text.TextWatcher;
import android.view.WindowManager;
import android.view.inputmethod.EditorInfo;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Zadanie bez skenovania – keď štítok chýba, je poškodený alebo ho čítačka neprečíta.
 * Hľadá tovar (kód, názov, EAN) alebo regál; vybraný kód sa spracuje, akoby bol naskenovaný.
 */
final class ManualDialog {

    private ManualDialog() {
    }

    static void show(BaseActivity a, String expect) {
        final String[] kind = {expect == null ? "any" : expect};
        final Handler h = new Handler(Looper.getMainLooper());
        final Runnable[] pending = {null};
        final boolean[] loading = {false};

        LinearLayout box = new LinearLayout(a);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setPadding(0, 0, 0, 0);

        /* prepínač: čo hľadám */
        LinearLayout tabs = new LinearLayout(a);
        tabs.setOrientation(LinearLayout.HORIZONTAL);
        String[][] opts = {{"product", "Tovar"}, {"location", "Regál"}, {"any", "Všetko"}};
        Button[] tb = new Button[3];
        for (int i = 0; i < 3; i++) {
            tb[i] = Ui.button(a, opts[i][1], Color.WHITE, Ui.INK);
            tb[i].setTextSize(17);
            tb[i].setAllCaps(false);
            LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(0, Ui.dp(a, 50), 1);
            lp.setMargins(i == 0 ? 0 : Ui.dp(a, 4), 0, i == 2 ? 0 : Ui.dp(a, 4), 0);
            tabs.addView(tb[i], lp);
        }
        tabs.setPadding(Ui.dp(a, 4), Ui.dp(a, 4), Ui.dp(a, 4), Ui.dp(a, 4));
        tabs.setBackground(Ui.round(a, Ui.BG, 16, 0));
        box.addView(tabs);

        EditText q = Ui.field(a, "Kód, názov alebo EAN", false);
        q.setImeOptions(EditorInfo.IME_ACTION_SEARCH);
        LinearLayout.LayoutParams qp = new LinearLayout.LayoutParams(-1, Ui.dp(a, 62));
        qp.topMargin = Ui.dp(a, 10);
        box.addView(q, qp);

        TextView hint = Ui.text(a, "Napíšte aspoň časť kódu alebo názvu.", 15, Ui.MUTED, false);
        hint.setPadding(0, Ui.dp(a, 8), 0, Ui.dp(a, 4));
        box.addView(hint);

        LinearLayout list = new LinearLayout(a);
        list.setOrientation(LinearLayout.VERTICAL);
        ScrollView sv = new ScrollView(a);
        sv.setNestedScrollingEnabled(true);
        sv.addView(list);
        box.addView(sv, new LinearLayout.LayoutParams(-1, Ui.dp(a, 300)));

        Sheet d = new Sheet(a).title("Zadať bez skenovania")
                .sub("Keď štítok nejde naskenovať – nájdite tovar alebo regál podľa kódu či názvu.");
        d.add(box);

        Runnable paintTabs = () -> {
            for (int i = 0; i < 3; i++) {
                boolean on = opts[i][0].equals(kind[0]);
                tb[i].setBackground(Ui.press(a, on ? Ui.INK : Ui.BG, 12, 0));
                tb[i].setTextColor(on ? Color.WHITE : Ui.INK);
            }
        };

        Runnable search = () -> {
            String text = q.getText().toString().trim();
            if (text.isEmpty()) {
                list.removeAllViews();
                hint.setText("Napíšte aspoň časť kódu alebo názvu.");
                return;
            }
            JSONObject query = Api.o("q", text, "kind", kind[0]);
            a.lookupScope(query);
            a.api.get("lookup", query, r -> {
                if (!d.dialog().isShowing() || !text.equals(q.getText().toString().trim())) {
                    return;
                }
                list.removeAllViews();
                if (!r.optBoolean("ok", false)) {
                    hint.setText(r.optString("error", "Hľadanie zlyhalo."));
                    return;
                }
                JSONArray rows = r.optJSONArray("rows");
                int n = rows == null ? 0 : rows.length();
                String sc = r.optString("scope");
                String where = "inventúra".equals(sc) ? " v tejto inventúre"
                        : "doklad".equals(sc) ? " na tomto doklade"
                        : "zásoba".equals(sc) ? " medzi tovarom na sklade" : "";
                hint.setText(n == 0 ? "Nič sa nenašlo" + where + ". Skúste inú časť kódu alebo názvu."
                        : "Hľadá sa" + (where.isEmpty() ? " na sklade" : where) + ". Ťuknite na správnu položku:");
                for (int i = 0; i < n; i++) {
                    JSONObject o = rows.optJSONObject(i);
                    boolean loc = "location".equals(o.optString("kind"));
                    LinearLayout c = Ui.card(a, loc ? Ui.WARN_BG : Color.WHITE, Ui.LINE);
                    c.addView(Ui.text(a, o.optString("title"), 18, Ui.INK, true));
                    if (!o.optString("sub").isEmpty()) {
                        c.addView(Ui.text(a, o.optString("sub"), 15, Ui.MUTED, false));
                    }
                    String code = o.optString("code");
                    c.setOnClickListener(v -> {
                        d.close();
                        a.hideKeyboard();
                        a.deliverManual(code);
                    });
                    list.addView(c);
                }
            });
        };

        for (int i = 0; i < 3; i++) {
            final String k = opts[i][0];
            tb[i].setOnClickListener(v -> {
                if (k.equals(kind[0])) {
                    return;
                }
                kind[0] = k;
                loading[0] = true;
                String t = a.prefs.manualText(k);
                q.setText(t);
                q.setSelection(t.length());
                loading[0] = false;
                paintTabs.run();
                search.run();
            });
        }
        q.addTextChangedListener(new TextWatcher() {
            @Override
            public void beforeTextChanged(CharSequence s, int st, int c, int af) {
            }

            @Override
            public void onTextChanged(CharSequence s, int st, int b, int c) {
            }

            @Override
            public void afterTextChanged(Editable e) {
                if (loading[0]) {
                    return;
                }
                a.prefs.manualText(kind[0], e.toString());
                if (pending[0] != null) {
                    h.removeCallbacks(pending[0]);
                }
                pending[0] = search;
                h.postDelayed(search, 300);
            }
        });
        q.setOnEditorActionListener((v, id, ev) -> {
            search.run();
            return true;
        });

        d.secondary("Zavrieť", a::hideKeyboard);
        d.primary("Použiť kód", Ui.INK, sh -> {
            String code = q.getText().toString().trim();
            if (code.isEmpty()) {
                Ui.toast(a, "Najprv napíšte kód.");
                return;
            }
            sh.close();
            a.hideKeyboard();
            a.deliverManual(code);
        });
        d.keyboard();
        d.show();
        paintTabs.run();
        String t0 = a.prefs.manualText(kind[0]);
        if (!t0.isEmpty()) {
            loading[0] = true;
            q.setText(t0);
            q.setSelection(t0.length());
            loading[0] = false;
            search.run();
        }
        q.requestFocus();
    }
}
