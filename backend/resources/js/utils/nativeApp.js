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

/**
 * Envoi en cours : l'application affiche sa progression en notification et
 * n'est plus gelée par le téléphone quand on passe à une autre.
 */
export function setNativeUploading(active, text = '', progress = 0) {
  plugin()?.setUploading?.({ active, text, progress }).catch(() => {});
}

// ---- Touche Retour d'Android ------------------------------------------------
// Une page peut la retenir (envoi en cours) : la fonction rend true si elle
// s'en est chargée.
let backGuard = null;
export const setBackGuard = (guard) => { backGuard = guard; };

const isVisible = (el) => el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
let lastLayer = null;

/**
 * Ferme la fenêtre, la feuille ou la photo ouverte, comme la touche Échap
 * (que toutes gèrent déjà). Rend false s'il n'y en a pas, ou si celle du
 * dessus n'a pas réagi la fois d'avant : la page précédente, alors.
 */
export function closeTopLayer() {
  const layers = [...document.querySelectorAll('[role="dialog"], [data-back-closes]')].filter(isVisible);
  const top = layers[layers.length - 1];
  if (!top || top === lastLayer) {
    lastLayer = null;
    return backGuard?.() === true;
  }
  lastLayer = top;
  for (const type of ['keydown', 'keyup']) {
    document.dispatchEvent(new KeyboardEvent(type, { key: 'Escape', bubbles: true }));
  }
  // Refermée : la prochaine du même genre pourra l'être aussi.
  setTimeout(() => { if (lastLayer && !(lastLayer.isConnected && isVisible(lastLayer))) lastLayer = null; }, 400);
  return true;
}

/** À appeler au démarrage (bootstrap.js). */
export function listenForNativeBack() {
  if (isNativeApp()) window.mlAppBack = closeTopLayer;
}
