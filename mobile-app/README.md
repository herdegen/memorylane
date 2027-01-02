# Applications Android et iPhone

Une coquille [Capacitor](https://capacitorjs.com) autour du site : l'interface
est celle de memory-lane.fr (une nouveauté du site arrive aussitôt dans
l'application) ; ce dossier n'ajoute que le natif.

| Fonction | Android | iPhone |
| --- | --- | --- |
| « Partager → MemoryLane » (photos, vidéos) | ✅ `SharedInbox` | à faire (extension de partage) |
| Choix de photos en gardant le lieu et le nom | ✅ `SiteWebChromeClient` | à vérifier |
| Liens des mails ouverts dans l'application | ✅ `/.well-known/assetlinks.json` | à faire (apple-app-site-association) |
| Téléchargements, hors ligne, touche Retour | ✅ | à faire |
| Plein écran (vidéos, diaporama) | ✅ `SiteWebChromeClient` | à vérifier |
| Envoi qui continue quand on quitte l'application | ✅ `UploadService` | à faire |
| Avis de nouvelle version | ✅ `AppUpdateBanner.vue` (`app_update`) | App Store |
| Scanner, notifications, widgets | étapes suivantes | étapes suivantes |

- Côté site : `backend/resources/js/utils/nativeApp.js` (inactif dans un navigateur).
- Construire Android : `./build.sh` (voir l'en-tête), publie `backend/resources/app/`,
  servi par `/application`. Toute modification du natif demande une nouvelle
  version (`versionCode`) ; une modification du site, non.
- iPhone : le projet `ios/` est généré mais n'a encore jamais été compilé (il faut un Mac
  avec Xcode, ou une compilation en ligne) : `npm ci && npx cap sync ios && npx cap open ios`.
- Clé de signature : `~/.memorylane-app/` sur le serveur, hors dépôt. **À sauvegarder.**
