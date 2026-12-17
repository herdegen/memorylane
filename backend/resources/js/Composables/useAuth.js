import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Composable for accessing authentication state
 * Centralizes auth logic to avoid undefined errors across pages
 */
export function useAuth() {
    const page = usePage();

    const user = computed(() => page.props.auth?.user || null);
    const isAuthenticated = computed(() => !!user.value);
    const isAdmin = computed(() => user.value?.role === 'admin');
    // Droit précis (rôle paramétrable) ; l'admin les a tous.
    const can = (permission) => isAdmin.value || (user.value?.permissions || []).includes(permission);
    // A-t-il accès à l'administration (admin, ou un outil d'administration) ?
    const canOpenAdmin = computed(() => isAdmin.value || (user.value?.permissions || []).some((p) => p.startsWith('admin.')));
    const flash = computed(() => page.props.flash || {});

    return {
        user,
        isAuthenticated,
        isAdmin,
        can,
        canOpenAdmin,
        flash,
    };
}
