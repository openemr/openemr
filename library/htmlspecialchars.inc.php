<?php

/**
 * Escaping Functions
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Boyd Stephen Smith Jr.
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2011 Boyd Stephen Smith Jr.
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 *
 * Design note for the escape helpers below (attr, text, js_escape, attr_js,
 * attr_url, js_url, xmlEscape, errorLogEscape, csvEscape, ...):
 *
 *   The `@param string` annotations are deliberately NARROW. They exist so
 *   PHPStan tells you when an escape is being applied to something that
 *   does NOT need escaping. An int, float, bool, or already-sanitized
 *   primitive carries no characters that any of these functions would
 *   modify, so wrapping it is dead work that hides intent at the call
 *   site.
 *
 *   When PHPStan reports "expects string, int given" (or similar) at a
 *   call site, treat it as a signal — not noise to silence. The right
 *   responses, in order of preference:
 *
 *     1. Drop the escape entirely. If the value is already a safe
 *        primitive (e.g., `echo (int) $pid`), emit it directly.
 *     2. If the value is a true union (e.g., `int|string` from a row
 *        cell), narrow it explicitly at the call site:
 *        `attr((string) $cell)`. The cast is harmless and makes the
 *        intent clear.
 *
 *   Do NOT widen these `@param` types to `mixed`/`scalar` to make the
 *   warnings disappear. That throws away the signal everywhere else and
 *   re-hides the dead-escape sites this file is trying to surface.
 */

/**
 * Escape a javascript literal.
 *
 * @param string $text
 * @return string
 */
#[NoDiscard]
function js_escape($text)
{
    return json_encode($text);
}

/**
 * Escape a javascript literal within html onclick attribute.
 *
 * @param string $text
 */
#[NoDiscard]
function attr_js($text): string
{
    return attr(json_encode($text));
}

/**
 * Escape html and url encode a url item.
 *
 * @param string $text
 */
#[NoDiscard]
function attr_url($text): string
{
    return attr(urlencode($text ?? ''));
}

/**
 * Validate URL scheme against an allowlist and escape for use in href/action attributes.
 *
 * Prevents javascript:, data:, vbscript:, blob:, and other dangerous URL schemes
 * from being rendered in HTML link attributes. Allows http, https, mailto, tel,
 * ftp, ftps, and relative URLs. Returns '#' for any disallowed scheme.
 *
 * Use this filter instead of |attr when the full URL comes from a variable,
 * e.g. href="{{ userUrl|safe_href }}". For URL query-string parameters,
 * continue using |attr_url.
 *
 * @param string|null $url The URL to validate and escape
 * @return string The escaped URL, or '#' if the scheme is disallowed
 */
#[NoDiscard]
function safe_href(?string $url): string
{
    $url = trim($url ?? '');

    // Empty string or fragment-only references are safe
    if ($url === '' || $url[0] === '#') {
        return attr($url);
    }

    // Relative URLs (path-only or query-only) are safe
    if ($url[0] === '/' || $url[0] === '?') {
        return attr($url);
    }

    // Determine the URL scheme
    $scheme = parse_url($url, PHP_URL_SCHEME);

    // No explicit scheme means a relative URL — safe
    if ($scheme === null) {
        return attr($url);
    }

    // Block malformed URLs that parse_url can't handle
    if ($scheme === false) {
        return '#';
    }

    // Allowlist of safe URL schemes
    $allowedSchemes = ['http', 'https', 'mailto', 'tel', 'ftp', 'ftps'];

    if (in_array(strtolower($scheme), $allowedSchemes, true)) {
        return attr($url);
    }

    // Disallowed scheme — log and return safe fallback
    \OpenEMR\BC\ServiceContainer::getLogger()->warning(
        "safe_href(): blocked disallowed URL scheme",
        ['scheme' => $scheme]
    );
    return '#';
}

/**
 * Escape js and url encode a url item.
 *
 * @param string $text
 * @return string
 */
#[NoDiscard]
function js_url($text)
{
    return js_escape(urlencode($text ?? ''));
}

/**
 * Escape variables that are outputted into the php error log.
 *
 * @param string $text
 */
#[NoDiscard]
function errorLogEscape($text): string
{
    return attr($text);
}

/**
 * Escape variables that are outputted into csv and spreadsheet files.
 * See here: https://www.owasp.org/index.php/CSV_Injection
 * Based mitigation strategy on this report: https://asecurityz.blogspot.com/2017/12/csv-injection-mitigations.html
 *  1. Remove all the following characters:  = + " |
 *  2. Only remove leading - characters (since need in dates)
 *  3. Only remove leading @ characters (since need in email addresses)
 *  4. Surround with double quotes (no reference link, but seems very reasonable, which will prevent commas from breaking things).
 * If needed in future, will add a second parameter called 'options' which will be an array of option tokens that will allow
 * less stringent (or more stringent) mechanisms to escape for csv.
 * @param string|null $text
 */
#[NoDiscard]
function csvEscape($text): string
{
    $text ??= '';
    // A plain negative number keeps its minus sign: a minus followed only by digits, commas and
    // periods (or digit groups split by single spaces) cannot start a spreadsheet formula, so it
    // passes through unchanged. Anything else starting with '-' still goes through the steps below.
    if (\Composer\Pcre\Preg::isMatch('/^-(?:\d{1,3}(?: \d{3})+(?:[.,]\d+)?|\d[\d.,]*)$/D', $text)) {
        return '"' . $text . '"';
    }

    // 1. Remove all the following characters:  = + " |
    $text = preg_replace('/[=+"|]/', '', $text);

    // 2. Only remove leading - characters (since need in dates)
    // 3. Only remove leading @ characters (since need in email addresses)
    // 4. Also remove leading tab and carriage return characters (formula injection vectors)
    $text = preg_replace('/^[\-@\t\r]+/', '', (string) $text);

    // 5. Surround with double quotes (no reference link, but seems very reasonable, which will prevent commas from breaking things).
    return '"' . $text . '"';
}

/**
 * references: https://stackoverflow.com/questions/3426090/how-do-you-make-strings-xml-safe
 *             https://www.php.net/htmlspecialchars
 *             https://www.php.net/XMLWriter
 *
 *
 * Escapes & < > ' "
 * TODO: not sure if need to escape ' and ", which are escaping for now (via the ENT_QUOTES flag)
 * @param string $text
 */
#[NoDiscard]
function xmlEscape($text): string
{
    return htmlspecialchars($text ?? '', ENT_XML1 | ENT_QUOTES);
}

/**
 * Special function to remove the 'javascript' strings (case insensitive) for when including a variable within a html link
 */
#[NoDiscard]
function javascriptStringRemove(?string $text): string
{
    $returnText = str_ireplace('javascript', '', $text ?? '');

    if (javascriptStringCheck($returnText)) {
        $returnText = javascriptStringRemove($returnText);
    }

    return $returnText;
}

/**
 * Special function to check if 'javascript' string (case insensitive) is in a variable within a html link
 */
#[NoDiscard]
function javascriptStringCheck(?string $text): bool
{
    // Must be case-insensitive: browsers execute mixed-case javascript: URIs,
    // and javascriptStringRemove() strips 'javascript' case-insensitively, so a
    // case-sensitive check here would abort the recursion early and leave an
    // executable payload (e.g. 'javasJAVASCRIPTcript' -> 'javascript').
    return stripos($text ?? '', 'javascript') !== false;
}

/**
 * Escape a PHP string for use as (part of) an HTML / XML text node.
 *
 * It only escapes a few special chars: the ampersand (&) and both the left-
 * pointing angle bracket (<) and the right-pointing angle bracket (>), since
 * these are the only characters that are special in a text node.  Minimal
 * quoting is preferred because it produces smaller and more easily human-
 * readable output.
 *
 * Some characters simply cannot appear in valid XML documents, even
 * as entities but, this function does not attempt to handle them.
 *
 * NOTE: Attribute values are NOT text nodes, and require additional escaping.
 *
 * @param string $text The string to escape, possibly including "&", "<",
 *                     or ">".
 * @return string The string, with "&", "<", and ">" escaped.
 */
#[NoDiscard]
function text($text): string
{
    return htmlspecialchars($text ?? '', ENT_NOQUOTES);
}

/**
 * Given an array of properties run through both the keys and values of the array and
 * escape each PHP string for use as (part of) an HTML / XML text node.
 *
 * It only escapes a few special chars: the ampersand (&) and both the left-
 * pointing angle bracket (<) and the right-pointing angle bracket (>), since
 * these are the only characters that are special in a text node.  Minimal
 * quoting is preferred because it produces smaller and more easily human-
 * readable output.
 *
 * Some characters simply cannot appear in valid XML documents, even
 * as entities but, this function does not attempt to handle them.
 *
 * NOTE: Attribute values are NOT text nodes, and require additional escaping.
 *
 * @param string $arr The array of strings to escape, possibly including "&", "<",
 *                     or ">".
 * @param int $depth The current recursive depth of the escaping function.  Defaults to 0 for initial call
 * @return array The array that has each key and property escaped.
 */
#[NoDiscard]
function textArray(array $arr, $depth = 0): array
{
    if ($depth > 50) {
        throw new \InvalidArgumentException("array was nested too deep for escaping.  Max limit reached");
    }

    $newArray = [];
    foreach ($arr as $key => $value) {
        $newArray[text($key)] = is_array($value) ? textArray($value, $depth + 1) : text($value);
    }
    return $newArray;
}

/**
 * Escape a PHP string for use as (part of) an HTML / XML attribute value.
 *
 * It escapes several special chars: the ampersand (&), the double quote
 * ("), the singlequote ('), and both the left-pointing angle bracket (<)
 * and the right-pointing angle bracket (>), since these are the characters
 * that are special in an attribute value.
 *
 * Some characters simply cannot appear in valid XML documents, even
 * as entities but, this function does not attempt to handle them.
 *
 * NOTE: This can be used as a "generic" HTML escape since it does maximal
 * quoting.  However, some HTML and XML contexts (CDATA) don't provide
 * escape mechanisms.  Also, further pre- or post-escaping might need to
 * be done when embedded other languages (like JavaScript) inside HTML /
 * XML documents.
 *
 * @param string $text The string to escape
 */
#[NoDiscard]
function attr($text): string
{
    return htmlspecialchars($text ?? '', ENT_QUOTES);
}

/**
 * Private helper used by xlt()/xla()/xlj()/xlx() to look up a translation.
 *
 * library/translation.inc.php (which declares xl()) and this file are both
 * in composer's autoload.files list, so xl() is always defined by the time
 * any caller can reach this helper. The null check exists so the xl*
 * wrappers can accept nullable input without sprinkling coalesces.
 *
 * TODO: Hide this function so it can be called from this file but not from
 * PHP that includes / requires this file. Either that, or write reasonable
 * documentation and clean up the name.
 */
#[NoDiscard]
function hsc_private_xl_or_warn(?string $key): string
{
    // @phpstan-ignore argument.type (intentional pass-through wrapper for translation)
    return $key === null ? '' : xl($key);
}

/**
 * Translate via xl() and then escape via text().
 *
 * @param literal-string $key The string to translate and escape.
 * @return string The translated string, with "&", "<", and ">" escaped.
 */
#[NoDiscard]
function xlt($key): string
{
    return text(hsc_private_xl_or_warn($key));
}

/**
 * Translate via xl() and then escape via attr().
 *
 * @param literal-string $key The string to translate and escape.
 * @return string The translated string, with (&), (<), (>), ("), and (') escaped.
 */
#[NoDiscard]
function xla($key): string
{
    return attr(hsc_private_xl_or_warn($key));
}

/**
 * Translate via xl() and then escape via js_escape() for use with JavaScript literals.
 *
 * @param literal-string $key The string to translate and escape.
 * @return string The translated string escaped for JavaScript.
 */
#[NoDiscard]
function xlj($key)
{
    return js_escape(hsc_private_xl_or_warn($key));
}

/**
 * Translate via xl() and then escape via xmlEscape() for use in XML contexts.
 *
 * @param literal-string $key The string to translate and escape.
 * @return string The translated string, escaped for XML contexts.
 */
#[NoDiscard]
function xlx($key): string
{
    return xmlEscape(hsc_private_xl_or_warn($key));
}

/**
 * Translate via xl() and then escape via csvEscape() for use in XML contexts.
 *
 * @param literal-string $key The string to translate and escape.
 * @return string The translated string, escaped for CSV contexts.
 */
#[NoDiscard]
function xlc($key): string
{
    return csvEscape(hsc_private_xl_or_warn($key));
}
