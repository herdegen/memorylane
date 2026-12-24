// Application Android / iPhone (mobile-app/, Capacitor) : elle affiche ce site
// et y injecte `window.Capacitor`. Dans un navigateur, tout ceci est inactif.
const capacitor = () => (typeof window === 'undefined' ? null : window.Capacitor);

/** Le site est-il ouvert dans l'application ? */
export const isNativeApp = () => capacitor()?.isNativePlatform?.() === true;

const plugin = () => (isNativeApp() ? capacitor().Plugins?.MemoryLane : null);

/**
 * Photos et vidéos reçues par « Partager → MemoryLane » (attend la fin de
 * leur copie par l'application). Rendues une seule fois.
 * @returns {Promise<{files: File[], failed: number}>} failed : fichiers illisibles
 */
export async function takeNativeSharedFiles() {
  const app = plugin();
  if (!app?.takeSharedFiles) return { files: [], failed: 0 };
  const result = await app.takeSharedFiles();
  const files = [];
  let failed = result.failed || 0;
  for (const item of result.files || []) {
    try {
      const response = await fetch(capacitor().convertFileSrc(item.path));
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const blob = await response.blob();
      if (blob.size !== item.size) throw new Error('fichier incomplet');
      files.push(new File([blob], item.name, { type: item.type }));
    } catch (e) {
      console.error(`Fichier partagé illisible : ${item.name}`, e);
      failed += 1;
    }
  }
  app.releaseSharedFiles?.().catch(() => {});
  return { files, failed };
}

/** Barres du téléphone assorties au thème clair ou sombre du site. */
export function syncNativeAppearance(dark) {
  plugin()?.setAppearance?.({ dark }).catch(() => {});
}
