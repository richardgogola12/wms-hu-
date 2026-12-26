package eu.rgogola.wms.scanner;

import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;

import java.nio.charset.StandardCharsets;
import java.security.KeyStore;

import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

/**
 * Šifrovanie prihlasovacieho tokenu kľúčom v Android Keystore.
 *
 * Kľúč sa nedá zo zariadenia vytiahnuť (ani zo zálohy, ani z kópie
 * súborov aplikácie) – token uložený v nastaveniach je bez neho
 * nepoužiteľný. Keď Keystore na niektorom (starom, poškodenom) zariadení
 * zlyhá, uloží sa token ako doteraz – v súkromných nastaveniach aplikácie,
 * kam iná aplikácia nevidí – aby sa obsluha vôbec dala prihlásiť.
 */
final class TokenVault {
    private static final String ALIAS = "wms_token_key";
    private static final String PREFIX = "k1:";

    private TokenVault() {
    }

    private static SecretKey key() throws Exception {
        KeyStore ks = KeyStore.getInstance("AndroidKeyStore");
        ks.load(null);
        KeyStore.Entry e = ks.getEntry(ALIAS, null);
        if (e instanceof KeyStore.SecretKeyEntry) {
            return ((KeyStore.SecretKeyEntry) e).getSecretKey();
        }
        KeyGenerator kg = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore");
        kg.init(new KeyGenParameterSpec.Builder(ALIAS, KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build());
        return kg.generateKey();
    }

    /** Zašifruje; pri chybe Keystore vráti token bez šifrovania (pozri vyššie). */
    static String seal(String plain) {
        if (plain == null || plain.isEmpty()) {
            return "";
        }
        try {
            Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
            c.init(Cipher.ENCRYPT_MODE, key());
            byte[] iv = c.getIV();
            byte[] ct = c.doFinal(plain.getBytes(StandardCharsets.UTF_8));
            byte[] all = new byte[iv.length + ct.length];
            System.arraycopy(iv, 0, all, 0, iv.length);
            System.arraycopy(ct, 0, all, iv.length, ct.length);
            return PREFIX + Base64.encodeToString(all, Base64.NO_WRAP);
        } catch (Exception e) {
            return plain;
        }
    }

    /** Odšifruje; staré nezašifrované tokeny (pred touto verziou) vráti, aby sa dali prešifrovať. */
    static String open(String stored) {
        if (stored == null || stored.isEmpty()) {
            return "";
        }
        if (!stored.startsWith(PREFIX)) {
            return stored.matches("[a-f0-9]{64}") ? stored : "";
        }
        try {
            byte[] all = Base64.decode(stored.substring(PREFIX.length()), Base64.NO_WRAP);
            if (all.length < 13) {
                return "";
            }
            Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
            c.init(Cipher.DECRYPT_MODE, key(), new GCMParameterSpec(128, all, 0, 12));
            return new String(c.doFinal(all, 12, all.length - 12), StandardCharsets.UTF_8);
        } catch (Exception e) {
            return "";
        }
    }
}
