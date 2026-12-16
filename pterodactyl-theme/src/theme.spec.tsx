import { afterEach, beforeAll, describe, expect, test } from 'vitest';
import { readFileSync } from 'node:fs';
import { screen } from '@testing-library/react';
import { Button } from '@pterodactyl/sdk';
import { preloadTheme, renderView, renderWithTheme, type RenderedView } from '@pterodactyl/sdk/testing';
import theme from './theme';
import { nebrixHref, normaliseBase, serverTicketQuery } from './nebrix';
import { AccountNotice, DashboardNotice } from './views/NebrixNotice';

const themes = [theme];
let rendered: RenderedView | undefined;

beforeAll(() => preloadTheme(themes));
afterEach(() => rendered?.unmount());

const nebrixLinks = () =>
    Array.from(document.querySelectorAll<HTMLAnchorElement>('a[href^="https://nebrix.net"]')).map((a) => a.getAttribute('href'));

describe('links into the Nebrix customer area', () => {
    test('build absolute links from the configured address', () => {
        expect(nebrixHref('https://nebrix.net', 'tickets')).toBe('https://nebrix.net/tickets');
        expect(nebrixHref('https://nebrix.net', 'orderGameserver', { a: 'b' })).toBe('https://nebrix.net/store?group=gameserver&a=b');
        expect(nebrixHref('https://nebrix.net', 'newTicket', { subject: 'Gameserver X (ab12)' })).toBe(
            'https://nebrix.net/tickets/create?subject=Gameserver+X+%28ab12%29'
        );
    });

    test('trim slashes and refuse anything that is not http(s)', () => {
        expect(normaliseBase('https://kunden.example.com/ ')).toBe('https://kunden.example.com');
        expect(normaliseBase('javascript:alert(1)')).toBe('https://nebrix.net');
        expect(normaliseBase('')).toBe('https://nebrix.net');
        expect(normaliseBase(undefined)).toBe('https://nebrix.net');
    });

    test('prefill a ticket with the server', () => {
        expect(serverTicketQuery({ name: 'Survival', identifier: 'a1b2c3d4' }).subject).toBe('Gameserver Survival (a1b2c3d4)');
    });
});

describe('shell', () => {
    test('shows the game panel links, the area and the customer area, and keeps the slots', () => {
        rendered = renderView('layout.app', {
            themes,
            fixture: 'admin',
            slots: {
                'nav.items.before': () => <span>vorher</span>,
                'nav.items.after': () => <span>nachher</span>,
            },
        });

        expect(screen.getByRole('navigation', { name: 'Gameserver' }).textContent).toContain('Meine Gameserver');
        expect(screen.getByText('vorher')).not.toBeNull();
        expect(screen.getByText('nachher')).not.toBeNull();
        expect(nebrixLinks()).toEqual(
            expect.arrayContaining([
                'https://nebrix.net/dashboard',
                'https://nebrix.net/invoices',
                'https://nebrix.net/tickets',
                'https://nebrix.net/tickets/create',
                'https://nebrix.net/store?group=gameserver',
            ])
        );
        expect(document.querySelector('main#main')).not.toBeNull();
    });

    test('draws the server navigation with its slots and a prefilled support link', () => {
        rendered = renderView('layout.app', {
            themes,
            fixture: 'serverArea',
            slots: { 'server.navigation.after': ({ data }) => <span>Mods für {data.attributes.name}</span> },
        });

        const support = screen.getByRole('link', { name: /Support anfragen/ });

        expect(support.getAttribute('href')).toMatch(/^https:\/\/nebrix\.net\/tickets\/create\?subject=Gameserver\+/);
        expect(screen.getByText(/Mods für/)).not.toBeNull();
    });

    test('renders the account and admin areas', () => {
        rendered = renderView('layout.app', { themes, fixture: 'accountArea' });
        expect(screen.getByText('Panel-Zugang')).not.toBeNull();

        rendered = renderView('layout.app', { themes, fixture: 'adminArea' });
        expect(screen.getByRole('navigation', { name: 'Administration' })).not.toBeNull();
    });

    test('keeps the area layouts to the page', () => {
        rendered = renderView('layout.server', { themes, fixture: 'owner' });
        expect(document.querySelector('main#main')).not.toBeNull();
    });
});

describe('sign-in', () => {
    test('keeps the engine field attributes on the form', () => {
        rendered = renderView('page.auth.login', { themes, fixture: 'invalid' });

        const password = screen.getByLabelText('Passwort');

        expect(password.getAttribute('autocomplete')).toBe('current-password');
        expect(password.getAttribute('aria-invalid')).toBe('true');
        expect(screen.getByRole('button', { name: 'Anmelden' })).not.toBeNull();
    });

    test('frames the classic auth pages beside the brand', () => {
        rendered = renderView('layout.auth', { themes, fixture: 'default' });

        expect(document.querySelector('[data-nebrix-auth] main')).not.toBeNull();
        expect(nebrixLinks()).toContain('https://nebrix.net/tickets/create');
    });
});

describe('notices', () => {
    test('point the dashboard and the account page to the customer area', () => {
        rendered = renderWithTheme(<DashboardNotice />, { themes });
        expect(nebrixLinks()).toEqual(expect.arrayContaining(['https://nebrix.net/tickets/create', 'https://nebrix.net/invoices']));

        rendered = renderWithTheme(<AccountNotice />, { themes });
        expect(nebrixLinks()).toContain('https://nebrix.net/account/profile');
    });
});

describe('components and stylesheet', () => {
    test('draws Nebrix buttons and keeps their state attributes', () => {
        rendered = renderWithTheme(<Button color='red'>Löschen</Button>, { themes });

        const button = rendered.container.querySelector('button');

        expect(button?.className).toContain('rounded-[10px]');
        expect(button?.dataset).toMatchObject({ ui: 'button', part: 'root', color: 'red' });
    });

    test('ships the Nebrix palette and Inter', () => {
        const css = readFileSync('dist/theme.css', 'utf8');

        expect(css).toContain('#7545f5');
        expect(css).toContain('#20c8e8');
        expect(css).toContain('#080b16');
        expect(css).toMatch(/font-family:\s*"?Inter/);
    });
});
