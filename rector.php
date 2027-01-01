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
use OpenEMR\Rector\Rules\FilterInputToRequestRector;
use OpenEMR\Rector\Rules\IfElseIfChainToMatchRector;
use OpenEMR\Rector\Rules\JsonThrowOnErrorToJsonWrapperRector;
use OpenEMR\Rector\Rules\OEGlobalsBagTypedGettersRector;
use OpenEMR\Rector\Rules\RemoveUselessDocblockSummaryRector;
use OpenEMR\Rector\Rules\SafeIdenticalOverEqualRector;
use OpenEMR\Rector\Rules\StrictBase64DecodeToConstantTimeRector;
use OpenEMR\Rector\Rules\SuperglobalToRequestRector;
use OpenEMR\Rector\Rules\UrlencodeConcatToQueryStringRector;
use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\Attribute\SortAttributeNamedArgsRector;
use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\ClassMethod\ExplicitReturnNullRector;
use Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\Equal\UseIdenticalOverEqualWithSameTypeRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodeQuality\Rector\If_\SimplifyIfNullableReturnRector;
use Rector\CodeQuality\Rector\Include_\AbsolutizeRequireAndIncludePathRector;
use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\CodeQuality\Rector\Ternary\NumberCompareToMaxFuncCallRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveArgumentFromDefaultParentCallRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveMixedDocblockOverruledByNativeTypeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveNullTagValueNodeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Closure\RemoveUnusedClosureVariableUseRector;
use Rector\DeadCode\Rector\Expression\RemoveDeadStmtRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;
use Rector\DeadCode\Rector\Stmt\RemoveUnreachableStatementRector;
use Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector;
use Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector;
use Rector\EarlyReturn\Rector\Return_\PreparedValueToEarlyReturnRector;
use Rector\Instanceof_\Rector\Ternary\FlipNegatedTernaryInstanceofRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\Privatization\Rector\MethodCall\PrivatizeLocalGetterToPropertyRector;
use Rector\Symfony\CodeQuality\Rector\BinaryOp\ResponseStatusCodeRector;
use Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberMethodReturnVoidRector;
use Rector\Symfony\CodeQuality\Rector\MethodCall\AssertSameResponseCodeWithDebugContentsRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Class_\TypedPropertyFromDocblockSetUpDefinedRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddMethodCallBasedStrictParamTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamTypeBasedOnPHPUnitDataProviderRector;
use Rector\TypeDeclaration\Rector\ClassMethod\KnownMagicClassMethodTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedPropertyRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddReturnTypeDeclarationFromYieldsRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromStrictSetUpRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withBootstrapFiles([
        __DIR__ . '/rector-bootstrap.php',
    ])
    // Keep this list aligned with the paths in phpstan.neon.dist.
    ->withPaths([
        __DIR__ . '/Documentation',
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
        // Deprecated third-party classes, to be deleted:
        // https://github.com/openemr/openemr/issues/16801
        __DIR__ . '/library/classes/smtp',
        // PHPStan rule tests analyze these files and assert the exact lines they
        // report, so a rewrite here removes the cases the tests check.
        __DIR__ . '/tests/Tests/Isolated/PHPStan/data',
        __DIR__ . '/tests/Tests/Isolated/PHPStan/Sql/data',
        // UseIdenticalOverEqualWithSameTypeRector turns == between two strings
        // into ===, but PHP compares two numeric strings as numbers
        // ("0.00" == "0"), so that can change behavior.
        // SafeIdenticalOverEqualRector runs instead until Rector handles this:
        // https://github.com/openemr/openemr/issues/16668
        UseIdenticalOverEqualWithSameTypeRector::class,
        // Typed class constants touch about 1,068 files, so they land in batches:
        // https://github.com/openemr/openemr/issues/16767
        AddTypeToConstRector::class,
        // The DeadCode level is raised ahead of these rules, which would change code.
        // Each one comes back in its own pull request, which removes its line here
        // and applies its changes. Each count is the files it changes on master.
        RemoveUselessReturnTagRector::class, // 945 files
        RemoveMixedDocblockOverruledByNativeTypeRector::class, // 236 files
        RemoveUnusedVariableAssignRector::class, // 144 files
        RemoveUnusedPrivateMethodParameterRector::class, // 29 files
        RemoveUnusedPrivateMethodRector::class, // 19 files
        RemoveUnreachableStatementRector::class, // 19 files
        RemoveDeadStmtRector::class, // 11 files
        RemoveUnusedPublicMethodParameterRector::class, // 9 files
        // RemoveNonExistingVarAnnotationRector removes inline @var casts above
        // return statements, which PHPStan reads, so it adds return.type errors.
        RemoveNonExistingVarAnnotationRector::class, // 8 files
        // RemoveNullTagValueNodeRector removes @param null and @var null tags,
        // which leaves those parameters and properties with no type at all.
        RemoveNullTagValueNodeRector::class, // 4 files
        // RemoveEmptyClassMethodRector deletes empty methods that are called
        // dynamically, such as a stream wrapper's stream_close() and ActionRouter
        // actions, so each of its changes needs a hand check.
        RemoveEmptyClassMethodRector::class, // 4 files
        // RemoveUnusedPromotedPropertyRector also removes the constructor
        // parameter, which changes the constructor's signature.
        RemoveUnusedPromotedPropertyRector::class, // 2 files
        // RemoveArgumentFromDefaultParentCallRector drops arguments that tests
        // pass on purpose to pin a behavior, such as the SSRF validator's schemes.
        RemoveArgumentFromDefaultParentCallRector::class, // 2 files
        // RemoveUnusedClosureVariableUseRector stays off: it removes a `use`
        // variable that the closure reads only through get_defined_vars().
        RemoveUnusedClosureVariableUseRector::class,
        // The CodeQuality level is raised ahead of these rules, which would change
        // code. Each one comes back in its own pull request, which removes its line
        // here and applies its changes. Each count is the files it changes on master.
        IssetOnPropertyObjectToPropertyExistsRector::class, // 656 files
        AbsolutizeRequireAndIncludePathRector::class, // 499 files
        // SafeDeclareStrictTypesRector adds declare(strict_types=1), which changes
        // how every call in the file coerces scalars.
        SafeDeclareStrictTypesRector::class, // 383 files
        ExplicitNullableObjectInstanceRector::class, // 339 files
        SimplifyEmptyCheckOnEmptyArrayRector::class, // 161 files
        SortCallLikeNamedArgsRector::class, // 71 files
        SortAttributeNamedArgsRector::class, // 61 files
        FlipNegatedTernaryInstanceofRector::class, // 35 files
        ExplicitReturnNullRector::class, // 31 files
        ChangeIfElseValueAssignToEarlyReturnRector::class, // 26 files
        ThrowWithPreviousExceptionRector::class, // 10 files
        PreparedValueToEarlyReturnRector::class, // 8 files
        NumberCompareToMaxFuncCallRector::class, // 4 files
        DirnameDirConcatStringToDirectStringPathRector::class, // 3 files
        // SimplifyIfNullableReturnRector stays off: it drops an assignment to a
        // by-reference parameter.
        SimplifyIfNullableReturnRector::class,
        // The Firehed container compiler inlines closure source code into the
        // compiled container; first-class callables have no closure body to
        // extract, so this rule breaks container compilation for definitions
        // under config/.
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
            __DIR__ . '/config',
        ],
        // getTestInputs() in these tests branches on the TEST_SUITE constant, which
        // a developer edits in G10ApiTestTrait to run a different test suite. Both
        // sides of the comparison are constants, so these rules would delete the
        // branch for the other suites.
        RemoveAlwaysElseRector::class => [
            __DIR__ . '/tests/Tests/Certification/HIT1/G10_Certification/SinglePatient311APITest.php',
            __DIR__ . '/tests/Tests/Certification/HIT1/G10_Certification/SinglePatient700APITest.php',
        ],
        RemoveAlwaysTrueIfConditionRector::class => [
            __DIR__ . '/tests/Tests/Certification/HIT1/G10_Certification/SinglePatient311APITest.php',
            __DIR__ . '/tests/Tests/Certification/HIT1/G10_Certification/SinglePatient700APITest.php',
        ],
        // The wrapper itself must keep calling the built-in functions.
        JsonThrowOnErrorToJsonWrapperRector::class => [
            __DIR__ . '/src/Common/Utils/Json.php',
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
        // Leave generated and bundled third-party docblocks as their
        // generators and authors wrote them.
        RemoveUselessDocblockSummaryRector::class => [
            __DIR__ . '/library/classes/TreeMenu.php',
            __DIR__ . '/src/FHIR/R4',
        ],
        // These files have no @license tag yet.
        AddMethodCallBasedStrictParamTypeRector::class => [
            __DIR__ . '/interface/modules/custom_modules/oe-module-comlink-telehealth/src/Services/ParticipantListService.php',
            __DIR__ . '/interface/modules/custom_modules/oe-module-weno/src/Services/WenoValidate.php',
            __DIR__ . '/library/classes/rulesets/Amc/library/AbstractAmcReport.php',
            __DIR__ . '/src/ClinicalDecisionRules/Interface/Controller/ControllerLog.php',
            __DIR__ . '/src/RestControllers/FHIR/Operations/FhirOperationDefinitionRestController.php',
            __DIR__ . '/src/Services/DecisionSupportInterventionService.php',
        ],
        TypedPropertyFromStrictSetUpRector::class => [
            __DIR__ . '/tests/Tests/Unit/Services/FHIR/Subscriber/UuidMappingEventsSubscriberTest.php',
            __DIR__ . '/tests/Tests/Services/Billing/MiscBillingOptionsTest.php',
            __DIR__ . '/tests/Tests/Unit/ClinicalDecisionRules/ControllerEditTest.php',
            __DIR__ . '/tests/Tests/Validators/PatientValidatorTest.php',
            // The generated FHIR getters declare non-null returns that can be null at runtime. Typing
            // the service properties makes PHPStan report the null guards in this test as always true.
            __DIR__ . '/tests/Tests/Services/FHIR/FhirMedicationDispenseUSCore8ComplianceTest.php',
        ],
        TypedPropertyFromDocblockSetUpDefinedRector::class => [
            __DIR__ . '/tests/Tests/Services/Billing/MiscBillingOptionsTest.php',
            __DIR__ . '/tests/Tests/Unit/ClinicalDecisionRules/ControllerEditTest.php',
            __DIR__ . '/tests/Tests/Validators/PatientValidatorTest.php',
        ],
        // Base64::decode() throws on whitespace that strict base64_decode()
        // skips. Key files can be provisioned by hand with a trailing newline,
        // and the fax content is a request parameter, so these need a
        // decision about whitespace, not a mechanical rewrite.
        StrictBase64DecodeToConstantTimeRector::class => [
            __DIR__ . '/interface/modules/custom_modules/oe-module-faxsms/src/Controller/FaxDocumentDisposalTrait.php',
            __DIR__ . '/src/Encryption/Storage/PlaintextKeyOnDisk.php',
        ],
        // The container compiler inlines these closures, see above.
        ClosureReturnTypeRector::class => [
            __DIR__ . '/config/database.php',
            __DIR__ . '/library/registry.inc.php',
            __DIR__ . '/tests/Tests/Isolated/Billing/BillingLoggerTest.php',
            __DIR__ . '/tests/Tests/Isolated/Common/Database/ConnectionManagerTest.php',
        ],
        // Event listeners here return the event on purpose.
        EventSubscriberMethodReturnVoidRector::class,
        // Adds a response content dump as the assert message.
        AssertSameResponseCodeWithDebugContentsRector::class,
        // These files have no @license tag yet.
        PrivatizeLocalGetterToPropertyRector::class => [
            __DIR__ . '/interface/modules/zend_modules/module/Patientvalidation/src/Patientvalidation/Controller/PatientvalidationController.php',
        ],
        ResponseStatusCodeRector::class => [
            __DIR__ . '/interface/super/rules/index.php',
            __DIR__ . '/src/ClinicalDecisionRules/Interface/Controller/ControllerLog.php',
            __DIR__ . '/tests/Tests/Isolated/Api/ApiApplicationTest.php',
            __DIR__ . '/tests/Tests/Isolated/RestControllers/Authorization/OAuth2PublicJsonWebKeyControllerTest.php',
            __DIR__ . '/tests/Tests/Unit/ClinicalDecisionRules/ActionRouterTest.php',
        ],
        // Rector 2.9.3+ applies these to far more methods than 2.9.2 did: about
        // 1,100 public methods across 300 files would gain a return type. A
        // subclass outside the repo, such as a module, that overrides one
        // without the same return type then fails to load, so that change is
        // a breaking change and gets its own PR, which removes these skips.
        AddVoidReturnTypeWhereNoReturnRector::class,
        ReturnTypeFromStrictTypedPropertyRector::class,
        // These files search values whose types are not known at the call,
        // so a strict search could miss matches the loose one finds. Remove
        // the skip once the inputs are typed at their source:
        // https://github.com/openemr/openemr/issues/16947
        StrictArraySearchRector::class => [
            __DIR__ . '/src/Billing/EdiHistory/X12File.php',
            __DIR__ . '/src/Gacl/GaclApi.php',
            __DIR__ . '/src/Services/PatientIssuesService.php',
        ],
        // Builds its landing page URL before the Composer autoloader is
        // loaded, so QueryString would be an undefined class there.
        UrlencodeConcatToQueryStringRector::class => [
            __DIR__ . '/interface/modules/custom_modules/oe-module-comlink-telehealth/public/index-portal.php',
        ],
        // These areas still read $_GET, $_POST and $_COOKIE. They convert one area
        // at a time, and each conversion removes its line here. Before removing
        // one, check its keys for the hazards that the rule cannot see:
        // https://github.com/openemr/openemr/issues/11254
        SuperglobalToRequestRector::class => [
            __DIR__ . '/controller.php',
            __DIR__ . '/gacl',
            __DIR__ . '/interface/batchcom',
            __DIR__ . '/interface/billing',
            __DIR__ . '/interface/drugs',
            // These pages read fields posted as arrays, such as code[].
            __DIR__ . '/interface/forms/clinical_notes/save.php',
            __DIR__ . '/interface/forms/eye_mag',
            __DIR__ . '/interface/forms/functional_cognitive_status/save.php',
            __DIR__ . '/interface/forms/physical_exam/edit_diagnoses.php',
            __DIR__ . '/interface/forms/track_anything/new.php',
            __DIR__ . '/interface/forms_admin',
            // Command-line scripts write $_GET['site'] for this file to read.
            __DIR__ . '/interface/globals.php',
            __DIR__ . '/interface/language',
            __DIR__ . '/interface/logview',
            __DIR__ . '/interface/main',
            __DIR__ . '/interface/modules',
            __DIR__ . '/interface/new',
            __DIR__ . '/interface/orders',
            __DIR__ . '/interface/patient_file',
            __DIR__ . '/interface/patient_tracker',
            __DIR__ . '/interface/reports',
            __DIR__ . '/interface/super',
            __DIR__ . '/interface/usergroup',
            __DIR__ . '/ippf_upgrade.php',
            __DIR__ . '/library',
            __DIR__ . '/portal',
            __DIR__ . '/setup.php',
            __DIR__ . '/sphere',
        ],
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
    ->withPhpVersion(PhpVersion::PHP_83)
    ->withRules([
        AddArrowFunctionParamArrayWhereDimFetchRector::class,
        AddClosureNeverReturnTypeRector::class,
        AddClosureParamTypeForArrayReduceRector::class,
        AddMethodCallBasedStrictParamTypeRector::class,
        AddParamTypeBasedOnPHPUnitDataProviderRector::class,
        AddReturnTypeDeclarationFromYieldsRector::class,
        CatchExceptionToThrowableRector::class,
        ClosureReturnTypeRector::class,
        ConsolidateImportsRector::class,
        FilterInputToRequestRector::class,
        IfElseIfChainToMatchRector::class,
        JsonThrowOnErrorToJsonWrapperRector::class,
        KnownMagicClassMethodTypeRector::class,
        NarrowObjectReturnTypeRector::class,
        OEGlobalsBagTypedGettersRector::class,
        RemoveUselessDocblockSummaryRector::class,
        SafeIdenticalOverEqualRector::class,
        StrictBase64DecodeToConstantTimeRector::class,
        SuperglobalToRequestRector::class,
        TypedPropertyFromDocblockSetUpDefinedRector::class,
        TypedPropertyFromStrictSetUpRector::class,
        UrlencodeConcatToQueryStringRector::class,
    ])
    ->withPhpSets()
    ->withPreparedSets(
        privatization: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withDeadCodeLevel(69)
    ->withCodeQualityLevel(65)
    ->withCodingStyleLevel(17)
    // vendor/rector/rector/src/Config/Level/TypeDeclarationLevel.php shows the coverage levels
    ->withTypeCoverageLevel(23)
    // vendor/rector/rector/src/Config/Level/TypeDeclarationDocblocksLevel.php shows the docblock levels
    ->withTypeCoverageDocblockLevel(0);
