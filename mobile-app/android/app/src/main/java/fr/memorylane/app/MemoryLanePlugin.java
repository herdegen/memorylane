package fr.memorylane.app;

import android.view.View;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

/** Ce que le site peut demander à l'application (cf. resources/js/utils/nativeApp.js). */
@CapacitorPlugin(name = "MemoryLane")
public class MemoryLanePlugin extends Plugin {

    /** Fichiers reçus par « Partager » : { files: [{ name, type, size, path }], failed }. */
    @PluginMethod
    public void takeSharedFiles(PluginCall call) {
        SharedInbox.take(getContext(), call::resolve);
    }

    /** La page a lu les fichiers : libérer le cache. */
    @PluginMethod
    public void releaseSharedFiles(PluginCall call) {
        SharedInbox.release(getContext());
        call.resolve();
    }

    /** Couleur des barres du système, selon le thème clair ou sombre du site. */
    @PluginMethod
    public void setAppearance(PluginCall call) {
        boolean dark = Boolean.TRUE.equals(call.getBoolean("dark", false));
        getActivity().runOnUiThread(() -> {
            Appearance.apply(getActivity(), (View) getBridge().getWebView().getParent(), dark);
            call.resolve();
        });
    }
}
