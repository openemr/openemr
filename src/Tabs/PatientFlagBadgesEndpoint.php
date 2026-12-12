<?php

/**
 * The badges near the patient's name in the tab bar's patient bar, as JSON: one per flag whose
 * current answer shows a badge, in priority order, with the flag and instruction as a tooltip.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs;

use OpenEMR\Services\PatientFlags\PatientFlagService;
use OpenEMR\Services\PatientFlags\PatientFlagStatus;
use OpenEMR\Services\PatientFlags\PatientId;
use Symfony\Component\HttpFoundation\JsonResponse;

final readonly class PatientFlagBadgesEndpoint
{
    /**
     * @param \Closure(string): string $translate translates an administrator-entered title, like xl_list_label()
     */
    public function __construct(
        private PatientFlagService $service,
        private \Closure $translate,
    ) {
    }

    /**
     * @param string $rawPid the pid as posted; anything but digits gets no badges
     */
    public function respond(string $rawPid): JsonResponse
    {
        $badges = ctype_digit($rawPid) ? $this->badges((int) $rawPid) : [];

        // Symfony marks it private (no shared caches), which patient data needs.
        return new JsonResponse(['badges' => $badges]);
    }

    /**
     * @return list<array{label: string, style: string, title: string}>
     */
    public function badges(int $pid): array
    {
        if ($pid <= 0) {
            return [];
        }
        $badges = [];
        foreach ($this->service->headerBadges(new PatientId($pid)) as $status) {
            $answer = $status->answer;
            if ($answer === null || $answer->badgeStyle === null) {
                continue;
            }
            $badges[] = [
                'label' => $status->definition->abbreviation,
                'style' => $answer->badgeStyle->value,
                'title' => $this->title($status),
            ];
        }

        return $badges;
    }

    private function title(PatientFlagStatus $status): string
    {
        $title = ($this->translate)($status->definition->title) . ': ' . ($this->translate)($status->answer->title ?? '');
        $action = $status->answer->actionText ?? '';

        return $action === '' ? $title : $title . "\n" . $action;
    }
}
