<?php

/**
 * Fail-open dispatcher for ESignFormRenderEvent.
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

final readonly class ESignFormRenderEventNotifier
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Narrow legacy esign form view fields and return listener HTML.
     */
    public function htmlForFormView(string $context, object $form): string
    {
        $userId = $form->userId ?? 0;
        $uid = (is_int($userId) || is_string($userId)) ? $userId : 0;

        $rawFormId = $form->formId ?? null;
        $formId = (is_int($rawFormId) || is_string($rawFormId)) ? $rawFormId : null;

        $rawEncounterId = $form->encounterId ?? null;
        $encounterId = (is_int($rawEncounterId) || is_string($rawEncounterId)) ? $rawEncounterId : null;

        return $this->notify(
            $context,
            $uid,
            $context === 'form' ? $formId : null,
            $encounterId,
        )->getHtml();
    }

    public function notify(
        string $context,
        int|string $userId,
        int|string|null $formId = null,
        int|string|null $encounterId = null,
    ): ESignFormRenderEvent {
        $event = new ESignFormRenderEvent($context, $userId, $formId, $encounterId);
        FailOpenEventDispatch::dispatch(
            $this->dispatcher,
            $this->logger,
            $event,
            ESignFormRenderEvent::EVENT_NAME,
            ['context' => $context],
        );
        return $event;
    }
}
