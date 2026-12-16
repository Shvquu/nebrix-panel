import { useEffect, useState, type ReactNode } from 'react';
import {
    Activity,
    ArrowUpRight,
    LayoutDashboard,
    LifeBuoy,
    LogOut,
    Menu,
    Moon,
    Receipt,
    Server,
    ShoppingCart,
    Sun,
    X,
    type LucideIcon,
} from 'lucide-react';
import { Avatar, Badge, NamedIcon, PanelLink, SpinnerOverlay, Tooltip, cn, usePanelLocation } from '@pterodactyl/sdk';
import {
    Main,
    Navigation,
    NavigationLink,
    Slot,
    View,
    usePageTitle,
    type AccountArea,
    type AdminArea,
    type AppArea,
    type AppLayoutModel,
    type ServerArea,
    type ViewProps,
} from '@pterodactyl/sdk/theme';
import { serverTicketQuery, useNebrix, type NebrixPage } from '../nebrix';

/** `.ui-nav__link` of the Nebrix panel. */
export const navLink = cn(
    'nebrix-active-bar flex min-h-10 items-center gap-3 rounded-[10px] px-2.5 py-2 text-[0.8125rem] font-medium no-underline',
    'text-sidebar-foreground transition-colors duration-150 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
    'data-[status=active]:bg-sidebar-primary data-[status=active]:text-sidebar-primary-foreground',
    'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-sidebar-ring',
    '[&_svg]:size-[1.125rem] [&_svg]:shrink-0 [&_svg]:text-(--sidebar-muted) hover:[&_svg]:text-current data-[status=active]:[&_svg]:text-(--nebrix-accent-color)'
);

const groupLabel = 'px-2.5 pt-4 pb-1 text-[0.6875rem] font-semibold tracking-[0.06em] text-(--sidebar-muted) uppercase';

const topButton = cn(
    'inline-flex h-9 items-center gap-2 rounded-[10px] px-3 text-sm font-semibold no-underline transition-colors',
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring'
);

const NEBRIX_LINKS: readonly { page: NebrixPage; label: string; icon: LucideIcon }[] = [
    { page: 'dashboard', label: 'Kundenbereich', icon: LayoutDashboard },
    { page: 'services', label: 'Meine Services', icon: Server },
    { page: 'invoices', label: 'Rechnungen', icon: Receipt },
    { page: 'tickets', label: 'Support-Tickets', icon: LifeBuoy },
    { page: 'status', label: 'Systemstatus', icon: Activity },
];

function Brand({ brand }: { brand: AppLayoutModel['brand'] }) {
    return (
        <PanelLink
            destination={{ to: '/' }}
            className='flex h-16 shrink-0 items-center gap-2.5 px-5 text-lg font-extrabold tracking-tight text-white no-underline'
        >
            {brand.logoUrl ? (
                <img src={brand.logoUrl} alt={brand.name} className='h-8 w-auto max-w-[11rem] object-contain' />
            ) : (
                <>
                    <span aria-hidden className='nebrix-gradient grid size-8 place-items-center rounded-[10px] text-base text-white'>
                        {brand.name.trim().charAt(0).toUpperCase() || 'N'}
                    </span>
                    <span className='truncate'>{brand.name}</span>
                </>
            )}
        </PanelLink>
    );
}

/** A link that leaves the game panel for the Nebrix customer area. */
export function ExternalNavLink({ href, icon: Glyph, children }: { href: string; icon: LucideIcon; children: ReactNode }) {
    return (
        <a href={href} className={cn(navLink, 'group')}>
            <Glyph aria-hidden />
            <span className='min-w-0 flex-1 truncate'>{children}</span>
            <ArrowUpRight aria-hidden className='size-3.5! opacity-0 transition-opacity group-hover:opacity-70' />
        </a>
    );
}

type Area = AccountArea | ServerArea | AdminArea;

function AreaSlot({ area, at }: { area: Area; at: 'before' | 'after' }) {
    if (area.kind === 'server') return <Slot name={`server.navigation.${at}`} data={area.server} />;
    if (area.kind === 'account') return <Slot name={`account.navigation.${at}`} />;
    return <Slot name={`panel.navigation.${at}`} />;
}

const stateLabels: Record<string, string> = {
    running: 'Online',
    starting: 'Startet',
    stopping: 'Stoppt',
    offline: 'Offline',
};

/** The pages of the area the user is in, with the area's slots, as its own layout would draw them. */
function AreaNav({ area }: { area: AppArea }) {
    const { href } = useNebrix();
    if (area.kind === 'dashboard') return null;

    const items = area.kind === 'server' && area.adminLink ? [...area.nav.items, area.adminLink] : area.nav.items;
    const label = { server: 'Server', account: 'Zugang zum Gameserver-Panel', admin: 'Administration' }[area.kind];

    return (
        <nav aria-label={label} className='flex flex-col gap-0.5'>
            {area.kind === 'server' ? (
                <div className='flex items-center gap-2 px-2.5 pt-4 pb-1'>
                    <span className='min-w-0 flex-1 truncate text-[0.8125rem] font-semibold text-white' title={area.name}>
                        {area.name}
                    </span>
                    <Badge size='sm' tone={area.state === 'running' ? 'success' : area.state === 'starting' ? 'warning' : 'neutral'}>
                        {(area.state && stateLabels[area.state]) ?? 'Unbekannt'}
                    </Badge>
                </div>
            ) : (
                <p className={groupLabel}>{area.kind === 'account' ? 'Panel-Zugang' : label}</p>
            )}
            <AreaSlot area={area} at='before' />
            <Navigation items={items}>
                {(item, { badge }) => (
                    <NavigationLink item={item} className={navLink}>
                        {item.icon && <NamedIcon name={item.icon} size={18} aria-hidden />}
                        <span className='min-w-0 flex-1 truncate'>{item.label}</span>
                        {badge}
                    </NavigationLink>
                )}
            </Navigation>
            {area.kind === 'server' && (
                <ExternalNavLink href={href('newTicket', serverTicketQuery(area))} icon={LifeBuoy}>
                    Support anfragen
                </ExternalNavLink>
            )}
            <AreaSlot area={area} at='after' />
        </nav>
    );
}

function SchemeToggle({ model }: { model: AppLayoutModel }) {
    const { setScheme } = model;
    if (!setScheme) return null;

    const next = model.scheme === 'dark' ? 'light' : 'dark';
    const label = next === 'light' ? 'Helles Design verwenden' : 'Dunkles Design verwenden';
    const Glyph = next === 'light' ? Sun : Moon;

    return (
        <Tooltip content={label}>
            <button type='button' aria-label={label} onClick={() => setScheme(next)} className={cn(navLink, 'min-h-9 px-2')}>
                <Glyph aria-hidden />
            </button>
        </Tooltip>
    );
}

function Sidebar({ model, open, onClose }: { model: AppLayoutModel; open: boolean; onClose: () => void }) {
    const { href } = useNebrix();

    return (
        <aside
            id='nebrix-sidebar'
            aria-label='Navigation'
            className={cn(
                'dark z-40 flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground',
                'fixed inset-y-0 left-0 w-[min(18rem,85vw)] shadow-lg lg:sticky lg:top-0 lg:h-dvh lg:w-sidebar lg:shrink-0 lg:shadow-none',
                open ? 'flex' : 'hidden lg:flex'
            )}
        >
            <div className='flex items-center border-b border-sidebar-border'>
                <div className='min-w-0 flex-1'>
                    <Brand brand={model.brand} />
                </div>
                <button type='button' aria-label='Menü schließen' onClick={onClose} className={cn(navLink, 'mr-3 lg:hidden')}>
                    <X aria-hidden />
                </button>
            </div>

            <div className='flex min-h-0 flex-1 flex-col overflow-y-auto px-3 pb-4'>
                <nav aria-label='Gameserver' className='flex flex-col gap-0.5'>
                    <p className={groupLabel}>Gameserver</p>
                    <Slot name='nav.items.before' />
                    {model.links.map((link) => (
                        <PanelLink key={link.id} destination={link.destination} exact={link.exact} className={navLink}>
                            <NamedIcon name={link.icon} size={18} aria-hidden />
                            <span className='min-w-0 flex-1 truncate'>{link.id === 'dashboard' ? 'Meine Gameserver' : link.label}</span>
                        </PanelLink>
                    ))}
                    <Slot name='nav.items.after' />
                </nav>

                <AreaNav area={model.area} />

                <nav aria-label='Nebrix-Kundenbereich' className='flex flex-col gap-0.5'>
                    <p className={groupLabel}>Nebrix-Kundenbereich</p>
                    {NEBRIX_LINKS.map((link) => (
                        <ExternalNavLink key={link.page} href={href(link.page)} icon={link.icon}>
                            {link.label}
                        </ExternalNavLink>
                    ))}
                </nav>
            </div>

            <div className='flex items-center gap-2 border-t border-sidebar-border px-4 py-3'>
                <Avatar name={model.user.uuid} image={model.user.avatar} size={32} />
                <span className='min-w-0 flex-1'>
                    <span className='block truncate text-[0.8125rem] font-semibold text-white'>{model.user.username}</span>
                    <span className='block truncate text-xs text-(--sidebar-muted)'>{model.user.email}</span>
                </span>
                <SchemeToggle model={model} />
                <Tooltip content='Abmelden'>
                    <button type='button' aria-label='Abmelden' onClick={model.signOut} className={cn(navLink, 'min-h-9 px-2')}>
                        <LogOut aria-hidden />
                    </button>
                </Tooltip>
            </div>
        </aside>
    );
}

/** The bar above the page: the page title, the panel's search and the ways into the Nebrix customer area. */
function TopBar({ open, onOpen, model }: { open: boolean; onOpen: () => void; model: AppLayoutModel }) {
    const { href, orderButton } = useNebrix();
    const title = usePageTitle();

    return (
        <header className='sticky top-0 z-30 border-b border-border bg-background/85 backdrop-blur-md'>
            <div className='flex h-16 items-center gap-2 px-3 sm:px-6'>
                <button
                    type='button'
                    aria-expanded={open}
                    aria-controls='nebrix-sidebar'
                    onClick={onOpen}
                    className={cn(topButton, 'px-2 text-foreground hover:bg-secondary lg:hidden')}
                >
                    <Menu className='size-5' aria-hidden />
                    <span className='sr-only'>Menü öffnen</span>
                </button>
                <PanelLink
                    destination={{ to: '/' }}
                    className='flex min-w-0 items-center gap-2 text-base font-extrabold text-foreground no-underline lg:hidden'
                >
                    {model.brand.logoUrl ? (
                        <img src={model.brand.logoUrl} alt={model.brand.name} className='h-7 w-auto max-w-[8rem] object-contain' />
                    ) : (
                        <span className='truncate'>{model.brand.name}</span>
                    )}
                </PanelLink>
                <p className='min-w-0 flex-1 truncate text-base font-semibold text-foreground max-lg:sr-only'>
                    {title?.split(' | ').reverse()[0] ?? ''}
                </p>
                <span className='flex-1 lg:hidden' aria-hidden />
                <View
                    name='app.search'
                    className={cn(topButton, 'border border-border bg-card text-muted-foreground hover:text-foreground')}
                />
                <a
                    href={href('newTicket')}
                    className={cn(topButton, 'hidden border border-border bg-card text-foreground hover:bg-secondary md:inline-flex')}
                >
                    <LifeBuoy className='size-4' aria-hidden />
                    Support
                </a>
                {orderButton && (
                    <a
                        href={href('orderGameserver')}
                        className={cn(topButton, 'bg-primary text-primary-foreground shadow-sm hover:bg-primary/88')}
                    >
                        <ShoppingCart className='size-4' aria-hidden />
                        <span className='max-sm:sr-only'>Gameserver bestellen</span>
                    </a>
                )}
            </div>
        </header>
    );
}

/**
 * The Nebrix panel shell: a dark sidebar with the game panel's pages, the area's pages and the
 * Nebrix customer area, a top bar, and the page. Below `lg` the sidebar is a drawer.
 */
export default function Shell({ model, className, children }: ViewProps<'layout.app'>) {
    const [open, setOpen] = useState(false);
    const { pathname } = usePanelLocation();

    // Close the drawer when one of its links navigates.
    useEffect(() => setOpen(false), [pathname]);

    useEffect(() => {
        if (!open) return undefined;
        const onKey = (event: KeyboardEvent) => event.key === 'Escape' && setOpen(false);
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [open]);

    return (
        <div data-nebrix-shell='' className={cn('min-h-dvh lg:flex', className)}>
            <SpinnerOverlay visible={model.signingOut} fixed />
            {open && (
                <div aria-hidden className='fixed inset-0 z-30 bg-black/55 backdrop-blur-[2px] lg:hidden' onClick={() => setOpen(false)} />
            )}
            <Sidebar model={model} open={open} onClose={() => setOpen(false)} />
            <div className='flex min-w-0 flex-1 flex-col'>
                <TopBar open={open} onOpen={() => setOpen(true)} model={model} />
                <Main className='min-w-0 flex-1'>{children}</Main>
            </div>
        </div>
    );
}
