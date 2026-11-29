<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\View;

use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductConfigurator;
use Nebrix\View\Translator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Singular and plural forms ("1 database" / "2 databases") through
 * Translator::plural() and the resource summaries that use them; every
 * text with forms has a German translation with the same number of forms.
 */
final class PluralTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private function translator(string $locale): Translator
    {
        $translator = new Translator(self::ROOT . '/resources/lang');
        $translator->setLocale($locale);

        return $translator;
    }

    public function testTheFormIsChosenByTheNumber(): void
    {
        $en = $this->translator('en');
        self::assertSame('1 database', $en->plural(':n database|:n databases', 1));
        self::assertSame('2 databases', $en->plural(':n database|:n databases', 2));
        self::assertSame('0 databases', $en->plural(':n database|:n databases', 0));
        self::assertSame('1 additional port', $en->plural(':n additional port|:n additional ports', 1));
        self::assertSame('1.5 cores', $en->plural(':n core|:n cores', 1.5));
        self::assertSame('-1 core', $en->plural(':n core|:n cores', -1));

        $de = $this->translator('de');
        self::assertSame('1 Datenbank', $de->plural(':n database|:n databases', 1));
        self::assertSame('2 Datenbanken', $de->plural(':n database|:n databases', 2));
        self::assertSame('0 Datenbanken', $de->plural(':n database|:n databases', 0));
        self::assertSame('1 zusätzlicher Port', $de->plural(':n additional port|:n additional ports', 1));
        self::assertSame('3 zusätzliche Ports', $de->plural(':n additional port|:n additional ports', 3));
        self::assertSame('1 Backup', $de->plural(':n backup|:n backups', 1));
        self::assertSame('1 Kern', $de->plural(':n core|:n cores', 1));
        self::assertSame('4 Kerne', $de->plural(':n core|:n cores', 4));
        self::assertSame('1 Slot', $de->plural(':n slot|:n slots', 1));
        // In another language without changing the current one (texts stored for a customer).
        self::assertSame('2 Kerne', $this->translator('en')->pluralTo('de', ':n core|:n cores', 2));
    }

    public function testPlaceholdersAndTextsWithoutForms(): void
    {
        $en = $this->translator('en');
        // :count and :n are the number unless given; other placeholders as usual.
        self::assertSame('{n} databases', $en->plural(':n database|:n databases', 2, ['n' => '{n}']));
        self::assertSame('3 files in Backups', $en->plural(':count file in :name|:count files in :name', 3, ['name' => 'Backups']));
        // A text without "|" is used for every number; an unknown key falls back to the English forms.
        self::assertSame('8 GB memory', $en->plural(':n GB memory', 8));
        self::assertSame('Ab 1 Kern', $this->translator('xx')->plural('Ab :n Kern|Ab :n Kernen', 1));
        self::assertSame(1, Translator::pluralIndex('de', 2));
        self::assertSame(0, Translator::pluralIndex('en', 1));
    }

    public function testResourceSummariesUseTheRightForms(): void
    {
        $de = $this->translator('de');
        $choice = ['memory_gb' => 8, 'cpu_cores' => 1, 'disk_gb' => 20, 'backups' => 1, 'databases' => 2, 'ports' => 1];
        self::assertSame('8 GB memory, 1 core, 20 GB storage, 1 backup, 2 databases, 1 additional port', ProductConfigurator::summaryText($de, 'en', ProductCategory::MINECRAFT, $choice));
        self::assertSame('8 GB Arbeitsspeicher, 1 Kern, 20 GB Speicher, 1 Backup, 2 Datenbanken, 1 zusätzlicher Port', ProductConfigurator::summaryText($de, 'de', ProductCategory::MINECRAFT, $choice));
        // Servers keep their previous wording (plural) and get the singular for one core.
        self::assertSame('4 vCores, 8 GB RAM, 50 GB disk', ProductConfigurator::summaryText($de, 'en', ProductCategory::VPS, ['cores' => 4, 'memory_gb' => 8, 'disk_gb' => 50]));
        self::assertSame('1 vCore, 1 GB RAM, 10 GB Speicher', ProductConfigurator::summaryText($de, 'de', ProductCategory::LXC, ['cores' => 1, 'memory_gb' => 1, 'disk_gb' => 10]));
        self::assertSame('1 Slot', ProductConfigurator::summaryText($de, 'de', ProductCategory::TEAMSPEAK, ['slots' => 1]));
    }

    /**
     * Every text with forms in the code and templates has a German
     * translation with the same number of forms.
     */
    public function testEveryTextWithFormsIsTranslated(): void
    {
        $german = Translator::load(self::ROOT . '/resources/lang', 'de');
        $texts = [];
        foreach ([self::ROOT . '/src' => '.php', self::ROOT . '/resources/views' => '.twig'] as $directory => $suffix) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
                if (!str_ends_with($file->getFilename(), $suffix)) {
                    continue;
                }
                // Texts with forms start with a placeholder or word and contain "|" between two ":n"/":count" forms.
                preg_match_all("/'((?:from )?:(?:n|count) [^'|]+\\|(?:from )?:(?:n|count) [^'|]+)'/", (string) file_get_contents($file->getPathname()), $matches);
                foreach ($matches[1] as $text) {
                    $texts[$text] = $file->getFilename();
                }
            }
        }
        self::assertArrayHasKey(':n database|:n databases', $texts, 'The scan finds the texts.');
        $problems = [];
        foreach ($texts as $text => $source) {
            if (!isset($german[$text])) {
                $problems[] = 'missing: ' . $text . ' (' . $source . ')';
            } elseif (substr_count($german[$text], '|') !== substr_count($text, '|')) {
                $problems[] = 'forms: ' . $text . ' (' . $source . ')';
            }
        }
        self::assertSame([], $problems);
    }
}
