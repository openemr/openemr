<?php

/**
 * Source check over the clinical decision rule log and review actions: each one checks
 * patients/med before it reads or writes rule or log data.
 *
 * The actions need a session and a database to run, so this test reads their tokens
 * instead: the method must call AclMain::aclCheckCore('patients', 'med') before its
 * first data call, in a statement of the method itself that throws AccessDeniedException
 * when the check fails.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalDecisionRules;

use Composer\Pcre\Preg;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ControllerMedAccessOrderTest extends TestCase
{
    /**
     * Calls that read or write the rule or log data the check protects.
     */
    private const DATA_CALL = '/^(getLogRecordsFromRequest|listingCDRReminderLog|getRuleManager|getRule'
        . '|fetchRecords|fetchSingleValue|sqlStatement\w*|sqlQuery\w*|sqlInsert\w*|setFeedback'
        . '|insertFeedbackForClinicalRuleLog)$/i';

    /**
     * The start of a guard that throws when patients/med is denied, as compact() joins it.
     */
    private const DENIAL_GUARD = '/^if\(!AclMain::aclCheckCore\([\'"]patients[\'"],[\'"]med[\'"]\)\)\{thrownewAccessDeniedException\(/';

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function actionProvider(): array
    {
        $dir = 'src/ClinicalDecisionRules/Interface/Controller/';
        return [
            'log view' => [$dir . 'ControllerLog.php', 'view'],
            'log download' => [$dir . 'ControllerLog.php', 'download'],
            'review view' => [$dir . 'ControllerReview.php', 'view'],
            'review submit feedback' => [$dir . 'ControllerReview.php', 'submit_feedback'],
        ];
    }

    #[Test]
    #[DataProvider('actionProvider')]
    public function checksPatientsMedBeforeData(string $file, string $action): void
    {
        $tokens = $this->methodBody($file, $action);

        $check = $this->firstMedCheck($tokens);
        $this->assertNotNull($check, "$file action $action calls AclMain::aclCheckCore('patients', 'med')");

        $data = $this->firstDataCall($tokens);
        $this->assertNotNull($data, "$file action $action has a data call");
        $this->assertLessThan($data, $check, "$file action $action checks patients/med before its first data call");

        // The order alone would also pass a guard that drops the "!", ignores the result,
        // or sits inside a block that may not run (if, try, closure).
        $guard = $this->topLevelDenialGuard($tokens);
        $this->assertNotNull(
            $guard,
            "$file action $action throws AccessDeniedException when patients/med is denied, as a statement of the method itself",
        );
        $this->assertLessThan($data, $guard, "$file action $action runs its patients/med guard before its first data call");
    }

    /**
     * Index of the first guard that throws when patients/med is denied and is a
     * statement of the method body itself, not of a block nested inside it.
     *
     * @param list<array{int, string, int}|string> $tokens the method body, starting at its "{"
     */
    private function topLevelDenialGuard(array $tokens): ?int
    {
        $depth = 0;
        foreach ($tokens as $i => $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (
                $depth === 1 && is_array($token) && $token[0] === T_IF
                && Preg::isMatch(self::DENIAL_GUARD, $this->compact(array_slice($tokens, $i, 40)))
            ) {
                return $i;
            }
            if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
            }
        }
        return null;
    }

    /**
     * Join code tokens without whitespace or comments.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private function compact(array $tokens): string
    {
        $code = '';
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    /**
     * Tokens of the body of the action's method, whether it is named _action_<name> or action<Name>.
     *
     * @return list<array{int, string, int}|string>
     */
    private function methodBody(string $file, string $action): array
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
        $this->assertIsString($source);
        $tokens = token_get_all($source);
        $wanted = [strtolower('_action_' . $action), strtolower('action' . str_replace('_', '', $action))];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }
            $name = $this->nextString($tokens, $i);
            if ($name === null || !in_array(strtolower($name), $wanted, true)) {
                continue;
            }
            $start = $i;
            while ($start < $count && $tokens[$start] !== '{') {
                $start++;
            }
            $depth = 0;
            for ($end = $start; $end < $count; $end++) {
                $text = is_array($tokens[$end]) ? $tokens[$end][1] : $tokens[$end];
                if ($text === '{' || (is_array($tokens[$end]) && $tokens[$end][0] === T_CURLY_OPEN)) {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return array_slice($tokens, $start, $end - $start + 1);
                    }
                }
            }
        }
        $this->fail("$file has no method for action $action");
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private function nextString(array $tokens, int $i): ?string
    {
        $count = count($tokens);
        for ($j = $i + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            if (is_array($token) && $token[0] === T_STRING) {
                return $token[1];
            }
            if ($token === '(') {
                return null;
            }
        }
        return null;
    }

    /**
     * Index of the first aclCheckCore('patients', 'med') call.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private function firstMedCheck(array $tokens): ?int
    {
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'aclCheckCore') {
                continue;
            }
            $args = [];
            for ($j = $i + 1; $j < count($tokens) && $tokens[$j] !== ')'; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $args[] = trim($tokens[$j][1], '\'"');
                }
            }
            if (array_slice($args, 0, 2) === ['patients', 'med']) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Index of the first call that reads or writes rule or log data.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private function firstDataCall(array $tokens): ?int
    {
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_STRING && Preg::isMatch(self::DATA_CALL, $token[1])) {
                return $i;
            }
        }
        return null;
    }
}
