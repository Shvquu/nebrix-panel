<?php

declare(strict_types=1);

/*
 * Settings of the marketing area (Admin → Configuration → Marketing):
 * search engines and social networks, blog, newsletter and review
 * invitations. Format as in config/settings.php.
 */

return [
    // ------------------------------------------------------------ SEO & sharing
    'seo.og_image' => ['group' => 'seo_files', 'type' => 'string', 'default' => '', 'label' => 'Preview image for social networks'],
    'seo.home_description' => ['group' => 'seo', 'type' => 'text', 'default' => '', 'label' => 'Meta description of the start page (empty = default text)', 'rules' => 'nullable|string|max:320', 'help' => 'Shown by search engines below the title; about 150 characters.'],
    'seo.same_as' => ['group' => 'seo', 'type' => 'text', 'default' => '', 'label' => 'Profiles of your company (one https:// address per line)', 'rules' => 'nullable|string|max:2000|regex:#^(https://[^\s<>"]{3,300}\s*)*$#', 'help' => 'E.g. your pages on LinkedIn, X or Trustpilot; included in the structured data of the start page.'],

    // ----------------------------------------------------------- social media
    // Profiles linked with their icons in the footer (Nebrix\Website\SocialLinks); empty = not shown.
    'social.discord' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Discord server (invite link)', 'rules' => \Nebrix\Website\SocialLinks::rule('discord'), 'help' => 'E.g. https://discord.gg/abc123 – use an invite link that does not expire.'],
    'social.youtube' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'YouTube', 'rules' => \Nebrix\Website\SocialLinks::rule('youtube'), 'help' => 'E.g. https://www.youtube.com/@nebrix'],
    'social.x' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'X (Twitter)', 'rules' => \Nebrix\Website\SocialLinks::rule('x'), 'help' => 'E.g. https://x.com/nebrix'],
    'social.instagram' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Instagram', 'rules' => \Nebrix\Website\SocialLinks::rule('instagram'), 'help' => 'E.g. https://www.instagram.com/nebrix'],
    'social.tiktok' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'TikTok', 'rules' => \Nebrix\Website\SocialLinks::rule('tiktok'), 'help' => 'E.g. https://www.tiktok.com/@nebrix'],
    'social.twitch' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Twitch', 'rules' => \Nebrix\Website\SocialLinks::rule('twitch')],
    'social.facebook' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Facebook', 'rules' => \Nebrix\Website\SocialLinks::rule('facebook')],
    'social.threads' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Threads', 'rules' => \Nebrix\Website\SocialLinks::rule('threads')],
    'social.bluesky' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Bluesky', 'rules' => \Nebrix\Website\SocialLinks::rule('bluesky')],
    'social.reddit' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'Reddit', 'rules' => \Nebrix\Website\SocialLinks::rule('reddit')],
    'social.github' => ['group' => 'social', 'type' => 'url', 'default' => '', 'label' => 'GitHub', 'rules' => \Nebrix\Website\SocialLinks::rule('github')],

    // ------------------------------------------------------------------- blog
    'blog.enabled' => ['group' => 'blog', 'type' => 'bool', 'default' => false, 'label' => 'Show the blog on the website', 'help' => 'Adds /blog, the news feed /blog/feed.xml and a link in the navigation. Posts are written in Marketing → Blog.'],
    'blog.per_page' => ['group' => 'blog', 'type' => 'int', 'default' => 10, 'label' => 'Posts per page', 'rules' => 'required|int|min:3|max:50'],
    'blog.home_posts' => ['group' => 'blog', 'type' => 'int', 'default' => 3, 'label' => 'Latest posts on the start page (0 = none)', 'rules' => 'required|int|min:0|max:6'],

    // ------------------------------------------------------- Holo AI blog
    'holo.embed_code' => ['group' => 'holo', 'type' => 'text', 'default' => '', 'label' => 'Embed code of the Holo AI blog', 'rules' => 'nullable|string|max:600|regex:' . \Nebrix\Marketing\HoloBlog::SETTING_PATTERN, 'help' => 'In Holo AI (tryholo.ai): copy the embed code (<div id="holo-blog"> and <script src="…">) and paste it here; the script address alone works too. Adds the guide page /ratgeber with the articles of Holo, a link in the navigation and an entry in the sitemap. Enter https://your-domain/ratgeber as the blog address in Holo. Empty = no guide page.'],
    'holo.nav_label' => ['group' => 'holo', 'type' => 'string', 'default' => '', 'label' => 'Name of the page in the navigation (empty = "Guides")', 'rules' => 'nullable|string|max:30'],

    // ------------------------------------------------------------- newsletter
    'newsletter.enabled' => ['group' => 'newsletter', 'type' => 'bool', 'default' => false, 'label' => 'Offer the newsletter', 'help' => 'Sign-up on the website (/newsletter) and in the customer account with double opt-in. Only confirmed addresses receive campaigns.'],
    'newsletter.confirm_hours' => ['group' => 'newsletter', 'type' => 'int', 'default' => 48, 'label' => 'Confirmation link valid for … hours', 'rules' => 'required|int|min:1|max:168'],
    'newsletter.confirm_mails_per_domain' => ['group' => 'newsletter', 'type' => 'int', 'default' => 20, 'label' => 'Confirmation e-mails per recipient domain and hour', 'rules' => 'required|int|min:1|max:1000', 'help' => 'Stops sign-ups of many addresses of one domain (e.g. a catch-all mailbox); large mail providers such as gmail.com count as one domain.'],
    'newsletter.confirm_mails_per_hour' => ['group' => 'newsletter', 'type' => 'int', 'default' => 100, 'label' => 'Confirmation e-mails per hour in total', 'rules' => 'required|int|min:1|max:10000', 'help' => 'Protects the reputation of your mail server if the sign-up form is abused. Reaching the limit is logged as a warning; further sign-ups get no e-mail until the next hour.'],
    'newsletter.batch_size' => ['group' => 'newsletter', 'type' => 'int', 'default' => 50, 'label' => 'E-mails per batch', 'rules' => 'required|int|min:1|max:1000', 'help' => 'Campaigns are sent in batches through the job queue, so the mail server is not flooded.'],
    'newsletter.batch_interval' => ['group' => 'newsletter', 'type' => 'int', 'default' => 60, 'label' => 'Seconds between two batches', 'rules' => 'required|int|min:10|max:3600'],

    // ---------------------------------------------------- review invitations
    'reviews.enabled' => ['group' => 'reviews', 'type' => 'bool', 'default' => false, 'label' => 'Invite customers to write a review', 'help' => 'Only customers who agreed (checkbox at registration or order, or in their account) receive one e-mail, a few days after their first service became active. Review requests by e-mail are advertising (§ 7 UWG): without consent nothing is sent.'],
    'reviews.delay_days' => ['group' => 'reviews', 'type' => 'int', 'default' => 14, 'label' => 'Send the invitation … days after the first service became active', 'rules' => 'required|int|min:1|max:180'],
    'reviews.review_url' => ['group' => 'reviews', 'type' => 'url', 'default' => '', 'label' => 'Review link (Trustpilot)', 'rules' => 'nullable|max:300|regex:#^https://([a-z]{2,3}\.)?trustpilot\.com/[A-Za-z0-9._~/?=&%+-]*$#', 'help' => 'E.g. https://de.trustpilot.com/evaluate/example.com – without a link no invitations are sent.'],

    // ------------------------------------------------- WhatsApp community
    'whatsapp.invite_url' => ['group' => 'whatsapp', 'type' => 'url', 'default' => '', 'label' => 'Invitation link of the WhatsApp community or channel', 'rules' => 'nullable|max:200|regex:#^https://(chat\\.whatsapp\\.com/[A-Za-z0-9]{10,40}|(www\\.)?whatsapp\\.com/channel/[A-Za-z0-9]{10,40})$#', 'help' => 'In WhatsApp: community → Invite members → Copy link (https://chat.whatsapp.com/…) or channel → Share → Copy link (https://whatsapp.com/channel/…). Empty = no WhatsApp offer. Adds the page /whatsapp with a QR code.'],
    'whatsapp.text' => ['group' => 'whatsapp', 'type' => 'text', 'default' => '', 'label' => 'Text of the invitation (empty = default text)', 'rules' => 'nullable|string|max:300'],
    'whatsapp.show_dashboard' => ['group' => 'whatsapp', 'type' => 'bool', 'default' => true, 'label' => 'Show the invitation in the customer dashboard'],
    'whatsapp.show_website' => ['group' => 'whatsapp', 'type' => 'bool', 'default' => true, 'label' => 'Link the invitation in the footer of the website'],
    'whatsapp.post_drafts' => ['group' => 'whatsapp', 'type' => 'bool', 'default' => true, 'label' => 'Prepare WhatsApp posts for maintenance, incidents, blog posts and changelog entries', 'help' => 'WhatsApp has no interface for posting automatically: the panel prepares the text, notifies the staff with the permission "whatsapp.post" and lists it under Marketing → WhatsApp posts to copy and mark as posted.'],
    'whatsapp.post_language' => ['group' => 'whatsapp', 'type' => 'select', 'default' => 'de', 'label' => 'Language of the WhatsApp posts', 'options' => ['de' => 'Deutsch', 'en' => 'English']],
    'whatsapp.show_status' => ['group' => 'whatsapp', 'type' => 'bool', 'default' => true, 'label' => 'Show the invitation on the status page'],
];
