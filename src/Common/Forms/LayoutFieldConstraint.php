<?php

/**
 * Decide whether a layout field value fails the rule saved on it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use Composer\Pcre\PcreException;
use Composer\Pcre\Preg;
use OpenEMR\Common\Layouts\LayoutsUtils;
use OpenEMR\Common\Utils\Json;

final class LayoutFieldConstraint
{
    /**
     * One address shape for the browser and the server.
     * A consecutive dot is not an address, and a trailing newline is not the end of it.
     * The server uses Unicode whitespace, matching the browser.
     */
    /**
     * Whitespace that the email and URL checks refuse. PCRE's Unicode \s and the
     * browser's \s differ (U+0085 and U+FEFF), so both sides list the same set.
     */
    private const HIDDEN_SPACE = '\t\n\x0B\f\r \x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    private const EMAIL_BODY = '^(?:(?:(?![' . self::HIDDEN_SPACE . '])[A-Za-z0-9\\x{007F}-\\x{10FFFF}!#$%&\'*+\\/=?^_`{|}~-])+(?:\\.(?:(?![' . self::HIDDEN_SPACE . '])[A-Za-z0-9\\x{007F}-\\x{10FFFF}!#$%&\'*+\\/=?^_`{|}~-])+)*)@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\\.)+[A-Za-z]{2,}$';

    /**
     * The names rule was stored with a class that includes the characters
     * between Z and a. Repair that class wherever the rule is read.
     */
    private const NAMES_PATTERN = "[A-Za-z]+(?:[ '\\s-][A-Za-z]+)*";

    public static function repairPattern(string $pattern): string
    {
        // The shipped names rule uses a class that includes the characters
        // between Z and a, and a separator class PCRE will not compile.
        if ($pattern === "[a-zA-z]+([ '-\\s][a-zA-Z]+)*") {
            return self::NAMES_PATTERN;
        }

        return $pattern;
    }

    /**
     * The stored rule is a whole-value pattern. validate.js treats it that
     * way. A raw PCRE match does not, unless the pattern is anchored.
     */
    /**
     * Normalize a valid user-entered date string to canonical YYYY-MM-DD.
     */
    public static function normalizeDate(string $value, int $dateFormat = 1): ?string
    {
        return self::calendarDay($value, true, self::dateFormat($dateFormat));
    }

    /**
     * A textarea posts CRLF line breaks, but the browser checked its value with LF
     * line breaks. Check the text the browser saw.
     */
    public static function submittedText(string $value, mixed $dataType): string
    {
        if ($dataType !== 3 && $dataType !== '3') {
            return $value;
        }

        return str_replace(["\r\n", "\r"], "\n", $value);
    }

    public static function anchored(string $pattern): string
    {
        // Group the whole pattern. A trailing escaped dollar is not an
        // anchor, and an alternation has to be bound on both sides.
        return '^(?:' . self::repairPattern($pattern) . ')$';
    }

    /**
     * @param array<string, mixed> $rule
     */
    public static function rejects(string $value, array $rule, int $dateFormat = 1): ?string
    {
        if (trim($value) === '') {
            return null;
        }

        $dateFormat = self::dateFormat($dateFormat);

        if (self::enabled($rule['email'] ?? null) && !self::isEmail($value)) {
            return 'email';
        }

        if (self::enabled($rule['url'] ?? null) && !self::isUrl($value, $rule['url'])) {
            return 'url';
        }

        $format = $rule['format'] ?? null;
        if (is_string($format) && $format !== '') {
            $format = ['pattern' => $format];
        }
        if (is_array($format)) {
            $pattern = $format['pattern'] ?? null;
            if (is_string($pattern) && $pattern !== '') {
                $patternValue = $value;
                // The old names rule accepted any whitespace between words, including a
                // non-breaking space or a tab. Only that stock rule treats them as a space.
                if (self::repairPattern($pattern) === self::NAMES_PATTERN) {
                    try {
                        $patternValue = Preg::replace('/(*UCP)\s/u', ' ', $value);
                    } catch (PcreException) {
                        $patternValue = $value;
                    }
                }
                // u mode makes PCRE \s match Unicode spaces. Rewrite \s and \S to ASCII first,
                // the same way the browser checker does, unless this is the stock names rule.
                if (self::repairPattern($pattern) !== self::NAMES_PATTERN && $pattern !== "[A-Za-z]+(?:[ '-][A-Za-z]+)*") {
                    $dotAll = str_contains(self::patternFlags($format['flags'] ?? null), 's');
                    $pattern = self::literalBraces(self::jsUnicodeEscapes(self::asciiSpace(self::escapeClassHyphens($pattern), !$dotAll)));
                }
                $pattern = self::anchored($pattern);
                if (!self::matches($pattern, $patternValue, self::patternFlags($format['flags'] ?? null))) {
                    return 'pattern';
                }
            }
        }

        $number = $rule['numericality'] ?? null;
        if (self::enabled($number)) {
            if (!is_array($number)) {
                $number = [];
            }
            $onlyInteger = ($number['onlyInteger'] ?? false) === true;
            if (($number['strict'] ?? false) === true) {
                $strictPattern = $onlyInteger ? '/\A(?:0|[1-9]\d*)\z/' : '/\A(?:0|[1-9]\d*)(?:\.\d+)?\z/';
                if (!Preg::isMatch($strictPattern, $value)) {
                    return 'integer';
                }
            } elseif (!Preg::isMatch('/\A[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?\z/', $value)) {
                return 'integer';
            }
            $numeric = (float) $value;
            if (!is_finite($numeric)) {
                return 'integer';
            }
            if ($onlyInteger && fmod($numeric, 1.0) != 0.0) {
                return 'integer';
            }
            $min = $number['greaterThanOrEqualTo'] ?? null;
            $max = $number['lessThanOrEqualTo'] ?? null;
            if ((is_int($min) || is_float($min)) && $numeric < $min) {
                return 'range';
            }
            if ((is_int($max) || is_float($max)) && $numeric > $max) {
                return 'range';
            }
            $greater = $number['greaterThan'] ?? null;
            $less = $number['lessThan'] ?? null;
            $equal = $number['equalTo'] ?? null;
            $step = $number['divisibleBy'] ?? null;
            if ((is_int($greater) || is_float($greater)) && $numeric <= $greater) {
                return 'range';
            }
            if ((is_int($less) || is_float($less)) && $numeric >= $less) {
                return 'range';
            }
            if ((is_int($equal) || is_float($equal)) && $numeric != $equal) {
                return 'range';
            }
            if ((is_int($step) || is_float($step)) && (float) $step != 0.0 && fmod($numeric, (float) $step) != 0.0) {
                return 'range';
            }
            if (($number['odd'] ?? false) === true && fmod($numeric, 2.0) !== 1.0) {
                return 'range';
            }
            if (($number['even'] ?? false) === true && fmod($numeric, 2.0) !== 0.0) {
                return 'range';
            }
        }

        if (self::enabled($rule['pastDate'] ?? null)) {
            $yearOnly = self::yearOnly($rule['pastDate']);
            $day = self::calendarDay($value, true, $dateFormat, $yearOnly);
            if ($day === null) {
                return 'past';
            }
            if ($yearOnly ? $day >= date('Y') . '-01-01' : $day > date('Y-m-d')) {
                return 'past';
            }
        }

        if (self::enabled($rule['futureDate'] ?? null)) {
            $yearOnly = self::yearOnly($rule['futureDate']);
            $day = self::calendarDay($value, true, $dateFormat, $yearOnly);
            if ($day === null) {
                return 'future';
            }
            $limit = $yearOnly ? date('Y') . '-12-31' : date('Y-m-d');
            if ($day <= $limit) {
                return 'future';
            }
        }

        if (self::enabled($rule['date'] ?? null)) {
            $yearOnly = self::yearOnly($rule['date']);
            $day = self::calendarDay($value, !self::dateOnly($rule['date']), $dateFormat, $yearOnly);
            if ($day === null || !self::withinDateBounds($day, $rule['date'], $dateFormat)) {
                return 'date';
            }
        }

        if (self::enabled($rule['luhn'] ?? null) && !self::luhn($value)) {
            return 'luhn';
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function map(string $json): array
    {
        if ($json === '') {
            return [];
        }

        try {
            $decoded = Json::decode($json);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $rules = [];
        foreach ($decoded as $field => $rule) {
            if (!is_string($field) || !is_array($rule)) {
                continue;
            }
            $narrowed = [];
            foreach ($rule as $key => $item) {
                if (is_string($key)) {
                    $narrowed[$key] = $item;
                }
            }
            $rules[$field] = $narrowed;
        }

        return $rules;
    }

    /**
     * Rules that actually check a value. A false switch is the list editor
     * leaving a criterion off, and it must not emit a browser check.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, array<string, mixed>>
     */
    public static function activeRules(array $constraints): array
    {
        $active = [];
        foreach ($constraints as $field => $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $narrowed = [];
            foreach ($rule as $key => $item) {
                if (is_string($key)) {
                    $narrowed[$key] = $item;
                }
            }
            if (!self::ruleEnabled($narrowed)) {
                continue;
            }
            $active[$field] = $narrowed;
        }

        return $active;
    }

    /**
     * JavaScript that runs inside the encounter form's validate().
     * An empty value is left to the required-field check.
     *
     * @param array<string, mixed> $constraints
     */
    public static function javascript(array $constraints, string $message, int $dateFormat = 1): string
    {
        $rules = self::activeRules($constraints);
        if ($rules === []) {
            return '';
        }

        return "var lbfConstraintPayload = " . Json::encode([
            'message' => $message,
            'dateFormat' => self::dateFormat($dateFormat),
            'today' => date('Y-m-d'),
            'timeZone' => date_default_timezone_get(),
            'rules' => $rules,
        ]) . ";\n" . self::checkerSource();
    }

    /**
     * The checker reads lbfConstraintPayload. It has no field values of its own.
     */
    public static function checkerSource(): string
    {
        return <<<'JS'
function lbfApplyLayoutConstraints(f) {
    var payload = window.lbfConstraintPayload;
    if (!payload || !payload.rules) {
        return true;
    }
    var dateFormat = payload.dateFormat === 0 || payload.dateFormat === 2 ? payload.dateFormat : 1;
    var today = typeof payload.today === 'string' ? payload.today : '';
    if (typeof payload.timeZone === 'string' && payload.timeZone !== '') {
        try {
            today = new Intl.DateTimeFormat('en-CA', {timeZone: payload.timeZone, year: 'numeric', month: '2-digit', day: '2-digit'}).format(new Date());
        } catch (e) {
            today = typeof payload.today === 'string' ? payload.today : '';
        }
    }
    var names = Object.keys(payload.rules);
    for (var i = 0; i < names.length; i++) {
        var name = names[i];
        var rule = payload.rules[name];
        var el = f[name];
        var checks = [];
        if (!el) {
            // A text-input set names its inputs name[option], so f[name] finds nothing.
            var groupPrefix = name + '[';
            var groupElements = f.elements || [];
            for (var gi = 0; gi < groupElements.length; gi++) {
                var groupEl = groupElements[gi];
                if (!groupEl || groupEl.disabled || groupEl.readOnly || typeof groupEl.name !== 'string') {
                    continue;
                }
                if ((groupEl.type === 'checkbox' || groupEl.type === 'radio') && !groupEl.checked) {
                    continue;
                }
                if (groupEl.name.indexOf(groupPrefix) === 0) {
                    checks.push(groupEl);
                }
            }
        } else {
            // Radio buttons that share a name come back as a collection. A select
            // also has a length, but it is an element with a tag name.
            var members = !el.tagName && typeof el.length === 'number' ? el : [el];
            for (var mi = 0; mi < members.length; mi++) {
                var member = members[mi];
                if (!member || member.disabled || member.readOnly) {
                    continue;
                }
                if ((member.type === 'checkbox' || member.type === 'radio') && !member.checked) {
                    continue;
                }
                checks.push(member);
            }
        }
        for (var ci = 0; ci < checks.length; ci++) {
            el = checks[ci];
            if (lbfIsHidden(el)) {
                continue;
            }
            var values = [];
            if (el.tagName && el.tagName.toUpperCase() === 'SELECT' && el.multiple && el.options) {
                for (var oi = 0; oi < el.options.length; oi++) {
                    if (el.options[oi].selected) {
                        values.push(el.options[oi].value == null ? '' : el.options[oi].value);
                    }
                }
            } else {
                values.push(el.value == null ? '' : el.value);
            }
            for (var vi = 0; vi < values.length; vi++) {
                var v = lbfTrim(values[vi]);
                if (v.length === 0) {
                    continue;
                }
                if (lbfConstraintBad(v, rule, dateFormat, today)) {
                    if (el.focus) {
                        el.focus();
                    }
                    alert(payload.message);
                    return false;
                }
            }
        }
    }
    return true;
}
function lbfConstraintBad(v, rule, dateFormat, today) {
    var bad = false;
    if (rule.email && !/^(?:(?:(?![\t\n\v\f\r \u0085\u00A0\u1680\u2000-\u200A\u2028\u2029\u202F\u205F\u3000\uFEFF])[A-Za-z0-9\u007F-\u{10FFFF}!#$%&'*+\/=?^_`{|}~-])+(?:\.(?:(?![\t\n\v\f\r \u0085\u00A0\u1680\u2000-\u200A\u2028\u2029\u202F\u205F\u3000\uFEFF])[A-Za-z0-9\u007F-\u{10FFFF}!#$%&'*+\/=?^_`{|}~-])+)*)@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$/u.test(v)) {
        bad = true;
    }
    if (rule.url && !lbfUrl(v, rule.url)) {
        bad = true;
    }
    var format = rule.format;
    if (typeof format === 'string' && format !== '') {
        format = {pattern: format};
    }
    if (format && typeof format.pattern === 'string' && format.pattern !== '') {
        var flags = '';
        var rawFlags = typeof format.flags === 'string' ? format.flags : '';
        for (var fi = 0; fi < rawFlags.length; fi++) {
            var flag = rawFlags.charAt(fi);
            if ((flag === 'i' || flag === 's') && flags.indexOf(flag) < 0) {
                flags += flag;
            }
        }
        flags += 'u';
        var body = format.pattern;
        if (body === "[a-zA-z]+([ '-\\s][a-zA-Z]+)*") {
            body = "[A-Za-z]+(?:[ '\\s-][A-Za-z]+)*";
        }
        if (body === "[A-Za-z]+(?:[ '\\s-][A-Za-z]+)*") {
            v = v.replace(/\s/g, ' ');
        } else if (body !== "[A-Za-z]+(?:[ '-][A-Za-z]+)*") {
            body = lbfEscapeClassHyphens(body);
            body = lbfAsciiSpace(body);
            body = lbfLiteralBraces(body);
            body = lbfUnicodeEscapes(body);
        }
        try {
            if (!(new RegExp('^(?:' + body + ')$', flags)).test(v)) {
                bad = true;
            }
        } catch (e) {
            bad = true;
        }
    }
    var number = rule.numericality;
    if (number) {
        if (number === true) {
            number = {};
        }
        var onlyInteger = number.onlyInteger === true;
        if (number.strict === true) {
            var strictRe = onlyInteger ? /^(?:0|[1-9]\d*)$/ : /^(?:0|[1-9]\d*)(?:\.\d+)?$/;
            if (!strictRe.test(v)) {
                bad = true;
            }
        } else if (!/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/.test(v)) {
            bad = true;
        }
        var numeric = Number(v);
        if (!isFinite(numeric)) {
            bad = true;
        } else {
            if (onlyInteger && (numeric % 1) !== 0) {
                bad = true;
            }
            if (typeof number.greaterThanOrEqualTo === 'number' && numeric < number.greaterThanOrEqualTo) {
                bad = true;
            }
            if (typeof number.lessThanOrEqualTo === 'number' && numeric > number.lessThanOrEqualTo) {
                bad = true;
            }
            if (typeof number.greaterThan === 'number' && numeric <= number.greaterThan) {
                bad = true;
            }
            if (typeof number.lessThan === 'number' && numeric >= number.lessThan) {
                bad = true;
            }
            if (typeof number.equalTo === 'number' && numeric !== number.equalTo) {
                bad = true;
            }
            if (typeof number.divisibleBy === 'number' && number.divisibleBy !== 0 && (numeric % number.divisibleBy) !== 0) {
                bad = true;
            }
            if (number.odd === true && (numeric % 2) !== 1) {
                bad = true;
            }
            if (number.even === true && (numeric % 2) !== 0) {
                bad = true;
            }
        }
    }
    var allowTime = !(rule.date && rule.date.dateOnly === true);
    if (rule.pastDate) {
        var pastYearOnly = rule.pastDate.onlyYear === true;
        var day = lbfConstraintDay(v, true, dateFormat, pastYearOnly);
        today = typeof today === 'string' ? today : '';
        if (day === '' || (pastYearOnly ? day.slice(0, 4) >= today.slice(0, 4) : day > today)) {
            bad = true;
        }
    }
    if (rule.futureDate) {
        var futureYearOnly = rule.futureDate.onlyYear === true;
        var day = lbfConstraintDay(v, true, dateFormat, futureYearOnly);
        today = typeof today === 'string' ? today : '';
        if (day === '' || (futureYearOnly ? day.slice(0, 4) <= today.slice(0, 4) : day <= today)) {
            bad = true;
        }
    }
    if (rule.date) {
        var dateYearOnly = rule.date.onlyYear === true;
        var day = lbfConstraintDay(v, allowTime, dateFormat, dateYearOnly);
        if (day === '') {
            bad = true;
        } else if (typeof rule.date === 'object') {
            var earliest = typeof rule.date.earliest === 'string' ? lbfConstraintDay(rule.date.earliest, true, dateFormat, false) : '';
            var latest = typeof rule.date.latest === 'string' ? lbfConstraintDay(rule.date.latest, true, dateFormat, false) : '';
            if (earliest === '' && typeof rule.date.earliest === 'string') {
                earliest = lbfConstraintDay(rule.date.earliest, true, 1, false);
            }
            if (latest === '' && typeof rule.date.latest === 'string') {
                latest = lbfConstraintDay(rule.date.latest, true, 1, false);
            }
            if ((earliest !== '' && day < earliest) || (latest !== '' && day > latest)) {
                bad = true;
            }
        }
    }
    if (rule.luhn && !lbfLuhn(v)) {
        bad = true;
    }
    return bad;
}
// The server matches \s and \S against ASCII whitespace only.
// Unicode mode rejects a backslash before a character that is not a syntax character,
// such as \- or \_. PCRE keeps those as the literal character. Drop that backslash,
// and inside a class write the character as \xHH so a hyphen does not become a range.
function lbfUnicodeEscapes(body) {
    var syntax = '^$\\.*+?()[]{}|/';
    var out = '';
    var inClass = false;
    for (var i = 0; i < body.length; i++) {
        var ch = body.charAt(i);
        if (ch === '\\' && i + 1 < body.length) {
            var next = body.charAt(i + 1);
            if (!/[A-Za-z0-9]/.test(next) && syntax.indexOf(next) < 0) {
                i++;
                if (inClass && next === '-') {
                    out += '\\x2d';
                } else {
                    out += next;
                }
                continue;
            }
            out += ch + next;
            i++;
            continue;
        }
        if (ch === '[') {
            inClass = true;
        } else if (ch === ']') {
            inClass = false;
        }
        out += ch;
    }
    return out;
}
// PCRE reads a brace or bracket that does not open a quantifier or a class as a literal.
// Unicode mode refuses those, so escape them. Quantifiers are written without the spaces
// and empty minimum that only newer PCRE accepts. The server makes the same change.
function lbfLiteralBraces(body) {
    var out = '';
    var inClass = false;
    var classStart = -1;
    for (var i = 0; i < body.length; i++) {
        var ch = body.charAt(i);
        if (ch === '\\' && i + 1 < body.length) {
            var next = body.charAt(i + 1);
            var stop = i + 2;
            if (next === 'Q') {
                var quoteEnd = body.indexOf('\\E', i + 2);
                stop = quoteEnd < 0 ? body.length : quoteEnd + 2;
            } else if ('xopPNgk'.indexOf(next) >= 0 && body.charAt(i + 2) === '{') {
                var argEnd = body.indexOf('}', i + 3);
                stop = argEnd < 0 ? i + 2 : argEnd + 1;
            } else if (next === 'u' && /^\{[0-9A-Fa-f]+\}/.test(body.slice(i + 2))) {
                // \u{1F600} is one escape. The server has already changed it to \x{1F600} here.
                stop = body.indexOf('}', i + 3) + 1;
            }
            out += body.slice(i, stop);
            i = stop - 1;
            continue;
        }
        if (inClass) {
            if (ch === '[' && body.charAt(i + 1) === ':') {
                var posixEnd = body.indexOf(':]', i + 2);
                if (posixEnd >= 0) {
                    out += body.slice(i, posixEnd + 2);
                    i = posixEnd + 1;
                    continue;
                }
            }
            if (ch === ']') {
                if (i === classStart) {
                    out += '\\]';
                    continue;
                }
                inClass = false;
            }
            out += ch;
            continue;
        }
        if (ch === '[') {
            inClass = true;
            classStart = i + 1;
            if (body.charAt(classStart) === '^') {
                out += '[^';
                i++;
                classStart++;
                continue;
            }
            out += ch;
            continue;
        }
        if (ch === '{') {
            var quantifier = body.slice(i).match(/^\{ *(\d*) *(?:(,) *(\d*) *)?\}/);
            if (quantifier && (quantifier[1] !== '' || (quantifier[2] === ',' && quantifier[3] !== ''))) {
                out += '{' + (quantifier[1] === '' ? '0' : quantifier[1]) + (quantifier[2] === ',' ? ',' + quantifier[3] : '') + '}';
                i += quantifier[0].length - 1;
                continue;
            }
            out += '\\{';
            continue;
        }
        if (ch === '}' || ch === ']') {
            out += '\\' + ch;
            continue;
        }
        out += ch;
    }
    return out;
}
function lbfEscapeClassHyphens(body) {
    var out = '';
    var inClass = false;
    var classStart = -1;
    var prevClassEscape = false;
    for (var i = 0; i < body.length; i++) {
        var ch = body.charAt(i);
        if (ch === '\\' && i + 1 < body.length) {
            var next = body.charAt(++i);
            out += ch + next;
            prevClassEscape = inClass && (next === 'd' || next === 'D' || next === 's' || next === 'S' || next === 'w' || next === 'W');
            continue;
        }
        if (inClass) {
            if (ch === ']' && i !== classStart) {
                inClass = false;
                prevClassEscape = false;
                out += ch;
                continue;
            }
            if (ch === '-') {
                var nextEscape = body.charAt(i + 1) === '\\' && i + 2 < body.length
                    ? body.charAt(i + 2)
                    : '';
                var beforeClassEscape = nextEscape === 'd' || nextEscape === 'D' || nextEscape === 's' || nextEscape === 'S' || nextEscape === 'w' || nextEscape === 'W';
                if (prevClassEscape || beforeClassEscape) {
                    out += '\\-';
                    prevClassEscape = false;
                    continue;
                }
            }
            prevClassEscape = false;
            out += ch;
            continue;
        }
        if (ch === '[') {
            inClass = true;
            classStart = i + 1;
            prevClassEscape = false;
            if (body.charAt(classStart) === '^') {
                out += '[^';
                i++;
                classStart++;
                continue;
            }
        }
        out += ch;
    }
    return out;
}
function lbfAsciiSpace(body) {
    var space = '\\t\\n\\v\\f\\r ';
    var other = '\\x00-\\x08\\x0E-\\x1F\\x21-\\u{10FFFF}';
    var out = '';
    var inClass = false;
    var classStart = -1;
    for (var i = 0; i < body.length; i++) {
        var ch = body.charAt(i);
        if (ch === '\\' && i + 1 < body.length) {
            var next = body.charAt(++i);
            if (next === 's') {
                out += inClass ? space : '[' + space + ']';
            } else if (next === 'S') {
                out += inClass ? other : '[^' + space + ']';
            } else {
                out += ch + next;
            }
            continue;
        }
        if (inClass) {
            if (ch === ']' && i !== classStart) {
                inClass = false;
            }
            out += ch;
            continue;
        }
        if (ch === '[') {
            inClass = true;
            classStart = i + 1;
            if (body.charAt(classStart) === '^') {
                out += '[^';
                i++;
                classStart++;
                continue;
            }
        }
        out += ch;
    }
    return out;
}
function lbfTrim(text) {
    return String(text).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
}
function lbfUrl(value, rule) {
    var host = '(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\\.)*'
        + '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
    var ipv6 = '\\[(?:[0-9A-Fa-f:.]*[0-9A-Fa-f][0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*'
        + '|[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*[0-9A-Fa-f][0-9A-Fa-f:.]*)\\]';
    var match = new RegExp(
        '^[A-Za-z][A-Za-z0-9+.-]*:\\/\\/(' + ipv6 + '|' + host + ')(?::(\\d{1,5}))?(?:[\\/?#][^\\t\\n\\v\\f\\r \\u0085\\u00A0\\u1680\\u2000-\\u200A\\u2028\\u2029\\u202F\\u205F\\u3000\\uFEFF]*)?$',
        'i'
    ).exec(value);
    if (!match) {
        return false;
    }
    if (match[2] == null) {
        return lbfSchemeAllowed(value, rule);
    }
    var port = Number(match[2]);
    if (!(port >= 1 && port <= 65535 && match[2] === String(port))) {
        return false;
    }
    return lbfSchemeAllowed(value, rule);
}
function lbfSchemeAllowed(value, rule) {
    var schemes = ['http', 'https'];
    if (rule && typeof rule === 'object' && rule.schemes && typeof rule.schemes.length === 'number') {
        schemes = [];
        for (var si = 0; si < rule.schemes.length; si++) {
            if (typeof rule.schemes[si] === 'string' && rule.schemes[si] !== '') {
                schemes.push(rule.schemes[si].toLowerCase());
            }
        }
    }
    var cut = value.indexOf('://');
    if (cut < 0) {
        return false;
    }
    return schemes.indexOf(value.slice(0, cut).toLowerCase()) >= 0;
}
function lbfIsHidden(el) {
    if (!el || el.type === 'hidden') {
        return true;
    }
    var cur = el;
    while (cur && cur.nodeType === 1) {
        if (cur.style && cur.style.display === 'none') {
            return true;
        }
        if (typeof window !== 'undefined' && window.getComputedStyle) {
            var cs = window.getComputedStyle(cur);
            if (cs && cs.display === 'none') {
                return true;
            }
        }
        cur = cur.parentNode;
    }
    return false;
}
function lbfConstraintDay(text, allowTime, dateFormat, allowYearOnly) {
    text = lbfTrim(text);
    if (allowYearOnly && /^[1-9]\d{3}$/.test(text)) {
        return text + '-01-01';
    }
    var clock = '(?:[01]\\d|2[0-3]):[0-5]\\d(?::[0-5]\\d)?';
    var twelve = '(?:0?[1-9]|1[0-2]):[0-5]\\d(?::[0-5]\\d)? ?[AaPp][Mm]';
    var time = allowTime ? '(?:[ T](?:' + clock + '|' + twelve + '))?' : '';
    var iso = text.match(new RegExp('^(\\d{4})-(\\d{2})-(\\d{2})' + time + '$'));
    var year = 0;
    var month = 0;
    var dayn = 0;
    if (iso) {
        year = +iso[1];
        month = +iso[2];
        dayn = +iso[3];
    } else if (dateFormat !== 0) {
        var shown = text.match(new RegExp('^(\\d{1,2})[\\/.\\-](\\d{1,2})[\\/.\\-](\\d{4})' + time + '$'));
        if (shown) {
            year = +shown[3];
            if (dateFormat === 2) {
                dayn = +shown[1];
                month = +shown[2];
            } else {
                month = +shown[1];
                dayn = +shown[2];
            }
        }
    }
    if (year <= 0) {
        return '';
    }
    var probe = new Date(0);
    probe.setUTCFullYear(year, month - 1, dayn);
    if (probe.getUTCFullYear() !== year || probe.getUTCMonth() !== month - 1 || probe.getUTCDate() !== dayn) {
        return '';
    }
    return ('0000' + year).slice(-4) + '-' + ('0' + month).slice(-2) + '-' + ('0' + dayn).slice(-2);
}
function lbfLuhn(value) {
    if (!/^[\d\s-]+$/.test(String(value))) {
        return false;
    }
    var digits = String(value).replace(/\D/g, '');
    if (!digits) {
        return false;
    }
    var sum = 0;
    var alt = false;
    for (var i = digits.length - 1; i >= 0; i--) {
        var n = parseInt(digits.charAt(i), 10);
        if (alt) {
            n *= 2;
            if (n > 9) {
                n -= 9;
            }
        }
        sum += n;
        alt = !alt;
    }
    return sum % 10 === 0;
}
JS;
    }

    /**
     * Replace \\s and \\S with ASCII whitespace, including inside a character class.
     */
    /**
     * In non-Unicode JS regex (validate.js), a hyphen next to a character-class
     * escape such as \w or \s inside [...] is a literal hyphen. Escape those
     * hyphens before whitespace expansion and Unicode compilation so both PCRE
     * and the browser accept them without forming an invalid or unintended range.
     */
    private static function escapeClassHyphens(string $body): string
    {
        $out = '';
        $inClass = false;
        $classStart = -1;
        $prevClassEscape = false;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $body[$i + 1];
                if ($next === 'Q') {
                    $quoteEnd = strpos($body, '\\E', $i + 2);
                    $stop = $quoteEnd === false ? $len : $quoteEnd + 2;
                    $out .= substr($body, $i, $stop - $i);
                    $i = $stop - 1;
                    $prevClassEscape = false;
                    continue;
                }
                $i++;
                $out .= $ch . $next;
                $prevClassEscape = $inClass && in_array($next, ['d', 'D', 's', 'S', 'w', 'W'], true);
                continue;
            }
            if ($inClass) {
                if ($ch === '[' && ($body[$i + 1] ?? '') === ':') {
                    $posixEnd = strpos($body, ':]', $i + 2);
                    if ($posixEnd !== false) {
                        $out .= substr($body, $i, $posixEnd + 2 - $i);
                        $i = $posixEnd + 1;
                        $prevClassEscape = false;
                        continue;
                    }
                }
                if ($ch === ']' && $i !== $classStart) {
                    $inClass = false;
                    $prevClassEscape = false;
                    $out .= $ch;
                    continue;
                }
                if ($ch === '-') {
                    $nextEscape = (($body[$i + 1] ?? '') === '\\') ? ($body[$i + 2] ?? '') : '';
                    $beforeClassEscape = in_array($nextEscape, ['d', 'D', 's', 'S', 'w', 'W'], true);
                    if ($prevClassEscape || $beforeClassEscape) {
                        $out .= '\\-';
                        $prevClassEscape = false;
                        continue;
                    }
                }
                $prevClassEscape = false;
                $out .= $ch;
                continue;
            }
            if ($ch === '[') {
                $inClass = true;
                $classStart = $i + 1;
                $prevClassEscape = false;
                if (($body[$classStart] ?? '') === '^') {
                    $out .= '[^';
                    $i++;
                    $classStart++;
                    continue;
                }
            }
            $out .= $ch;
        }

        return $out;
    }

    private static function asciiSpace(string $body, bool $browserDot = false): string
    {
        $space = '\\t\\n\\x0B\\f\\r ';
        $other = '\\x00-\\x08\\x0E-\\x1F\\x21-\\x{10FFFF}';
        $out = '';
        $inClass = false;
        $classStart = -1;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $body[$i + 1];
                if ($next === 'Q') {
                    $quoteEnd = strpos($body, '\\E', $i + 2);
                    $stop = $quoteEnd === false ? $len : $quoteEnd + 2;
                    $out .= substr($body, $i, $stop - $i);
                    $i = $stop - 1;
                    continue;
                }
                $i++;
                if ($next === 's') {
                    $out .= $inClass ? $space : '[' . $space . ']';
                } elseif ($next === 'S') {
                    $out .= $inClass ? $other : '[^' . $space . ']';
                } else {
                    $out .= $ch . $next;
                }
                continue;
            }
            if ($inClass) {
                if ($ch === '[' && ($body[$i + 1] ?? '') === ':') {
                    $posixEnd = strpos($body, ':]', $i + 2);
                    if ($posixEnd !== false) {
                        $out .= substr($body, $i, $posixEnd + 2 - $i);
                        $i = $posixEnd + 1;
                        continue;
                    }
                }
                if ($ch === ']' && $i !== $classStart) {
                    $inClass = false;
                }
                $out .= $ch;
                continue;
            }
            if ($ch === '[') {
                $inClass = true;
                $classStart = $i + 1;
                if (($body[$classStart] ?? '') === '^') {
                    $out .= '[^';
                    $i++;
                    $classStart++;
                    continue;
                }
            }
            if ($ch === '.' && $browserDot) {
                // Without the s flag the browser's dot also stops at CR and at the
                // Unicode line and paragraph separators. PCRE's dot stops only at LF.
                $out .= '[^\\n\\r\\x{2028}\\x{2029}]';
                continue;
            }
            $out .= $ch;
        }

        return $out;
    }

    /**
     * PCRE reads a brace or bracket that does not open a quantifier or a class as a
     * literal, but the browser's Unicode mode refuses it. Escape those literals and
     * write quantifiers without the spaces and empty minimum that only newer PCRE
     * accepts, so both sides read the pattern the same way. lbfLiteralBraces() in
     * the browser checker makes the same change.
     */
    private static function literalBraces(string $body): string
    {
        $out = '';
        $inClass = false;
        $classStart = -1;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $body[$i + 1];
                $stop = $i + 2;
                if ($next === 'Q') {
                    $quoteEnd = strpos($body, '\\E', $i + 2);
                    $stop = $quoteEnd === false ? $len : $quoteEnd + 2;
                } elseif (str_contains('xopPNgk', $next) && ($body[$i + 2] ?? '') === '{') {
                    $argEnd = strpos($body, '}', $i + 3);
                    $stop = $argEnd === false ? $i + 2 : $argEnd + 1;
                }
                $out .= substr($body, $i, $stop - $i);
                $i = $stop - 1;
                continue;
            }
            if ($inClass) {
                if ($ch === '[' && ($body[$i + 1] ?? '') === ':') {
                    $posixEnd = strpos($body, ':]', $i + 2);
                    if ($posixEnd !== false) {
                        $out .= substr($body, $i, $posixEnd + 2 - $i);
                        $i = $posixEnd + 1;
                        continue;
                    }
                }
                if ($ch === ']') {
                    if ($i === $classStart) {
                        $out .= '\\]';
                        continue;
                    }
                    $inClass = false;
                }
                $out .= $ch;
                continue;
            }
            if ($ch === '[') {
                $inClass = true;
                $classStart = $i + 1;
                if (($body[$classStart] ?? '') === '^') {
                    $out .= '[^';
                    $i++;
                    $classStart++;
                    continue;
                }
                $out .= $ch;
                continue;
            }
            if ($ch === '{') {
                if (
                    Preg::match('/\G\{ *(\d*) *(?:(,) *(\d*) *)?\}/', $body, $quantifier, 0, $i) === 1
                    && (($quantifier[1] ?? '') !== '' || (($quantifier[2] ?? '') === ',' && ($quantifier[3] ?? '') !== ''))
                ) {
                    $min = ($quantifier[1] ?? '') === '' ? '0' : $quantifier[1];
                    $out .= '{' . $min . (($quantifier[2] ?? '') === ',' ? ',' . ($quantifier[3] ?? '') : '') . '}';
                    $i += strlen($quantifier[0] ?? '{') - 1;
                    continue;
                }
                $out .= '\\{';
                continue;
            }
            if ($ch === '}' || $ch === ']') {
                $out .= '\\' . $ch;
                continue;
            }
            $out .= $ch;
        }

        return $out;
    }

    private static function matches(string $pattern, string $value, string $flags = ''): bool
    {
        foreach (["\x1f", "\x1e", "\x1d", '~'] as $delimiter) {
            if (str_contains($pattern, $delimiter)) {
                continue;
            }
            set_error_handler(static fn (): bool => true, E_WARNING);
            try {
                return Preg::match($delimiter . $pattern . $delimiter . $flags . 'D', $value) === 1;
            } catch (PcreException) {
                return false;
            } finally {
                restore_error_handler();
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private static function ruleEnabled(array $rule): bool
    {
        if (
            self::enabled($rule['email'] ?? null)
            || self::enabled($rule['url'] ?? null)
            || self::enabled($rule['numericality'] ?? null)
            || self::enabled($rule['pastDate'] ?? null)
            || self::enabled($rule['futureDate'] ?? null)
            || self::enabled($rule['date'] ?? null)
            || self::enabled($rule['luhn'] ?? null)
        ) {
            return true;
        }

        $format = $rule['format'] ?? null;
        if (is_string($format) && $format !== '') {
            return true;
        }

        return is_array($format) && is_string($format['pattern'] ?? null) && $format['pattern'] !== '';
    }

    private static function enabled(mixed $rule): bool
    {
        return $rule === true || is_array($rule);
    }

    private static function yearOnly(mixed $rule): bool
    {
        return is_array($rule) && ($rule['onlyYear'] ?? false) === true;
    }

    private static function dateOnly(mixed $rule): bool
    {
        return is_array($rule) && ($rule['dateOnly'] ?? false) === true;
    }

    private static function dateFormat(int $dateFormat): int
    {
        if ($dateFormat === 0 || $dateFormat === 2) {
            return $dateFormat;
        }

        return 1;
    }

    private static function patternFlags(mixed $flags): string
    {
        if (!is_string($flags)) {
            return 'u';
        }

        $unique = [];
        foreach (str_split($flags) as $flag) {
            if ($flag === 'i' || $flag === 's') {
                $unique[$flag] = true;
            }
        }

        // Unicode mode counts code points, matching the browser's u flag.
        $unique['u'] = true;

        return implode('', array_keys($unique));
    }

    /**
     * ISO date, or a numeric date in the configured display order, with an optional time.
     * Null when it is not a calendar day. Trailing text does not count.
     */
    private static function calendarDay(string $value, bool $allowTime = true, int $dateFormat = 1, bool $allowYearOnly = false): ?string
    {
        $value = trim($value);
        if ($allowYearOnly && Preg::isMatch('/\A[1-9]\d{3}\z/', $value)) {
            return $value . '-01-01';
        }
        $dateFormat = self::dateFormat($dateFormat);
        $clock = '(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?';
        $twelve = '(?:0?[1-9]|1[0-2]):[0-5]\d(?::[0-5]\d)? ?[AaPp][Mm]';
        $time = $allowTime ? '(?:[ T](?:' . $clock . '|' . $twelve . '))?' : '';
        $iso = self::dateParts(Preg::match('/\A(\d{4})-(\d{2})-(\d{2})' . $time . '\z/', $value, $match) === 1 ? $match : []);
        if ($iso !== null) {
            return checkdate($iso[1], $iso[2], $iso[0]) ? sprintf('%04d-%02d-%02d', $iso[0], $iso[1], $iso[2]) : null;
        }
        if ($dateFormat === 0) {
            return null;
        }
        $shown = self::dateParts(Preg::match('/\A(\d{1,2})[\/\.\-](\d{1,2})[\/\.\-](\d{4})' . $time . '\z/', $value, $match) === 1 ? $match : []);
        if ($shown === null) {
            return null;
        }
        $year = $shown[2];
        if ($dateFormat === 2) {
            $day = $shown[0];
            $month = $shown[1];
        } else {
            $month = $shown[0];
            $day = $shown[1];
        }
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Year, or the two numbers in front of it, as integers. Null when a capture is missing.
     *
     * @param array<int, string|null> $match
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function dateParts(array $match): ?array
    {
        $first = $match[1] ?? null;
        $second = $match[2] ?? null;
        $third = $match[3] ?? null;
        if (!is_string($first) || !is_string($second) || !is_string($third)) {
            return null;
        }
        if (!ctype_digit($first) || !ctype_digit($second) || !ctype_digit($third)) {
            return null;
        }

        return [(int) $first, (int) $second, (int) $third];
    }

    private static function isUrl(string $value, mixed $rule = true): bool
    {
        try {
            $matched = Preg::isMatch(
                '/(*UCP)\A[A-Za-z][A-Za-z0-9+.-]*:\/\/(?:'
                . '\[(?:[0-9A-Fa-f:.]*[0-9A-Fa-f][0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*'
                . '|[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*[0-9A-Fa-f][0-9A-Fa-f:.]*)\]'
                . '|(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*'
                . '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?'
                . ')(?::(?<port>\d{1,5}))?(?:[\/?#][^' . self::HIDDEN_SPACE . ']*)?\z/iu',
                $value,
                $match
            );
        } catch (PcreException) {
            return false;
        }
        if (!$matched) {
            return false;
        }
        $port = $match['port'] ?? null;
        if (!is_string($port) || $port === '') {
            return self::schemeAllowed($value, $rule);
        }
        if (!ctype_digit($port)) {
            return false;
        }
        $number = (int) $port;
        if (!($number >= 1 && $number <= 65535 && (string) $number === $port)) {
            return false;
        }

        return self::schemeAllowed($value, $rule);
    }

    /**
     * Stock URL rules are true and keep http and https. A saved schemes list replaces that default.
     */
    private static function schemeAllowed(string $value, mixed $rule): bool
    {
        $schemes = ['http', 'https'];
        if (is_array($rule) && isset($rule['schemes']) && is_array($rule['schemes'])) {
            $schemes = [];
            foreach ($rule['schemes'] as $scheme) {
                if (is_string($scheme) && $scheme !== '') {
                    $schemes[] = strtolower($scheme);
                }
            }
        }
        $cut = strpos($value, '://');
        if ($cut === false) {
            return false;
        }

        return in_array(strtolower(substr($value, 0, $cut)), $schemes, true);
    }

    /**
     * Saved earliest and latest bounds are inclusive. A bound that is not a day is ignored.
     */
    private static function withinDateBounds(string $day, mixed $rule, int $dateFormat): bool
    {
        if (!is_array($rule)) {
            return true;
        }
        foreach (['earliest' => -1, 'latest' => 1] as $key => $side) {
            $bound = $rule[$key] ?? null;
            if (!is_string($bound) || trim($bound) === '') {
                continue;
            }
            $boundDay = self::calendarDay(trim($bound), true, $dateFormat);
            $boundDay ??= self::calendarDay(trim($bound), true, 1);
            if ($boundDay === null) {
                continue;
            }
            if ($side < 0 && $day < $boundDay) {
                return false;
            }
            if ($side > 0 && $day > $boundDay) {
                return false;
            }
        }

        return true;
    }

    private static function isEmail(string $value): bool
    {
        try {
            return Preg::isMatch('/(*UCP)' . self::EMAIL_BODY . '/uD', $value);
        } catch (PcreException) {
            return false;
        }
    }

    private static function luhn(string $value): bool
    {
        try {
            if (!Preg::isMatch('/(*UCP)\A[\d\s-]+\z/u', $value)) {
                return false;
            }
            $digits = Preg::replace('/(*UCP)\D/u', '', $value);
        } catch (PcreException) {
            return false;
        }
        if ($digits === '' || !ctype_digit($digits)) {
            return false;
        }

        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }

        return $sum % 10 === 0;
    }

    /**
     * Exempt an unchanged Write Once (edit option '1') value that is already stored,
     * so an older non-conforming stored value does not block saving the rest of the form.
     * A tampered or newly entered value is still validated.
     */
    public static function isUnchangedWriteOnce(string $editOptions, mixed $storedValue, mixed $submittedValue): bool
    {
        if (!LayoutsUtils::isOption($editOptions, '1')) {
            return false;
        }
        if (!is_scalar($storedValue) || !is_scalar($submittedValue)) {
            return false;
        }
        $stored = trim((string) $storedValue);
        if ($stored === '' || $stored === '*?*') {
            return false;
        }
        return trim((string) $submittedValue) === $stored;
    }

    /**
     * Translate JavaScript Unicode escapes (\uHHHH, surrogate pairs \uD800-\uDBFF\uDC00-\uDFFF,
     * and ES6 \u{H...}) into PCRE \x{...} escapes while preserving escaped backslashes and \Q...\E.
     */
    private static function jsUnicodeEscapes(string $body): string
    {
        $out = '';
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($ch !== '\\' || $i + 1 >= $len) {
                $out .= $ch;
                continue;
            }
            $next = $body[$i + 1];
            if ($next === 'Q') {
                $end = strpos($body, '\\E', $i + 2);
                $stop = $end === false ? $len : $end + 2;
                $out .= substr($body, $i, $stop - $i);
                $i = $stop - 1;
                continue;
            }
            if ($next === 'u') {
                // ES6 \u{HEX}
                if (($body[$i + 2] ?? '') === '{') {
                    $close = strpos($body, '}', $i + 3);
                    if ($close !== false && $close > $i + 3) {
                        $hex = substr($body, $i + 3, $close - ($i + 3));
                        if (ctype_xdigit($hex) && strlen($hex) <= 8) {
                            $cp = (int) hexdec($hex);
                            if ($cp <= 0x10FFFF && ($cp < 0xD800 || $cp > 0xDFFF)) {
                                $out .= '\\x{' . $hex . '}';
                                $i = $close;
                                continue;
                            }
                        }
                    }
                }
                // BMP \uHHHH or surrogate pair \uHHHH\uLLLL
                if ($i + 5 < $len) {
                    $hex = substr($body, $i + 2, 4);
                    if (ctype_xdigit($hex)) {
                        $code = (int) hexdec($hex);
                        if ($code >= 0xD800 && $code <= 0xDBFF && $i + 11 < $len && substr($body, $i + 6, 2) === '\\u') {
                            $lowHex = substr($body, $i + 8, 4);
                            if (ctype_xdigit($lowHex)) {
                                $low = (int) hexdec($lowHex);
                                if ($low >= 0xDC00 && $low <= 0xDFFF) {
                                    $cp = 0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00);
                                    $out .= sprintf('\\x{%X}', $cp);
                                    $i += 11;
                                    continue;
                                }
                            }
                        } elseif ($code < 0xD800 || $code > 0xDFFF) {
                            $out .= '\\x{' . $hex . '}';
                            $i += 5;
                            continue;
                        }
                    }
                }
            }
            $out .= $ch . $next;
            $i++;
        }
        return $out;
    }
}
