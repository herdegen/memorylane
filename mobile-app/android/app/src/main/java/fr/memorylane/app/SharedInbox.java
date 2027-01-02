package fr.memorylane.app;

import android.content.ContentResolver;
import android.content.Context;
import android.database.Cursor;
import android.net.Uri;
import android.provider.OpenableColumns;
import android.webkit.MimeTypeMap;
import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.Logger;
import java.io.File;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Photos et vidéos reçues par « Partager → MemoryLane ».
 *
 * Le droit de lire un fichier partagé ne dure que le temps de l'écran qui l'a
 * reçu : on les copie donc aussitôt dans le cache, d'où la page d'envoi les
 * reprend (y compris après une connexion). Un seul partage est gardé à la fois,
 * 24 h au plus. Tout passe par un seul fil d'exécution : la page qui demande
 * les fichiers attend d'elle-même la fin de la copie.
 */
final class SharedInbox {

    private static final long MAX_AGE_MS = 24L * 3600 * 1000;
    private static final String MANIFEST = "partage.json";
    private static final ExecutorService WORK = Executors.newSingleThreadExecutor();

    interface Callback {
        void done(JSObject result);
    }

    private SharedInbox() {}

    private static File dir(Context context) {
        return new File(context.getCacheDir(), "partage");
    }

    static void receive(Context activity, List<Uri> uris) {
        Context context = activity.getApplicationContext();
        WORK.execute(() -> {
            File dir = dir(context);
            clear(dir);
            JSArray files = new JSArray();
            int failed = 0;
            if (dir.mkdirs() || dir.isDirectory()) {
                for (int i = 0; i < uris.size(); i++) {
                    try {
                        files.put(copy(context, uris.get(i), dir, i));
                    } catch (Exception e) { // fichier illisible, disque plein, refus du partage…
                        Logger.error("Partage : fichier ignoré", e);
                        failed++;
                    }
                }
            } else {
                failed = uris.size();
            }
            JSObject manifest = new JSObject();
            manifest.put("files", files);
            manifest.put("failed", failed);
            try {
                Files.write(new File(dir, MANIFEST).toPath(), manifest.toString().getBytes(StandardCharsets.UTF_8));
            } catch (IOException e) {
                Logger.error("Partage : liste non enregistrée", e);
            }
        });
    }

    /** Rend les fichiers une seule fois ; la page les efface ensuite par release(). */
    static void take(Context context, Callback callback) {
        WORK.execute(() -> {
            JSObject result = new JSObject();
            File manifest = new File(dir(context), MANIFEST);
            try {
                if (manifest.isFile() && System.currentTimeMillis() - manifest.lastModified() < MAX_AGE_MS) {
                    result = new JSObject(new String(Files.readAllBytes(manifest.toPath()), StandardCharsets.UTF_8));
                }
            } catch (Exception e) {
                Logger.error("Partage : liste illisible", e);
            }
            manifest.delete();
            if (!result.has("files")) {
                result.put("files", new JSArray());
                result.put("failed", 0);
            }
            callback.done(result);
        });
    }

    /** Partage jamais repris (connexion abandonnée…) : ne pas garder ces copies. */
    static void purge(Context activity) {
        Context context = activity.getApplicationContext();
        WORK.execute(() -> {
            long limit = System.currentTimeMillis() - MAX_AGE_MS;
            File[] files = dir(context).listFiles();
            if (files == null) return;
            for (File file : files) if (file.lastModified() < limit) file.delete();
        });
    }

    static void release(Context context) {
        WORK.execute(() -> {
            // Un nouveau partage est arrivé entre-temps : le garder.
            if (!new File(dir(context), MANIFEST).exists()) clear(dir(context));
        });
    }

    private static JSObject copy(Context context, Uri uri, File dir, int index) throws IOException {
        // Une autre application ne doit pas pouvoir nous faire envoyer nos
        // propres fichiers (session, cache) en les désignant à notre place.
        String authority = uri.getAuthority();
        if (!ContentResolver.SCHEME_CONTENT.equals(uri.getScheme()) || authority == null
                || authority.contains(context.getPackageName())) {
            throw new IOException("adresse refusée");
        }

        ContentResolver resolver = context.getContentResolver();
        String type = resolver.getType(uri);
        String name = null;
        try (Cursor cursor = resolver.query(uri, new String[] { OpenableColumns.DISPLAY_NAME }, null, null, null)) {
            if (cursor != null && cursor.moveToFirst()) name = cursor.getString(0);
        } catch (RuntimeException e) {
            Logger.debug("Partage : nom inconnu");
        }

        MimeTypeMap types = MimeTypeMap.getSingleton();
        String extension = type == null ? null : types.getExtensionFromMimeType(type);
        if (name == null || name.isEmpty()) {
            name = "partage-" + (index + 1) + (extension == null ? "" : "." + extension);
        }

        // Nom de fichier à nous : celui d'origine ne sert qu'à l'affichage.
        File target = new File(dir, String.valueOf(index));
        try (InputStream in = Photos.open(context, uri)) {
            if (in == null) throw new IOException("fichier introuvable");
            Files.copy(in, target.toPath());
        }

        JSObject file = new JSObject();
        file.put("name", name);
        file.put("type", type == null ? "" : type);
        file.put("size", target.length());
        file.put("path", target.getAbsolutePath());
        return file;
    }

    private static void clear(File dir) {
        File[] files = dir.listFiles();
        if (files == null) return;
        for (File file : files) file.delete();
    }
}
