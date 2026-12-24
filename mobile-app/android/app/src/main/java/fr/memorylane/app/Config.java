package fr.memorylane.app;

import android.net.Uri;

/** Le site ouvert par l'application (fixé à la construction, cf. build.sh). */
final class Config {

    private Config() {}

    static boolean isSite(Uri url) {
        Uri site = Uri.parse(BuildConfig.SITE_URL);
        return site.getScheme().equals(url.getScheme()) && site.getHost().equals(url.getHost()) && site.getPort() == url.getPort();
    }
}
