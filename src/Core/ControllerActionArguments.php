<?php

/**
 * Resolves query-string parameters into named arguments for legacy controller actions.
 *
 * Controller::dispatch() used to pass every parameter positionally, so the
 * meaning of a value depended on its position in the query string. This class
 * maps parameters by the action method's parameter names instead, accepts the
 * legacy names still used by existing URLs, and ignores extra parameters.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core;

use ReflectionMethod;
use ReflectionParameter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ControllerActionArguments
{
    /**
     * Legacy query-string parameter names, keyed by "ControllerClass::method",
     * then by the action method parameter they supply. ControllerClass is the
     * short class name: the controllers live outside the autoloaded code, so
     * composer-require-checker can't resolve their namespaced names.
     *
     * Exact method parameter names always take precedence over aliases. Each
     * alias below comes from URLs or redirects in the tree that predate named
     * dispatch.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const LEGACY_PARAMETER_ALIASES = [
        'DocumentController::upload_action' => [
            'category_id' => ['parent_id'],
        ],
        'DocumentController::view_action' => [
            'doc_id' => ['document_id'],
        ],
        'DocumentController::retrieve_action' => [
            'document_id' => ['doc_id'],
        ],
        'DocumentCategoryController::add_node_action' => [
            'parent_is' => ['parent_id'],
        ],
        'DocumentCategoryController::edit_node_action' => [
            'parent_is' => ['parent_id'],
        ],
        'DocumentCategoryController::delete_node_action_process' => [
            'id' => ['parent_id'],
        ],
        'PracticeSettingsController::pharmacy_action' => [
            'arg' => ['sub_action'],
        ],
        'PracticeSettingsController::insurance_company_action' => [
            'arg' => ['sub_action'],
        ],
        'PracticeSettingsController::insurance_numbers_action' => [
            'arg' => ['sub_action'],
        ],
        'PracticeSettingsController::document_action' => [
            'arg' => ['sub_action'],
        ],
        'PracticeSettingsController::document_category_action' => [
            'arg' => ['sub_action'],
        ],
        'PracticeSettingsController::x12_partner_action' => [
            'arg' => ['sub_action'],
        ],
        'PracticeSettingsController::hl7_action' => [
            'arg' => ['sub_action'],
        ],
        'PrescriptionController::edit_action' => [
            'patient_id' => ['pid'],
        ],
        'PrescriptionController::list_action' => [
            'id' => ['pid'],
        ],
        'PrescriptionController::block_action' => [
            'id' => ['pid'],
        ],
        'X12PartnerController::edit_action' => [
            'id' => ['x12_partner_id'],
        ],
    ];

    /**
     * Match parameters to the method's declared parameters by name, then by
     * a legacy alias. Empty strings become null, matching the old
     * Controller::act() behavior. A missing required parameter is an error,
     * never guessed from another value: that could swap a patient ID with a
     * document ID. Remaining string-keyed parameters go to a variadic parameter
     * (PracticeSettingsController forwards them to a child controller), and are
     * ignored when the method has no variadic parameter.
     *
     * @param object $controller Controller instance that owns the method
     * @param string $method Action method name
     * @param array<string|int, mixed> $params Parameters after controller/action/process were removed
     * @return array<string|int, mixed> Arguments to unpack into the method call
     * @throws BadRequestHttpException when a required parameter is missing
     */
    public static function resolve(object $controller, string $method, array $params): array
    {
        $reflection = new ReflectionMethod($controller, $method);
        $parameters = $reflection->getParameters();

        // A positional array, such as a numeric array from internal code,
        // keeps its original positional meaning.
        if (self::hasOnlyIntegerKeys($params)) {
            self::rejectIfRequired(array_slice($parameters, count($params)));
            return array_map(self::normalize(...), array_values($params));
        }

        $aliases = self::LEGACY_PARAMETER_ALIASES[
            $reflection->getDeclaringClass()->getShortName() . '::' . $reflection->getName()
        ] ?? [];

        $arguments = [];
        $consumed = [];
        $unmatched = [];

        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }
            $name = $parameter->getName();
            $source = self::findSource($name, $aliases[$name] ?? [], $params, $consumed);
            if ($source === null) {
                $unmatched[] = $parameter;
                continue;
            }
            $arguments[$name] = self::normalize($params[$source]);
            $consumed[$source] = true;
        }

        self::rejectIfRequired($unmatched);

        $lastParameter = $parameters[count($parameters) - 1] ?? null;
        if ($lastParameter !== null && $lastParameter->isVariadic()) {
            foreach ($params as $key => $value) {
                if (isset($consumed[$key]) || is_int($key)) {
                    continue;
                }
                $arguments[$key] = self::normalize($value);
            }
        }

        return $arguments;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    private static function hasOnlyIntegerKeys(array $params): bool
    {
        foreach (array_keys($params) as $key) {
            if (!is_int($key)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<ReflectionParameter> $unmatched Declared parameters the request did not supply
     */
    private static function rejectIfRequired(array $unmatched): void
    {
        foreach ($unmatched as $parameter) {
            if (!$parameter->isOptional()) {
                throw new BadRequestHttpException("Missing required parameter '{$parameter->getName()}'");
            }
        }
    }

    /**
     * @param list<string> $aliases
     * @param array<string|int, mixed> $params
     * @param array<string|int, true> $consumed
     * @return string|null The parameter key supplying the value, or null when absent
     */
    private static function findSource(string $parameterName, array $aliases, array $params, array $consumed): ?string
    {
        if (array_key_exists($parameterName, $params) && !isset($consumed[$parameterName])) {
            return $parameterName;
        }
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $params) && !isset($consumed[$alias])) {
                return $alias;
            }
        }
        return null;
    }

    private static function normalize(mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }
}
