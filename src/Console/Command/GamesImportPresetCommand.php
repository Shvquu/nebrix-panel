<?php

declare(strict_types=1);

namespace Nebrix\Console\Command;

use Nebrix\Billing\Money;
use Nebrix\Console\Command;
use Nebrix\Console\Input;
use Nebrix\Console\Output;
use Nebrix\Game\GameVariantService;
use Nebrix\Game\PresetImportException;
use Nebrix\Game\PresetImporter;
use Nebrix\Integration\IntegrationException;

/**
 * bin/nebrix games:import-preset --integration=ID [--location=ID] [--dry-run]
 *
 * Imports the game catalog preset (resources/games/preset.php) like
 * Admin → Games → "Import preset": games, server software matched from the
 * Pterodactyl panel and products with prices. --dry-run only shows what
 * would happen. Nothing existing is overwritten.
 */
final class GamesImportPresetCommand implements Command
{
    public function __construct(
        private readonly PresetImporter $importer,
        private readonly GameVariantService $panels,
    ) {
    }

    public static function description(): string
    {
        return 'Import the game catalog preset (--integration=ID [--location=ID] [--dry-run])';
    }

    public function run(Input $input, Output $output): int
    {
        $integrationId = (string) $input->option('integration', '');
        $locationId = (string) $input->option('location', '');
        if (preg_match('/^\d{1,10}$/', $integrationId) !== 1 || ($locationId !== '' && preg_match('/^\d{1,10}$/', $locationId) !== 1)) {
            $output->error('Usage: bin/nebrix games:import-preset --integration=ID [--location=ID] [--dry-run]');

            return 2;
        }
        $integration = $this->panels->panel((int) $integrationId);
        if ($integration === null) {
            $output->error('Choose an active Pterodactyl integration (--integration=ID).');

            return 2;
        }
        $dryRun = $input->flag('dry-run');
        try {
            $report = $dryRun
                ? $this->importer->preview($integration, $locationId !== '' ? (int) $locationId : null)
                : $this->importer->apply($integration, $locationId !== '' ? (int) $locationId : null, null, null);
        } catch (IntegrationException $exception) {
            $output->error('Pterodactyl could not be reached or answered with an error: ' . $exception->getMessage());

            return 1;
        } catch (PresetImportException $exception) {
            $output->error($exception->getMessage());

            return 1;
        }

        $output->info(sprintf('%s · Pterodactyl %s · location #%d %s', $dryRun ? 'Dry run (nothing is changed)' : 'Import', $report['generation'] === 2 ? '2.x' : '1.x', $report['location'], $report['location_name']));
        foreach ($report['games'] as $game) {
            $state = $game['action'] === 'skip' ? 'exists – skipped' : ($game['active'] ? 'new, active' : 'new, INACTIVE – assign an egg');
            $output->line(sprintf('%-26s %s', $game['name'], $state));
            foreach ($game['matched'] as $matched) {
                $output->line(sprintf('    software  %-14s ← egg #%d %s%s', $matched['variant'], $matched['egg_id'], $matched['egg'], $matched['default'] ? ' (default)' : ''));
            }
            if ($game['missing'] !== []) {
                $output->line('    not in the panel: ' . implode(', ', $game['missing']));
            }
            foreach ($game['products'] as $product) {
                $output->line(sprintf(
                    '    %-8s %-32s net %9s  gross %9s%s',
                    $product['action'],
                    $product['name'],
                    Money::format($product['net'], 'EUR'),
                    Money::format($product['gross'], 'EUR'),
                    $product['exact'] ? '' : ' (target ' . Money::format($product['gross_target'], 'EUR') . ' not possible with 19 % VAT)',
                ));
            }
        }
        $counts = $report['counts'];
        $output->success(sprintf(
            '%d game(s) %s (%d without egg), %d variant(s), %d product(s); %d game(s) and %d product(s) skipped.',
            $counts['games'],
            $dryRun ? 'would be created' : 'created',
            $counts['unmatched'],
            $counts['variants'],
            $counts['products'],
            $counts['games_skipped'],
            $counts['products_skipped'],
        ));

        return 0;
    }
}
