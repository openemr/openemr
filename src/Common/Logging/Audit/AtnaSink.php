<?php

/**
 * ATNA audit sink for sending RFC 3881 audit messages
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Composer\Pcre\Preg;
use ParagonIE\ConstantTime\Base64;
use Psr\Clock\ClockInterface;

readonly class AtnaSink implements SinkInterface
{
    /**
     * Event action codes indicate whether the event is read/write.
     * C = create, R = read, U = update, D = delete, E = execute
     */
    private const EVENT_ACTION_CODE_EXECUTE = 'E';
    private const EVENT_ACTION_CODE_CREATE = 'C';
    private const EVENT_ACTION_CODE_INSERT = 'C';
    private const EVENT_ACTION_CODE_SELECT = 'R';
    private const EVENT_ACTION_CODE_UPDATE = 'U';
    private const EVENT_ACTION_CODE_DELETE = 'D';

    /**
     * RFC 5424 syslog line. The writer adds the RFC 5425 octet count.
     * MSGID is the IHE ATNA identifier for an RFC 3881 payload.
     */
    private const RFC3881_MSG_PRIMARY_TEMPLATE = <<<'MSG'
<13>1 %s %s OpenEMR %s IHE+RFC-3881 - %s<?xml version="1.0" encoding="UTF-8"?>
<AuditMessage xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="healthcare-security-audit.xsd">
 <EventIdentification EventActionCode="%s" EventDateTime="%s" EventOutcomeIndicator="%s">
  <EventID code="%s" displayName="%s" codeSystemName="%s" />
%s </EventIdentification>
 <ActiveParticipant UserID="%s" UserIsRequestor="true" NetworkAccessPointID="%s" NetworkAccessPointTypeCode="2" >
  <RoleIDCode code="110153" displayName="Source" codeSystemName="DCM" />
 </ActiveParticipant>
 <ActiveParticipant UserID="%s" UserIsRequestor="false" NetworkAccessPointID="%s" NetworkAccessPointTypeCode="2" >
  <RoleIDCode code="110152" displayName="Destination" codeSystemName="DCM" />
 </ActiveParticipant>
 <AuditSourceIdentification AuditSourceID="%s" />
 <ParticipantObjectIdentification ParticipantObjectID="%s" ParticipantObjectTypeCode="1" ParticipantObjectTypeCodeRole="6" >
  <ParticipantObjectIDTypeCode code="11" displayName="User Identifier" codeSystemName="RFC-3881" />
  %s
 </ParticipantObjectIdentification>
 %s
</AuditMessage>
MSG;

    private const RFC3881_MSG_PATIENT_TEMPLATE = <<<'MSG'
<ParticipantObjectIdentification ParticipantObjectID="%s" ParticipantObjectTypeCode="1" ParticipantObjectTypeCodeRole="1">
 <ParticipantObjectIDTypeCode code="2" displayName="Patient Number" codeSystemName="RFC-3881" />
</ParticipantObjectIdentification>
MSG;

    public function __construct(
        private ClockInterface $clock,
        private Atna\WriterInterface $writer,
        private string $host,
        private string $serverName,
        private string $serverAddress,
    ) {
    }

    public function record(Event $event): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $message = $this->createRfc3881Msg(
            $event->user ?? '',
            $event->group ?? '',
            $event->event,
            $event->patientId ?? 0,
            $event->success,
            $event->comments,
        );
        $this->writer->writeMessage($message);
    }

    /**
     * Create an XML audit record corresponding to RFC 3881.
     * The parameters passed are the column values (from table 'log')
     * for a single audit record.
     */
    protected function createRfc3881Msg(string $user, string $group, string $event, int $patientId, int $outcome, string $comments): string
    {
        $eventActionCode = $this->determineRFC3881EventActionCode($event);
        $eventIdDisplayName = $this->determineRFC3881EventIdDisplayName($event);
        [$eventId, $eventType] = $this->eventCodes($eventIdDisplayName);

        $eventDateTime = $this->clock->now()->format(DATE_ATOM);

        /* For EventOutcomeIndicator, 0 = success and 4 = minor error */
        $eventOutcome = ($outcome === 1) ? 0 : 4;

        // Variables used in ActiveParticipant section, which identifies
        // the IP address and application of the source and destination.
        $srcUserID = $this->xml($this->serverName) . '|OpenEMR';
        $safeHost = $this->xml($this->host);
        $safeAddress = $this->xml($this->serverAddress);

        $detail = '';
        if ($comments !== '') {
            // recordLogItem() already stores the comment base64-encoded.
            $detail = '<ParticipantObjectDetail type="Comments" value="'
                . $this->xml($this->redactCsrfToken($comments))
                . '" />';
        }

        $typeElement = '';
        if ($eventType !== null) {
            $typeElement = sprintf(
                "  <EventTypeCode code=\"%s\" displayName=\"%s\" codeSystemName=\"%s\" />\n",
                $this->xml($eventType[0]),
                $this->xml($eventType[1]),
                $this->xml($eventType[2]),
            );
        }

        $pid = getmypid();
        $procId = $pid === false ? '-' : (string) $pid;

        $patientRecordForMsg = ($eventIdDisplayName === 'Patient Record' && $patientId !== 0)
            ? sprintf(self::RFC3881_MSG_PATIENT_TEMPLATE, $this->xml((string) $patientId))
            : '';

        return sprintf(
            self::RFC3881_MSG_PRIMARY_TEMPLATE,
            $this->xml($eventDateTime),
            $this->syslogHost(),
            $procId,
            "\xEF\xBB\xBF",
            $eventActionCode,
            $this->xml($eventDateTime),
            (string) $eventOutcome,
            $this->xml($eventId[0]),
            $this->xml($eventId[1]),
            $this->xml($eventId[2]),
            $typeElement,
            $srcUserID,
            $safeAddress,
            $safeHost,
            $safeHost,
            $srcUserID,
            $this->xml($user),
            $detail,
            $patientRecordForMsg,
        );
    }

    /**
     * EventID is DICOM CID 400. Login and logout are CID 401 type codes
     * under user authentication. A type code is omitted when the event
     * id already names the action.
     *
     * @return array{0: array{0: string, 1: string, 2: string}, 1: ?array{0: string, 1: string, 2: string}}
     */
    private function eventCodes(string $display): array
    {
        return match ($display) {
            'Login' => [
                ['110114', 'User Authentication', 'DCM'],
                ['110122', 'Login', 'DCM'],
            ],
            'Logout' => [
                ['110114', 'User Authentication', 'DCM'],
                ['110123', 'Logout', 'DCM'],
            ],
            'Patient Record' => [
                ['110110', 'Patient Record', 'DCM'],
                null,
            ],
            'Patient Care Assignment' => [
                ['patient-care-assignment', 'Patient Care Assignment', 'OpenEMR'],
                null,
            ],
            'Security Administration' => [
                ['security-administration', 'Security Administration', 'OpenEMR'],
                null,
            ],
            default => [
                ['openemr-event', $display, 'OpenEMR'],
                null,
            ],
        };
    }

    /**
     * Event action codes indicate whether the event is read/write.
     * C = create, R = read, U = update, D = delete, E = execute
     */
    protected function determineRFC3881EventActionCode(string $event): string
    {
        return match (substr($event, -7)) {
            '-create' => self::EVENT_ACTION_CODE_CREATE,
            '-insert' => self::EVENT_ACTION_CODE_INSERT,
            '-select' => self::EVENT_ACTION_CODE_SELECT,
            '-update' => self::EVENT_ACTION_CODE_UPDATE,
            '-delete' => self::EVENT_ACTION_CODE_DELETE,
            default => self::EVENT_ACTION_CODE_EXECUTE,
        };
    }

    /**
     * The choice of event codes is up to OpenEMR.
     * We're using the same event codes as
     * https://iheprofiles.projects.openhealthtools.org/
     */
    protected function determineRFC3881EventIdDisplayName(string $event): string
    {
        return match (true) {
            str_contains($event, 'patient-record') => 'Patient Record',
            str_contains($event, 'view') => 'Patient Record',
            str_contains($event, 'login') => 'Login',
            str_contains($event, 'logout') => 'Logout',
            str_contains($event, 'scheduling') => 'Patient Care Assignment',
            str_contains($event, 'security-administration') => 'Security Administration',
            default => $event,
        };
    }

    private function syslogHost(): string
    {
        $host = Preg::replace('/[^\x21-\x7E]/', '_', trim($this->serverName));
        $host = trim($host, '_');
        if ($host === '') {
            return 'openemr';
        }
        if (strlen($host) > 255) {
            return substr($host, 0, 255);
        }

        return $host;
    }

    /**
     * Drop csrf and credential query values before a comment is exported.
     * The stored comment is base64, so decode it, redact, and encode it
     * again. A comment that is not base64 is redacted as plain text.
     * Names are decoded the way PHP fills the query. A billing code stays.
     */
    private function redactCsrfToken(string $comments): string
    {
        try {
            $decoded = Base64::decode($comments, true);
            $encoded = base64_encode($decoded) === $comments;
        } catch (\RangeException) {
            $decoded = $comments;
            $encoded = false;
        }
        $plain = $encoded ? $decoded : $comments;
        $bound = $this->redactCredentialBinds($plain);
        // Keys that PHP reads differently from a plain split on the separators
        // (brackets, NUL bytes, semicolons, encoded delimiters) are not parsed
        // here. When such a query also names a credential, every query in the
        // comment is replaced whole; SQL binds carrying a percent-encoded
        // credential query have their bind list replaced whole.
        $redacted = $this->redactSensitiveQuery($bound);
        if ($this->hasAmbiguousCredentialQuery($bound)) {
            $redacted = $this->redactAmbiguousComment($bound, $redacted);
        } elseif ($this->hasEncodedCredentialSqlBind($bound)) {
            $binds = strpos($bound, " ('");
            if ($binds === false) {
                $binds = strrpos($bound, ' (');
            }
            if ($binds !== false) {
                $redacted = substr($bound, 0, $binds) . " ('REDACTED')";
            }
        }
        if ($redacted === $plain) {
            return $comments;
        }

        return $encoded ? base64_encode($redacted) : $redacted;
    }

    /**
     * SQL comments carry their bound values as " ('a','b')". When the
     * statement names the OAuth client registration token, which is stored
     * as issued, none of those values is exported.
     */
    /**
     * True when a SQL audit comment carries a percent-encoded query containing
     * a credential name and equals sign in its bound parameter list, even
     * without an ambiguous delimiter (e.g. %2Fp%3Fpassword%3Dsecret).
     */
    private function hasEncodedCredentialSqlBind(string $plain): bool
    {
        if (!Preg::isMatch('/^(?:\/\*.*?\*\/\s*)*(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|WITH)\b/is', $plain)) {
            return false;
        }
        $binds = strpos($plain, " ('");
        if ($binds === false) {
            $binds = strrpos($plain, ' (');
        }
        if ($binds === false) {
            return false;
        }
        $tail = substr($plain, $binds);
        if (!Preg::isMatch('/%(?:25)*(?:3f|3d)/i', $tail)) {
            return false;
        }
        $text = $tail;
        for ($level = 1; $level <= 3; $level++) {
            $text = rawurldecode($text);
            if (str_contains($text, '?') && str_contains($text, '=') && Preg::isMatch(self::CREDENTIAL_NAME, $text)) {
                return true;
            }
        }

        return false;
    }

    private function redactCredentialBinds(string $plain): string
    {
        $match = Preg::matchWithOffsets('/\b(?:registration_token|onetime_auth)\b/i', $plain, $matches);
        if ($match === 0) {
            return $plain;
        }
        $column = (int) $matches[0][1];
        // An earlier IN ('...') list is not the bound values, so look after the column/table.
        $binds = strpos($plain, " ('", $column);
        if ($binds === false) {
            return $plain;
        }

        return substr($plain, 0, $binds) . " ('REDACTED')";
    }

    /**
     * True when the comment holds a query that names a credential and also
     * uses a bracket, a NUL byte, a semicolon, or an encoded delimiter.
     * Each decoded form is checked too, up to the nesting limit. A delimiter
     * that decodes away, such as %26 becoming &, still counts at the later
     * levels, where the credential name or equals sign may first appear.
     */
    private function hasAmbiguousCredentialQuery(string $plain): bool
    {
        $text = $plain;
        $equals = false;
        $delimiter = false;
        $credential = false;
        for ($level = 0; $level <= 3; $level++) {
            $equals = $equals || str_contains($text, '=');
            $delimiter = $delimiter || Preg::isMatch('/[\[\];\x00]|%(?:25)*(?:5b|5d|00|3b|26|23)/i', $text);
            $credential = $credential || Preg::isMatch(self::CREDENTIAL_NAME, $text);
            if ($equals && $delimiter && $credential) {
                return true;
            }
            $decoded = urldecode($text);
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }

        return false;
    }

    /**
     * Replace every query, from its question mark up to whitespace or a
     * fragment, with REDACTED. A comment whose query is only visible after
     * decoding is replaced whole.
     */
    private function redactAmbiguousComment(string $bound, string $perValue): string
    {
        // A SQL audit comment starts with the statement. Its question marks
        // are placeholders, so only the bound values after it are replaced.
        if (Preg::isMatch('/\A\s*(?:SELECT\b[\s\S]*\bFROM\b|INSERT\s+INTO\b|REPLACE\s+INTO\b|UPDATE\s+\S+\s+SET\b|DELETE\s+FROM\b)/i', $bound)) {
            $binds = strpos($bound, " ('");
            if ($binds === false) {
                return $this->hasAmbiguousCredentialQuery($perValue) ? 'REDACTED' : $perValue;
            }
            $statement = substr($bound, 0, $binds);
            $values = substr($bound, $binds);
            $redactedStatement = $this->redactSensitiveQuery($statement);
            if ($this->hasAmbiguousCredentialQuery($redactedStatement)) {
                return 'REDACTED';
            }
            if ($this->hasAmbiguousCredentialQuery($values) || $this->decodedQueryHasCredential($values)) {
                return $redactedStatement . " ('REDACTED')";
            }

            return $perValue;
        }

        $result = $this->redactWholeQueries($bound);
        if ($result === 'REDACTED') {
            return $result;
        }
        // Text kept after a query, past whitespace or a fragment, can still
        // hold a credential. Redact plain pairs there, and if an ambiguous
        // credential remains, replace the whole comment.
        $result = $this->redactSensitiveQuery($result);

        return $this->hasAmbiguousCredentialQuery($result) ? 'REDACTED' : $result;
    }

    private function decodedQueryHasCredential(string $text): bool
    {
        for ($level = 0; $level <= 3; $level++) {
            if (str_contains($text, '=') && Preg::isMatch(self::CREDENTIAL_NAME, $text)) {
                return true;
            }
            $decoded = urldecode($text);
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }

        return false;
    }

    /**
     * Replace every query, from its question mark up to whitespace or a
     * fragment, with REDACTED. Text before the first question mark is kept
     * only when the per-value redaction already cleared it. Otherwise, and
     * when the query is visible only after decoding, the comment is replaced
     * whole.
     */
    private function redactWholeQueries(string $plain): string
    {
        $q = strpos($plain, '?');
        if ($q === false) {
            return 'REDACTED';
        }
        $prefix = substr($plain, 0, $q);
        if (str_contains($prefix, '=') || Preg::isMatch('/%(?:25)*3[df]/i', $prefix)) {
            return 'REDACTED';
        }
        $out = '';
        $length = strlen($plain);
        $cursor = 0;
        while (($q = strpos($plain, '?', $cursor)) !== false) {
            $out .= substr($plain, $cursor, $q - $cursor + 1) . 'REDACTED';
            // A question mark can sit inside a bracketed key, so only
            // whitespace or a fragment ends the query.
            $cursor = $q + 1 + strcspn($plain, "#\n\r\t ", $q + 1);
            if ($cursor >= $length) {
                break;
            }
        }

        return $out . substr($plain, $cursor);
    }

    private function redactSensitiveQuery(string $plain, int $depth = 0): string
    {
        if (!str_contains($plain, '=')) {
            return $plain;
        }

        // A run that has no equals sign is consumed whole, so later question
        // marks in that run do not scan it again. A question mark before
        // whitespace still starts the next segment. A decoded nested value is
        // one URL, so whitespace and semicolons inside it stay in the value.
        $pattern = $depth > 0
            ? '/((?:[?]|(?i:&amp;)|[&;]|\A))((?:[^=&#;?]++|\?(?=[^&#;]))++(?:=[^&#;]*+)?)/'
            : '/((?:\A|[?]|(?i:&amp;)|[&;])\s*)((?:[^=&#;\s?]++|\?(?!\s))++(?:=[^&#;\s]*+)?)/';

        $out = '';
        $cursor = 0;
        $length = strlen($plain);
        $offset = 0;
        while ($offset <= $length && Preg::matchWithOffsets($pattern, $plain, $match, 0, $offset)) {
            $start = $match[0][1];
            $segment = $match[2][0] ?? '';
            $out .= substr($plain, $cursor, $start - $cursor) . ($match[1][0] ?? '');
            $end = $start + strlen($match[0][0] ?? '');
            if (str_contains($segment, '=')) {
                $redacted = $this->redactQuerySegment($segment, $depth);
                // A semicolon ends a sensitive value only when another pair follows it.
                while (
                    $redacted !== $segment
                    && str_ends_with($redacted, '=REDACTED')
                    && $end < $length
                    && $plain[$end] === ';'
                ) {
                    $next = $end + 1;
                    // A decoded nested value is one URL, so whitespace stays inside it.
                    $stop = strcspn($plain, $depth > 0 ? ";&#" : ";&#\n\r\t ", $next);
                    $piece = substr($plain, $next, $stop);
                    if (str_contains($piece, '=') || ($piece === '' && ($plain[$next] ?? '') !== ';')) {
                        break;
                    }
                    $end = $next + $stop;
                }
            } else {
                $redacted = $depth > 0 ? $this->redactEncodedValue($segment, $depth) : $segment;
            }
            $out .= $redacted;
            $cursor = $end;
            $offset = $end > $start ? $end : $start + 1;
        }
        $out .= substr($plain, $cursor);

        return $out;
    }

    /**
     * A value may hold a percent-encoded URL. Decode it, redact its query,
     * and encode it again only when something was redacted.
     */
    private function redactEncodedValue(string $value, int $depth): string
    {
        // A nested URL can encode its question mark and keep a literal equals sign.
        if (!Preg::isMatch('/%(?:25)*3[df]/i', $value)) {
            return $value;
        }
        if ($depth >= 3) {
            return 'REDACTED';
        }
        $decoded = urldecode($value);
        // A question mark that is still encoded before the first equals sign means
        // the nested URL was encoded again, so its key only shows after another decode.
        $firstEquals = strpos($decoded, '=');
        $redacted = $firstEquals !== false && !Preg::isMatch('/%(?:25)*3f/i', substr($decoded, 0, $firstEquals))
            ? $this->redactSensitiveQuery($decoded, $depth + 1)
            : $this->redactEncodedValue($decoded, $depth + 1);

        return $redacted === $decoded ? $value : rawurlencode($redacted);
    }

    private function redactQuerySegment(string $body, int $depth = 0): string
    {
        $len = strlen($body);
        $pos = 0;
        $out = '';
        // Where the last encoded equals sign or question mark starts. Checking it
        // against each pair keeps the scan linear instead of rescanning the rest.
        $lastEncoded = -1;
        if (Preg::matchAllWithOffsets('/%(?:25)*3[df]/i', $body, $encoded) > 0) {
            foreach ($encoded[0] as $encodedMatch) {
                $lastEncoded = max($lastEncoded, $encodedMatch[1]);
            }
        }

        while ($pos < $len) {
            $eq = strpos($body, '=', $pos);
            if ($eq === false) {
                $out .= substr($body, $pos);
                break;
            }

            $keySlice = substr($body, $pos, $eq - $pos);
            $closeLiteral = strrpos($keySlice, ']');
            $closeEncoded = strripos($keySlice, '%5d');
            $lastClose = max(
                $closeLiteral === false ? -1 : $closeLiteral,
                $closeEncoded === false ? -1 : $closeEncoded,
            );

            $candidateStart = $pos;
            $matched = false;
            while ($candidateStart < $eq) {
                $nextQ = strpos($body, '?', $candidateStart);
                if ($nextQ === false || $nextQ >= $eq) {
                    $candidate = substr($body, $candidateStart, $eq - $candidateStart);
                    if ($this->queryKeyIsSensitive($this->normalizeQueryKey($candidate))) {
                        $out .= substr($body, $pos, $eq - $pos + 1) . 'REDACTED';
                        $matched = true;
                    }
                    break;
                }

                if ($nextQ > $candidateStart) {
                    $head = substr($body, $candidateStart, $nextQ - $candidateStart);
                    $probe = $head . ($lastClose >= 0 && ($pos + $lastClose) > $nextQ ? '?]' : '?');
                    if ($this->queryKeyIsSensitive($this->normalizeQueryKey($probe))) {
                        $out .= substr($body, $pos, $eq - $pos + 1) . 'REDACTED';
                        $matched = true;
                        break;
                    }
                }
                $candidateStart = $nextQ + 1;
            }

            if ($matched) {
                break;
            }

            $nestedQ = strpos($body, '?', $eq + 1);
            $out .= substr($body, $pos, $eq - $pos + 1);
            // A literal question mark can sit before an encoded equals sign, as in
            // /b.php?password%3Dsecret. Decode the whole value in that case.
            if ($nestedQ === false || $lastEncoded > $eq) {
                $out .= $this->redactEncodedValue(substr($body, $eq + 1), $depth);
                break;
            }
            $out .= $this->redactEncodedValue(substr($body, $eq + 1, $nestedQ - $eq - 1), $depth) . '?';
            $pos = $nestedQ + 1;
        }

        return $out;
    }

    private function normalizeQueryKey(string $raw): string
    {
        $decoded = urldecode($raw);
        $nullAt = strpos($decoded, "\0");
        if ($nullAt !== false) {
            $decoded = substr($decoded, 0, $nullAt);
        }
        $decoded = ltrim($decoded, " \t\n\r\0\x0B");
        $bracketAt = strpos($decoded, '[');
        if ($bracketAt !== false && strpos($decoded, ']', $bracketAt + 1) !== false) {
            $decoded = substr($decoded, 0, $bracketAt);
        }

        return strtr($decoded, [
            '.' => '_',
            ' ' => '_',
            '[' => '_',
        ]);
    }

    private function queryKeyIsSensitive(string $normalized): bool
    {
        $key = strtolower($normalized);
        if (str_starts_with($key, 'csrf_token')) {
            return true;
        }

        return in_array($key, [
            'password',
            'passwd',
            'pwd',
            'secret',
            'token',
            'access_token',
            'refresh_token',
            'registration_access_token',
            'client_secret',
            'api_key',
            'service_auth',
            'forward',
            'forward_email_verify',
        ], true);
    }

    private const CREDENTIAL_NAME = '/(?<![A-Za-z0-9])(?:csrf|password|passwd|pwd|secret|token|service(?:[_.+\[ ]|%(?:25)*(?:20|5b))*auth|forward(?:_email_verify)?|api(?:[_.+\[ ]|%(?:25)*(?:20|5b))*key)(?![A-Za-z0-9])/i';

    private function xml(string $value): string
    {
        // XML 1.0 rejects U+FFFE and U+FFFF. Escape first so a broken
        // byte sequence cannot join into those characters.
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8');

        return Preg::replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/', '', $escaped);
    }

    private function isEnabled(): bool
    {
        return $this->host !== '';
    }
}
