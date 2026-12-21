// Lien vers un moment de la frise d'une personne : la fiche s'ouvre défilée
// jusqu'à ce moment, mis en évidence un instant (cf. PersonTimeline).
// `moment` : l'id du moment (life_event), ou « birth » / « death » pour les
// cartes Naissance et Décès.
export function momentUrl(personId, moment) {
  return moment
    ? `/people/${personId}?moment=${encodeURIComponent(moment)}#frise`
    : `/people/${personId}#frise`;
}

// Moment demandé par l'adresse de la page : ?moment=<id> ou #moment-<id>.
export function requestedMoment() {
  if (typeof window === 'undefined') return null;
  const fromQuery = new URLSearchParams(window.location.search).get('moment');
  if (fromQuery) return fromQuery;
  const hash = window.location.hash.match(/^#moment-(.+)$/);
  return hash ? decodeURIComponent(hash[1]) : null;
}

// Un document (PDF, scan d'acte…) plutôt qu'une photo.
export const isDocument = (m) => !!m && (m.is_document || m.type === 'document');

// Image affichable d'un média de la frise : jamais le fichier d'un PDF
// (un <img> cassé), seulement ses aperçus.
export function mediaImage(m) {
  if (!m) return null;
  if (m.type === 'document') return m.medium_url || m.thumbnail_url || null;
  return m.medium_url || m.thumbnail_url || m.url || null;
}

// Nom lisible d'un document : son titre, sinon son nom de fichier sans extension.
export function documentName(m) {
  return m?.title || (m?.original_name || '').replace(/\.[a-z0-9]{2,5}$/i, '') || '';
}
