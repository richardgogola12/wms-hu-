package eu.rgogola.wms.scanner;

import android.content.Intent;
import android.os.Bundle;
import android.text.InputType;
import android.view.inputmethod.EditorInfo;
import android.widget.Button;
import android.widget.EditText;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.TextView;

/** Prihlásenie obsluhy. */
public class LoginActivity extends BaseActivity {

    private EditText login;
    private EditText pass;

    @Override
    protected boolean hasBack() {
        return false;
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        if (prefs.url().isEmpty()) {
            setupServer();          // prvé spustenie – najprv adresa servera
            return;
        }
        setTitles(prefs.brandName() + " Skener", "Prihlásenie");

        ImageView logo = new ImageView(this);
        logo.setScaleType(ImageView.ScaleType.FIT_CENTER);
        Brand.logo(this, prefs, logo);
        if (!prefs.url().isEmpty()) {
            /* značka servera ešte pred prihlásením */
            get("brand", null, r -> {
                if (r.optBoolean("ok")) {
                    Brand.apply(prefs, r);
                    setTitles(prefs.brandName() + " Skener", "Prihlásenie");
                    Brand.logo(this, prefs, logo);
                    org.json.JSONObject br = r.optJSONObject("brand");
                    String mode = br == null ? "" : br.optString("login", "");
                    if (!mode.isEmpty() && !mode.equals(prefs.loginMode())) {
                        prefs.loginMode(mode);
                        recreate();         // správca zmenil spôsob prihlásenia
                    }
                }
            });
        }
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(dp(84), dp(84));
        lp.gravity = android.view.Gravity.CENTER_HORIZONTAL;
        lp.topMargin = dp(12);
        lp.bottomMargin = dp(12);
        body.addView(logo, lp);

        if ("pin".equals(prefs.loginMode())) {
            buildPinLogin();
            return;
        }

        body.addView(section("Prihlasovacie meno"));
        login = Ui.field(this, "meno alebo e-mail", false);
        login.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS);
        login.setText(prefs.lastLogin());
        body.addView(login, new LinearLayout.LayoutParams(-1, dp(64)));
        Button pick = Ui.secondary(this, "Vybrať zo zoznamu používateľov");
        pick.setOnClickListener(v -> pickUser());
        body.addView(pick);

        body.addView(section("Heslo"));
        pass = Ui.field(this, "heslo", false);
        pass.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        Ui.noAutofill(pass);
        pass.setImeOptions(EditorInfo.IME_ACTION_GO);
        pass.setOnEditorActionListener((v, a, e) -> {
            doLogin();
            return true;
        });
        body.addView(pass, new LinearLayout.LayoutParams(-1, dp(64)));

        Button go = Ui.primary(this, "Prihlásiť sa");
        go.setOnClickListener(v -> doLogin());
        body.addView(go);

        TextView server = Ui.text(this, "Server: " + (prefs.url().isEmpty() ? "nie je nastavený" : prefs.url()),
                14, prefs.url().isEmpty() ? Ui.BAD : Ui.MUTED, prefs.url().isEmpty());
        server.setPadding(dp(2), dp(18), 0, 0);
        body.addView(server);

        Button set = Ui.secondary(this, "Nastavenia (server, čítačka)");
        set.setOnClickListener(v -> startActivity(new Intent(this, SettingsActivity.class)));
        body.addView(set);

        String msg = getIntent().getStringExtra("msg");
        if (msg != null && !msg.isEmpty()) {
            msgWarn(msg);
        }
    }

    /**
     * Prvé spustenie: adresa servera. Pole je prázdne, bez príkladu – adresu
     * dá správca. Po uložení sa overí spojenie (načíta sa názov systému);
     * server s vlastným certifikátom sa potvrdí odtlačkom.
     */
    private void setupServer() {
        setTitles("WMS Skener", "Pripojenie k serveru");
        body.addView(section("Adresa servera"));
        EditText u = Ui.field(this, "", false);
        u.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        u.setImeOptions(EditorInfo.IME_ACTION_GO);
        body.addView(u, new LinearLayout.LayoutParams(-1, dp(64)));
        Button go = Ui.primary(this, "Uložiť a pripojiť");
        Runnable save = () -> {
            String v = u.getText().toString().trim();
            if (v.isEmpty()) {
                msgWarn("Zadajte adresu servera.");
                return;
            }
            hideKeyboard();
            prefs.url(v);
            connect();
        };
        go.setOnClickListener(v -> save.run());
        u.setOnEditorActionListener((v, a, e) -> {
            save.run();
            return true;
        });
        body.addView(go);
        Button set = Ui.secondary(this, "Ďalšie nastavenia (čítačka)");
        set.setOnClickListener(v -> startActivity(new Intent(this, SettingsActivity.class)));
        body.addView(set);
        u.requestFocus();
    }

    /** Overí nový server; pri úspechu prejde na prihlásenie, inak adresu zahodí. */
    private void connect() {
        msgWarn("Pripájam sa k serveru…");
        get("brand", null, r -> {
            if ("cert".equals(r.optString("code"))) {
                offerTrust(this::connect);
                return;
            }
            if (r.optBoolean("ok") && r.has("brand")) {
                Brand.apply(prefs, r);
                recreate();
                return;
            }
            String err = r.optString("error", "");
            prefs.url("");
            msgErr("Na tejto adrese sa skener WMS nenašiel" + (err.isEmpty() ? "." : ": " + err)
                    + " Skontrolujte adresu (dá vám ju správca systému).");
        });
    }

    /**
     * Prihlásenie len PINom: zoznam ľudí priamo na obrazovke (ťuk → PIN).
     * Zoznam dostane len zaregistrované zariadenie; inak (a pre ľudí mimo
     * zoznamu) sa meno napíše raz a pokračuje sa PINom.
     */
    private void buildPinLogin() {
        body.addView(section("Kto sa prihlasuje?"));
        LinearLayout list = new LinearLayout(this);
        list.setOrientation(LinearLayout.VERTICAL);
        body.addView(list);
        TextView wait = Ui.text(this, "Načítavam zoznam…", 16, Ui.MUTED, false);
        list.addView(wait);
        get("users", null, r -> {
            list.removeAllViews();
            org.json.JSONArray a = r.optJSONArray("users");
            if (!r.optBoolean("ok") || a == null || a.length() == 0) {
                list.addView(Ui.text(this, "off".equals(r.optString("why")) ? "Zoznam mien správca vypol – napíšte meno nižšie."
                        : "Zoznam mien sa ukáže, keď sa na tomto zariadení raz prihlásite. Teraz napíšte meno nižšie.",
                        16, Ui.MUTED, false));
                return;
            }
            String last = prefs.lastLogin();
            for (int i = 0; i < a.length(); i++) {
                org.json.JSONObject o = a.optJSONObject(i);
                if (o == null) {
                    continue;
                }
                final String lg = o.optString("login");
                final String nm = o.optString("name", lg);
                Button b = lg.equals(last) ? Ui.primary(this, nm) : Ui.secondary(this, nm);
                b.setOnClickListener(v -> pinLogin(lg, nm));
                list.addView(b);
            }
        });

        body.addView(section("Iné meno"));
        login = Ui.field(this, "prihlasovacie meno", false);
        login.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS);
        login.setImeOptions(EditorInfo.IME_ACTION_GO);
        body.addView(login, new LinearLayout.LayoutParams(-1, dp(64)));
        Runnable typed = () -> {
            String l = login.getText().toString().trim();
            if (l.isEmpty()) {
                msgWarn("Napíšte prihlasovacie meno.");
                return;
            }
            hideKeyboard();
            pinLogin(l, l);
        };
        login.setOnEditorActionListener((v, x, e) -> {
            typed.run();
            return true;
        });
        Button cont = Ui.secondary(this, "Pokračovať na PIN");
        cont.setOnClickListener(v -> typed.run());
        body.addView(cont);

        TextView server = Ui.text(this, "Server: " + prefs.url(), 14, Ui.MUTED, false);
        server.setPadding(dp(2), dp(18), 0, 0);
        body.addView(server);
        Button set = Ui.secondary(this, "Nastavenia (server, čítačka)");
        set.setOnClickListener(v -> startActivity(new Intent(this, SettingsActivity.class)));
        body.addView(set);
        String msg = getIntent().getStringExtra("msg");
        if (msg != null && !msg.isEmpty()) {
            msgWarn(msg);
        }
    }

    /** Prihlásenie PINom (cielená číselná klávesnica). */
    private void pinLogin(String lg, String nm) {
        PinPad.show(this, nm, "Zadajte PIN (4 číslice).", true, null,
                (pin, pad) -> api.post("login", Api.o("login", lg, "pin", pin), r -> {
                    if ("cert".equals(r.optString("code"))) {
                        pad.close();
                        offerTrust(() -> pinLogin(lg, nm));
                        return;
                    }
                    if (!r.optBoolean("ok")) {
                        pad.error(r.optString("error", "Prihlásenie sa nepodarilo."));
                        return;
                    }
                    pad.close();
                    loggedIn(lg, r, pin);
                }));
    }

    private void loggedIn(String l, org.json.JSONObject r, String pin) {
        prefs.lastLogin(l);
        prefs.token(r.optString("token"));
        prefs.userName(r.optString("name"));
        Brand.apply(prefs, r);
        if (pass != null) {
            pass.setText("");
        }
        Runnable go = () -> {
            startActivity(new Intent(this, MenuActivity.class).addFlags(Intent.FLAG_ACTIVITY_CLEAR_TASK
                    | Intent.FLAG_ACTIVITY_NEW_TASK));
            finish();
        };
        if (r.optBoolean("pin_change") && pin != null && !pin.isEmpty()) {
            PinPad.change(this, api, pin, true, go);
            return;
        }
        go.run();
    }

    /** Zoznam ľudí zo systému – ťuknutím sa doplní meno, zostáva heslo. */
    private void pickUser() {
        get("users", null, r -> {
            org.json.JSONArray a = r.optJSONArray("users");
            if (!r.optBoolean("ok") || a == null || a.length() == 0) {
                msgWarn("off".equals(r.optString("why")) ? "Zoznam používateľov správca vypol – zadajte meno."
                        : "Zoznam sa zobrazí, keď sa na tomto zariadení raz prihlásite na sklad.");
                return;
            }
            Sheet sh = new Sheet(this).title("Kto sa prihlasuje?");
            for (int i = 0; i < a.length(); i++) {
                org.json.JSONObject o = a.optJSONObject(i);
                if (o == null) {
                    continue;
                }
                final String lg = o.optString("login");
                String nm = o.optString("name", lg);
                final boolean byPin = PinPad.has(o);
                sh.action("👤", nm, nm.equals(lg) ? "" : lg, Ui.INK, () -> {
                    login.setText(lg);
                    if (byPin) {
                        prefs.lastLogin(lg);
                        pinLogin(lg, nm);
                        return;
                    }
                    prefs.lastLogin(lg);
                    pass.setText("");
                    pass.requestFocus();
                    showKeyboard(pass);
                });
            }
            sh.secondary("Zavrieť", null).show();
        });
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (login == null || pass == null) {
            return;             // nastavenie servera alebo prihlásenie PINom
        }
        AppUpdater.check(this, prefs.url(), false);
        if (login.getText().length() > 0) {
            pass.requestFocus();
        } else {
            login.requestFocus();
        }
    }

    private void doLogin() {
        String l = login.getText().toString().trim();
        String p = pass.getText().toString();
        if (prefs.url().isEmpty()) {
            msgWarn("Najprv zadajte adresu servera v Nastaveniach.");
            startActivity(new Intent(this, SettingsActivity.class));
            return;
        }
        if (l.isEmpty() || p.isEmpty()) {
            msgWarn("Zadajte meno aj heslo.");
            return;
        }
        hideKeyboard();
        post("login", Api.o("login", l, "password", p), r -> {
            if ("cert".equals(r.optString("code"))) {
                offerTrust();          // server s vlastným certifikátom – ukázať odtlačok, nič neposielať
                return;
            }
            if (failed(r)) {
                return;
            }
            loggedIn(l, r, "");
        });
    }

    /**
     * Server má vlastný certifikát (napr. XAMPP v sklade). Prečíta sa len
     * certifikát (bez mena a hesla), ukáže sa jeho odtlačok a obsluha ho
     * porovná s odtlačkom na stránke Skenery na serveri. Po potvrdení
     * aplikácia verí presne tomuto certifikátu, nikomu inému.
     */
    private void offerTrust() {
        offerTrust(this::doLogin);
    }

    private void offerTrust(Runnable then) {
        final String base = prefs.url();
        msgWarn("Overujem certifikát servera…");
        new Thread(() -> {
            java.security.cert.X509Certificate c = null;
            String err = "";
            try {
                c = Tls.peek(base);
            } catch (Exception e) {
                err = e.getMessage() == null ? e.toString() : e.getMessage();
            }
            final java.security.cert.X509Certificate cert = c;
            final String fe = err;
            runOnUiThread(() -> {
                if (cert == null) {
                    msgErr("Certifikát servera sa nepodarilo prečítať" + (fe.isEmpty() ? "." : ": " + fe));
                    return;
                }
                final String fp = Tls.sha256(cert);
                final String key;
                try {
                    key = Tls.key(new java.net.URL(base));
                } catch (Exception e) {
                    msgErr("Neplatná adresa servera.");
                    return;
                }
                java.text.SimpleDateFormat df = new java.text.SimpleDateFormat("d.M.yyyy", java.util.Locale.ROOT);
                String subj = cert.getSubjectX500Principal().getName();
                new Sheet(this)
                        .title("Server má vlastný certifikát")
                        .text("Server " + key + " sa preukazuje certifikátom, ktorý nevydala verejná autorita "
                                + "(bežné pri serveri v sklade, napr. XAMPP).\n\n"
                                + "Porovnajte odtlačok s odtlačkom na serveri (Sklad → Skenery). Ak sedí, "
                                + "aplikácia bude odteraz veriť len tomuto certifikátu.\n\n"
                                + "Odtlačok SHA-256:\n" + fp + "\n\n"
                                + "Vydaný pre: " + subj + "\nPlatný do: " + df.format(cert.getNotAfter()))
                        .secondary("Zrušiť", () -> msgErr("Spojenie zrušené – certifikát servera nie je potvrdený."))
                        .primary("Odtlačok sedí – dôverovať", () -> {
                            prefs.certPin(key, fp);
                            msgOk("Certifikát servera je potvrdený.");
                            then.run();
                        })
                        .show();
            });
        }).start();
    }
}
