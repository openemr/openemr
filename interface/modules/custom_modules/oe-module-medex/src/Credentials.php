<?php

/**
 * MedEx Onboarding - the practice's MedEx account id and key.
 *
 * Stored in medex_prefs (created by Schema when missing), the same place earlier OpenEMR releases kept them. A
 * practice that used MedEx before upgrading OpenEMR therefore keeps its connection: nothing to
 * re-enter. Only MedEx_id, ME_username and ME_api_key are read or written here; the practice's
 * other saved preferences in that row are left as they are.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\MedExOnboarding;

use OpenEMR\Common\Database\QueryUtils;

final readonly class Credentials
{
    public function __construct(
        public int $practiceId,
        public string $apiKey,
        public string $username
    ) {
    }

    public static function load(): ?self
    {
        if (!self::tableExists()) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            "SELECT `MedEx_id`, `ME_api_key`, `ME_username` FROM `medex_prefs` ORDER BY `MedEx_lastupdated` DESC LIMIT 1",
            [],
            false
        );
        if (!is_array($row)) {
            return null;
        }
        $idRaw = $row['MedEx_id'] ?? 0;
        $id = is_numeric($idRaw) ? (int) $idRaw : 0;
        $keyRaw = $row['ME_api_key'] ?? '';
        $key = trim(is_string($keyRaw) ? $keyRaw : '');
        if ($id <= 0 || $key === '') {
            return null;
        }
        $usernameRaw = $row['ME_username'] ?? '';
        $username = trim(is_string($usernameRaw) ? $usernameRaw : '');
        return new self($id, $key, $username);
    }

    public static function save(int $practiceId, string $apiKey, string $username): void
    {
        Schema::ensureTables();
        $exists = QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM `medex_prefs`", 'n');
        $count = is_numeric($exists) ? (int) $exists : 0;
        if ($count > 0) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE `medex_prefs` SET `MedEx_id` = ?, `ME_api_key` = ?, `ME_username` = ?",
                [$practiceId, $apiKey, $username],
                true
            );
        } else {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO `medex_prefs` (`MedEx_id`, `ME_api_key`, `ME_username`) VALUES (?, ?, ?)",
                [$practiceId, $apiKey, $username],
                true
            );
        }
    }

    public static function forget(): void
    {
        if (self::tableExists()) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE `medex_prefs` SET `MedEx_id` = 0, `ME_api_key` = NULL, `ME_username` = NULL",
                [],
                true
            );
        }
    }

    /** @return array{site:int,token:string} */
    public function authFields(): array
    {
        return ['site' => $this->practiceId, 'token' => $this->apiKey];
    }

    private static function tableExists(): bool
    {
        return QueryUtils::fetchRecordsNoLog("SHOW TABLES LIKE 'medex_prefs'") !== [];
    }
}
