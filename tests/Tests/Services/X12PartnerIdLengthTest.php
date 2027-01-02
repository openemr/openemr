<?php

/**
 * ISA06 and ISA08 are AN 15/15. The X12 partner form must reject a sender or
 * receiver ID longer than 15 characters rather than truncating it, because the
 * fixed 106-character ISA lets a receiver find the separators by position.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve Wiig
 * @copyright Copyright (c) 2026 Steve Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Billing\X12Partner;
use OpenEMR\Billing\X12PartnerController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class X12PartnerIdLengthTest extends TestCase
{
    protected function setUp(): void
    {
        // Legacy, non-autoloaded classes; the suite bootstrap has loaded globals.
        require_once __DIR__ . '/../../../library/classes/X12Partner.class.php';
        require_once __DIR__ . '/../../../controllers/C_X12Partner.class.php';
        $_SERVER['QUERY_STRING'] = '';
    }

    private function guardResult(X12Partner $partner): ?string
    {
        $guard = new ReflectionMethod(X12PartnerController::class, 'x12IdLengthError');
        $result = $guard->invoke(new X12PartnerController(), $partner);
        return is_string($result) ? $result : null;
    }

    private function errorFor(string $senderId, string $receiverId): ?string
    {
        $partner = new X12Partner();
        $partner->set_x12_sender_id($senderId);
        $partner->set_x12_receiver_id($receiverId);
        return $this->guardResult($partner);
    }

    #[Test]
    public function acceptsIdsOfExactlyFifteenCharacters(): void
    {
        $id = str_repeat('A', 15);
        $this->assertNull($this->errorFor($id, $id));
    }

    #[Test]
    public function rejectsASixteenCharacterSenderId(): void
    {
        $this->assertNotNull($this->errorFor(str_repeat('A', 16), str_repeat('B', 15)));
    }

    #[Test]
    public function rejectsASixteenCharacterReceiverId(): void
    {
        $this->assertNotNull($this->errorFor(str_repeat('A', 15), str_repeat('B', 16)));
    }

    #[Test]
    public function acceptsEmptyIds(): void
    {
        $this->assertNull($this->errorFor('', ''));
    }

    #[Test]
    public function acceptsIdsThatWereNeverSet(): void
    {
        // A new, unconfigured partner leaves both IDs unset.
        $this->assertNull($this->guardResult(new X12Partner()));
    }
}
