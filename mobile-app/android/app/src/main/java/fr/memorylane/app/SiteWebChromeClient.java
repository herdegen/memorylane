package fr.memorylane.app;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.ClipData;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowManager;
import android.webkit.ValueCallback;
import android.webkit.WebView;
import android.widget.FrameLayout;
import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts.StartActivityForResult;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import com.getcapacitor.Bridge;
import com.getcapacitor.BridgeWebChromeClient;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;

/**
 * « Choisir dans mes photos ».
 *
 * Le sélecteur d'Android efface le lieu de prise de vue des photos qu'il
 * remet, et remplace leur nom par un numéro. Celui de Google Photos remet
 * l'original : on l'ouvre quand il est là, sinon le sélecteur habituel.
 */
class SiteWebChromeClient extends BridgeWebChromeClient {

    private static final String GOOGLE_PHOTOS = "com.google.android.apps.photos";

    private final ActivityResultLauncher<Intent> photos;
    private final MainActivity activity;
    private ValueCallback<Uri[]> waiting;
    private FrameLayout fullscreen;
    private CustomViewCallback fullscreenCallback;

    /** À créer avant l'affichage de l'écran (Android refuse un « launcher » tardif). */
    SiteWebChromeClient(MainActivity activity, Bridge bridge) {
        super(bridge);
        this.activity = activity;
        photos = activity.registerForActivityResult(new StartActivityForResult(), result -> {
            ValueCallback<Uri[]> callback = waiting;
            waiting = null;
            if (callback == null) return;
            Uri[] chosen = result.getResultCode() == Activity.RESULT_OK ? chosen(result.getData()) : null;
            callback.onReceiveValue(chosen);
        });
    }

    @Override
    public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
        String[] types = params.getAcceptTypes();
        boolean onlyPhotos = types.length > 0
            && Arrays.stream(types).allMatch(type -> type.startsWith("image/") || type.startsWith("video/"));
        if (!onlyPhotos || params.isCaptureEnabled()) {
            return super.onShowFileChooser(view, callback, params);
        }

        Intent intent = new Intent(Intent.ACTION_GET_CONTENT)
            .setPackage(GOOGLE_PHOTOS)
            .addCategory(Intent.CATEGORY_OPENABLE)
            .setType(types.length == 1 ? types[0] : "*/*")
            .putExtra(Intent.EXTRA_MIME_TYPES, types)
            .putExtra(Intent.EXTRA_ALLOW_MULTIPLE, params.getMode() == FileChooserParams.MODE_OPEN_MULTIPLE);
        if (waiting != null) waiting.onReceiveValue(null);
        waiting = callback;
        try {
            photos.launch(intent);
            return true;
        } catch (ActivityNotFoundException e) { // Google Photos absent ou désactivé
            waiting = null;
            return super.onShowFileChooser(view, callback, params);
        }
    }

    /** Vidéo ou diaporama en plein écran (Capacitor ne le gère pas : rien ne s'afficherait). */
    @Override
    public void onShowCustomView(View view, CustomViewCallback callback) {
        if (fullscreen != null) {
            callback.onCustomViewHidden();
            return;
        }
        fullscreen = new FrameLayout(activity);
        fullscreen.setBackgroundColor(Color.BLACK);
        fullscreen.addView(view, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        fullscreenCallback = callback;
        ((ViewGroup) activity.getWindow().getDecorView()).addView(fullscreen);
        WindowInsetsControllerCompat bars = bars();
        bars.setSystemBarsBehavior(WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE);
        bars.hide(WindowInsetsCompat.Type.systemBars());
        activity.getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
    }

    @Override
    public void onHideCustomView() {
        if (fullscreen == null) return;
        fullscreen.removeAllViews();
        ((ViewGroup) activity.getWindow().getDecorView()).removeView(fullscreen);
        fullscreen = null;
        bars().show(WindowInsetsCompat.Type.systemBars());
        activity.getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        fullscreenCallback.onCustomViewHidden();
        fullscreenCallback = null;
    }

    /** Touche Retour : quitte le plein écran s'il y en a un. */
    boolean leaveFullscreen() {
        if (fullscreen == null) return false;
        onHideCustomView();
        return true;
    }

    private WindowInsetsControllerCompat bars() {
        return WindowCompat.getInsetsController(activity.getWindow(), activity.getWindow().getDecorView());
    }

    private static Uri[] chosen(Intent data) {
        if (data == null) return null;
        List<Uri> uris = new ArrayList<>();
        ClipData clip = data.getClipData();
        for (int i = 0; clip != null && i < clip.getItemCount(); i++) {
            if (clip.getItemAt(i).getUri() != null) uris.add(clip.getItemAt(i).getUri());
        }
        if (uris.isEmpty() && data.getData() != null) uris.add(data.getData());
        return uris.isEmpty() ? null : uris.toArray(new Uri[0]);
    }
}
