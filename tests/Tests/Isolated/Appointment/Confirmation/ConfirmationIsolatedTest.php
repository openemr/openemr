<?php

/**
 * Isolated tests of how a confirmation reads (code and name) and how the appointment dialog's
 * posted confirmation is read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Confirmation;

use OpenEMR\Appointment\Confirmation\ConfirmationLabel;
use OpenEMR\Appointment\Confirmation\PostedConfirmation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

#[Group('isolated')]
final class ConfirmationIsolatedTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function labelProvider(): array
    {
        return [
            'code and name' => ['L/M', 'Left message', 'L/M – Left message'],
            'a code no longer in the list' => ['Q', '', 'Q'],
            'a name the same as its code' => ['Y', 'Y', 'Y'],
        ];
    }

    #[DataProvider('labelProvider')]
    public function testALabelIsTheCodeAndItsName(string $code, string $title, string $expected): void
    {
        $this->assertSame($expected, ConfirmationLabel::of($code, $title));
    }

    /**
     * @return array<string, array{array<string, mixed>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function postedProvider(): array
    {
        return [
            'no field: keep what it has' => [[], null],
            'not contacted' => [['form_confirmation' => ''], ''],
            'a code, trimmed' => [['form_confirmation' => ' N/A '], 'N/A'],
            'an array' => [['form_confirmation' => ['Y']], null],
            'too long to store' => [['form_confirmation' => str_repeat('a', 32)], null],
            'as long as it can be' => [['form_confirmation' => str_repeat('a', 31)], str_repeat('a', 31)],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('postedProvider')]
    public function testThePostedConfirmation(array $post, ?string $expected): void
    {
        $this->assertSame($expected, PostedConfirmation::posted(new ParameterBag($post)));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dialogProvider(): array
    {
        return [
            'a patient\'s appointment' => [['eid' => '60', 'prov' => '0'], true],
            'no prov' => [['eid' => '60'], true],
            'empty prov' => [['prov' => ''], true],
            'the Provider tab' => [['prov' => 'true'], false],
            'a provider category' => [['prov' => '1'], false],
            'a value the calendar never sends, not a crash' => [['prov' => 'undefined'], false],
            'a group session' => [['group' => 'true', 'prov' => '0'], false],
            'an array' => [['prov' => ['x']], false],
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('dialogProvider')]
    public function testOnlyAPatientsAppointmentDialogHasTheField(array $query, bool $expected): void
    {
        $this->assertSame($expected, PostedConfirmation::isPatientDialog(new ParameterBag($query)));
    }

    public function testAnInsertTakesTheConfirmationItWasGivenElseThePostedOne(): void
    {
        $post = new ParameterBag(['form_confirmation' => 'N']);

        $this->assertSame('Y', PostedConfirmation::forInsert(['confirmation' => 'Y'], $post));
        $this->assertSame('N', PostedConfirmation::forInsert(['confirmation' => null], $post));
        $this->assertSame('N', PostedConfirmation::forInsert('not an array', $post));
        $this->assertNull(PostedConfirmation::forInsert([], null));
    }

    public function testAPostedConfirmationIsKeptWithoutLookingUpTheAppointment(): void
    {
        $this->assertSame('Y', PostedConfirmation::kept(new ParameterBag(['form_confirmation' => 'Y']), 60));
        $this->assertSame('', PostedConfirmation::kept(new ParameterBag(), 0));
    }
}
