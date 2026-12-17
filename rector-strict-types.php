<?php

/**
 * Rector configuration for the declare(strict_types=1) burn-down.
 *
 * Runs only SafeDeclareStrictTypesRector, which adds the declaration to files
 * where no call, return or property assignment relies on scalar coercion. It
 * stays out of rector.php so that a change elsewhere never makes rector-check
 * ask a contributor to add the declaration. Run it through the
 * strict-types-candidates and strict-types-apply composer scripts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Rector\Rules\SafeDeclareStrictTypesRector;
use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withBootstrapFiles([
        __DIR__ . '/rector-bootstrap.php',
    ])
    // The paths in rector.php, less interface/, library/ and portal/. Those
    // directories are frozen (CONTRIBUTING.md), so their files get the
    // declaration when their code moves to src/. Paths given on the command
    // line replace this list, so the skip below keeps them out as well.
    ->withSkip([
        __DIR__ . '/interface',
        __DIR__ . '/library',
        __DIR__ . '/portal',
        // Test input files (analyzer data, golden input/expected pairs) must
        // stay exactly as written; some exist to lack the declaration.
        __DIR__ . '/tests/*/data/*',
        __DIR__ . '/tests/*/fixtures/*',
        // Its header carries a third-party copyright and license notice, so
        // the License Headers check fails on any change and the project
        // cannot add its own @license tag.
        __DIR__ . '/tests/Tests/Unit/NumberToTextTest.php',
    ])
    ->withPaths([
        __DIR__ . '/Documentation',
        __DIR__ . '/_rest_routes.inc.php',
        __DIR__ . '/acl_upgrade.php',
        __DIR__ . '/admin.php',
        __DIR__ . '/apis',
        __DIR__ . '/ccr',
        __DIR__ . '/cli',
        __DIR__ . '/config',
        __DIR__ . '/contrib',
        __DIR__ . '/controller.php',
        __DIR__ . '/controllers',
        __DIR__ . '/custom',
        __DIR__ . '/gacl',
        __DIR__ . '/index.php',
        __DIR__ . '/ippf_upgrade.php',
        __DIR__ . '/oauth2',
        __DIR__ . '/setup.php',
        __DIR__ . '/sites',
        __DIR__ . '/sphere',
        __DIR__ . '/sql_patch.php',
        __DIR__ . '/sql_upgrade.php',
        __DIR__ . '/src',
        __DIR__ . '/templates',
        __DIR__ . '/tests',
        __DIR__ . '/tools/event-catalog/bin',
        __DIR__ . '/tools/event-catalog/src',
        __DIR__ . '/tools/release/bin',
        __DIR__ . '/tools/release/src',
        __DIR__ . '/version.php',
    ])
    ->withCache(
        cacheClass: FileCacheStorage::class,
        cacheDirectory: '/tmp/rector-strict-types'
    )
    ->withPHPStanConfigs([
        __DIR__ . '/.phpstan/rector-scan.neon',
    ])
    ->withParallel(
        timeoutSeconds: 1200,
        maxNumberOfProcess: 12,
        jobSize: 12
    )
    ->withPhpVersion(PhpVersion::PHP_82)
    ->withRules([
        SafeDeclareStrictTypesRector::class,
    ]);
