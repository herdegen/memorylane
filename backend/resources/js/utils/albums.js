// Petites fonctions d'API album, partagées par le modal « Ajouter à un album »
// et le sélecteur d'album de l'uploader. `Accept: application/json` est explicite
// pour que `store()` renvoie du JSON (et non une redirection Inertia).
import axios from 'axios';

const JSON_HEADERS = { headers: { Accept: 'application/json' } };

// Albums où l'utilisateur peut ajouter des médias : les siens, intelligents
// compris (un ajout à la main y reste, le recalcul n'y touche pas), et ceux
// d'autres membres ouverts aux contributions (`can_contribute` : il n'y
// ajoute alors que ses propres photos). Avec `circleId`, seuls les albums de
// ce cercle et ceux partagés avec aucun cercle (privés) sont proposés : un
// album d'un autre cercle n'a rien à faire dans un envoi fait depuis celui-ci.
export async function fetchTargetAlbums({ circleId = null } = {}) {
  const { data } = await axios.get('/albums', JSON_HEADERS);
  return (data || []).filter((a) => (a.is_owner || a.can_contribute)
    && (!circleId || !a.household_ids?.length || a.household_ids.includes(circleId)));
}

// Prénom du propriétaire d'un album qui n'est pas le sien (« album de Marie »).
export function albumOwnerFirstName(album) {
  return album?.is_owner ? null : (album?.user?.name || '').trim().split(/\s+/)[0] || null;
}

// Crée un album et y attache directement les médias (appel atomique côté serveur).
export async function createAlbumWithMedia(name, mediaIds) {
  const { data } = await axios.post('/albums', { name, media_ids: mediaIds }, JSON_HEADERS);
  return data.album;
}

// Rend l'album visible à tout un cercle (comme « Partager avec ce cercle »).
export async function shareAlbumWithCircle(albumId, circleId) {
  await axios.post(`/albums/${albumId}/circles`, { household_id: circleId }, JSON_HEADERS);
}

// Ajoute des médias à un album existant.
export async function addMediaToAlbum(albumId, mediaIds) {
  await axios.post(`/albums/${albumId}/media`, { media_ids: mediaIds }, JSON_HEADERS);
}
