package fr.memorylane.app;

import android.content.ActivityNotFoundException;
import android.content.Context;
import android.content.Intent;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import android.text.TextUtils;
import android.webkit.HttpAuthHandler;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebView;
import com.getcapacitor.Bridge;
import com.getcapacitor.BridgeWebViewClient;

/**
 * Navigation : téléchargements confiés à Android, et page d'attente quand la
 * connexion manque. (L'option errorPath de Capacitor ne convient pas : elle
 * remplace aussi les pages 403 et 404 du site.)
 */
class SiteWebViewClient extends BridgeWebViewClient {

    private static final long RETRY_MS = 10_000;
    private static final String APK_PATH = "/application";

    private final MainActivity activity;
    private final Handler handler = new Handler(Looper.getMainLooper());

    SiteWebViewClient(MainActivity activity, Bridge bridge) {
        super(bridge);
        this.activity = activity;
    }

    @Override
    public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
        handler.removeCallbacksAndMessages(null); // « Réessayer » ou départ ailleurs
        Uri url = request.getUrl();
        if (request.isForMainFrame() && !Config.isSite(url) && Downloads.isStorageDownload(url)) {
            Downloads.start(activity, url.toString(), Downloads.disposition(url), null);
            return true;
        }
        // Nouvelle version de l'application : le navigateur sait la télécharger et l'installer.
        if (Config.isSite(url) && APK_PATH.equals(url.getPath())) {
            openInBrowser(url);
            return true;
        }
        return super.shouldOverrideUrlLoading(view, request);
    }

    /** Sans passer par « ouvrir avec » : nos propres liens reviendraient dans l'application. */
    private void openInBrowser(Uri url) {
        Intent browser = Intent.makeMainSelectorActivity(Intent.ACTION_MAIN, Intent.CATEGORY_APP_BROWSER).setData(url);
        try {
            activity.startActivity(browser.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
        } catch (ActivityNotFoundException e) {
            Downloads.start(activity, url.toString(), null, "application/vnd.android.package-archive");
        }
    }

    @Override
    public void onPageCommitVisible(WebView view, String url) {
        super.onPageCommitVisible(view, url);
        activity.onPageVisible();
    }

    /**
     * Mémoire pleine : Android a arrêté l'affichage de la page. Sans réponse de
     * notre part il fermerait l'application ; on la rouvre là où elle en était.
     */
    @Override
    public boolean onRenderProcessGone(WebView view, RenderProcessGoneDetail detail) {
        super.onRenderProcessGone(view, detail);
        handler.removeCallbacksAndMessages(null);
        activity.recreate();
        return true;
    }

    @Override
    public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
        super.onReceivedError(view, request, error);
        if (!request.isForMainFrame()) return;

        // Un formulaire ne se renvoie pas tout seul : on repart de l'accueil.
        String target = "GET".equals(request.getMethod()) ? request.getUrl().toString() : BuildConfig.SITE_URL;
        view.loadDataWithBaseURL(null, offlinePage(target), "text/html", "utf-8", target);
        handler.removeCallbacksAndMessages(null);
        handler.postDelayed(() -> {
            if (!activity.isDestroyed()) view.loadUrl(target);
        }, RETRY_MS);
    }

    /** Variante d'essai : dev.memory-lane.fr est protégé par un mot de passe. */
    @Override
    public void onReceivedHttpAuthRequest(WebView view, HttpAuthHandler auth, String host, String realm) {
        boolean ours = host != null && host.equals(Uri.parse(BuildConfig.SITE_URL).getHost());
        if (ours && !BuildConfig.AUTH_USER.isEmpty() && auth.useHttpAuthUsernamePassword()) {
            auth.proceed(BuildConfig.AUTH_USER, BuildConfig.AUTH_PASSWORD);
        } else {
            auth.cancel();
        }
    }

    private String offlinePage(String target) {
        return messagePage(activity, R.string.offline, target, R.string.retry);
    }

    /** Page de l'application elle-même (sans connexion, navigateur intégré trop ancien). */
    static String messagePage(Context context, int message, String link, int button) {
        return "<!doctype html><meta charset=utf-8><meta name=viewport content='width=device-width'><style>"
            + ":root{color-scheme:light dark}"
            + "body{margin:0;min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;"
            + "background:#dadfd6;color:#17181a;font:17px/1.5 sans-serif;text-align:center;padding:0 28px;box-sizing:border-box}"
            + "h1{font:600 30px serif;margin:0 0 12px}p{margin:0 0 24px;color:#4d5751}"
            + "a{background:#984616;color:#fff;text-decoration:none;font-weight:600;padding:14px 28px;border-radius:4px}"
            + "@media(prefers-color-scheme:dark){body{background:#1a1b1c;color:#f1efe8}p{color:#b3b1aa}a{background:#f4c93c;color:#17181a}}</style>"
            + "<h1>MemoryLane</h1><p>" + TextUtils.htmlEncode(context.getString(message)) + "</p>"
            + "<a href=\"" + TextUtils.htmlEncode(link) + "\">" + TextUtils.htmlEncode(context.getString(button)) + "</a>";
    }
}
