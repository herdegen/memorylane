package fr.memorylane.app;

import android.content.Context;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.provider.MediaStore;
import java.io.IOException;
import java.io.InputStream;

/**
 * Lecture d'une photo avec le LIEU de prise de vue : depuis Android 10, le
 * système l'efface des fichiers remis aux applications, sauf autorisation
 * « lieu des photos » et demande explicite de l'original.
 */
final class Photos {

    /** (Constante recopiée : le nom n'existe dans le système qu'à partir d'Android 10.) */
    static final String LOCATION_PERMISSION = "android.permission.ACCESS_MEDIA_LOCATION";

    private Photos() {}

    static boolean isMediaStore(Uri uri) {
        return MediaStore.AUTHORITY.equals(uri.getAuthority());
    }

    static boolean canReadLocation(Context context) {
        return Build.VERSION.SDK_INT < Build.VERSION_CODES.Q
            || context.checkSelfPermission(LOCATION_PERMISSION) == PackageManager.PERMISSION_GRANTED;
    }

    /** Vrai la première fois seulement : ne pas redemander à qui a refusé. */
    static boolean firstRequest(Context context) {
        SharedPreferences prefs = context.getSharedPreferences("photos", Context.MODE_PRIVATE);
        if (prefs.getBoolean("lieu_demande", false)) return false;
        prefs.edit().putBoolean("lieu_demande", true).apply();
        return true;
    }

    static InputStream open(Context context, Uri uri) throws IOException {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q && isMediaStore(uri) && canReadLocation(context)) {
            try {
                return context.getContentResolver().openInputStream(MediaStore.setRequireOriginal(uri));
            } catch (IOException | RuntimeException e) {
                // Original refusé pour ce fichier : la version ordinaire suffit.
            }
        }
        return context.getContentResolver().openInputStream(uri);
    }
}
