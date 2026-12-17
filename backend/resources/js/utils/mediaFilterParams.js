// Paramètres envoyés au serveur pour les filtres de la galerie (barre
// MediaFilters) : « Mes photos » et la fenêtre « Ajouter des médias » d'un
// album passent par ici, pour qu'un filtre ajouté marche partout à la fois.
export function mediaFilterParams(state) {
  return {
    // « Plus récentes d'abord » est le tri par défaut du serveur.
    sort: state.sort && state.sort !== 'recent' ? state.sort : undefined,
    year_from: state.undated ? undefined : state.yearFrom || undefined,
    year_to: state.undated ? undefined : state.yearTo || undefined,
    undated: state.undated ? 1 : undefined,
    people: state.people?.length ? state.people : undefined,
    people_mode: state.peopleMode || undefined,
    tags: state.tags?.length ? state.tags : undefined,
    no_album: state.noAlbum ? 1 : undefined,
  };
}
