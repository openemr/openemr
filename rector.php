<?php

/**
 * Rector configuration.
 *
 * https://getrector.com/documentation
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Rector\Rules\CatchExceptionToThrowableRector;
use OpenEMR\Rector\Rules\ConsolidateImportsRector;
use OpenEMR\Rector\Rules\OEGlobalsBagTypedGettersRector;
use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\Ternary\UnnecessaryTernaryExpressionRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\FuncCall\CallUserFuncArrayToVariadicRector;
use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberMethodReturnVoidRector;
use Rector\Symfony\CodeQuality\Rector\MethodCall\AssertSameResponseCodeWithDebugContentsRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Class_\PropertyTypeFromStrictSetterGetterRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamFromDimFetchKeyUseRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamTypeFromPropertyTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddReturnTypeDeclarationBasedOnParentClassMethodRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNullableTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictFluentReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNativeCallRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictParamRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedPropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnUnionTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromAssignsRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromStrictConstructorRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withBootstrapFiles([
        __DIR__ . '/rector-bootstrap.php',
    ])
    // Keep this list aligned with the paths in phpstan.neon.dist.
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
        __DIR__ . '/interface',
        __DIR__ . '/ippf_upgrade.php',
        __DIR__ . '/library',
        __DIR__ . '/oauth2',
        __DIR__ . '/portal',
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
    // oe-module-claimrev-connect and oe-module-dorn are Composer dependencies
    // (claimrevolution/oe-module-claimrev-connect, claimrevolution/oe-module-dorn),
    // relocated into these paths by the oe-module-installer-plugin during
    // `composer install`. They are third-party code, not maintained in this
    // repo, so skip them the same way vendor/ is skipped.
    ->withSkip([
        __DIR__ . '/interface/modules/custom_modules/oe-module-claimrev-connect',
        __DIR__ . '/interface/modules/custom_modules/oe-module-dorn',
        // The Firehed container compiler inlines closure source code into the
        // compiled container; first-class callables have no closure body to
        // extract, so this rule breaks container compilation for definitions
        // under config/.
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
            __DIR__ . '/config',
        ],
        // Rector infers `: int` return types on the two arrow functions in
        // ObservationController::saveObservation that walk untyped `mixed`
        // sub-observation arrays: `fn($sub) => $sub['id'] ?? 0`. Adding the
        // return type would then force the body to also be int-typed, but
        // the postData / form arrays lack shape typing — so satisfying the
        // new signature would require a `(int)` cast, which
        // phpstan-strict-rules `cast.int` forbids ("Cannot cast mixed to
        // int"). Skip only these sites until ObservationService returns
        // array-shape-typed sub-observations. Other arrow functions in the
        // tree should still get inferred return types where safe.
        AddArrowFunctionReturnTypeRector::class => [
            __DIR__ . '/src/Controllers/Interface/Forms/Observation/ObservationController.php',
        ],
        // The container compiler inlines these closures, see above.
        ClosureReturnTypeRector::class => [
            __DIR__ . '/config/database.php',
        ],
        // Skipped rules of the enabled sets, to be removed one by one.
        // Return types on public and protected methods break overrides in
        // modules outside of this repository.
        AddVoidReturnTypeWhereNoReturnRector::class,
        ReturnNullableTypeRector::class,
        ReturnTypeFromStrictTypedPropertyRector::class,
        ReturnTypeFromStrictNativeCallRector::class,
        ReturnTypeFromStrictTypedCallRector::class,
        ReturnUnionTypeRector::class,
        ReturnTypeFromStrictParamRector::class,
        ReturnTypeFromStrictFluentReturnRector::class,
        ReturnNeverTypeRector::class,
        AddReturnTypeDeclarationBasedOnParentClassMethodRector::class,
        // Param types guessed from the method body, callers may pass other types.
        AddParamTypeFromPropertyTypeRector::class,
        AddParamFromDimFetchKeyUseRector::class,
        StrictArrayParamDimFetchRector::class,
        AddArrowFunctionParamArrayWhereDimFetchRector::class,
        // Property types guessed from assigns, values read from the database differ.
        TypedPropertyFromAssignsRector::class,
        PropertyTypeFromStrictSetterGetterRector::class,
        // Adds mostly @var docblocks to public properties.
        TypedPropertyFromStrictConstructorRector::class,
        // Adds a response content dump as the assert message.
        AssertSameResponseCodeWithDebugContentsRector::class,
        // Event listeners here return the event on purpose.
        EventSubscriberMethodReturnVoidRector::class,
    ])
    ->withCache(
        // ensure file system caching is used instead of in-memory
        cacheClass: FileCacheStorage::class,
        // specify a path that works locally as well as on CI job runners
        cacheDirectory: '/tmp/rector'
    )
    // Scan non-composer-autoloaded class directories so type inference is
    // identical whether rector analyzes the full withPaths tree or just the
    // filenames a pre-commit hook passes. See the comment in the neon file.
    ->withPHPStanConfigs([
        __DIR__ . '/.phpstan/rector-scan.neon',
    ])
    ->withConfiguredRule(ClassPropertyAssignToConstructorPromotionRector::class, [
        'allow_model_based_classes' => true,
        'inline_public' => false,
        'rename_property' => true,
    ])
    // https://getrector.com/documentation/troubleshooting-parallel
    ->withParallel(
        timeoutSeconds: 1200,
        maxNumberOfProcess: 12,
        jobSize: 12
    )
    // FIXME rector should pick the php version from composer.json
    // but that doesn't seem to be working, so hard-coding for now.
    ->withPhpVersion(PhpVersion::PHP_82)
    ->withRules([
        CallUserFuncArrayToVariadicRector::class,
        CatchExceptionToThrowableRector::class,
        ConsolidateImportsRector::class,
        OEGlobalsBagTypedGettersRector::class,
        UnnecessaryTernaryExpressionRector::class,
    ])
    ->withPhpSets()
    ->withPreparedSets(
        typeDeclarations: true,
        privatization: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withDeadCodeLevel(20)
    ->withCodeQualityLevel(14)
    // vendor/rector/rector/src/Config/Level/TypeDeclarationDocblocksLevel.php shows the docblock levels
    ->withTypeCoverageDocblockLevel(0);
