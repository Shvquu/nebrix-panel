import { ArrowUpRight, LifeBuoy, ShoppingCart } from 'lucide-react';
import type { ViewProps } from '@pterodactyl/sdk/theme';
import { useNebrix } from '../nebrix';

/**
 * The split sign-in screen of the Nebrix panel (auth.css: `.auth-aside` + `.auth-main`): the brand on
 * a gradient beside the form. `Default` renders classic's auth layout inside, which keeps the brand
 * context the classic password and two-factor pages read.
 */
export default function AuthLayout({ model, Default }: ViewProps<'layout.auth'>) {
    const { href, orderButton } = useNebrix();
    const { brand } = model;

    return (
        <div data-nebrix-auth='' className='grid min-h-dvh lg:grid-cols-[minmax(0,1.05fr)_minmax(0,1fr)]'>
            <section className='nebrix-gradient relative isolate hidden flex-col justify-between gap-8 overflow-hidden p-12 text-white lg:flex'>
                <div aria-hidden className='absolute inset-0 -z-10 bg-[radial-gradient(40rem_24rem_at_10%_0%,rgba(255,255,255,.18),transparent_60%),radial-gradient(36rem_22rem_at_100%_100%,rgba(32,200,232,.28),transparent_60%)]' />
                <a href={href('dashboard')} className='flex items-center gap-3 text-xl font-extrabold text-white no-underline'>
                    {brand.logoUrl ? (
                        <img src={brand.logoUrl} alt={brand.name} className='h-9 w-auto' />
                    ) : (
                        <>
                            <span aria-hidden className='grid size-9 place-items-center rounded-[10px] bg-white/18 ring-1 ring-white/25'>
                                {brand.name.trim().charAt(0).toUpperCase() || 'N'}
                            </span>
                            {brand.name}
                        </>
                    )}
                </a>
                <div>
                    <h2 className='max-w-md text-[1.875rem] leading-tight font-bold tracking-tight text-white'>
                        Dein Gameserver-Panel
                    </h2>
                    <p className='mt-2 max-w-md text-[1.0625rem] text-white/80'>
                        Konsole, Dateien, Backups und Datenbanken deiner Gameserver an einem Ort. Verträge, Rechnungen und
                        Support findest du wie gewohnt im Nebrix-Kundenbereich.
                    </p>
                </div>
                <ul className='flex flex-wrap gap-2 text-sm'>
                    <li>
                        <a href={href('dashboard')} className='inline-flex items-center gap-1.5 rounded-full bg-white/14 px-3 py-1.5 text-white no-underline ring-1 ring-white/20 hover:bg-white/22'>
                            Zum Kundenbereich <ArrowUpRight className='size-3.5' aria-hidden />
                        </a>
                    </li>
                    <li>
                        <a href={href('newTicket')} className='inline-flex items-center gap-1.5 rounded-full bg-white/14 px-3 py-1.5 text-white no-underline ring-1 ring-white/20 hover:bg-white/22'>
                            <LifeBuoy className='size-3.5' aria-hidden /> Support
                        </a>
                    </li>
                    {orderButton && (
                        <li>
                            <a href={href('orderGameserver')} className='inline-flex items-center gap-1.5 rounded-full bg-white/14 px-3 py-1.5 text-white no-underline ring-1 ring-white/20 hover:bg-white/22'>
                                <ShoppingCart className='size-3.5' aria-hidden /> Gameserver bestellen
                            </a>
                        </li>
                    )}
                </ul>
            </section>
            <div className='flex min-w-0 flex-col justify-center px-4 py-10 sm:px-8'>
                <Default className='pt-0 xl:pt-0' />
            </div>
        </div>
    );
}
