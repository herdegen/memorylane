import { usePage } from '@inertiajs/vue3';

/**
 * Onglet actif d'après le composant de page, partagé par la barre du bas
 * (téléphone) et les onglets du haut (tablette). « Proches » couvre aussi
 * l'arbre, le réseau et la carte ; « Souvenirs », les récaps et les histoires.
 * « Mes photos » (ses propres envois) est un outil de rangement : menu du compte.
 */
export function useNavTab() {
  const page = usePage();

  const isActive = (tab) => {
    const c = page.component;
    switch (tab) {
      case 'home': return c === 'Dashboard';
      case 'photos': return c.startsWith('Media/');
      case 'memories': return c.startsWith('Recaps/') || c.startsWith('Stories/');
      case 'albums': return c.startsWith('Albums/');
      case 'people': return c.startsWith('People/') || c.startsWith('FamilyTree/') || c.startsWith('Network/') || c.startsWith('Map/');
      default: return false;
    }
  };

  return { isActive };
}
