// Réglages communs aux applications Android et iPhone. L'interface EST le site :
// l'application ouvre ML_URL et y ajoute les fonctions natives.
// Autre serveur (installation chez soi) : ML_URL=https://photos.mafamille.fr
const url = (process.env.ML_URL || 'https://memory-lane.fr').replace(/\/+$/, '');

// « MemoryLaneApp/1.0 » : le site sait quelle version il sert (avis de mise à jour).
const gradle = require('fs').readFileSync(require('path').join(__dirname, 'android/app/build.gradle'), 'utf8');
const version = gradle.match(/versionName "([^"]+)"/)[1];

module.exports = {
  appId: 'fr.memorylane.app',
  appName: 'MemoryLane',
  webDir: 'www',
  appendUserAgent: `MemoryLaneApp/${version}`,
  backgroundColor: '#DADFD6',
  loggingBehavior: 'debug',
  server: {
    url,
    // http seulement pour les essais sur émulateur (localhost).
    cleartext: url.startsWith('http://localhost'),
  },
  plugins: {
    // Barres du système : marges posées par l'application (MainActivity), le
    // site n'a rien à savoir de l'encoche ni de la barre d'état.
    SystemBars: { insetsHandling: 'disable' },
  },
};
