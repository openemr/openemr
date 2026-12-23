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

final class ControllerActionArguments
{
    /**
     * Legacy query-string parameter names, keyed by "ControllerClass::method",
     * then by the action method parameter they supply.
     *
     * Exact method parameter names always take precedence over aliases. Each
     * alias below comes from URLs or redirects in the tree that predate named
     * dispatch.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const LEGACY_PARAMETER_ALIASES = [
        'C_Document::upload_action' => [
            'category_id' => ['parent_id'],
        ],
        'C_Document::view_action' => [
            'doc_id' => ['document_id'],
        ],
        'C_Document::retrieve_action' => [
            'document_id' => ['doc_id'],
        ],
        'C_DocumentCategory::add_node_action' => [
            'parent_is' => ['parent_id'],
        ],
        'C_DocumentCategory::edit_node_action' => [
            'parent_is' => ['parent_id'],
        ],
        'C_DocumentCategory::delete_node_action_process' => [
            'id' => ['parent_id'],
        ],
        'C_PracticeSettings::pharmacy_action' => [
            'arg' => ['sub_action'],
        ],
        'C_PracticeSettings::insurance_company_action' => [
            'arg' => ['sub_action'],
        ],
        'C_PracticeSettings::insurance_numbers_action' => [
            'arg' => ['sub_action'],
        ],
        'C_PracticeSettings::document_action' => [
            'arg' => ['sub_action'],
        ],
        'C_PracticeSettings::document_category_action' => [
            'arg' => ['sub_action'],
        ],
        'C_PracticeSettings::x12_partner_action' => [
            'arg' => ['sub_action'],
        ],
        'C_PracticeSettings::hl7_action' => [
            'arg' => ['sub_action'],
        ],
        'C_Prescription::edit_action' => [
            'patient_id' => ['pid'],
        ],
        'C_Prescription::list_action' => [
            'id' => ['pid'],
        ],
        'C_Prescription::block_action' => [
            'id' => ['pid'],
        ],
        'C_X12Partner::edit_action' => [
            'id' => ['x12_partner_id'],
        ],
    ];

    /**
     * Build the argument array for an action method.
     *
     * Parameters are matched to the method's declared parameters by name,
     * then by a legacy alias. Empty strings become null, matching the old
     * Controller::act() behavior. Unmatched required parameters are filled
     * from any remaining values in query-string order, preserving the old
     * positional contract for callers that use unrecognized parameter names.
     * Remaining string-keyed parameters go to a variadic parameter
     * (C_PracticeSettings forwards them to a child controller), and are
     * ignored when the method has no variadic parameter.
     *
     * @param object $controller Controller instance that owns the method
     * @param string $method Action method name
     * @param array<string|int, mixed> $params Parameters after controller/action/process were removed
     * @return array<string|int, mixed> Arguments to unpack into the method call
     */
    public static function resolve(object $controller, string $method, array $params): array
    {
        // A positional array, such as a numeric array from internal code,
        // keeps its original positional meaning.
        if (self::hasOnlyIntegerKeys($params)) {
            return array_map(self::normalize(...), array_values($params));
        }

        $reflection = new ReflectionMethod($controller, $method);
        $parameters = $reflection->getParameters();
        $aliases = self::LEGACY_PARAMETER_ALIASES[
            $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName()
        ] ?? [];

        $values = [];
        $consumed = [];

        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }
            $name = $parameter->getName();
            $source = self::findSource($name, $aliases[$name] ?? [], $params, $consumed);
            if ($source !== null) {
                $values[$name] = self::normalize($params[$source]);
                $consumed[$source] = true;
            }
        }

        // Preserve the old positional contract for legacy callers whose
        // parameter names are not recognized: fill unmatched required
        // parameters from the remaining values in query-string order.
        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            if ($parameter->isVariadic() || $parameter->isOptional() || array_key_exists($name, $values)) {
                continue;
            }
            $source = self::findNextUnconsumedSource($params, $consumed);
            if ($source === null) {
                break;
            }
            $values[$name] = self::normalize($params[$source]);
            $consumed[$source] = true;
        }

        $arguments = [];
        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            if ($parameter->isVariadic()) {
                break;
            }
            if (array_key_exists($name, $values)) {
                $arguments[$name] = $values[$name];
            }
        }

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
     * @param array<string|int, mixed> $params
     * @param array<string|int, true> $consumed
     * @return string|int|null
     */
    private static function findNextUnconsumedSource(array $params, array $consumed): string|int|null
    {
        foreach (array_keys($params) as $key) {
            if (!isset($consumed[$key])) {
                return $key;
            }
        }
        return null;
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
