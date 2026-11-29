<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Ai;

use Nebrix\Ai\TextTemplates;
use Nebrix\Marketing\LandingPages;
use Nebrix\Website\WebsiteCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Templates of the AI texts: strict JSON schemas and the mapping of the
 * structured answers onto the form formats of the panel (lengths enforced).
 */
final class TextTemplatesTest extends TestCase
{
    public function testEverySchemaIsStrict(): void
    {
        self::assertSame(['blog_post', 'blog_teaser', 'landing_page', 'product', 'seo', 'newsletter', 'social_post', 'help_article', 'canned_response'], array_keys(TextTemplates::all()));
        foreach (array_keys(TextTemplates::all()) as $template) {
            $schema = TextTemplates::schema($template);
            self::assertSame(array_keys(TextTemplates::get($template)['fields']), $schema['required'], $template);
            $this->assertStrict($schema, $template);
            self::assertArrayHasKey(TextTemplates::get($template)['main'], TextTemplates::get($template)['fields']);
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function assertStrict(array $node, string $path): void
    {
        if (($node['type'] ?? null) === 'object') {
            self::assertFalse($node['additionalProperties'], $path);
            self::assertSame(array_keys($node['properties']), $node['required'], $path);
            foreach ($node['properties'] as $name => $property) {
                $this->assertStrict($property, $path . '.' . $name);
            }
        }
        if (($node['type'] ?? null) === 'array') {
            $this->assertStrict($node['items'], $path . '[]');
        }
    }

    public function testBlogPost(): void
    {
        $fields = TextTemplates::map('blog_post', [
            'title' => "  „Schneller hosten mit NVMe“ \n",
            'teaser' => 'Unsere neuen Server sind da.',
            'outline' => ['Was ist neu?', '', 'Für wen?', 42],
            'body' => "## Was ist neu?\r\nMehr **Leistung**.\n\n\n\nEnde.",
        ]);

        self::assertSame(['title', 'teaser', 'outline', 'body'], array_keys($fields));
        self::assertSame('Schneller hosten mit NVMe', $fields['title'], 'One line, surrounding quotes removed.');
        self::assertSame("- Was ist neu?\n- Für wen?", $fields['outline']);
        self::assertSame("## Was ist neu?\nMehr **Leistung**.\n\nEnde.", $fields['body']);
    }

    public function testLandingPageAdvantagesAndFaqUseTheFormFormats(): void
    {
        $fields = TextTemplates::map('landing_page', [
            'hero_title' => 'Minecraft-Server *mieten*',
            'hero_teaser' => 'Starten Sie in wenigen Minuten.',
            'intro' => 'Ein **Server** für Ihre Community.',
            'features' => [
                ['title' => 'Schnell | sofort', 'text' => 'Bereit in Minuten.'],
                ['title' => 'Backups', 'text' => "Täglich\nautomatisch."],
                ['title' => '', 'text' => 'ohne Titel'],
                'kaputt',
            ],
            'faq' => [
                ['question' => 'Wie schnell ist der Server bereit?', 'answer' => "Nach der Zahlung.\n\nMeist sofort."],
                ['question' => 'Ohne Antwort', 'answer' => ''],
                ['question' => 'Kann ich wechseln?', 'answer' => 'Ja, jederzeit im Kundenbereich.'],
            ],
        ]);

        self::assertSame("Schnell – sofort | Bereit in Minuten.\nBackups | Täglich automatisch.", $fields['features']);
        self::assertSame([['title' => 'Schnell – sofort', 'text' => 'Bereit in Minuten.'], ['title' => 'Backups', 'text' => 'Täglich automatisch.']], LandingPages::features($fields['features']));
        self::assertSame([
            ['question' => 'Wie schnell ist der Server bereit?', 'answer' => "Nach der Zahlung.\nMeist sofort."],
            ['question' => 'Kann ich wechseln?', 'answer' => 'Ja, jederzeit im Kundenbereich.'],
        ], LandingPages::faq($fields['faq']), 'Blocks separated by blank lines, answers without blank lines.');
        self::assertSame('Minecraft-Server *mieten*', $fields['hero_title']);
    }

    public function testProductFeaturesUseTheWebsiteSectionFormat(): void
    {
        $fields = TextTemplates::map('product', [
            'description' => 'Ein schneller vServer für Ihre Projekte.',
            'features' => [
                ['heading' => '## Hardware', 'items' => ['- 4 vCPU-Kerne', '# 8 GB RAM', '', '€ 0 Einrichtung']],
                ['heading' => 'Leer', 'items' => []],
                ['heading' => '', 'items' => ['Support per Ticket']],
            ],
        ]);

        self::assertSame("# Hardware\n4 vCPU-Kerne\n8 GB RAM\n€ 0 Einrichtung\nSupport per Ticket", $fields['features']);
        self::assertSame([
            ['title' => 'Hardware', 'items' => ['4 vCPU-Kerne', '8 GB RAM', '€ 0 Einrichtung', 'Support per Ticket']],
        ], WebsiteCatalog::sections($fields['features']), 'Items never start with "#"; sections without items are dropped.');
    }

    public function testSeoTitleAndDescriptionAreShortenedSafely(): void
    {
        $title = 'Günstige Minecraft-Server mieten für Ihre Community mit Übersicht und Backups';
        $description = str_repeat('Schnelle Server für Spieler und Teams in Deutschland ', 5);
        $fields = TextTemplates::map('seo', ['seo_title' => $title, 'meta_description' => $description]);

        self::assertLessThanOrEqual(60, mb_strlen($fields['seo_title']));
        self::assertStringStartsWith($fields['seo_title'], $title, 'Cut at a word boundary.');
        self::assertStringEndsNotWith(' ', $fields['seo_title']);
        self::assertStringNotContainsString('…', $fields['seo_title']);
        self::assertLessThanOrEqual(155, mb_strlen($fields['meta_description']));
        self::assertStringEndsWith('…', $fields['meta_description']);
        self::assertTrue(mb_check_encoding($fields['meta_description'], 'UTF-8'));

        self::assertSame('Ärger', TextTemplates::truncate('Ärger überall', 7, false));
        self::assertSame('Ärger…', TextTemplates::truncate('Ärger überall', 7));
        self::assertSame('ÄÖÜäöüß', TextTemplates::truncate('ÄÖÜäöüßÄÖÜ', 7, false), 'No word boundary: cut by characters, never inside a character.');
        self::assertSame('kurz', TextTemplates::truncate(' kurz ', 60));
    }

    public function testNewsletterSocialHelpArticleAndCannedResponse(): void
    {
        self::assertSame(['subject' => 'Neuigkeiten im Dezember', 'body' => "Guten Tag,\n\n## Neu\nText."], TextTemplates::map('newsletter', ['subject' => "Neuigkeiten\nim Dezember", 'body' => "Guten Tag,\n\n## Neu\nText."]));
        self::assertSame(['text' => 'Unsere neuen Server sind da.', 'hashtags' => '#Hosting #NVMe #Server2026'], TextTemplates::map('social_post', ['text' => 'Unsere neuen Server sind da.', 'hashtags' => ['#Hosting', 'NVMe', 'Server 2026', '!!!']]));
        self::assertSame(['title' => 'Passwort zurücksetzen', 'body' => "## Schritte\n1. `Dienste` öffnen"], TextTemplates::map('help_article', ['title' => 'Passwort zurücksetzen', 'body' => "## Schritte\n1. `Dienste` öffnen"]));
        self::assertSame(['title' => 'Zahlung erhalten', 'body' => "Guten Tag {customer_name},\n\nvielen Dank.\n\n{staff_name}"], TextTemplates::map('canned_response', ['title' => 'Zahlung erhalten', 'body' => "Guten Tag {customer_name},\n\nvielen Dank.\n\n{staff_name}"]));
        self::assertSame(['teaser' => 'Kurz und gut.'], TextTemplates::map('blog_teaser', ['teaser' => 'Kurz und gut.']));
    }

    public function testMalformedValuesBecomeEmptyAndUnstructuredTextGoesIntoTheMainField(): void
    {
        self::assertSame(['title' => '', 'teaser' => '', 'outline' => '', 'body' => ''], TextTemplates::map('blog_post', ['title' => 42, 'teaser' => ['x'], 'outline' => 'kein Array', 'extra' => 'ignored']));
        self::assertSame(['title' => '', 'teaser' => '', 'outline' => '', 'body' => 'Nur Text ohne JSON.'], TextTemplates::fallback('blog_post', "  Nur Text ohne JSON.\x07 "));
        self::assertSame(['seo_title' => '', 'meta_description' => str_repeat('a', 154) . '…'], TextTemplates::fallback('seo', str_repeat('a', 300)));
        self::assertSame(['description' => 'Text', 'features' => ''], TextTemplates::fallback('product', 'Text'));
        $this->expectException(\InvalidArgumentException::class);
        TextTemplates::get('unknown');
    }
}
