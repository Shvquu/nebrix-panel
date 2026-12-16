import { useId, type FormEvent } from 'react';
import { Button, Input, Label, PanelLink, type FieldModel } from '@pterodactyl/sdk';
import { Slot, type ViewProps } from '@pterodactyl/sdk/theme';
import { useNebrix } from '../nebrix';

/** Spreads the engine's `fieldProps` (name, type, autocomplete, value, handlers) onto the input. */
function Field({ field, label }: { field: FieldModel; label: string }) {
    const id = useId();

    return (
        <div className='space-y-1.5'>
            <Label htmlFor={id}>{label}</Label>
            <Input
                {...field.fieldProps}
                id={id}
                $hasError={field.error !== null}
                aria-invalid={field.error !== null || undefined}
                aria-describedby={field.error ? `${id}-error` : undefined}
            />
            {field.error && (
                <p id={`${id}-error`} className='input-help error'>
                    {field.error}
                </p>
            )}
        </div>
    );
}

/**
 * The sign-in card of the Nebrix panel (`.auth-card`). The engine owns the request, the CSRF cookie,
 * the captcha, two-factor and the redirect: the form submits through `model.submit`.
 */
export default function LoginPage({ model, className }: ViewProps<'page.auth.login'>) {
    const { fields, Captcha } = model;
    const { href } = useNebrix();
    const submit = (event: FormEvent) => {
        event.preventDefault();
        model.submit();
    };

    return (
        <div className={className ?? 'mx-auto w-full max-w-auth'}>
            <form
                onSubmit={submit}
                noValidate
                className='space-y-5 rounded-[18px] border border-border bg-card p-6 text-card-foreground shadow-md sm:p-8'
            >
                <div>
                    <h1 className='text-2xl font-bold tracking-tight'>Anmelden</h1>
                    <p className='mt-1 text-sm text-muted-foreground'>Melde dich mit deinen Zugangsdaten für das Gameserver-Panel an.</p>
                </div>
                <Field field={fields.username} label='Benutzername oder E-Mail' />
                <Field field={fields.password} label='Passwort' />
                <Button type='submit' size='xlarge' disabled={!model.canSubmit} isLoading={model.submitting}>
                    Anmelden
                </Button>
                <Slot name='auth.login.form.after' data={model.route} />
                {Captcha && <Captcha />}
                <PanelLink destination={model.forgotPassword} className='block text-center text-sm font-semibold text-primary no-underline hover:underline'>
                    Passwort vergessen?
                </PanelLink>
            </form>
            <p className='mt-5 text-center text-sm text-muted-foreground'>
                Probleme beim Anmelden?{' '}
                <a href={href('newTicket')} className='font-semibold text-primary no-underline hover:underline'>
                    Support kontaktieren
                </a>
            </p>
        </div>
    );
}
