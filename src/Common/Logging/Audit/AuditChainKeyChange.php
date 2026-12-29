<?php

/**
 * A validated request to restart or rotate the audit chain key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

final readonly class AuditChainKeyChange
{
    public string $actor;

    public string $reason;

    public function __construct(
        public AuditChainEpochKind $kind,
        string $actor,
        string $reason,
        public string $osAccount,
    ) {
        $this->actor = self::clean($actor, 200, 'Name the person responsible in at most 200 characters.');
        $this->reason = self::clean($reason, 1000, 'Give a reason in at most 1000 characters.');
    }

    private static function clean(string $value, int $limit, string $refusal): string
    {
        $text = trim($value);
        if ($text === '' || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit || strpbrk($text, "\r\n\0") !== false) {
            throw new AuditChainRefusal($refusal);
        }

        return $text;
    }
}
