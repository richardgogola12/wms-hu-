package eu.rgogola.wms.scanner;

import android.content.Context;
import android.content.SharedPreferences;

import java.text.SimpleDateFormat;
import java.util.ArrayDeque;
import java.util.Date;
import java.util.Locale;

/**
 * Denník posledných krokov skenera (150 záznamov) – pripojí sa k hláseniu
 * problému, aby správca videl, čo sa dialo. Heslá sa nezapisujú.
 */
final class Log {

    private static final int MAX = 150;
    private static final ArrayDeque<String> LINES = new ArrayDeque<>();
    private static SharedPreferences sp;
    private static final SimpleDateFormat F = new SimpleDateFormat("dd.MM HH:mm:ss", Locale.ROOT);

    private Log() {
    }

    static synchronized void init(Context c) {
        if (sp != null) {
            return;
        }
        sp = c.getApplicationContext().getSharedPreferences("rga_log", Context.MODE_PRIVATE);
        String all = sp.getString("log", "");
        if (!all.isEmpty()) {
            for (String l : all.split("\n")) {
                LINES.add(l);
            }
        }
    }

    static synchronized void add(String s) {
        String line = F.format(new Date()) + "  " + (s.length() > 300 ? s.substring(0, 300) : s).replace('\n', ' ');
        LINES.add(line);
        while (LINES.size() > MAX) {
            LINES.removeFirst();
        }
        if (sp != null) {
            sp.edit().putString("log", text()).apply();
        }
    }

    static synchronized String text() {
        return android.text.TextUtils.join("\n", LINES);
    }

    static synchronized int count() {
        return LINES.size();
    }
}
