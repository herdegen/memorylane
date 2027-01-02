package fr.memorylane.app;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.pm.ServiceInfo;
import android.os.Build;
import android.os.IBinder;
import androidx.core.app.NotificationCompat;
import androidx.core.app.ServiceCompat;
import com.getcapacitor.Logger;

/**
 * « Envoi de vos souvenirs… » : notification affichée pendant un envoi. C'est
 * la page qui envoie ; ce service dit seulement à Android de ne pas geler
 * l'application quand on passe à une autre ou que l'écran s'éteint.
 */
public class UploadService extends Service {

    private static final String CHANNEL = "envois";
    private static final int ID = 1;
    private static final String TEXT = "texte";
    private static final String PROGRESS = "progression";

    private static volatile UploadService running;

    static void show(Context context, String text, int progress) {
        UploadService service = running;
        if (service != null) { // déjà lancé : seule la notification change
            service.getSystemService(NotificationManager.class).notify(ID, service.notification(text, progress));
            return;
        }
        try {
            // startService et non startForegroundService : un envoi très court peut
            // s'arrêter avant le démarrage complet, ce qu'Android punit d'un plantage.
            context.startService(new Intent(context, UploadService.class).putExtra(TEXT, text).putExtra(PROGRESS, progress));
        } catch (RuntimeException e) { // refusé si l'application est déjà en arrière-plan : l'envoi continue sans
            Logger.error("Envoi en arrière-plan indisponible", e);
        }
    }

    static void stop(Context context) {
        context.stopService(new Intent(context, UploadService.class));
    }

    @Override
    public void onCreate() {
        super.onCreate();
        NotificationChannel channel = new NotificationChannel(CHANNEL, getString(R.string.uploads), NotificationManager.IMPORTANCE_LOW);
        getSystemService(NotificationManager.class).createNotificationChannel(channel);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        String text = intent == null ? "" : intent.getStringExtra(TEXT);
        int progress = intent == null ? 0 : intent.getIntExtra(PROGRESS, 0);
        int type = Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q ? ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC : 0;
        try {
            ServiceCompat.startForeground(this, ID, notification(text, progress), type);
            running = this;
        } catch (RuntimeException e) {
            Logger.error("Envoi en arrière-plan indisponible", e);
            stopSelf();
        }
        return START_NOT_STICKY; // appli arrêtée : la page qui envoyait n'existe plus
    }

    private Notification notification(String text, int progress) {
        PendingIntent open = PendingIntent.getActivity(this, 0,
            new Intent(this, MainActivity.class).setAction(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_LAUNCHER),
            PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        return new NotificationCompat.Builder(this, CHANNEL)
            .setSmallIcon(android.R.drawable.stat_sys_upload)
            .setContentTitle(text)
            .setProgress(100, progress, false)
            .setContentIntent(open)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .build();
    }

    @Override
    public void onDestroy() {
        running = null;
        super.onDestroy();
    }

    /** Durée maximale accordée par Android (6 h par jour) : s'arrêter proprement. */
    @Override
    public void onTimeout(int startId, int fgsType) {
        stopSelf();
    }

    /** Application fermée depuis la liste des applis récentes. */
    @Override
    public void onTaskRemoved(Intent rootIntent) {
        stopSelf();
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }
}
