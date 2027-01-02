<?php

/**
 * Class aliases for legacy procedural symbols.
 *
 * Some legacy classes have been lifted into PSR-4 namespaces under `src/`
 * but keep their old global name available for procedural callers via
 * `class_alias()` in their original `library/` files. PHPStan does not
 * follow runtime `class_alias()` calls, so the same aliases are mirrored
 * here at bootstrap so the legacy names resolve during static analysis.
 *
 * Each alias must be paired with a runtime `class_alias()` in the legacy
 * file at the original path. Removing the legacy file (or changing its
 * alias target) requires updating this file in lockstep.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

class_alias(\OpenEMR\Billing\EdiHistory\X12File::class, 'edih_x12_file');

// PHPStan asks the autoloaders whether constant strings name a class. A
// string such as 'Person' or the MFA method 'TOTP' then reaches
// LegacyClassNames, which matches old class names case-insensitively and
// emits a deprecation that PHPStan reports as an error. Static analysis has
// no use for the deprecated names, so drop that loader. Code that still uses
// an old name then fails analysis instead of loading it quietly.
$isLegacyClassNamesLoader = static fn (mixed $loader): bool => $loader instanceof \Closure
    && (new \ReflectionFunction($loader))->getClosureScopeClass()?->getName() === \OpenEMR\BC\LegacyClassNames::class;
foreach (spl_autoload_functions() as $loader) {
    if ($isLegacyClassNamesLoader($loader)) {
        spl_autoload_unregister($loader);
    }
}
// PHPStan keeps its own copy of the project's extra autoloaders and calls
// them directly when it looks for a class.
if (isset($GLOBALS['__phpstanAutoloadFunctions']) && is_array($GLOBALS['__phpstanAutoloadFunctions'])) {
    $GLOBALS['__phpstanAutoloadFunctions'] = array_values(array_filter(
        $GLOBALS['__phpstanAutoloadFunctions'],
        static fn (mixed $loader): bool => !$isLegacyClassNamesLoader($loader),
    ));
}
