<?php

declare(strict_types=1);

namespace Nebrix\View;

/**
 * Emphasis (**bold**, *italic*, __bold__, _italic_) for the escaping
 * Markdown renderers (Nebrix\Marketing\Markdown, Nebrix\Support\Markdown)
 * in linear time.
 *
 * A rule gives the same result as
 * preg_replace('/OPEN(content+?)CLOSE/u', '<tag>$1</tag>'): every opening
 * delimiter, from left to right, is paired with the nearest closing
 * delimiter after it (content not empty and without the stop character);
 * an opener without a closer stays text. The regular expression retries
 * the lazy content for every opener up to the end of the text when no
 * closer follows, which is quadratic ("**a **a **a …" took seconds for
 * 100 kB). Here the possible openers and closers are found once with
 * zero-width patterns (each position is checked in constant time) and
 * paired in one pass, so the time grows linearly with the text.
 */
final class MarkdownEmphasis
{
    /**
     * @param string $text       escaped HTML (valid UTF-8)
     * @param string $delimiter  ASCII delimiter, e.g. "**"
     * @param string $opener     zero-width pattern (lookarounds only, /u) matching where an opening delimiter starts
     * @param string $closer     zero-width pattern (lookarounds only, /u) matching where a closing delimiter starts
     * @param string $tag        element name the content is wrapped in
     * @param string $stop       ASCII character the content must not contain ('' = none)
     */
    public static function wrap(string $text, string $delimiter, string $opener, string $closer, string $tag, string $stop = ''): string
    {
        // No delimiter, no opener or no closer (or a failed match): nothing to wrap.
        if (!str_contains($text, $delimiter)
            || (int) preg_match_all($opener, $text, $openMatches, PREG_OFFSET_CAPTURE) === 0
            || (int) preg_match_all($closer, $text, $closeMatches, PREG_OFFSET_CAPTURE) === 0) {
            return $text;
        }
        $closers = array_column($closeMatches[0], 1);
        $closerCount = count($closers);
        $length = strlen($delimiter);
        $html = '';
        $copied = 0;    // bytes of $text already copied; openers before it are inside a match
        $next = 0;      // index of the first closer that may still close
        $stopAt = -1;   // first stop character at or after the last checked content start
        foreach (array_column($openMatches[0], 1) as $open) {
            if ($open < $copied) {
                continue;
            }
            $start = $open + $length;
            // Openers only move right, so closers at or before this content start are done for good.
            while ($next < $closerCount && $closers[$next] <= $start) {
                $next++;
            }
            if ($next === $closerCount) {
                break;
            }
            $close = $closers[$next];
            if ($stop !== '') {
                if ($stopAt < $start) {
                    $found = strpos($text, $stop, $start);
                    $stopAt = $found === false ? PHP_INT_MAX : $found;
                }
                if ($stopAt < $close) {
                    continue; // the nearest closer is behind a stop character: no match for this opener
                }
            }
            $html .= substr($text, $copied, $open - $copied) . '<' . $tag . '>' . substr($text, $start, $close - $start) . '</' . $tag . '>';
            $copied = $close + $length;
        }

        return $html . substr($text, $copied);
    }
}
