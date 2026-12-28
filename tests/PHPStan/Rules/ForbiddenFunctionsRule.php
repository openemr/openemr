<?php

/**
 * Custom PHPStan Rule to Forbid Legacy Functions in Modern Code
 *
 * This rule prevents use of:
 * - Legacy sql.inc.php functions (use QueryUtils or DatabaseQueryTrait instead)
 * - Legacy call_user_func and call_user_func_array (use modern PHP syntax instead)
 * - error_log() (use ServiceContainer::getLogger() instead)
 * - mail() (use MyMailer instead, so sends respect the configured EMAIL_METHOD/SMTP settings)
 * - preg_* functions that signal errors with false or null (use Composer\Pcre\Preg instead)
 * - filter_input(), filter_input_array() and filter_has_var() (read the Symfony Request bags instead)
 * - base64_decode() (use ParagonIE\ConstantTime\Base64::decode() instead)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025-2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\PHPStan\Rules;

use OpenEMR\Common\Utils\LenientBase64;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<FuncCall>
 */
class ForbiddenFunctionsRule implements Rule
{
    /**
     * Map of forbidden functions to their error messages
     */
    private const FORBIDDEN_FUNCTIONS = [
        'generate_id' => 'Use QueryUtils::generateId() instead.',
        'edi_generate_id' => 'Use QueryUtils::ediGenerateId() instead.',
        'sqlQuery' => 'Use QueryUtils::querySingleRow() or QueryUtils::fetchRecords() instead of sqlQuery().',
        'sqlStatement' => 'Use QueryUtils::sqlStatementThrowException() or QueryUtils::fetchRecords() instead of sqlStatement().',
        'sqlInsert' => 'Use QueryUtils::sqlInsert() instead of sqlInsert().',
        'sqlFetchArray' => 'Use QueryUtils::fetchRecords() or QueryUtils::fetchArrayFromResultSet() instead of sqlFetchArray().',
        'sqlBeginTrans' => 'Use QueryUtils::inTransaction() instead of sqlBeginTrans().',
        'sqlCommitTrans' => 'Use QueryUtils::inTransaction() instead of sqlCommitTrans().',
        'sqlRollbackTrans' => 'Use QueryUtils::inTransaction() instead of sqlRollbackTrans().',
        'sqlStatementNoLog' => 'Use QueryUtils::fetchRecordsNoLog() instead of sqlStatementNoLog().',
        'sqlStatementThrowException' => 'Use QueryUtils::sqlStatementThrowException() instead of global sqlStatementThrowException().',
        'sqlQueryNoLog' => 'Use QueryUtils::querySingleRow() instead of sqlQueryNoLog().',
        'call_user_func' => 'Use uniform variable syntax $callable(...$args) or the argument unpacking operator instead of call_user_func().',
        'call_user_func_array' => 'Use uniform variable syntax $callable(...$args) or the argument unpacking operator instead of call_user_func_array().',
        'error_log' => 'Use a PSR-3 logger such as ' . \OpenEMR\BC\ServiceContainer::class . '::getLogger() instead of error_log().',
        'mail' => 'Use MyMailer instead of mail(), so sends respect the configured EMAIL_METHOD/SMTP settings.',
        'preg_match' => 'Use ' . \Composer\Pcre\Preg::class . '::match() instead of preg_match(), which signals errors by returning false or null.',
        'preg_match_all' => 'Use ' . \Composer\Pcre\Preg::class . '::matchAll() instead of preg_match_all(), which signals errors by returning false or null.',
        'preg_replace' => 'Use ' . \Composer\Pcre\Preg::class . '::replace() instead of preg_replace(), which signals errors by returning false or null.',
        'preg_replace_callback' => 'Use ' . \Composer\Pcre\Preg::class . '::replaceCallback() instead of preg_replace_callback(), which signals errors by returning false or null.',
        'preg_replace_callback_array' => 'Use ' . \Composer\Pcre\Preg::class . '::replaceCallbackArray() instead of preg_replace_callback_array(), which signals errors by returning false or null.',
        'preg_split' => 'Use ' . \Composer\Pcre\Preg::class . '::split() instead of preg_split(), which signals errors by returning false or null.',
        'preg_grep' => 'Use ' . \Composer\Pcre\Preg::class . '::grep() instead of preg_grep(), which signals errors by returning false or null.',
        'filter_input' => 'Read the Symfony Request input bags instead of filter_input(), which signals errors by returning false or null.',
        'filter_input_array' => 'Read the Symfony Request input bags instead of filter_input_array(), which signals errors by returning false or null.',
        'filter_has_var' => 'Call has() on the Symfony Request input bag instead of filter_has_var(), which reads the raw input.',
        'base64_decode' => 'Use ' . \ParagonIE\ConstantTime\Base64::class . '::decode() instead of base64_decode(), which returns false on bad input in strict mode and silently drops invalid characters otherwise.',
    ];

    /**
     * @return key-of<self::FORBIDDEN_FUNCTIONS>|null
     */
    private static function forbiddenName(string $calledName): ?string
    {
        foreach (array_keys(self::FORBIDDEN_FUNCTIONS) as $name) {
            if (strcasecmp($name, $calledName) === 0) {
                return $name;
            }
        }
        return null;
    }

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    /**
     * @param FuncCall $node
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!($node->name instanceof Name)) {
            return [];
        }

        // PHP function names are case-insensitive, so `SqlQuery()` is `sqlQuery()`.
        $functionName = self::forbiddenName($node->name->toString());
        if ($functionName === null) {
            return [];
        }

        $message = self::FORBIDDEN_FUNCTIONS[$functionName];

        // Determine error identifier and tip based on function type
        if (in_array($functionName, ['call_user_func', 'call_user_func_array'], true)) {
            return [
                RuleErrorBuilder::message($message)
                    ->identifier('openemr.legacyCallUserFunc')
                    ->tip('Example: $myFunction(...$args) or [$object, \'method\'](...$args)')
                    ->build()
            ];
        }

        if ($functionName === 'error_log') {
            return [
                RuleErrorBuilder::message($message)
                    ->identifier('openemr.forbiddenErrorLog')
                    ->tip('Example: ServiceContainer::getLogger()->error("message", ["context" => $data])')
                    ->build()
            ];
        }

        if ($functionName === 'mail') {
            return [
                RuleErrorBuilder::message($message)
                    ->identifier('openemr.forbiddenMailFunction')
                    ->tip('See library/classes/postmaster.php; $mail = new MyMailer(); $mail->addAddress(...); $mail->send();')
                    ->build()
            ];
        }

        if ($functionName === 'base64_decode') {
            // The lenient wrapper is the one place a non-strict decode lives.
            if ($scope->getClassReflection()?->getName() === LenientBase64::class) {
                return [];
            }
            return [
                RuleErrorBuilder::message($message)
                    ->identifier('openemr.forbiddenBase64Decode')
                    ->tip('Base64::decode($s, true) throws RangeException on bad input, including whitespace, which base64_decode() skips.')
                    ->build()
            ];
        }

        if (str_starts_with($functionName, 'preg_')) {
            return [
                RuleErrorBuilder::message($message)
                    ->identifier('openemr.forbiddenPregFunction')
                    ->tip('Preg methods throw Composer\\Pcre\\PcreException on error. Preg::isMatch() returns a bool, and Preg::match() always sets PREG_UNMATCHED_AS_NULL.')
                    ->build()
            ];
        }

        if (str_starts_with($functionName, 'filter_')) {
            return [
                RuleErrorBuilder::message($message)
                    ->identifier('openemr.forbiddenFilterInput')
                    ->tip('Get the request with ' . \OpenEMR\Common\Http\CurrentRequest::class . '::get(), or take one as a constructor parameter. INPUT_GET -> $request->query, INPUT_POST -> $request->request, INPUT_COOKIE -> $request->cookies, INPUT_SERVER -> $request->server. getInt() and getString() throw BadRequestException on an array or a malformed value.')
                    ->build()
            ];
        }

        // Default for SQL functions
        return [
            RuleErrorBuilder::message($message)
                ->identifier('openemr.deprecatedSqlFunction')
                ->tip('Or use DatabaseQueryTrait in your class')
                ->build()
        ];
    }
}
