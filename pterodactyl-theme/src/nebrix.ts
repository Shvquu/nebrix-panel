import { useThemeSettings } from '@pterodactyl/sdk/theme';
import type { ThemeSettings } from './theme-types';

/**
 * Pages of the Nebrix customer area (nebrix-panel: src/Shell/CustomerNavigation.php). Support,
 * billing and the customer account stay there; the game panel only links to them.
 */
export const NEBRIX_PAGES = {
    dashboard: '/dashboard',
    services: '/services',
    invoices: '/invoices',
    wallet: '/wallet',
    tickets: '/tickets',
    newTicket: '/tickets/create',
    help: '/help',
    status: '/status',
    profile: '/account/profile',
    orderGameserver: '/store?group=gameserver',
} as const;

export type NebrixPage = keyof typeof NEBRIX_PAGES;

export const DEFAULT_NEBRIX_URL = 'https://nebrix.net';

/** The configured base address without a trailing slash; anything that is not http(s) falls back to nebrix.net. */
export function normaliseBase(value: unknown): string {
    const raw = typeof value === 'string' ? value.trim() : '';
    if (!/^https?:\/\/[^\s"'<>]+$/i.test(raw)) {
        return DEFAULT_NEBRIX_URL;
    }

    return raw.replace(/\/+$/, '');
}

/** An absolute link into the Nebrix customer area, with an optional query. */
export function nebrixHref(base: string, page: NebrixPage, query?: Record<string, string>): string {
    const path = NEBRIX_PAGES[page];
    if (!query) {
        return base + path;
    }

    const params = new URLSearchParams(query).toString();

    return base + path + (path.includes('?') ? '&' : '?') + params;
}

/** The theme settings the views read, with safe fallbacks. */
export function useNebrix() {
    const settings = useThemeSettings<ThemeSettings>();
    const base = normaliseBase(settings.nebrixUrl);

    return {
        base,
        orderButton: settings.orderButton !== false,
        href: (page: NebrixPage, query?: Record<string, string>) => nebrixHref(base, page, query),
    };
}

/** A prefilled ticket about one game server: the Nebrix ticket form reads `subject` and `message`. */
export function serverTicketQuery(server: { name: string; identifier: string }): Record<string, string> {
    return {
        subject: `Gameserver ${server.name} (${server.identifier})`.slice(0, 200),
        message: `Betrifft meinen Gameserver "${server.name}" (ID ${server.identifier}).\n\n`,
    };
}
