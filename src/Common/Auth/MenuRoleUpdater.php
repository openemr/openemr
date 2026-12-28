<?php

/**
 * Updates a user's menu roles inside a transaction and audits each change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Logging\EventAuditLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\InputBag;

final class MenuRoleUpdater
{
    private readonly EventAuditLogger $auditLogger;
    private readonly LoggerInterface $logger;

    /** @var callable(callable(): list<string>): list<string> */
    private $runInTransaction;

    /** @var callable(mixed): (array<mixed>|false) */
    private $fetchUserRow;

    /** @var callable(string, string, mixed): void */
    private $updateRoleColumn;

    /**
     * @param (callable(callable(): list<string>): list<string>)|null $runInTransaction
     * @param (callable(mixed): (array<mixed>|false))|null    $fetchUserRow
     * @param (callable(string, string, mixed): void)|null            $updateRoleColumn
     */
    public function __construct(
        ?EventAuditLogger $auditLogger = null,
        ?LoggerInterface $logger = null,
        ?callable $runInTransaction = null,
        ?callable $fetchUserRow = null,
        ?callable $updateRoleColumn = null,
    ) {
        $this->auditLogger = $auditLogger ?? EventAuditLogger::getInstance();
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->runInTransaction = $runInTransaction ?? static function (callable $work): array {
            /** @var list<string> $result */
            $result = QueryUtils::inTransaction($work);
            return $result;
        };
        $this->fetchUserRow = $fetchUserRow ?? static fn (mixed $userId): array|false => QueryUtils::querySingleRow(
            'SELECT id, username, main_menu_role, patient_menu_role FROM users WHERE id = ? FOR UPDATE',
            [$userId],
            false,
        );
        $this->updateRoleColumn = $updateRoleColumn ?? static function (string $column, string $value, mixed $userId): void {
            $sql = match ($column) {
                'main_menu_role' => 'update `users` set `main_menu_role` = ? where `id` = ? ',
                'patient_menu_role' => 'update `users` set `patient_menu_role` = ? where `id` = ? ',
                default => throw new \InvalidArgumentException('Unsupported menu role column: ' . $column),
            };
            QueryUtils::sqlStatementThrowException($sql, [$value, $userId], true);
        };
    }

    /**
     * @param InputBag<string> $roleRequest
     */
    public function updateFromRequest(InputBag $roleRequest, string $actorName, string $providerName): void
    {
        if (!$roleRequest->has('main_menu_role') && !$roleRequest->has('patient_menu_role')) {
            return;
        }

        $rawId = $roleRequest->all()['id'] ?? null;
        $roleUserId = self::normalizeUserId($rawId);
        if ($roleUserId === null) {
            return;
        }

        try {
            $roleEvents = ($this->runInTransaction)(function () use ($roleRequest, $roleUserId, $actorName, $providerName): array {
                $roleRow = ($this->fetchUserRow)($roleUserId);
                if (!is_array($roleRow)) {
                    return [];
                }

                $username = $roleRow['username'] ?? null;
                $main = $roleRow['main_menu_role'] ?? null;
                $patient = $roleRow['patient_menu_role'] ?? null;
                $roleUser = is_string($username) ? $username : '';
                $roleId = self::formatUserId($roleRow['id'] ?? $roleUserId);
                if ($roleId !== null) {
                    $roleUser = $roleUser === '' ? $roleId : $roleUser . ' (' . $roleId . ')';
                }
                $oldMain = is_string($main) ? $main : '';
                $oldPatient = is_string($patient) ? $patient : '';
                $pending = [];

                if ($roleRequest->has('main_menu_role')) {
                    $postedMain = InputString::of($roleRequest, 'main_menu_role');
                    if (is_string($postedMain)) {
                        $mainMenuRole = MenuRoleAudit::stored($postedMain);
                        $roleComment = MenuRoleAudit::comment(
                            'Main menu role',
                            $roleUser,
                            $oldMain,
                            $mainMenuRole
                        );
                        if ($roleComment !== null) {
                            ($this->updateRoleColumn)('main_menu_role', $mainMenuRole, $roleUserId);
                            $pending[] = $roleComment;
                        }
                    }
                }

                if ($roleRequest->has('patient_menu_role')) {
                    $postedPatient = InputString::of($roleRequest, 'patient_menu_role');
                    if (is_string($postedPatient)) {
                        $patientMenuRole = MenuRoleAudit::stored($postedPatient);
                        $roleComment = MenuRoleAudit::comment(
                            'Patient menu role',
                            $roleUser,
                            $oldPatient,
                            $patientMenuRole
                        );
                        if ($roleComment !== null) {
                            ($this->updateRoleColumn)('patient_menu_role', $patientMenuRole, $roleUserId);
                            $pending[] = $roleComment;
                        }
                    }
                }

                if ($pending !== []) {
                    // Durable pre-record before commit so a crash between commit and
                    // post-commit audit persistence still leaves a trail in the app log.
                    $this->logger->notice('Menu role change committing', [
                        'event' => 'security-administration-update',
                        'user' => $actorName,
                        'groupname' => $providerName,
                        'comments' => $pending,
                    ]);
                }

                return $pending;
            });
        } catch (\Throwable $updateFailure) {
            $targetId = self::formatUserId($roleUserId);
            $failureComment = $targetId !== null
                ? 'Menu role update failed for user (' . $targetId . ')'
                : 'Menu role update failed';
            $this->recordAuditComments($actorName, $providerName, 0, [$failureComment]);
            throw $updateFailure;
        }

        if ($roleEvents !== []) {
            $this->recordAuditComments($actorName, $providerName, 1, $roleEvents);
        }
    }

    /**
     * @param list<string> $comments
     */
    private function recordAuditComments(string $actorName, string $providerName, int $success, array $comments): void
    {
        $recordRole = false;
        try {
            $recordRole = $this->auditLogger->recordsSecurityAdministration($actorName);
        } catch (DbalException $roleAuditFailure) {
            $this->logAuditFailure($roleAuditFailure, $actorName, $providerName, $success, implode("\n", $comments));
        }

        if (!$recordRole) {
            return;
        }

        foreach ($comments as $roleComment) {
            try {
                $this->auditLogger->newEvent(
                    'security-administration-update',
                    $actorName,
                    $providerName,
                    $success,
                    $roleComment
                );
            } catch (DbalException $roleAuditFailure) {
                $this->logAuditFailure($roleAuditFailure, $actorName, $providerName, $success, $roleComment);
            }
        }
    }

    private static function normalizeUserId(mixed $rawId): ?int
    {
        if (is_int($rawId)) {
            return $rawId >= 0 ? $rawId : null;
        }
        if (!is_string($rawId)) {
            return null;
        }

        $trimmed = trim($rawId);
        if ($trimmed === '') {
            return null;
        }

        $digits = str_starts_with($trimmed, '+') ? substr($trimmed, 1) : $trimmed;
        if ($digits === '' || !ctype_digit($digits)) {
            return null;
        }

        $normalized = filter_var($digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return is_int($normalized) ? $normalized : null;
    }

    private static function formatUserId(mixed $roleUserId): ?string
    {
        if (is_int($roleUserId) && $roleUserId >= 0) {
            return (string) $roleUserId;
        }
        if (is_string($roleUserId) && ctype_digit($roleUserId)) {
            return $roleUserId;
        }

        return null;
    }

    private function logAuditFailure(
        DbalException $failure,
        string $actorName,
        string $providerName,
        int $success,
        ?string $comment,
    ): void {
        $this->logger->error('Menu role audit was not saved', [
            'event' => 'security-administration-update',
            'user' => $actorName,
            'groupname' => $providerName,
            'success' => $success,
            'comment' => $comment,
            'exception' => $failure,
        ]);
    }
}
