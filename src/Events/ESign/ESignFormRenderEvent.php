<?php

/**
 * Fired while building the e-sign dialog so listeners can append form HTML
 * (for example an optional OpenPGP checkbox). With no listeners, the dialog
 * is unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\ESign;

use Symfony\Contracts\EventDispatcher\Event;

final class ESignFormRenderEvent extends Event
{
    public const EVENT_NAME = 'esign.form.render';

    /** @var list<string> */
    private array $htmlFragments = [];

    public function __construct(
        private readonly string $context,
        private readonly int|string $userId,
        private readonly int|string|null $formId = null,
        private readonly int|string|null $encounterId = null,
    ) {
    }

    /**
     * "form" or "encounter" (which e-sign dialog is being rendered).
     */
    public function getContext(): string
    {
        return $this->context;
    }

    public function getUserId(): int|string
    {
        return $this->userId;
    }

    public function getFormId(): int|string|null
    {
        return $this->formId;
    }

    public function getEncounterId(): int|string|null
    {
        return $this->encounterId;
    }

    public function appendHtml(string $html): void
    {
        if ($html === '') {
            return;
        }
        $this->htmlFragments[] = $html;
    }

    public function getHtml(): string
    {
        return implode("\n", $this->htmlFragments);
    }
}
