import { defineTheme, lazyView } from '@pterodactyl/sdk/theme';
import { skins } from './skins';
import AreaLayout from './views/AreaLayout';
import AuthLayout from './views/AuthLayout';
import { AccountNotice, DashboardNotice } from './views/NebrixNotice';

/**
 * Nebrix: the shell, sign-in screen and components of the Nebrix panel over classic. Pages and
 * blocks that are not listed stay classic, recoloured by src/theme.css.
 */
export default defineTheme({
    ui: skins,
    views: {
        // The sign-in screen renders without waiting for a chunk.
        'layout.auth': AuthLayout,
        'page.auth.login': lazyView(() => import('./views/LoginPage')),
        'layout.app': lazyView(() => import('./views/Shell')),
        // The shell draws each area's navigation in its sidebar.
        'layout.account': AreaLayout,
        'layout.server': AreaLayout,
        'layout.admin': AreaLayout,
    },
    setup({ slots }) {
        slots.register('dashboard.before', DashboardNotice);
        slots.register('account.overview.before', AccountNotice);
    },
});
