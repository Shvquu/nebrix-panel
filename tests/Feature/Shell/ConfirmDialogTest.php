<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use Nebrix\Auth\Role;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * The shared confirmation dialog (partials/ui/confirm.twig, ui/confirm.js): rendered
 * once per customer and admin page, opened by ui/confirm.js for every form with a
 * data-confirm question; without JavaScript the forms submit directly.
 */
final class ConfirmDialogTest extends FeatureTestCase
{
    use ShellTestHelpers;

    private const DIALOG = '<dialog class="ui-dialog ui-dialog--sm ui-dialog--confirm" data-confirm-dialog aria-labelledby="ui-confirm-title" aria-describedby="ui-confirm-text">';

    public function testCustomerAndAdminPagesRenderTheDialogOnce(): void
    {
        $this->actingAs($this->createUser());
        $page = $this->get('/dashboard')->body();
        self::assertSame(1, substr_count($page, self::DIALOG));
        self::assertStringContainsString('<h2 id="ui-confirm-title" data-confirm-title>Please confirm</h2>', $page);
        self::assertStringContainsString('<p id="ui-confirm-text" data-confirm-text></p>', $page);
        self::assertStringContainsString('<button type="button" class="btn btn-outline" data-confirm-cancel>Cancel</button>', $page);
        self::assertStringContainsString('<button type="button" class="btn btn-primary" data-confirm-ok>Confirm</button>', $page);
        self::assertMatchesRegularExpression('#<script src="/assets/js/ui/confirm\.js\?v=[0-9a-f]+" defer></script>#', $page);

        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        $admin = $this->get('/admin')->body();
        self::assertSame(1, substr_count($admin, self::DIALOG));
        self::assertStringContainsString('js/ui/confirm.js', $admin);
    }

    public function testAuthPagesDoNotRenderTheDialog(): void
    {
        $login = $this->get('/login')->body();
        self::assertStringNotContainsString('data-confirm-dialog', $login);
        self::assertStringNotContainsString('js/ui/confirm.js', $login);
    }

    public function testFormsKeepTheirQuestionAndTheScriptsFallBackWithoutTheDialog(): void
    {
        $customer = $this->createUser();
        $service = $this->makeService($customer, 'ending-vps');
        $this->db->run('UPDATE nx_services SET cancel_at = ? WHERE id = ?', ['2027-01-31 00:00:00', $service]);
        $this->actingAs($customer);
        $page = $this->get('/services/' . $service)->body();
        self::assertStringContainsString('data-confirm="Take back the cancellation? The service will be renewed as usual."', $page, 'The question stays on the form (no-JS fallback = plain submit).');

        $root = dirname(__DIR__, 3) . '/public/assets/js/';
        $app = (string) file_get_contents($root . 'app.js');
        self::assertStringContainsString('!window.NebrixConfirm && !window.confirm(message)', $app, 'window.confirm only without the dialog module.');
        $confirm = (string) file_get_contents($root . 'ui/confirm.js');
        self::assertStringContainsString("typeof dialog.showModal !== 'function'", $confirm, 'Feature detection: without showModal the module stays out.');
        self::assertStringContainsString("dialog.addEventListener('cancel'", $confirm, 'Escape answers "no".');
        self::assertStringContainsString('form.requestSubmit', $confirm);
        self::assertStringContainsString("'alertdialog'", $confirm, 'Danger tone is announced as an alert dialog.');
        self::assertStringContainsString('window.NebrixConfirm = { ask: ask }', $confirm);
    }

    public function testTheScriptImplementsTheGenericDataConfirmContract(): void
    {
        $confirm = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/ui/confirm.js');
        self::assertStringContainsString("document.addEventListener('submit'", $confirm, 'Forms are handled by delegation (forms added later are covered).');
        self::assertStringContainsString("document.addEventListener('click'", $confirm, 'Links and plain buttons are handled by delegation.');
        self::assertStringContainsString("submitter.hasAttribute('data-confirm') ? submitter : form", $confirm, 'A submit button may carry its own question.');
        self::assertStringContainsString('form.requestSubmit(button)', $confirm, 'The chosen submitter (formaction, name/value) is kept.');
        self::assertStringContainsString("'data-confirm-tone'", $confirm);
        self::assertStringContainsString("'data-confirm-label'", $confirm);
        self::assertStringContainsString("'data-confirm-title'", $confirm);
        self::assertStringContainsString("closest('[data-confirm]')", $confirm);
        self::assertSame(1, substr_count($confirm, 'window.NebrixConfirm ='), 'Only ask() is exposed.');
    }
}
