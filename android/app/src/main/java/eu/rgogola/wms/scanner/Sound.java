package eu.rgogola.wms.scanner;

import android.content.Context;
import android.media.AudioManager;
import android.media.ToneGenerator;
import android.os.Build;
import android.os.VibrationEffect;
import android.os.Vibrator;

/**
 * Zvuky a vibrácie skenera podľa nastavení: úspech, upozornenie, chyba
 * a krátky klik pri stlačení spúšte. Hlasitosť a vypnutie sú v Nastaveniach.
 */
final class Sound {

    private static ToneGenerator tones;
    private static int tonesVol = -1;

    private Sound() {
    }

    static synchronized void play(Context c, String type) {
        Prefs p = new Prefs(c);
        long[] pattern;
        int tone;
        int ms;
        switch (type) {
            case "err":
                pattern = new long[]{0, 90, 70, 180};
                tone = ToneGenerator.TONE_CDMA_ABBR_REORDER;
                ms = 450;
                break;
            case "warn":
                pattern = new long[]{0, 50, 50, 50};
                tone = ToneGenerator.TONE_PROP_BEEP2;
                ms = 180;
                break;
            case "trigger":
                pattern = new long[]{0, 15};
                tone = ToneGenerator.TONE_PROP_ACK;
                ms = 40;
                break;
            default:
                pattern = new long[]{0, 40};
                tone = ToneGenerator.TONE_PROP_BEEP;
                ms = 90;
        }
        boolean trig = "trigger".equals(type);
        if (p.soundOn() && (!trig || p.triggerClick())) {
            try {
                int vol = p.soundVol();
                if (tones == null || tonesVol != vol) {
                    if (tones != null) {
                        tones.release();
                    }
                    tones = new ToneGenerator(AudioManager.STREAM_MUSIC, vol);
                    tonesVol = vol;
                }
                tones.startTone(tone, ms);
            } catch (RuntimeException ignored) {
                tones = null;
            }
        }
        if (p.vibrateOn() && (!trig || p.triggerClick())) {
            Vibrator v = (Vibrator) c.getSystemService(Context.VIBRATOR_SERVICE);
            if (v != null && v.hasVibrator()) {
                if (Build.VERSION.SDK_INT >= 26) {
                    v.vibrate(VibrationEffect.createWaveform(pattern, -1));
                } else {
                    v.vibrate(pattern, -1);
                }
            }
        }
    }
}
