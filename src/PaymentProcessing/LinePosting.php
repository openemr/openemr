<?php

/**
 * Builds the Recorder::recordActivity() payload for a payment or adjustment
 * posted against one billing line.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PaymentProcessing;

/**
 * Values go into the payload unchanged, so the rows match what the posting
 * pages wrote before. The unions are the types those pages pass: ids from the
 * database or a cast, amounts from the form or from invoice arithmetic, and a
 * NULL code type for product lines.
 */
final class LinePosting
{
    /**
     * @return array<string, int|float|string|null>
     */
    public static function payment(
        int|string $patientId,
        int|string $encounterId,
        int|string $sessionId,
        int|float|string $amount,
        int|string $lineKey,
        int|string $payerType,
        string $memo,
        ?string $codeType,
        int|string $postUser,
        ?string $postDate = null,
        ?string $payerClaimNumber = null,
    ): array {
        $line = LineCode::fromLineKey($lineKey);
        return [
            'patientId' => $patientId,
            'encounterId' => $encounterId,
            'codeType' => $codeType,
            'code' => $line->code,
            'modifier' => $line->modifier,
            'payerType' => $payerType,
            'postDate' => $postDate,
            'postUser' => $postUser,
            'sessionId' => $sessionId,
            'memo' => $memo,
            'payAmount' => $amount,
            'adjustmentAmount' => '0.0',
            'payerClaimNumber' => $payerClaimNumber,
        ];
    }

    /**
     * @return array<string, int|float|string|null>
     */
    public static function adjustment(
        int|string $patientId,
        int|string $encounterId,
        int|string $sessionId,
        int|float|string $amount,
        int|string $lineKey,
        int|string $payerType,
        string $reason,
        ?string $codeType,
        int|string $postUser,
        ?string $payerClaimNumber = null,
    ): array {
        $line = LineCode::fromLineKey($lineKey);
        return [
            'patientId' => $patientId,
            'encounterId' => $encounterId,
            'codeType' => $codeType,
            'code' => $line->code,
            'modifier' => $line->modifier,
            'payerType' => $payerType,
            'postUser' => $postUser,
            'sessionId' => $sessionId,
            'payAmount' => '0.0',
            'adjustmentAmount' => $amount,
            'memo' => $reason,
            'payerClaimNumber' => $payerClaimNumber,
        ];
    }
}
