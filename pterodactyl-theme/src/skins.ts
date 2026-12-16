import { skin, type PrimitiveState, type ThemeSkins } from '@pterodactyl/sdk/theme';

type ButtonState = PrimitiveState<'Button'>;

/** `.ui-btn--primary`, `--danger`, `--success` and `--subtle` of the Nebrix panel. */
const fills: Record<ButtonState['color'], string> = {
    primary: 'border-transparent bg-primary text-primary-foreground shadow-sm hover:not-disabled:bg-primary/88',
    grey: 'border-transparent bg-secondary text-secondary-foreground hover:not-disabled:bg-border',
    green: 'border-transparent bg-success text-success-foreground hover:not-disabled:bg-success/85',
    red: 'border-transparent bg-destructive text-destructive-foreground hover:not-disabled:bg-destructive/85',
    orange: 'border-transparent bg-caution text-caution-foreground hover:not-disabled:bg-caution/85',
};

/** `.ui-btn--ghost`: transparent with a border, tinted by the colour on hover. */
const outlines: Record<ButtonState['color'], string> = {
    primary: 'hover:not-disabled:border-primary hover:not-disabled:bg-primary/12',
    grey: 'hover:not-disabled:bg-secondary',
    green: 'hover:not-disabled:border-success hover:not-disabled:bg-success/12',
    red: 'hover:not-disabled:border-destructive hover:not-disabled:bg-destructive/12 hover:not-disabled:text-destructive',
    orange: 'hover:not-disabled:border-caution hover:not-disabled:bg-caution/12',
};

const sizes: Record<ButtonState['size'], string> = {
    xsmall: 'min-h-8 px-2.5 py-1 text-xs rounded-md',
    small: 'min-h-[2.375rem] px-[0.95rem] py-2 text-[0.8125rem]',
    large: 'min-h-11 px-5 py-2.5 text-[0.9375rem]',
    xlarge: 'min-h-11 w-full px-5 py-2.5 text-[0.9375rem]',
};

/**
 * Nebrix buttons and cards (`.ui-btn`, `.ui-card`); every primitive left out keeps classic's recipe.
 */
export const skins = {
    // Replaces the root recipe; the spinner and label keep classic's.
    Button: skin('Button', {
        root: ({ color, size, secondary }) =>
            [
                'relative inline-flex items-center justify-center gap-1.5 rounded-[10px] border font-semibold leading-tight',
                'transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-55 disabled:shadow-none',
                'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
                sizes[size],
                secondary ? `border-input-border bg-transparent text-foreground ${outlines[color]}` : fills[color],
            ].join(' '),
    }),
    Card: skin('Card', {
        root: (state, below) => below('rounded-[14px] border border-border shadow-sm'),
    }),
    Badge: skin('Badge', {
        root: (state, below) => below('rounded-full font-semibold'),
    }),
} satisfies ThemeSkins;
