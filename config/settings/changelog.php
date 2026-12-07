<?php

declare(strict_types=1);

/*
 * Public changelog (/changelog). Entries are written in Marketing →
 * Changelog. Shown in Admin → Settings → Marketing.
 */
return [
    'changelog.enabled' => ['group' => 'changelog', 'type' => 'bool', 'default' => false, 'label' => 'Show the changelog on the website', 'help' => 'Adds /changelog and a link in the footer of the website. Entries are written in Marketing → Changelog.'],
    'changelog.per_page' => ['group' => 'changelog', 'type' => 'int', 'default' => 20, 'label' => 'Entries per page', 'rules' => 'required|int|min:5|max:100'],
];
