package fr.memorylane.app;

import android.content.Intent;
import android.content.pm.PackageInfo;
import android.net.Uri;
import android.os.Bundle;
import android.os.SystemClock;
import android.view.View;
import android.webkit.WebView;
import androidx.activity.EdgeToEdge;
import androidx.activity.OnBackPressedCallback;
import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts;
import androidx.core.content.IntentCompat;
import androidx.core.graphics.Insets;
import androidx.core.splashscreen.SplashScreen;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.webkit.WebViewCompat;
import com.getcapacitor.BridgeActivity;
import java.util.ArrayList;
import java.util.List;

/**
 * L'application MemoryLane : le site, plus ce qu'une page web ne peut pas faire
 * seule. Ici : les photos reçues par « Partager », les liens reçus par mail,
 * la touche Retour et les marges des barres du système.
 */
public class MainActivity extends BridgeActivity {

    /** Page d'envoi, qui reprend les fichiers partagés (cf. resources/js/utils/sharedFiles.js). */
    private static final String UPLOAD_PATH = "/media/upload?partage=1";
    /** Depuis l'accueil, Retour quitte l'application au lieu de remonter jusqu'à la connexion. */
    private static final String HOME_PATH = "/dashboard";

    /** Le style du site (Tailwind 4) demande au moins cette version du navigateur intégré. */
    private static final int MIN_WEBVIEW = 111;

    /** Connexion lente : au-delà, on montre la page en cours de chargement. */
    private static final long SPLASH_MAX_MS = 4000;

    private boolean restored;
    private volatile boolean pageVisible;

    /** Fichiers partagés en attente de la réponse à « autoriser le lieu des photos ». */
    private List<Uri> pendingShare = List.of();
    private final ActivityResultLauncher<String> locationPermission = registerForActivityResult(
        new ActivityResultContracts.RequestPermission(),
        granted -> receive(pendingShare) // refusé : les photos arrivent quand même, sans leur lieu
    );

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        // Écran recréé par Android : l'intention de départ a déjà été traitée.
        restored = savedInstanceState != null;
        // Le logo reste affiché jusqu'à la première page : pas d'écran vide entre les deux.
        long start = SystemClock.uptimeMillis();
        SplashScreen.installSplashScreen(this)
            .setKeepOnScreenCondition(() -> !pageVisible && SystemClock.uptimeMillis() - start < SPLASH_MAX_MS);
        registerPlugin(MemoryLanePlugin.class);
        super.onCreate(savedInstanceState);
        restored = false;
        EdgeToEdge.enable(this);
        if (bridge == null) {
            return; // pas de WebView sur ce téléphone : Capacitor affiche son message
        }

        WebView web = bridge.getWebView();
        bridge.setWebViewClient(new SiteWebViewClient(this, bridge));
        SiteWebChromeClient chrome = new SiteWebChromeClient(this, bridge);
        web.setWebChromeClient(chrome);
        SharedInbox.purge(this);
        web.setDownloadListener((url, agent, disposition, mime, length) -> Downloads.start(this, url, disposition, mime));

        PackageInfo webView = WebViewCompat.getCurrentWebViewPackage(this);
        if (webView != null && olderThan(webView.versionName, MIN_WEBVIEW)) {
            web.loadDataWithBaseURL(null, SiteWebViewClient.messagePage(this, R.string.webview_too_old,
                "https://play.google.com/store/apps/details?id=" + webView.packageName, R.string.update), "text/html", "utf-8", null);
        }

        View root = (View) web.getParent();
        Appearance.restore(this, root);
        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            Insets bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout());
            Insets keyboard = insets.getInsets(WindowInsetsCompat.Type.ime());
            view.setPadding(bars.left, bars.top, bars.right, Math.max(bars.bottom, keyboard.bottom));
            return WindowInsetsCompat.CONSUMED;
        });

        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                if (chrome.leaveFullscreen()) return;
                // La page d'abord : fermer la fenêtre, la feuille ou la photo ouverte.
                web.evaluateJavascript("!!(window.mlAppBack && window.mlAppBack())", handled -> {
                    if (!"true".equals(handled)) leavePage(web);
                });
            }
        });
    }

    private void leavePage(WebView web) {
        Uri page = web.getUrl() == null ? null : Uri.parse(web.getUrl());
        boolean home = page != null && HOME_PATH.equals(page.getPath());
        if (!home && web.canGoBack()) {
            web.goBack();
        } else {
            moveTaskToBack(true);
        }
    }

    /** Première page affichée (ou écran d'attente) : le logo de démarrage peut partir. */
    void onPageVisible() {
        pageVisible = true;
    }

    /** Appelée aussi au démarrage, par BridgeActivity.load(). */
    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        boolean fromHistory = intent != null && (intent.getFlags() & Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY) != 0;
        if (bridge == null || intent == null || restored || fromHistory || intent.getAction() == null) {
            return;
        }
        switch (intent.getAction()) {
            case Intent.ACTION_SEND, Intent.ACTION_SEND_MULTIPLE -> {
                List<Uri> uris = sharedUris(intent);
                // La Galerie remet l'adresse du système, dont Android retire le lieu
                // de prise de vue sans cette autorisation (Google Photos : inutile).
                // La question d'Android est large (« accéder aux photos ») : posée une seule fois.
                if (uris.stream().anyMatch(Photos::isMediaStore) && !Photos.canReadLocation(this) && Photos.firstRequest(this)) {
                    pendingShare = uris;
                    locationPermission.launch(Photos.LOCATION_PERMISSION);
                } else {
                    receive(uris);
                }
            }
            case Intent.ACTION_VIEW -> {
                Uri url = intent.getData();
                Uri site = Uri.parse(bridge.getServerUrl());
                if (url != null && "https".equals(url.getScheme()) && site.getHost() != null && site.getHost().equals(url.getHost())) {
                    open(url.toString());
                }
            }
            default -> { }
        }
    }

    private static boolean olderThan(String version, int major) {
        try {
            return Integer.parseInt(version.split("\\.")[0]) < major;
        } catch (RuntimeException e) { // numérotation inconnue (téléphone sans Google) : essayer
            return false;
        }
    }

    private void receive(List<Uri> uris) {
        pendingShare = List.of();
        if (uris.isEmpty()) return;
        SharedInbox.receive(this, uris);
        open(Uri.parse(bridge.getServerUrl()).buildUpon().encodedPath(null) + UPLOAD_PATH);
    }

    private void open(String url) {
        bridge.getWebView().post(() -> bridge.getWebView().loadUrl(url));
    }

    private static List<Uri> sharedUris(Intent intent) {
        List<Uri> uris = new ArrayList<>();
        if (Intent.ACTION_SEND.equals(intent.getAction())) {
            Uri one = IntentCompat.getParcelableExtra(intent, Intent.EXTRA_STREAM, Uri.class);
            if (one != null) uris.add(one);
        } else {
            List<Uri> many = IntentCompat.getParcelableArrayListExtra(intent, Intent.EXTRA_STREAM, Uri.class);
            if (many != null) uris.addAll(many);
        }
        uris.removeIf(uri -> uri == null);
        return uris;
    }
}
