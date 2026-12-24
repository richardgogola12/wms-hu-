package eu.rgogola.wms.scanner;

import android.content.Intent;
import android.os.Bundle;

import java.nio.charset.StandardCharsets;

/**
 * Vytiahne načítaný kód zo systémovej správy čítačky. Každý výrobca
 * ho posiela pod iným názvom – skúsia sa známe, prípadne názov
 * nastavený v Nastaveniach.
 */
final class ScanIntents {

    private static final String[] STRING_KEYS = {
            "com.symbol.datawedge.data_string",   // Zebra DataWedge
            "barcode_string",                      // Urovo
            "SCAN_BARCODE1",                       // Newland
            "data",                                // Honeywell
            "value",                               // iData, Seuic
            "scannerdata",
            "barcode",
            "barcodeData",
            "decode_rslt",
            "EXTRA_BARCODE_DECODING_DATA",
            "scan_result",
            "code"
    };

    private static final String[] BYTE_KEYS = {
            "barocode",                            // Urovo scan.rcv.message (preklep výrobcu)
            "barcode",
            "data"
    };

    private ScanIntents() {
    }

    static String extract(Intent intent, String customKey) {
        Bundle b = intent.getExtras();
        if (b == null) {
            return null;
        }
        if (customKey != null && !customKey.isEmpty()) {
            String v = asString(b.get(customKey), b);
            if (v != null) {
                return clean(v);
            }
        }
        for (String k : STRING_KEYS) {
            Object o = b.get(k);
            if (o instanceof String && !((String) o).isEmpty()) {
                return clean((String) o);
            }
        }
        for (String k : BYTE_KEYS) {
            Object o = b.get(k);
            if (o instanceof byte[]) {
                int len = b.getInt("length", ((byte[]) o).length);
                return clean(new String((byte[]) o, 0, Math.min(len, ((byte[]) o).length), StandardCharsets.UTF_8));
            }
        }
        return null;
    }

    private static String asString(Object o, Bundle b) {
        if (o instanceof String) {
            return (String) o;
        }
        if (o instanceof byte[]) {
            byte[] a = (byte[]) o;
            int len = b.getInt("length", a.length);
            return new String(a, 0, Math.min(len, a.length), StandardCharsets.UTF_8);
        }
        return null;
    }

    /** Bez koncového Enteru a riadiacich znakov. */
    private static String clean(String v) {
        return v.replaceAll("[\\u0000-\\u001F]+", "").trim();
    }
}
