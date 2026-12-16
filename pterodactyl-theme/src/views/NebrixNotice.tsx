import { LifeBuoy, Receipt, ShoppingCart, UserRound } from 'lucide-react';
import { cn } from '@pterodactyl/sdk';
import { useNebrix } from '../nebrix';

const action = cn(
    'inline-flex h-9 items-center gap-2 rounded-[10px] px-3.5 text-sm font-semibold no-underline transition-colors',
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring'
);
const secondary = cn(action, 'border border-border bg-background/60 text-foreground hover:bg-secondary');

/** Above the server list: the way to the customer area for everything the game panel does not do. */
export function DashboardNotice() {
    const { href, orderButton } = useNebrix();

    return (
        <section
            aria-label='Nebrix-Kundenbereich'
            className='relative mb-6 overflow-hidden rounded-[14px] border border-border bg-card p-5 shadow-sm sm:p-6'
        >
            <div aria-hidden className='nebrix-gradient absolute inset-y-0 left-0 w-1' />
            <div className='flex flex-col gap-4 lg:flex-row lg:items-center'>
                <div className='min-w-0 flex-1'>
                    <h2 className='text-base font-semibold text-card-foreground'>Verträge, Rechnungen und Support</h2>
                    <p className='mt-1 text-sm text-muted-foreground'>
                        Hier verwaltest du deine Gameserver. Laufzeiten, Upgrades, Rechnungen und Support-Tickets laufen
                        über den Nebrix-Kundenbereich.
                    </p>
                </div>
                <div className='flex flex-wrap gap-2'>
                    <a href={href('newTicket')} className={secondary}>
                        <LifeBuoy className='size-4' aria-hidden /> Support
                    </a>
                    <a href={href('invoices')} className={secondary}>
                        <Receipt className='size-4' aria-hidden /> Rechnungen
                    </a>
                    {orderButton && (
                        <a href={href('orderGameserver')} className={cn(action, 'bg-primary text-primary-foreground hover:bg-primary/88')}>
                            <ShoppingCart className='size-4' aria-hidden /> Gameserver bestellen
                        </a>
                    )}
                </div>
            </div>
        </section>
    );
}

/** Above the account page: this page only holds the game panel login, the customer account is in Nebrix. */
export function AccountNotice() {
    const { href } = useNebrix();

    return (
        <section
            aria-label='Hinweis zum Konto'
            className='mb-6 flex flex-col gap-3 rounded-[14px] border border-border bg-card p-4 text-sm shadow-sm sm:flex-row sm:items-center'
        >
            <UserRound className='size-5 shrink-0 text-accent' aria-hidden />
            <p className='min-w-0 flex-1 text-muted-foreground'>
                Hier änderst du nur die Zugangsdaten für das Gameserver-Panel. Kundendaten, Zahlungen und Support-Tickets
                verwaltest du im Nebrix-Kundenbereich.
            </p>
            <a href={href('profile')} className={secondary}>
                Zum Kundenkonto
            </a>
        </section>
    );
}
