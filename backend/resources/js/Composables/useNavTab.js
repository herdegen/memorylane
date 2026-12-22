import { usePage } from '@inertiajs/vue3';
import { useCircle } from '@/Composables/useCircle';

/**
 * Onglet actif d'après le composant de page, partagé par la barre du bas
 * (téléphone) et les onglets du haut (tablette). « Proches » couvre aussi
 * l'arbre, le réseau et la carte (chez les amis, la carte a son propre onglet,
 * à la place des histoires, réservées à la famille).
 * « Mes photos » (ses propres envois) est un outil de rangement : menu du compte.
 */
export function useNavTab() {
  const page = usePage();
  const { isFriends } = useCircle();

  const isActive = (tab) => {
    const c = page.component;
    switch (tab) {
      case 'home': return c === 'Dashboard';
      case 'photos': return c.startsWith('Media/');
      case 'stories': return c.startsWith('Stories/');
      case 'map': return c.startsWith('Map/');
      case 'albums': return c.startsWith('Albums/');
      case 'people': return c.startsWith('People/') || c.startsWith('FamilyTree/') || c.startsWith('Network/') || (!isFriends.value && c.startsWith('Map/'));
      default: return false;
    }
  };

  return { isActive };
}
