package eu.rgogola.wms.scanner;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.graphics.drawable.GradientDrawable;
import android.media.Image;
import android.os.Handler;
import android.os.Looper;
import android.view.Gravity;
import android.view.MotionEvent;
import android.view.ScaleGestureDetector;
import android.view.View;
import android.view.ViewGroup;
import android.widget.FrameLayout;
import android.widget.TextView;

import androidx.camera.core.Camera;
import androidx.camera.core.CameraSelector;
import androidx.camera.core.ExperimentalGetImage;
import androidx.camera.core.ImageAnalysis;
import androidx.camera.core.ImageProxy;
import androidx.camera.core.Preview;
import androidx.camera.lifecycle.ProcessCameraProvider;
import androidx.camera.view.PreviewView;
import androidx.lifecycle.LifecycleOwner;

import com.google.common.util.concurrent.ListenableFuture;
import com.google.mlkit.vision.barcode.BarcodeScanner;
import com.google.mlkit.vision.barcode.BarcodeScanning;
import com.google.mlkit.vision.barcode.common.Barcode;
import com.google.mlkit.vision.common.InputImage;

import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * KAMERA V BUBLINE
 *
 * Plávajúce okno s kamerou nad každou obrazovkou so skenovaním. Kód
 * prečíta samo, bez stláčania. Bublina sa dá posúvať (ťahať za okno),
 * zväčšovať a zmenšovať (rohový úchyt vpravo dole alebo dvoma prstami),
 * zapnúť svetlo a zbaliť do malého tlačidla. Poloha, veľkosť a svetlo
 * sa pamätajú.
 */
final class CameraBubble {

    interface OnCode {
        void code(String c);
    }

    static final int REQ_CAMERA = 41;

    private final Activity act;
    private final Prefs prefs;
    private final OnCode onCode;
    private final FrameLayout layer;
    private final Handler ui = new Handler(Looper.getMainLooper());

    private FrameLayout bubble;
    private PreviewView preview;
    private TextView torchBtn;
    private TextView permBtn;
    private TextView mini;
    private View frame;

    private ProcessCameraProvider provider;
    private Camera camera;
    private ExecutorService analyzerExec;
    private BarcodeScanner scanner;
    private boolean resumed;
    private String lastCode = "";
    private long lastAt;
    private long pauseUntil;

    CameraBubble(Activity act, Prefs prefs, FrameLayout layer, OnCode onCode) {
        this.act = act;
        this.prefs = prefs;
        this.layer = layer;
        this.onCode = onCode;
        build();
    }

    private int dp(float v) {
        return Ui.dp(act, v);
    }

    @SuppressLint("ClickableViewAccessibility")
    private void build() {
        /* ---- rozbalená bublina ---- */
        bubble = new FrameLayout(act);
        GradientDrawable bg = Ui.round(act, Color.BLACK, 18, Ui.INK);
        bg.setStroke(dp(3), Ui.INK);
        bubble.setBackground(bg);
        bubble.setClipToOutline(true);
        bubble.setElevation(dp(10));
        bubble.setPadding(dp(3), dp(3), dp(3), dp(3));

        preview = new PreviewView(act);
        preview.setScaleType(PreviewView.ScaleType.FILL_CENTER);
        preview.setImplementationMode(PreviewView.ImplementationMode.COMPATIBLE);
        bubble.addView(preview, BaseActivity.match());

        /* zelený rámik po úspešnom skene */
        frame = new View(act);
        GradientDrawable fr = new GradientDrawable();
        fr.setColor(Color.TRANSPARENT);
        fr.setStroke(dp(6), Color.parseColor("#2EC26A"));
        fr.setCornerRadius(dp(14));
        frame.setBackground(fr);
        frame.setVisibility(View.GONE);
        bubble.addView(frame, BaseActivity.match());

        /* čiara cieľa */
        View aim = new View(act);
        aim.setBackgroundColor(Color.parseColor("#CCE8690B"));
        FrameLayout.LayoutParams ap = new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(2), Gravity.CENTER);
        ap.leftMargin = dp(16);
        ap.rightMargin = dp(16);
        bubble.addView(aim, ap);

        torchBtn = roundBtn("☀", 22);
        torchBtn.setOnClickListener(v -> setTorch(!prefs.torch()));
        FrameLayout.LayoutParams tp = new FrameLayout.LayoutParams(dp(46), dp(46), Gravity.TOP | Gravity.START);
        tp.setMargins(dp(6), dp(6), 0, 0);
        bubble.addView(torchBtn, tp);

        TextView minBtn = roundBtn("−", 26);
        minBtn.setOnClickListener(v -> setMinimized(true));
        FrameLayout.LayoutParams mp = new FrameLayout.LayoutParams(dp(46), dp(46), Gravity.TOP | Gravity.END);
        mp.setMargins(0, dp(6), dp(6), 0);
        bubble.addView(minBtn, mp);

        /* priehľadnosť: každé ťuknutie o krok, dlhé podržanie = späť na plnú */
        TextView alphaBtn = roundBtn("◐", 22);
        alphaBtn.setContentDescription("Priehľadnosť");
        alphaBtn.setOnClickListener(v -> {
            int a = prefs.bubbleAlpha() - 15;
            if (a < 30) {
                a = 100;
            }
            prefs.bubbleAlpha(a);
            applyAlpha();
            Ui.toast(act, "Priehľadnosť kamery " + (100 - prefs.bubbleAlpha()) + " %");
        });
        alphaBtn.setOnLongClickListener(v -> {
            prefs.bubbleAlpha(100);
            applyAlpha();
            return true;
        });
        FrameLayout.LayoutParams alp = new FrameLayout.LayoutParams(dp(46), dp(46), Gravity.BOTTOM | Gravity.START);
        alp.setMargins(dp(4), 0, 0, dp(4));
        bubble.addView(alphaBtn, alp);

        TextView resize = roundBtn("⤡", 22);
        FrameLayout.LayoutParams rp = new FrameLayout.LayoutParams(dp(46), dp(46), Gravity.BOTTOM | Gravity.END);
        rp.setMargins(0, 0, dp(4), dp(4));
        bubble.addView(resize, rp);

        permBtn = Ui.text(act, "Povoliť kameru", 17, Color.WHITE, true);
        permBtn.setGravity(Gravity.CENTER);
        permBtn.setBackground(Ui.press(act, Ui.INK, 12, 0));
        permBtn.setPadding(dp(12), dp(10), dp(12), dp(10));
        permBtn.setOnClickListener(v -> act.requestPermissions(new String[]{Manifest.permission.CAMERA}, REQ_CAMERA));
        bubble.addView(permBtn, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT,
                ViewGroup.LayoutParams.WRAP_CONTENT, Gravity.CENTER));

        /* posun: ťahanie za bublinu */
        final float[] d = new float[4];
        ScaleGestureDetector pinch = new ScaleGestureDetector(act, new ScaleGestureDetector.SimpleOnScaleGestureListener() {
            @Override
            public boolean onScale(ScaleGestureDetector g) {
                FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
                applySize(Math.round(lp.width * g.getScaleFactor()), Math.round(lp.height * g.getScaleFactor()));
                return true;
            }

            @Override
            public void onScaleEnd(ScaleGestureDetector g) {
                save();
            }
        });
        bubble.setOnTouchListener((v, e) -> {
            pinch.onTouchEvent(e);
            if (e.getPointerCount() > 1) {
                return true;
            }
            FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
            switch (e.getActionMasked()) {
                case MotionEvent.ACTION_DOWN:
                    d[0] = e.getRawX();
                    d[1] = e.getRawY();
                    d[2] = lp.leftMargin;
                    d[3] = lp.topMargin;
                    return true;
                case MotionEvent.ACTION_MOVE:
                    if (!pinch.isInProgress()) {
                        move(Math.round(d[2] + e.getRawX() - d[0]), Math.round(d[3] + e.getRawY() - d[1]));
                    }
                    return true;
                case MotionEvent.ACTION_UP:
                    save();
                    return true;
                default:
                    return true;
            }
        });

        /* zmena veľkosti: rohový úchyt */
        final float[] r = new float[4];
        resize.setOnTouchListener((v, e) -> {
            FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
            switch (e.getActionMasked()) {
                case MotionEvent.ACTION_DOWN:
                    r[0] = e.getRawX();
                    r[1] = e.getRawY();
                    r[2] = lp.width;
                    r[3] = lp.height;
                    return true;
                case MotionEvent.ACTION_MOVE:
                    applySize(Math.round(r[2] + e.getRawX() - r[0]), Math.round(r[3] + e.getRawY() - r[1]));
                    return true;
                case MotionEvent.ACTION_UP:
                    save();
                    return true;
                default:
                    return true;
            }
        });

        /* ---- zbalená bublina: malé tlačidlo ---- */
        mini = Ui.text(act, "📷", 26, Color.WHITE, false);
        mini.setGravity(Gravity.CENTER);
        GradientDrawable mb = new GradientDrawable();
        mb.setShape(GradientDrawable.OVAL);
        mb.setColor(Ui.INK);
        mb.setStroke(dp(3), Ui.MARK);
        mini.setBackground(mb);
        mini.setElevation(dp(10));
        mini.setContentDescription("Kamera");
        final float[] m = new float[5];
        mini.setOnTouchListener((v, e) -> {
            FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) mini.getLayoutParams();
            switch (e.getActionMasked()) {
                case MotionEvent.ACTION_DOWN:
                    m[0] = e.getRawX();
                    m[1] = e.getRawY();
                    m[2] = lp.leftMargin;
                    m[3] = lp.topMargin;
                    m[4] = 0;
                    return true;
                case MotionEvent.ACTION_MOVE:
                    float dx = e.getRawX() - m[0], dy = e.getRawY() - m[1];
                    if (Math.abs(dx) + Math.abs(dy) > dp(8)) {
                        m[4] = 1;
                    }
                    lp.leftMargin = clamp(Math.round(m[2] + dx), 0, layer.getWidth() - dp(64));
                    lp.topMargin = clamp(Math.round(m[3] + dy), 0, layer.getHeight() - dp(64));
                    mini.setLayoutParams(lp);
                    return true;
                case MotionEvent.ACTION_UP:
                    if (m[4] == 0) {
                        setMinimized(false);
                    }
                    return true;
                default:
                    return true;
            }
        });

        layer.addView(bubble, new FrameLayout.LayoutParams(dp(220), dp(160)));
        layer.addView(mini, new FrameLayout.LayoutParams(dp(64), dp(64)));
        layer.post(this::place);
    }

    private TextView roundBtn(String s, float sp) {
        TextView t = Ui.text(act, s, sp, Color.WHITE, true);
        t.setGravity(Gravity.CENTER);
        GradientDrawable g = new GradientDrawable();
        g.setShape(GradientDrawable.OVAL);
        g.setColor(Color.parseColor("#99000000"));
        t.setBackground(g);
        return t;
    }

    private static int clamp(int v, int lo, int hi) {
        return Math.max(lo, Math.min(v, Math.max(lo, hi)));
    }

    /** Úvodné umiestnenie podľa uloženia (inak vpravo dole). */
    private void place() {
        int W = layer.getWidth(), H = layer.getHeight();
        int[] s = prefs.bubbleRect();
        int w = s[2] > 0 ? s[2] : Math.min(dp(240), W / 2 + dp(40));
        int h = s[3] > 0 ? s[3] : Math.round(w * 0.72f);
        FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
        lp.width = clamp(w, dp(130), W);
        lp.height = clamp(h, dp(100), Math.round(H * 0.8f));
        lp.leftMargin = s[0] >= 0 ? clamp(s[0], 0, W - lp.width) : W - lp.width - dp(12);
        lp.topMargin = s[1] >= 0 ? clamp(s[1], 0, H - lp.height) : H - lp.height - dp(110);
        bubble.setLayoutParams(lp);
        FrameLayout.LayoutParams mp = (FrameLayout.LayoutParams) mini.getLayoutParams();
        mp.leftMargin = W - dp(64) - dp(12);
        mp.topMargin = H - dp(64) - dp(110);
        mini.setLayoutParams(mp);
        showState();
    }

    private void move(int x, int y) {
        FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
        lp.leftMargin = clamp(x, 0, layer.getWidth() - lp.width);
        lp.topMargin = clamp(y, 0, layer.getHeight() - lp.height);
        bubble.setLayoutParams(lp);
    }

    private void applySize(int w, int h) {
        FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
        lp.width = clamp(w, dp(130), layer.getWidth() - lp.leftMargin);
        lp.height = clamp(h, dp(100), layer.getHeight() - lp.topMargin);
        bubble.setLayoutParams(lp);
    }

    private void save() {
        FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) bubble.getLayoutParams();
        prefs.bubbleRect(lp.leftMargin, lp.topMargin, lp.width, lp.height);
    }

    private void showState() {
        boolean min = prefs.bubbleMin();
        bubble.setVisibility(min ? View.GONE : View.VISIBLE);
        mini.setVisibility(min ? View.VISIBLE : View.GONE);
        boolean perm = act.checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED;
        permBtn.setVisibility(perm ? View.GONE : View.VISIBLE);
        torchBtn.setTextColor(prefs.torch() ? Ui.MARK : Color.WHITE);
        applyAlpha();
    }

    void applyAlpha() {
        bubble.setAlpha(prefs.bubbleAlpha() / 100f);
    }

    void setMinimized(boolean min) {
        prefs.bubbleMin(min);
        showState();
        if (min) {
            stop();
        } else {
            start();
        }
    }

    private void setTorch(boolean on) {
        prefs.torch(on);
        showState();
        if (camera != null && camera.getCameraInfo().hasFlashUnit()) {
            camera.getCameraControl().enableTorch(on);
        } else if (on) {
            Ui.toast(act, "Toto zariadenie nemá svetlo pri kamere.");
        }
    }

    /* ---------------- kamera ---------------- */

    void onResume() {
        resumed = true;
        showState();
        start();
    }

    void onPause() {
        resumed = false;
        stop();
    }

    void onPermission() {
        showState();
        start();
    }

    private void start() {
        if (!resumed || prefs.bubbleMin()
                || act.checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            return;
        }
        ListenableFuture<ProcessCameraProvider> f = ProcessCameraProvider.getInstance(act);
        f.addListener(() -> {
            try {
                provider = f.get();
                bind();
            } catch (Exception e) {
                Ui.toast(act, "Kameru sa nepodarilo spustiť: " + e.getMessage());
            }
        }, androidx.core.content.ContextCompat.getMainExecutor(act));
    }

    @ExperimentalGetImage
    private void analyze(ImageProxy img) {
        Image media = img.getImage();
        if (media == null || System.currentTimeMillis() < pauseUntil) {
            img.close();
            return;
        }
        InputImage in = InputImage.fromMediaImage(media, img.getImageInfo().getRotationDegrees());
        scanner.process(in)
                .addOnSuccessListener(list -> found(list))
                .addOnCompleteListener(t -> img.close());
    }

    @androidx.annotation.OptIn(markerClass = ExperimentalGetImage.class)
    private void bind() {
        if (provider == null || !resumed || prefs.bubbleMin()) {
            return;
        }
        provider.unbindAll();
        if (scanner == null) {
            scanner = BarcodeScanning.getClient();
        }
        if (analyzerExec == null) {
            analyzerExec = Executors.newSingleThreadExecutor();
        }
        Preview pv = new Preview.Builder().build();
        pv.setSurfaceProvider(preview.getSurfaceProvider());
        ImageAnalysis an = new ImageAnalysis.Builder()
                .setBackpressureStrategy(ImageAnalysis.STRATEGY_KEEP_ONLY_LATEST)
                .build();
        an.setAnalyzer(analyzerExec, this::analyze);
        try {
            camera = provider.bindToLifecycle((LifecycleOwner) act, CameraSelector.DEFAULT_BACK_CAMERA, pv, an);
            if (prefs.torch() && camera.getCameraInfo().hasFlashUnit()) {
                camera.getCameraControl().enableTorch(true);
            }
        } catch (Exception e) {
            Ui.toast(act, "Kamera nie je dostupná: " + e.getMessage());
        }
    }

    private void found(List<Barcode> list) {
        if (list == null || list.isEmpty()) {
            return;
        }
        String v = list.get(0).getRawValue();
        if (v == null || v.trim().isEmpty()) {
            return;
        }
        String code = v.trim();
        long now = System.currentTimeMillis();
        if (code.equals(lastCode) && now - lastAt < 2500) {
            return;   // ten istý kód stále pred kamerou
        }
        lastCode = code;
        lastAt = now;
        pauseUntil = now + 700;
        ui.post(() -> {
            frame.setVisibility(View.VISIBLE);
            ui.postDelayed(() -> frame.setVisibility(View.GONE), 450);
            onCode.code(code);
        });
    }

    private void stop() {
        if (provider != null) {
            provider.unbindAll();
        }
        camera = null;
    }

    void destroy() {
        stop();
        if (analyzerExec != null) {
            analyzerExec.shutdown();
        }
        if (scanner != null) {
            scanner.close();
        }
    }
}
