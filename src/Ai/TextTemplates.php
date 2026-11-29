<?php

declare(strict_types=1);

namespace Nebrix\Ai;

/**
 * Prompt templates of the AI text studio: what each template asks for, the
 * JSON schema of the answer (Structured Outputs) and how the answer is
 * mapped onto the form fields of the panel (e.g. the "Title | Text" lines of
 * landing page advantages or the "# Heading" feature lines of products, see
 * LandingPages::features() and WebsiteCatalog::sections()).
 *
 * Field types: line (one line), summary (one line, shortened with "…"),
 * text (plain text), markdown, list (outline),
 * hashtags, features (title/text), faq (question/answer) and sections
 * (heading/items). Lengths are enforced here, not trusted from the model.
 */
final class TextTemplates
{
    public const MODES = ['create', 'rewrite', 'improve', 'shorten', 'translate'];
    public const LENGTHS = ['short', 'medium', 'long'];
    public const TONES = ['professional', 'friendly', 'factual', 'enthusiastic', 'relaxed'];
    public const LANGUAGES = ['de' => 'German', 'en' => 'English'];

    /**
     * @return array<string, array{label: string, hint: string, task: string, main: string, preview: string, lengths: array<string, string>|null, fields: array<string, array{label: string, type: string, max: int, describe: string}>}>
     */
    public static function all(): array
    {
        $words = static fn (int $short, int $medium, int $long): array => ['short' => 'about ' . $short . ' words', 'medium' => 'about ' . $medium . ' words', 'long' => 'about ' . $long . ' words'];

        return [
            'blog_post' => [
                'label' => 'Blog post',
                'hint' => 'Title, teaser, outline and article text (Markdown) for the blog.',
                'task' => 'Write a blog post for the company blog. title: a concise, informative headline. teaser: one or two sentences (max. 300 characters) that make readers want to read on; it is also used as description for search engines. outline: the headings of the sections in order. body: the article in Markdown that follows the outline – a short introduction, ## headings for the sections (never a single #, the title is shown separately), short paragraphs, lists where they help, and a short closing paragraph with a call to action that does not promise anything.',
                'main' => 'body',
                'preview' => 'marketing',
                'lengths' => $words(300, 600, 1000),
                'fields' => [
                    'title' => ['label' => 'Title', 'type' => 'line', 'max' => 150, 'describe' => 'Headline of the post, plain text, max. 100 characters.'],
                    'teaser' => ['label' => 'Teaser', 'type' => 'text', 'max' => 500, 'describe' => 'One or two sentences, plain text, max. 300 characters.'],
                    'outline' => ['label' => 'Outline', 'type' => 'list', 'max' => 2000, 'describe' => 'Section headings in order, plain text.'],
                    'body' => ['label' => 'Text (Markdown)', 'type' => 'markdown', 'max' => 100000, 'describe' => 'The article in Markdown.'],
                ],
            ],
            'blog_teaser' => [
                'label' => 'Blog teaser',
                'hint' => 'A short teaser for a blog post – from the article text or a topic.',
                'task' => 'Write the teaser of a blog post: one or two sentences (max. 300 characters) that summarise the article in <source> (or the topic in <input>) and make readers want to read on. Plain text, no Markdown, no hashtags.',
                'main' => 'teaser',
                'preview' => 'marketing',
                'lengths' => null,
                'fields' => [
                    'teaser' => ['label' => 'Teaser', 'type' => 'text', 'max' => 500, 'describe' => 'One or two sentences, plain text, max. 300 characters.'],
                ],
            ],
            'landing_page' => [
                'label' => 'Landing page',
                'hint' => 'Headline, text below it, introduction, advantages and FAQ of a landing page.',
                'task' => 'Write the content of a landing page (a marketing page for search engines and campaigns). hero_title: the headline (max. 80 characters); you may mark one or two key words with *asterisks* to highlight them. hero_teaser: one or two sentences below the headline (max. 300 characters). intro: the introduction in Markdown – two to four short paragraphs, ## headings allowed, no single # heading. features: 3 to 6 advantages, each with a short title (max. 40 characters) and one sentence, only advantages that follow from the given facts. faq: 3 to 6 frequently asked questions with short, factual answers that follow from the given facts – leave out questions you cannot answer from them.',
                'main' => 'intro',
                'preview' => 'marketing',
                'lengths' => $words(100, 200, 350),
                'fields' => [
                    'hero_title' => ['label' => 'Headline', 'type' => 'line', 'max' => 150, 'describe' => 'Headline, plain text (key words may be marked with *asterisks*), max. 80 characters.'],
                    'hero_teaser' => ['label' => 'Text below the headline', 'type' => 'text', 'max' => 400, 'describe' => 'One or two sentences, plain text, max. 300 characters.'],
                    'intro' => ['label' => 'Introduction (Markdown)', 'type' => 'markdown', 'max' => 20000, 'describe' => 'Introduction in Markdown.'],
                    'features' => ['label' => 'Advantages', 'type' => 'features', 'max' => 5000, 'describe' => 'Advantages with a short title and one sentence each, plain text.'],
                    'faq' => ['label' => 'Frequently asked questions', 'type' => 'faq', 'max' => 20000, 'describe' => 'Questions with short answers, plain text.'],
                ],
            ],
            'product' => [
                'label' => 'Product description',
                'hint' => 'Short description and feature list of a product (website format with "# Heading" lines).',
                'task' => 'Write the website texts of a product (a hosting package). description: one to three sentences of plain text (max. 300 characters) shown on the product card. features: the feature list in 1 to 4 sections; each section has a short heading (e.g. "Hardware", "Network", "Support") and 2 to 6 short items (max. 60 characters each, e.g. "4 vCPU cores"). Use only technical data and services that are given in <product> or <input>; leave out anything else.',
                'main' => 'description',
                'preview' => 'marketing',
                'lengths' => null,
                'fields' => [
                    'description' => ['label' => 'Description', 'type' => 'text', 'max' => 600, 'describe' => 'One to three sentences, plain text, max. 300 characters.'],
                    'features' => ['label' => 'Features', 'type' => 'sections', 'max' => 5000, 'describe' => 'Sections with a heading and short items, plain text.'],
                ],
            ],
            'seo' => [
                'label' => 'SEO title and meta description',
                'hint' => 'Title (max. 60 characters) and meta description (max. 155 characters) for search engines.',
                'task' => 'Write the title and the meta description of a web page for search engines. seo_title: max. 60 characters including spaces, the main keyword near the beginning, without the company name (it is added automatically). meta_description: max. 155 characters including spaces, one or two sentences that describe the page and invite to click, without exaggerations.',
                'main' => 'meta_description',
                'preview' => 'marketing',
                'lengths' => null,
                'fields' => [
                    'seo_title' => ['label' => 'Title for search engines', 'type' => 'line', 'max' => 60, 'describe' => 'Plain text, max. 60 characters.'],
                    'meta_description' => ['label' => 'Meta description', 'type' => 'summary', 'max' => 155, 'describe' => 'Plain text, max. 155 characters.'],
                ],
            ],
            'newsletter' => [
                'label' => 'Newsletter campaign',
                'hint' => 'Subject and text (Markdown) of a newsletter e-mail.',
                'task' => 'Write a newsletter campaign (an e-mail to subscribers who opted in). subject: the subject line (max. 70 characters, no clickbait, no "Re:" or "Fwd:", no words in capitals only). body: the e-mail text in Markdown – a short greeting without a name (the recipient\'s name is not known, e.g. "Guten Tag," or "Hello,"), short paragraphs, ## headings when there are several topics, a clear call to action and a friendly closing with the company name. Do not add an unsubscribe link, an imprint or other legal notes – they are added automatically.',
                'main' => 'body',
                'preview' => 'marketing',
                'lengths' => $words(150, 300, 500),
                'fields' => [
                    'subject' => ['label' => 'Subject', 'type' => 'line', 'max' => 200, 'describe' => 'Subject line, plain text, max. 70 characters.'],
                    'body' => ['label' => 'Text (Markdown)', 'type' => 'markdown', 'max' => 100000, 'describe' => 'The e-mail text in Markdown.'],
                ],
            ],
            'social_post' => [
                'label' => 'Social media post',
                'hint' => 'A short post with hashtags for social networks.',
                'task' => 'Write a social media post. text: the post as plain text (max. 600 characters, short sentences, at most two emojis, no links unless an address is given in <input>). hashtags: 2 to 5 relevant hashtags without the # sign.',
                'main' => 'text',
                'preview' => 'marketing',
                'lengths' => ['short' => 'one or two sentences', 'medium' => 'three or four sentences', 'long' => 'about six sentences'],
                'fields' => [
                    'text' => ['label' => 'Post', 'type' => 'text', 'max' => 2000, 'describe' => 'The post, plain text.'],
                    'hashtags' => ['label' => 'Hashtags', 'type' => 'hashtags', 'max' => 400, 'describe' => 'Hashtags without the # sign.'],
                ],
            ],
            'help_article' => [
                'label' => 'Help center article',
                'hint' => 'Title and text (Markdown) of a help center article.',
                'task' => 'Write a help center article that explains a topic or a task to customers. title: a clear title (max. 100 characters), ideally phrased as the question or task customers have. body: the article in Markdown – a short introduction, ## headings, numbered steps for procedures, `code` for commands and file names, and a short final note that customers can open a support ticket if they need help. Describe only steps, menus and settings that are given in <input> or <source>; do not invent menu names, paths or commands.',
                'main' => 'body',
                'preview' => 'help',
                'lengths' => $words(200, 400, 800),
                'fields' => [
                    'title' => ['label' => 'Title', 'type' => 'line', 'max' => 200, 'describe' => 'Title, plain text, max. 100 characters.'],
                    'body' => ['label' => 'Text (Markdown)', 'type' => 'markdown', 'max' => 100000, 'describe' => 'The article in Markdown.'],
                ],
            ],
            'canned_response' => [
                'label' => 'Canned response',
                'hint' => 'A reusable reply for support tickets with placeholders.',
                'task' => 'Write a canned response – a reusable reply that support staff insert into customer tickets. title: a short internal title (max. 60 characters). body: the reply as plain text without Markdown – a greeting with the placeholder {customer_name} (e.g. "Guten Tag {customer_name}," or "Hello {customer_name},"), the answer in short paragraphs and a closing with the placeholder {staff_name}. You may also use the placeholders {ticket_id} and {ticket_subject}; use no other placeholders and no real names.',
                'main' => 'body',
                'preview' => 'none',
                'lengths' => $words(50, 100, 200),
                'fields' => [
                    'title' => ['label' => 'Title', 'type' => 'line', 'max' => 120, 'describe' => 'Short internal title, plain text.'],
                    'body' => ['label' => 'Text', 'type' => 'text', 'max' => 20000, 'describe' => 'The reply, plain text with placeholders.'],
                ],
            ],
        ];
    }

    public static function exists(string $template): bool
    {
        return array_key_exists($template, self::all());
    }

    /**
     * @return array{label: string, hint: string, task: string, main: string, preview: string, lengths: array<string, string>|null, fields: array<string, array{label: string, type: string, max: int, describe: string}>}
     */
    public static function get(string $template): array
    {
        return self::all()[$template] ?? throw new \InvalidArgumentException(sprintf('Unknown AI text template "%s".', $template));
    }

    /**
     * JSON schema of the answer (Structured Outputs, strict: every property
     * required, no additional properties).
     *
     * @return array<string, mixed>
     */
    public static function schema(string $template): array
    {
        $object = static fn (array $properties): array => [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
        $string = static fn (string $description = ''): array => $description === '' ? ['type' => 'string'] : ['type' => 'string', 'description' => $description];

        $properties = [];
        foreach (self::get($template)['fields'] as $name => $field) {
            $properties[$name] = match ($field['type']) {
                'list', 'hashtags' => ['type' => 'array', 'description' => $field['describe'], 'items' => $string()],
                'features' => ['type' => 'array', 'description' => $field['describe'], 'items' => $object(['title' => $string(), 'text' => $string()])],
                'faq' => ['type' => 'array', 'description' => $field['describe'], 'items' => $object(['question' => $string(), 'answer' => $string()])],
                'sections' => ['type' => 'array', 'description' => $field['describe'], 'items' => $object(['heading' => $string(), 'items' => ['type' => 'array', 'items' => $string()]])],
                default => $string($field['describe']),
            };
        }

        return $object($properties);
    }

    /**
     * Maps a structured answer onto the form fields (plain strings, lengths
     * enforced). Missing or malformed values become empty strings.
     *
     * @param array<mixed> $data decoded JSON answer
     * @return array<string, string>
     */
    public static function map(string $template, array $data): array
    {
        $fields = [];
        foreach (self::get($template)['fields'] as $name => $field) {
            $fields[$name] = self::value($field['type'], $data[$name] ?? null, $field['max']);
        }

        return $fields;
    }

    /**
     * Unstructured answer (no valid JSON): the whole text goes into the main
     * field of the template, the other fields stay empty.
     *
     * @return array<string, string>
     */
    public static function fallback(string $template, string $text): array
    {
        $definition = self::get($template);
        $fields = array_fill_keys(array_keys($definition['fields']), '');
        $main = $definition['fields'][$definition['main']];
        $type = in_array($main['type'], ['markdown', 'text', 'line', 'summary'], true) ? $main['type'] : 'text';
        $fields[$definition['main']] = self::value($type, $text, $main['max']);

        return $fields;
    }

    private static function value(string $type, mixed $value, int $max): string
    {
        return match ($type) {
            'line' => is_string($value) ? self::truncate(self::line($value), $max, false) : '',
            'summary' => is_string($value) ? self::truncate(self::line($value), $max, true) : '',
            'text' => is_string($value) ? self::truncate(self::text($value), $max, true) : '',
            'markdown' => is_string($value) ? mb_substr(self::text($value), 0, $max) : '',
            'list' => self::joinLimited(array_map(static fn (string $item): string => '- ' . $item, self::strings($value, 20, 150)), "\n", $max),
            'hashtags' => self::joinLimited(array_map(
                static fn (string $tag): string => '#' . $tag,
                array_values(array_filter(array_map(static fn (string $tag): string => mb_substr((string) preg_replace('/[^\p{L}\p{N}_]/u', '', $tag), 0, 40), self::strings($value, 10, 60)), static fn (string $tag): bool => $tag !== '')),
            ), ' ', $max),
            'features' => self::joinLimited(self::features($value), "\n", $max),
            'faq' => self::joinLimited(self::faq($value), "\n\n", $max),
            'sections' => self::joinLimited(self::sections($value), "\n", $max),
            default => '',
        };
    }

    /**
     * Shortens text to $max characters at a word boundary (never in the
     * middle of a multibyte character); with $ellipsis a "…" is appended
     * within the limit.
     */
    public static function truncate(string $text, int $max, bool $ellipsis = true): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $limit = $ellipsis ? $max - 1 : $max;
        $cut = mb_substr($text, 0, $limit + 1);
        $space = max((int) mb_strrpos($cut, ' '), (int) mb_strrpos($cut, "\n"));
        $cut = $space > $limit / 2 ? mb_substr($cut, 0, $space) : mb_substr($cut, 0, $limit);
        $cut = (string) preg_replace('/[\s,;:(–—-]+$/u', '', $cut);

        return $ellipsis ? $cut . '…' : $cut;
    }

    /** One line: no line breaks, single spaces, surrounding quotes removed. */
    private static function line(string $value): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', self::clean($value)));
        if (preg_match('/^(["„“”»«\'])(.+)(["“”«»\'])$/u', $line, $match) === 1 && !str_contains($match[2], $match[1])) {
            $line = trim($match[2]);
        }

        return $line;
    }

    /** Multi-line text: normalised line breaks, at most one blank line in a row. */
    private static function text(string $value): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", self::clean($value));
        $text = (string) preg_replace('/[ \t]+\n/u', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    private static function clean(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value, int $count, int $max): array
    {
        $strings = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item) && ($line = self::truncate(self::line($item), $max, false)) !== '') {
                $strings[] = $line;
            }
        }

        return array_slice($strings, 0, $count);
    }

    /**
     * "Title | Text" lines (LandingPages::features()).
     *
     * @return list<string>
     */
    private static function features(mixed $value): array
    {
        $lines = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (!is_array($item) || !is_string($item['title'] ?? null)) {
                continue;
            }
            $title = self::truncate(str_replace('|', '–', self::line($item['title'])), 60, false);
            $text = is_string($item['text'] ?? null) ? self::truncate(self::line($item['text']), 250) : '';
            if ($title !== '') {
                $lines[] = $text !== '' ? $title . ' | ' . $text : $title;
            }
        }

        return array_slice($lines, 0, 24);
    }

    /**
     * Blocks of "question\nanswer" (LandingPages::faq(): blocks are
     * separated by a blank line, so answers contain none).
     *
     * @return list<string>
     */
    private static function faq(mixed $value): array
    {
        $blocks = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (!is_array($item) || !is_string($item['question'] ?? null) || !is_string($item['answer'] ?? null)) {
                continue;
            }
            $question = self::truncate(self::line($item['question']), 250, false);
            $answer = self::truncate((string) preg_replace('/\n\s*\n/u', "\n", self::text($item['answer'])), 1500);
            if ($question !== '' && $answer !== '') {
                $blocks[] = $question . "\n" . $answer;
            }
        }

        return array_slice($blocks, 0, 50);
    }

    /**
     * "# Heading" lines followed by one item per line (WebsiteCatalog::sections()).
     *
     * @return list<string>
     */
    private static function sections(mixed $value): array
    {
        $lines = [];
        foreach (is_array($value) ? $value : [] as $section) {
            if (!is_array($section)) {
                continue;
            }
            $items = [];
            foreach (is_array($section['items'] ?? null) ? $section['items'] : [] as $item) {
                if (is_string($item) && ($line = self::truncate((string) preg_replace('/^[#*•·\s-]+/u', '', self::line($item)), 80, false)) !== '') {
                    $items[] = $line;
                }
            }
            if ($items === []) {
                continue;
            }
            $heading = is_string($section['heading'] ?? null) ? self::truncate((string) preg_replace('/^[#\s]+/u', '', self::line($section['heading'])), 60, false) : '';
            if ($heading !== '') {
                $lines[] = '# ' . $heading;
            }
            array_push($lines, ...array_slice($items, 0, 10));
            if (count($lines) >= 60) {
                break;
            }
        }

        return $lines;
    }

    /**
     * Joins the parts while the result stays within $max characters (whole
     * parts only).
     *
     * @param list<string> $parts
     */
    private static function joinLimited(array $parts, string $glue, int $max): string
    {
        $result = '';
        foreach ($parts as $part) {
            $next = $result === '' ? $part : $result . $glue . $part;
            if (mb_strlen($next) > $max) {
                break;
            }
            $result = $next;
        }

        return $result;
    }
}
