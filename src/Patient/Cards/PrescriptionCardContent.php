<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use Closure;
use Symfony\Component\String\LazyString;
use Twig\TemplateWrapper;

final class PrescriptionCardContent
{
    /** @param Closure(): string $loadFragment */
    public static function render(TemplateWrapper $template, array $variables, Closure $loadFragment): string
    {
        $variables['content'] = $template->hasBlock('lazy_prescription_fragment', $variables)
            ? LazyString::fromCallable($loadFragment)
            : $loadFragment();

        return $template->render($variables);
    }
}
