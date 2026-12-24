package fr.memorylane.app;

import android.app.DownloadManager;
import android.content.Context;
import android.net.Uri;
import android.os.Build;
import android.os.Environment;
import android.webkit.CookieManager;
import android.webkit.URLUtil;
import android.widget.Toast;
import com.getcapacitor.Logger;

/** « Télécharger » : une page intégrée ne sait pas le faire, on le confie à Android. */
final class Downloads {

    private static final String DISPOSITION = "response-content-disposition";

    private Downloads() {}

    /** Original d'une photo : lien signé du stockage, qui demande lui-même le téléchargement. */
    static boolean isStorageDownload(Uri url) {
        return "https".equals(url.getScheme()) && url.isHierarchical() && disposition(url) != null;
    }

    static String disposition(Uri url) {
        for (String name : url.getQueryParameterNames()) {
            if (DISPOSITION.equalsIgnoreCase(name)) return url.getQueryParameter(name);
        }
        return null;
    }

    static void start(Context context, String url, String disposition, String mime) {
        try {
            String name = URLUtil.guessFileName(url, disposition, mime);
            DownloadManager.Request request = new DownloadManager.Request(Uri.parse(url));
            request.setTitle(name);
            if (mime != null && !mime.isEmpty()) request.setMimeType(mime);
            request.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            // La session n'accompagne que les adresses du site, jamais celles du stockage.
            if (Config.isSite(Uri.parse(url))) {
                String cookies = CookieManager.getInstance().getCookie(url);
                if (cookies != null) request.addRequestHeader("Cookie", cookies);
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                request.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
            } else { // sans demander l'accès à tout le stockage
                request.setDestinationInExternalFilesDir(context, Environment.DIRECTORY_DOWNLOADS, name);
            }
            context.getSystemService(DownloadManager.class).enqueue(request);
            Toast.makeText(context, R.string.download_started, Toast.LENGTH_SHORT).show();
        } catch (RuntimeException e) {
            Logger.error("Téléchargement impossible", e);
            Toast.makeText(context, R.string.download_failed, Toast.LENGTH_LONG).show();
        }
    }
}
