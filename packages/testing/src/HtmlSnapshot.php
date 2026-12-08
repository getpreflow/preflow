<?php

declare(strict_types=1);

namespace Preflow\Testing;

/**
 * Turns a page's HTML into the text an HTML snapshot file holds: the same page always gives the
 * same text, whatever the request, the session or the build. The HTML is not reformatted; only
 * the values that change per request are replaced by placeholders.
 *
 * @since 0.97.0
 */
final class HtmlSnapshot
{
    /** The value of an attribute in HTML, JSON in an attribute included: no quote, no `&quot;`. */
    private const string VALUE = '(?:[^"&\\\\]|&(?!quot;|#0*34;))+';

    /** A quote as the render prints it inside an attribute: `"`, `&quot;` or `&#34;`. */
    private const string Q = '(?:"|&quot;|&#0*34;)';

    /**
     * Pattern => replacement, applied in order, before a site's own:
     * - the CSRF token of a hidden `_csrf_token` input, of a csrf meta tag and of an `X-CSRF-Token`
     *   JSON key (a component call's hx-headers, since 0.104): `{{csrf}}`;
     * - the component token of a `_component_token` input or JSON key (hx-vals), and of a `token=`
     *   query value in a component endpoint URL: `{{token}}`;
     * - the value of each `_state[<componentId>]` carrier input: `{{state}}`. The component id
     *   stays, it is deterministic;
     * - the CSP nonce of every `nonce="…"` (single quotes work in the attributes above and here) and of a `"…Nonce":"…"` JSON key (the htmx-config meta): `{{nonce}}`;
     * - the 8 to 64 hex characters after `?v=` in an asset URL: `{{hash}}`.
     *
     * @var array<string, string>
     */
    public const array REPLACEMENTS = [
        // <input … name="_csrf_token" … value="…"> (value before or after the name; ' or " around a value)
        '/(<input\b(?=[^>]*\bname=(["\'])_csrf_token\2)[^>]*?\bvalue=)(["\'])(?:(?!\3).)*\3/' => '${1}${3}{{csrf}}${3}',
        // <meta name="csrf-token" content="…"> (or csrf_token, X-CSRF-TOKEN; content before or after)
        '/(<meta\b(?=[^>]*\bname=(["\'])[^"\']*csrf[^"\']*\2)[^>]*?\bcontent=)(["\'])(?:(?!\3).)*\3/i' => '${1}${3}{{csrf}}${3}',
        // "X-CSRF-Token":"…" in hx-headers JSON (a component call's, 0.104), quotes plain or as &quot;
        '/(' . self::Q . 'X-CSRF-Token' . self::Q . ':' . self::Q . ')' . self::VALUE . '(' . self::Q . ')/i' => '${1}{{csrf}}${2}',
        // <input … name="_component_token" … value="…">
        '/(<input\b(?=[^>]*\bname=(["\'])_component_token\2)[^>]*?\bvalue=)(["\'])(?:(?!\3).)*\3/' => '${1}${3}{{token}}${3}',
        // "_component_token":"…" in hx-vals JSON, quotes plain or as &quot;
        '/(' . self::Q . '_component_token' . self::Q . ':' . self::Q . ')' . self::VALUE . '(' . self::Q . ')/' => '${1}{{token}}${2}',
        // ?token=… and &token=… (also &amp;token=…) in an endpoint URL
        '/(?<=[?&;])token=[^&"\'\s<>#]+/' => 'token={{token}}',
        // <input … name="_state[<componentId>]" … value="…">
        '/(<input\b(?=[^>]*\bname=(["\'])_state\[[^"\'\]]*\]\2)[^>]*?\bvalue=)(["\'])(?:(?!\3).)*\3/' => '${1}${3}{{state}}${3}',
        '/(?<![\w-])nonce=(["\'])(?:(?!\1).)*\1/' => 'nonce=${1}{{nonce}}${1}',
        // "inlineScriptNonce":"…" and "inlineStyleNonce":"…" in the htmx-config meta's JSON
        '/(' . self::Q . '\w*Nonce' . self::Q . ':' . self::Q . ')' . self::VALUE . '(' . self::Q . ')/' => '${1}{{nonce}}${2}',
        '/\?v=[0-9a-f]{8,64}(?![0-9A-Za-z])/' => '?v={{hash}}',
    ];

    /** @var array<string, string> snapshot file => the test (and name) that claimed it, in this process */
    private static array $claims = [];

    /**
     * Records that $owner writes or reads $file. Another owner claiming the same file fails.
     *
     * @internal used by MatchesHtmlSnapshots
     * @throws \PHPUnit\Framework\AssertionFailedError
     */
    public static function claim(string $file, string $owner, string $display): void
    {
        $first = self::$claims[$file] ?? null;
        if ($first !== null && $first !== $owner) {
            \PHPUnit\Framework\Assert::fail(
                "The HTML snapshot file {$display} is claimed by both {$first} and {$owner}. "
                . 'Give the calls distinct names: assertMatchesHtmlSnapshot($html, \'name\').',
            );
        }
        self::$claims[$file] = $owner;
    }

    /**
     * @param array<string, string> $replacements A site's own pattern => replacement, applied after REPLACEMENTS
     * @throws \InvalidArgumentException a pattern PHP cannot compile (the message names it)
     */
    public static function normalize(string $html, array $replacements = []): string
    {
        $text = rtrim(str_replace(["\r\n", "\r"], "\n", $html), "\n") . "\n";

        foreach (self::REPLACEMENTS as $pattern => $replacement) {
            $text = self::replace($pattern, $replacement, $text);
        }
        foreach ($replacements as $pattern => $replacement) {
            $text = self::replace((string) $pattern, $replacement, $text);
        }

        return $text;
    }

    private static function replace(string $pattern, string $replacement, string $text): string
    {
        $result = @preg_replace($pattern, $replacement, $text);
        if ($result !== null) {
            return $result;
        }

        $error = preg_last_error();
        if (@preg_match($pattern, '') === false) {
            throw new \InvalidArgumentException(sprintf(
                'The HTML snapshot replacement pattern %s is not a valid regular expression (%s). '
                . 'Fix the key in htmlSnapshotReplacements().',
                $pattern,
                preg_last_error_msg(),
            ));
        }
        if (in_array($error, [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR], true)) {
            throw new \InvalidArgumentException(sprintf(
                'The HTML snapshot replacement pattern %s hit a PCRE limit (%s) on this page. '
                . 'Snapshot a smaller part of the page, or simplify the pattern in htmlSnapshotReplacements().',
                $pattern,
                preg_last_error_msg(),
            ));
        }

        throw new \InvalidArgumentException(sprintf(
            'The HTML snapshot replacement pattern %s could not be applied (%s). '
            . 'Check the pattern in htmlSnapshotReplacements().',
            $pattern,
            preg_last_error_msg(),
        ));
    }
}
