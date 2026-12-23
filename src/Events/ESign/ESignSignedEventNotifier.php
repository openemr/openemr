<?php

/**
 * Fail-open dispatcher for ESignSignedEvent.
 *
 * A throwing listener is logged and swallowed so the e-signature insert still stands.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\ESign;

use OpenEMR\Events\FailOpenEventDispatch;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class ESignSignedEventNotifier
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Narrow legacy DbRow_Signable::sign() fields and dispatch.
     */
    public function notifyAfterSign(
        mixed $signatureId,
        mixed $tableId,
        mixed $tableName,
        mixed $userId,
        bool $locked,
        mixed $amendment,
        mixed $data,
    ): ?ESignSignedEvent {
        if (!is_int($signatureId) && !is_string($signatureId)) {
            return null;
        }

        return $this->notify(
            $signatureId,
            (is_int($tableId) || is_string($tableId)) ? $tableId : 0,
            is_string($tableName) ? $tableName : '',
            $this->normalizeUserId($userId),
            $locked,
            $amendment,
            is_array($data) ? $data : [$data],
        );
    }

    /**
     * @param array<mixed> $data
     */
    public function notify(
        int|string $signatureId,
        int|string $tableId,
        string $tableName,
        int $userId,
        bool $locked,
        mixed $amendment,
        array $data,
    ): ESignSignedEvent {
        $event = new ESignSignedEvent(
            $signatureId,
            $tableId,
            $tableName,
            $userId,
            $locked,
            $amendment,
            $data,
        );

        FailOpenEventDispatch::dispatch(
            $this->dispatcher,
            $this->logger,
            $event,
            ESignSignedEvent::EVENT_NAME,
            ['signature_id' => $signatureId],
        );

        return $event;
    }

    private function normalizeUserId(mixed $userId): int
    {
        if (is_int($userId) && $userId > 0) {
            return $userId;
        }
        if (is_string($userId) && ctype_digit($userId)) {
            $normalized = (int) $userId;
            return $normalized > 0 ? $normalized : 0;
        }
        return 0;
    }
}
