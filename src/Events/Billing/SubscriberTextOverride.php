<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

/** Replace a subscriber field only while its source still matches. */
final readonly class SubscriberTextOverride
{
    private function __construct(public string $expected, public string $replacement)
    {
    }

    public static function replace(string $expected, string $with): self
    {
        return new self($expected, $with);
    }
}
