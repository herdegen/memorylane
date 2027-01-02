// Réseau d'un téléphone : tunnel, ascenseur, passage du Wi-Fi à la 4G… Une
// coupure ne doit pas faire échouer un envoi, seulement le suspendre.
const MAX_WAIT_MS = 30000;
// Sans réseau : on insiste dix minutes. Serveur en panne : cinq nouveaux essais.
const NETWORK_PATIENCE_MS = 10 * 60 * 1000;
const SERVER_RETRIES = 5;

/** Attend, ou repart dès que le téléphone retrouve le réseau. */
const pause = (ms) => new Promise((resolve) => {
  const done = () => { clearTimeout(timer); window.removeEventListener('online', done); resolve(); };
  const timer = setTimeout(done, ms);
  window.addEventListener('online', done);
});

const statusOf = (error) => error?.response?.status ?? error?.status;

/** Relance `attempt` tant que la panne semble passagère, de plus en plus espacé. */
export async function withRetry(attempt) {
  const start = Date.now();
  for (let tries = 1; ; tries++) {
    try {
      return await attempt();
    } catch (error) {
      const status = statusOf(error);
      const again = status
        ? [408, 425, 429, 500, 502, 503, 504].includes(status) && tries <= SERVER_RETRIES
        : Date.now() - start < NETWORK_PATIENCE_MS;
      if (!again) throw error;
      await pause(Math.min(1000 * 2 ** (tries - 1), MAX_WAIT_MS));
    }
  }
}

/** PUT vers le stockage, avec progression (fetch n'en donne pas). Rend l'ETag. */
export function putBlob(url, blob, onProgress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest(); // sans cookies ni en-têtes du site : S3 les refuserait
    const fail = (message, status) => reject(Object.assign(new Error(message), { status }));
    // Connexion morte sans erreur (changement de réseau) : deux minutes sans rien envoyer.
    let watchdog;
    const alive = () => {
      clearTimeout(watchdog);
      watchdog = setTimeout(() => xhr.abort(), 120000);
    };
    xhr.open('PUT', url);
    xhr.upload.onprogress = (e) => { alive(); if (e.lengthComputable) onProgress?.(e.loaded); };
    xhr.onload = () => {
      if (xhr.status < 200 || xhr.status >= 300) return fail(`Le stockage a répondu ${xhr.status}`, xhr.status);
      const etag = xhr.getResponseHeader('ETag');
      return etag ? resolve(etag) : fail('ETag manquant (CORS ExposeHeaders ETag ?)', 400);
    };
    xhr.onerror = () => fail('Connexion coupée');
    xhr.onabort = () => fail('Connexion muette');
    xhr.onloadend = () => clearTimeout(watchdog);
    alive();
    xhr.send(blob);
  });
}
