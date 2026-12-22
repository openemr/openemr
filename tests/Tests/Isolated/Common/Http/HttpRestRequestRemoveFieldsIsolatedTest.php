<?php

/**
 * HttpRestRequest::removeFields(): fields meant only for code that ran before the page are
 * taken out of the request and of the superglobals legacy pages read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Tabs\PatientTabs\PatientTabGuard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class HttpRestRequestRemoveFieldsIsolatedTest extends TestCase
{
    /**
     * Saved verbatim and restored verbatim; never indexed.
     *
     * @var array<mixed>
     */
    private array $originalGet;

    /** @var array<mixed> */
    private array $originalPost;

    /** @var array<mixed> */
    private array $originalRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalGet = $_GET;
        $this->originalPost = $_POST;
        $this->originalRequest = $_REQUEST;
    }

    protected function tearDown(): void
    {
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        $_REQUEST = $this->originalRequest;
        parent::tearDown();
    }

    public function testThePatientTabRoutingFieldsLeaveTheRequestAndTheSuperglobals(): void
    {
        // A form post as request-tagging.js sends it: the page's fields and the routing fields.
        $fields = ['dictation' => 'kept', 'oe_window' => 'w1', 'oe_patient_tab' => 'b', 'oe_patient_page' => 'b.20.x'];
        $_POST = $fields;
        $_GET = ['mode' => 'new', 'oe_patient_tab' => 'b'];
        $_REQUEST = $_GET + $_POST;
        $request = new HttpRestRequest($_GET, $_POST);

        $request->removeFields(PatientTabGuard::ROUTING_FIELDS);

        self::assertSame(['dictation' => 'kept'], $request->request->all());
        self::assertSame(['mode' => 'new'], $request->query->all());
        self::assertSame(['dictation' => 'kept'], $_POST);
        self::assertSame(['mode' => 'new'], $_GET);
        self::assertSame(['mode' => 'new', 'dictation' => 'kept'], $_REQUEST);
    }
}
