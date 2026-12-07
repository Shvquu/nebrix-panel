<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Discord\Bot\BotContext;
use Nebrix\Status\StatusService;

/**
 * Discord texts of the status page: the status board, one message per
 * incident or maintenance, the /status answer and the bot status. All data
 * comes from StatusService::overview() (only published entries and visible
 * components, like the public status page).
 *
 * Discord limits an embed to 6000 characters: descriptions are cut to 3500,
 * list fields to 1024 characters.
 */
final class StatusMessages
{
    /** Overall / component state => [emoji, overall label, component label, colour] (labels as on the status page). */
    private const STATES = [
        StatusService::OPERATIONAL => ['🟢', 'All systems operational', 'Operational', 0x2ECC71],
        StatusService::MAINTENANCE => ['🔧', 'Maintenance in progress', 'Maintenance', 0x3498DB],
        StatusService::DEGRADED => ['🟡', 'Some systems are degraded', 'Degraded performance', 0xF1C40F],
        StatusService::PARTIAL_OUTAGE => ['🟠', 'Partial outage', 'Partial outage', 0xE67E22],
        StatusService::MAJOR_OUTAGE => ['🔴', 'Major outage', 'Major outage', 0xE74C3C],
    ];

    private const STATUS_LABELS = [
        'investigating' => 'Investigating', 'identified' => 'Identified', 'monitoring' => 'Monitoring', 'resolved' => 'Resolved',
        'scheduled' => 'Scheduled', 'in_progress' => 'In progress', 'completed' => 'Completed',
    ];

    private const IMPACTS = [
        'none' => ['⚪', 'None (information)', 0x95A5A6],
        'minor' => ['🟡', 'Minor (degraded performance)', 0xF1C40F],
        'major' => ['🟠', 'Major (partial outage)', 0xE67E22],
        'critical' => ['🔴', 'Critical (major outage)', 0xE74C3C],
    ];

    public function __construct(private readonly BotContext $context)
    {
    }

    public static function emoji(string $state): string
    {
        return self::STATES[$state][0] ?? '⚪';
    }

    /** "All systems operational", "Partial outage", … in $language. */
    public function stateLabel(string $state, string $language): string
    {
        return $this->context->t($language, self::STATES[$state][1] ?? self::STATES[StatusService::OPERATIONAL][1]);
    }

    /**
     * The status board: overall state, components by group, current
     * incidents and upcoming maintenance.
     *
     * @param array{state: string, groups: array<string, list<array<string, mixed>>>, active: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, history: list<array<string, mixed>>} $overview
     * @return array<string, mixed>
     */
    public function boardEmbed(array $overview, string $language): array
    {
        $blocks = [];
        foreach ($overview['groups'] as $group => $components) {
            $lines = $group !== '' ? ['**' . BotContext::escape((string) $group) . '**'] : [];
            foreach ($components as $component) {
                $state = (string) $component['effective_status'];
                $lines[] = self::emoji($state) . ' ' . BotContext::escape((string) $component['name']) . ' – ' . $this->context->t($language, self::STATES[$state][2] ?? 'Operational');
            }
            $blocks[] = implode("\n", $lines);
        }
        $description = $blocks !== [] ? implode("\n\n", $blocks) : $this->context->t($language, 'No components have been set up yet.');

        $fields = [];
        if ($overview['active'] !== []) {
            $fields[] = ['name' => $this->context->t($language, 'Current incidents'), 'value' => $this->incidentList($overview['active'], $language, false)];
        }
        if ($overview['upcoming'] !== []) {
            $fields[] = ['name' => $this->context->t($language, 'Scheduled maintenance'), 'value' => $this->incidentList($overview['upcoming'], $language, true)];
        }

        return [
            'title' => self::emoji($overview['state']) . ' ' . $this->stateLabel($overview['state'], $language),
            'url' => $this->context->url('/status'),
            'description' => self::cut($description, 3500),
            'color' => self::STATES[$overview['state']][3] ?? self::STATES[StatusService::OPERATIONAL][3],
            'fields' => $fields,
            'footer' => ['text' => mb_substr($this->context->brand() . ' · ' . $this->context->t($language, 'Status'), 0, 2048)],
        ];
    }

    /**
     * One incident or maintenance with its latest update.
     *
     * @param array<string, mixed> $incident a row of StatusService::overview()
     * @return array<string, mixed>
     */
    public function incidentEmbed(array $incident, string $language): array
    {
        $maintenance = $incident['type'] === StatusService::PLANNED;
        $status = (string) $incident['status'];
        $final = StatusService::isFinal($status);
        $impact = self::IMPACTS[(string) $incident['impact']] ?? self::IMPACTS['minor'];
        $latest = $incident['updates'][0] ?? null;

        $fields = [['name' => $this->context->t($language, 'Status'), 'value' => ($final ? '✅ ' : '') . $this->context->t($language, self::STATUS_LABELS[$status] ?? 'Investigating'), 'inline' => true]];
        if (!$maintenance) {
            $fields[] = ['name' => $this->context->t($language, 'Impact'), 'value' => $impact[0] . ' ' . $this->context->t($language, $impact[1]), 'inline' => true];
        }
        $window = self::timestamp((string) $incident['starts_at'], 'f');
        if ($maintenance && $incident['ends_at'] !== null) {
            $window .= ' – ' . self::timestamp((string) $incident['ends_at'], 'f');
        }
        $fields[] = ['name' => $this->context->t($language, $maintenance ? 'Maintenance window' : 'Since'), 'value' => $window, 'inline' => true];
        if ($incident['components'] !== []) {
            $names = array_map(static fn (array $c): string => BotContext::escape((string) $c['name']), $incident['components']);
            $fields[] = ['name' => $this->context->t($language, 'Affects:'), 'value' => self::cut(implode(', ', $names), 1024)];
        }

        $embed = [
            'title' => mb_substr(($final ? '✅' : ($maintenance ? '🔧' : $impact[0])) . ' ' . BotContext::escape((string) $incident['title']), 0, 256),
            'url' => $this->context->url('/status'),
            'color' => $final ? self::STATES[StatusService::OPERATIONAL][3] : ($maintenance ? self::STATES[StatusService::MAINTENANCE][3] : $impact[2]),
            'fields' => $fields,
            'footer' => ['text' => $this->context->t($language, $maintenance ? 'Maintenance' : 'Incident')],
        ];
        if ($latest !== null) {
            if (trim((string) $latest['message']) !== '') {
                $embed['description'] = self::cut(BotContext::escape((string) $latest['message']), 3000);
            }
            $embed['timestamp'] = self::iso((string) $latest['created_at']);
        }

        return $embed;
    }

    /**
     * Short summary for /status.
     *
     * @param array{state: string, groups: array<string, list<array<string, mixed>>>, active: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, history: list<array<string, mixed>>} $overview
     * @return array<string, mixed>
     */
    public function summaryEmbed(array $overview, string $language): array
    {
        $affected = [];
        foreach ($overview['groups'] as $components) {
            foreach ($components as $component) {
                $state = (string) $component['effective_status'];
                if ($state !== StatusService::OPERATIONAL) {
                    $affected[] = self::emoji($state) . ' ' . BotContext::escape((string) $component['name']) . ' – ' . $this->context->t($language, self::STATES[$state][2] ?? 'Operational');
                }
            }
        }
        $fields = [];
        if ($overview['active'] !== []) {
            $fields[] = ['name' => $this->context->t($language, 'Current incidents'), 'value' => $this->incidentList($overview['active'], $language, false)];
        }
        if ($overview['upcoming'] !== []) {
            $fields[] = ['name' => $this->context->t($language, 'Scheduled maintenance'), 'value' => $this->incidentList($overview['upcoming'], $language, true)];
        }

        return [
            'title' => self::emoji($overview['state']) . ' ' . $this->stateLabel($overview['state'], $language),
            'url' => $this->context->url('/status'),
            'description' => $affected !== [] ? self::cut(implode("\n", $affected), 3500) : $this->context->t($language, 'All components are working normally.'),
            'color' => self::STATES[$overview['state']][3] ?? self::STATES[StatusService::OPERATIONAL][3],
            'fields' => $fields,
        ];
    }

    /**
     * Bot status: "All systems operational", "1 incident", …
     *
     * @param array{state: string, groups: array<string, list<array<string, mixed>>>, active: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, history: list<array<string, mixed>>} $overview
     * @return array{text: string, status: string}
     */
    public function presence(array $overview, string $language): array
    {
        $incidents = count(array_filter($overview['active'], static fn (array $i): bool => $i['type'] !== StatusService::PLANNED));
        $severe = in_array($overview['state'], [StatusService::PARTIAL_OUTAGE, StatusService::MAJOR_OUTAGE], true);
        if ($incidents > 0) {
            $text = $incidents === 1 ? $this->context->t($language, '1 incident') : $this->context->t($language, ':n incidents', ['n' => $incidents]);

            return ['text' => $text, 'status' => $severe ? 'dnd' : 'idle'];
        }
        if ($overview['state'] === StatusService::OPERATIONAL) {
            return ['text' => $this->stateLabel(StatusService::OPERATIONAL, $language), 'status' => 'online'];
        }

        return ['text' => $this->stateLabel($overview['state'], $language), 'status' => $severe ? 'dnd' : 'idle'];
    }

    /**
     * @param list<array<string, mixed>> $incidents
     */
    private function incidentList(array $incidents, string $language, bool $upcoming): string
    {
        $lines = [];
        foreach ($incidents as $incident) {
            $maintenance = $incident['type'] === StatusService::PLANNED;
            $emoji = $maintenance ? '🔧' : (self::IMPACTS[(string) $incident['impact']][0] ?? '🟡');
            $lines[] = $emoji . ' ' . BotContext::escape((string) $incident['title']) . ' – '
                . ($upcoming ? self::timestamp((string) $incident['starts_at'], 'f') : $this->context->t($language, self::STATUS_LABELS[(string) $incident['status']] ?? 'Investigating'));
        }

        return self::cut(implode("\n", $lines), 1024);
    }

    /** Discord renders the time in the reader's time zone and language. */
    public static function timestamp(string $utc, string $style): string
    {
        return '<t:' . (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp() . ':' . $style . '>';
    }

    public static function iso(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }

    /** Cuts at a line end when possible, never in the middle of a Discord timestamp. */
    public static function cut(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit - 1);
        $line = mb_strrpos($cut, "\n");

        return rtrim($line !== false && $line > $limit / 2 ? mb_substr($cut, 0, $line) : $cut) . '…';
    }
}
