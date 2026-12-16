import type { ReactNode } from 'react';
import { Main } from '@pterodactyl/sdk/theme';

/**
 * The Nebrix shell draws the navigation of every area (account, server, admin) in its sidebar, with
 * the areas' slots, so an area's own layout only places its pages.
 */
export default function AreaLayout({ children }: { children?: ReactNode }) {
    return <Main>{children}</Main>;
}
