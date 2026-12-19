<?php

namespace OpenEMR\Tests\Rector\FixtureUselessDocblock;

/**
 * Description of Widget
 *
 * @author Someone <someone@example.com>
 */
class Widget
{
    /**
     * Constructor
     */
    public function __construct()
    {
    }

    /**
     * [updateStatus description]
     *
     * @param  string  $status SOAP process to update import status
     * @return static          This object, for chaining
     */
    public function updateStatus($status)
    {
        return $this;
    }

    /**
     * Forward a fax
     */
    public function forwardFax()
    {
    }

    /**
     * Gets the patient name, falling back to the chart name.
     */
    public function getPatientName()
    {
    }
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\FixtureUselessDocblock;

/**
 * @author Someone <someone@example.com>
 */
class Widget
{
    public function __construct()
    {
    }

    /**
     * @param  string  $status SOAP process to update import status
     * @return static          This object, for chaining
     */
    public function updateStatus($status)
    {
        return $this;
    }

    public function forwardFax()
    {
    }

    /**
     * Gets the patient name, falling back to the chart name.
     */
    public function getPatientName()
    {
    }
}

?>
