// Réglages communs aux applications Android et iPhone. L'interface EST le site :
// l'application ouvre ML_URL et y ajoute les fonctions natives.
// Autre serveur (installation chez soi) : ML_URL=https://photos.mafamille.fr
const url = (process.env.ML_URL || 'https://memory-lane.fr').replace(/\/+$/, '');

module.exports = {
  appId: 'fr.memorylane.app',
  appName: 'MemoryLane',
  webDir: 'www',
  // Reconnue par le site et dans les journaux.
  appendUserAgent: 'MemoryLaneApp/1.0',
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
