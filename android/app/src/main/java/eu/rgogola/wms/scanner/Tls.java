package eu.rgogola.wms.scanner;

import java.net.HttpURLConnection;
import java.net.URL;
import java.security.KeyStore;
import java.security.MessageDigest;
import java.security.cert.CertificateException;
import java.security.cert.X509Certificate;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;

import javax.net.ssl.HostnameVerifier;
import javax.net.ssl.HttpsURLConnection;
import javax.net.ssl.SSLContext;
import javax.net.ssl.SSLSocket;
import javax.net.ssl.SSLSocketFactory;
import javax.net.ssl.TrustManager;
import javax.net.ssl.TrustManagerFactory;
import javax.net.ssl.X509TrustManager;

/**
 * Server s vlastným certifikátom (sklad v lokálnej sieti, XAMPP, …).
 *
 * Bežne platí len certifikát, ktorému telefón verí (verejná alebo firemná
 * certifikačná autorita). Server s vlastným (self-signed) certifikátom sa
 * dá pridať „pripnutím": aplikácia ukáže odtlačok SHA-256 certifikátu,
 * obsluha ho porovná s odtlačkom na stránke Skenery na serveri a potvrdí.
 * Odvtedy aplikácia tomuto serveru verí – ale LEN tomuto presnému
 * certifikátu. Keby sa niekto v sieti vydával za server (iný certifikát),
 * spojenie sa odmietne. Nešifrované http:// sa nepovolí nikdy.
 */
final class Tls {
    private Tls() {
    }

    /** Certifikát, ktorý server poslal pri odmietnutom spojení (na zobrazenie a potvrdenie). */
    static final class Untrusted extends CertificateException {
        final X509Certificate cert;

        Untrusted(X509Certificate cert, Throwable cause) {
            super("Server používa certifikát, ktorému telefón neverí.", cause);
            this.cert = cert;
        }
    }

    private static final Map<String, SSLSocketFactory> CACHE = new HashMap<>();

    static String key(URL u) {
        int port = u.getPort() > 0 ? u.getPort() : 443;
        return u.getHost().toLowerCase(Locale.ROOT) + ":" + port;
    }

    static String sha256(X509Certificate c) {
        try {
            byte[] d = MessageDigest.getInstance("SHA-256").digest(c.getEncoded());
            StringBuilder sb = new StringBuilder();
            for (int i = 0; i < d.length; i++) {
                if (i > 0) {
                    sb.append(':');
                }
                sb.append(String.format(Locale.ROOT, "%02X", d[i]));
            }
            return sb.toString();
        } catch (Exception e) {
            return "";
        }
    }

    private static X509TrustManager systemTm() throws Exception {
        TrustManagerFactory f = TrustManagerFactory.getInstance(TrustManagerFactory.getDefaultAlgorithm());
        f.init((KeyStore) null);
        for (TrustManager t : f.getTrustManagers()) {
            if (t instanceof X509TrustManager) {
                return (X509TrustManager) t;
            }
        }
        throw new IllegalStateException("bez TrustManagera");
    }

    /** Systémová dôvera + presne pripnutý certifikát pre tento server. */
    private static synchronized SSLSocketFactory factory(final String pin) throws Exception {
        SSLSocketFactory f = CACHE.get(pin);
        if (f != null) {
            return f;
        }
        final X509TrustManager sys = systemTm();
        X509TrustManager tm = new X509TrustManager() {
            @Override
            public void checkClientTrusted(X509Certificate[] chain, String auth) throws CertificateException {
                sys.checkClientTrusted(chain, auth);
            }

            @Override
            public void checkServerTrusted(X509Certificate[] chain, String auth) throws CertificateException {
                try {
                    sys.checkServerTrusted(chain, auth);
                } catch (CertificateException e) {
                    if (chain != null && chain.length > 0 && !pin.isEmpty() && pin.equals(sha256(chain[0]))) {
                        return;                 // pripnutý certifikát tohto servera
                    }
                    throw new Untrusted(chain != null && chain.length > 0 ? chain[0] : null, e);
                }
            }

            @Override
            public X509Certificate[] getAcceptedIssuers() {
                return sys.getAcceptedIssuers();
            }
        };
        SSLContext ctx = SSLContext.getInstance("TLS");
        ctx.init(null, new TrustManager[]{tm}, null);
        f = ctx.getSocketFactory();
        CACHE.put(pin, f);
        return f;
    }

    /**
     * Pripraví HTTPS spojenie na server z nastavení: ak má server pripnutý
     * certifikát, prijme ho (aj keď meno v certifikáte nesedí s IP adresou).
     */
    static void apply(HttpURLConnection c, Prefs prefs) {
        if (!(c instanceof HttpsURLConnection)) {
            return;
        }
        final String pin = prefs.certPin(key(c.getURL()));
        if (pin.isEmpty()) {
            return;          // bežná systémová dôvera
        }
        try {
            HttpsURLConnection h = (HttpsURLConnection) c;
            h.setSSLSocketFactory(factory(pin));
            final HostnameVerifier def = HttpsURLConnection.getDefaultHostnameVerifier();
            h.setHostnameVerifier((host, session) -> {
                if (def.verify(host, session)) {
                    return true;
                }
                try {
                    java.security.cert.Certificate[] pc = session.getPeerCertificates();
                    return pc.length > 0 && pc[0] instanceof X509Certificate && pin.equals(sha256((X509Certificate) pc[0]));
                } catch (Exception e) {
                    return false;
                }
            });
        } catch (Exception ignored) {
            // zostane systémová dôvera
        }
    }

    /** Je chyba spojenia nedôveryhodný certifikát? Vráti ho, inak null. */
    static X509Certificate untrusted(Throwable e) {
        for (Throwable t = e; t != null; t = t.getCause()) {
            if (t instanceof Untrusted && ((Untrusted) t).cert != null) {
                return ((Untrusted) t).cert;
            }
        }
        return null;
    }

    /** Je chyba spojenia problém s certifikátom (bez ohľadu na to, či ho poznáme)? */
    static boolean isCertError(Throwable e) {
        for (Throwable t = e; t != null; t = t.getCause()) {
            if (t instanceof java.security.cert.CertPathValidatorException || t instanceof CertificateException
                    || t instanceof javax.net.ssl.SSLPeerUnverifiedException) {
                return true;
            }
        }
        return false;
    }

    /**
     * Prečíta certifikát servera len z úvodu šifrovaného spojenia – nič sa
     * neposiela (ani meno, ani heslo). Na zobrazenie odtlačku pred potvrdením.
     */
    static X509Certificate peek(String url) throws Exception {
        URL u = new URL(url);
        final X509Certificate[] got = new X509Certificate[1];
        TrustManager grab = new X509TrustManager() {
            @Override
            public void checkClientTrusted(X509Certificate[] chain, String auth) {
            }

            @Override
            public void checkServerTrusted(X509Certificate[] chain, String auth) throws CertificateException {
                if (chain != null && chain.length > 0) {
                    got[0] = chain[0];
                }
                throw new CertificateException("len čítanie certifikátu");
            }

            @Override
            public X509Certificate[] getAcceptedIssuers() {
                return new X509Certificate[0];
            }
        };
        SSLContext ctx = SSLContext.getInstance("TLS");
        ctx.init(null, new TrustManager[]{grab}, null);
        int port = u.getPort() > 0 ? u.getPort() : 443;
        try (SSLSocket s = (SSLSocket) ctx.getSocketFactory().createSocket()) {
            s.connect(new java.net.InetSocketAddress(u.getHost(), port), 8000);
            s.setSoTimeout(8000);
            try {
                s.startHandshake();
            } catch (Exception ignored) {
                // zámerne – spojenie sa po prečítaní certifikátu preruší
            }
        }
        return got[0];
    }
}
