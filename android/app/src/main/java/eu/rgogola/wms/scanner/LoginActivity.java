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
                }
            });
        }
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(dp(84), dp(84));
        lp.gravity = android.view.Gravity.CENTER_HORIZONTAL;
        lp.topMargin = dp(12);
        lp.bottomMargin = dp(12);
        body.addView(logo, lp);

        body.addView(section("Prihlasovacie meno"));
        login = Ui.field(this, "meno alebo e-mail", false);
        login.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_VISIBLE_PASSWORD);
        login.setText(prefs.lastLogin());
        body.addView(login, new LinearLayout.LayoutParams(-1, dp(64)));

        body.addView(section("Heslo"));
        pass = Ui.field(this, "heslo", false);
        pass.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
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
        if (prefs.url().isEmpty()) {
            msgWarn("Najprv zadajte adresu servera – Nastavenia (server, čítačka). Adresu vám dá správca systému.");
        } else if (msg != null && !msg.isEmpty()) {
            msgWarn(msg);
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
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
            prefs.lastLogin(l);
            prefs.token(r.optString("token"));
            prefs.userName(r.optString("name"));
            Brand.apply(prefs, r);
            pass.setText("");
            startActivity(new Intent(this, MenuActivity.class).addFlags(Intent.FLAG_ACTIVITY_CLEAR_TASK
                    | Intent.FLAG_ACTIVITY_NEW_TASK));
            finish();
        });
    }

    /**
     * Server má vlastný certifikát (napr. XAMPP v sklade). Prečíta sa len
     * certifikát (bez mena a hesla), ukáže sa jeho odtlačok a obsluha ho
     * porovná s odtlačkom na stránke Skenery na serveri. Po potvrdení
     * aplikácia verí presne tomuto certifikátu, nikomu inému.
     */
    private void offerTrust() {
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
                            msgOk("Certifikát servera je potvrdený. Prihlasujem…");
                            doLogin();
                        })
                        .show();
            });
        }).start();
    }
}
