<?php

declare(strict_types=1);

/*
 * Discord announcements and status (DOCUMENTATION/DISCORD.md): channels for
 * the changelog, blog posts, manual announcements and the status board,
 * switches per kind and the role mentioned with new messages. Shown in
 * Admin → Settings → Discord.
 *
 * A mentioned role is the only mention a message can ever resolve
 * (allowed_mentions lists exactly that role).
 */
return [
    // ------------------------------------------------------------ news
    'discord_announce.changelog_enabled' => ['group' => 'discord_announce', 'type' => 'bool', 'default' => false, 'label' => 'Post changelog entries to Discord', 'help' => 'Posted when an entry becomes public, edited when it changes and removed when it is deleted or set back to draft.'],
    'discord_announce.changelog_channel' => ['group' => 'discord_announce', 'type' => 'string', 'default' => '', 'label' => 'Channel for the changelog (channel ID)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_announce.changelog_role' => ['group' => 'discord_announce', 'type' => 'string', 'default' => '', 'label' => 'Role mentioned with new changelog entries (role ID, optional)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_announce.blog_enabled' => ['group' => 'discord_announce', 'type' => 'bool', 'default' => false, 'label' => 'Post blog posts to Discord', 'help' => 'Only posts that become public from now on (or within the last 7 days) are posted; older posts are left out.'],
    'discord_announce.blog_channel' => ['group' => 'discord_announce', 'type' => 'string', 'default' => '', 'label' => 'Channel for blog posts (channel ID)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_announce.blog_role' => ['group' => 'discord_announce', 'type' => 'string', 'default' => '', 'label' => 'Role mentioned with new blog posts (role ID, optional)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_announce.announcement_channel' => ['group' => 'discord_announce', 'type' => 'string', 'default' => '', 'label' => 'Default channel for announcements (channel ID)', 'help' => 'Announcements are written in Admin → Discord → Announcements.', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_announce.announcement_role' => ['group' => 'discord_announce', 'type' => 'string', 'default' => '', 'label' => 'Role suggested for announcements (role ID, optional)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],

    // ------------------------------------------------------------ status
    'discord_status.enabled' => ['group' => 'discord_status', 'type' => 'bool', 'default' => false, 'label' => 'Show the status page in Discord', 'help' => 'A status board message that is kept up to date, and one message per incident or maintenance with its latest update.'],
    'discord_status.channel' => ['group' => 'discord_status', 'type' => 'string', 'default' => '', 'label' => 'Status channel (channel ID)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_status.incident_role' => ['group' => 'discord_status', 'type' => 'string', 'default' => '', 'label' => 'Role mentioned with new incidents (role ID, optional)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord_status.presence' => ['group' => 'discord_status', 'type' => 'bool', 'default' => true, 'label' => 'Show the state of the status page as bot status', 'help' => 'For example "Watching All systems operational". A fixed bot status text (Bot & commands) takes precedence.'],
];
