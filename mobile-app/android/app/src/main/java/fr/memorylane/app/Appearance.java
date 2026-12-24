package fr.memorylane.app;

import android.app.Activity;
import android.content.Context;
import android.content.SharedPreferences;
import android.content.res.Configuration;
import android.view.View;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsControllerCompat;

/** Fond des barres du système, assorti à la barre du haut du site. */
final class Appearance {

    private static final String KEY = "dark";

    private Appearance() {}

    private static SharedPreferences prefs(Context context) {
        return context.getSharedPreferences("apparence", Context.MODE_PRIVATE);
    }

    /** Au démarrage : le dernier thème choisi sur le site, sinon celui du téléphone. */
    static void restore(Activity activity, View root) {
        int night = activity.getResources().getConfiguration().uiMode & Configuration.UI_MODE_NIGHT_MASK;
        paint(activity, root, prefs(activity).getBoolean(KEY, night == Configuration.UI_MODE_NIGHT_YES));
    }

    static void apply(Activity activity, View root, boolean dark) {
        prefs(activity).edit().putBoolean(KEY, dark).apply();
        paint(activity, root, dark);
    }

    private static void paint(Activity activity, View root, boolean dark) {
        root.setBackgroundColor(activity.getColor(dark ? R.color.bars_dark : R.color.bars_light));
        WindowInsetsControllerCompat bars = WindowCompat.getInsetsController(activity.getWindow(), root);
        bars.setAppearanceLightStatusBars(!dark);
        bars.setAppearanceLightNavigationBars(!dark);
    }
}
