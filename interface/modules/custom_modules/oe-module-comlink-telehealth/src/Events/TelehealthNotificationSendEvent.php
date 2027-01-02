<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Comlink\OpenEMR\Modules\TeleHealthModule\Events;

use Comlink\OpenEMR\Modules\TeleHealthModule\Models\NotificationSendAddress;

class TelehealthNotificationSendEvent
{
    const EVENT_HANDLE = "comlink.telehealth.notification.send";

    /**
     * @var string
     */
    private $messageId;

    /**
     * Note as this table changes this data record could change.  If you need type safety its recommended to use the pid.
     *
     * @var array The patient record array from the patient_data table.
     */
    private $patient;

    /**
     * @var int The unique pid id of the patient
     */
    private $pid;

    /**
     * @var string
     */
    private $subject;

    /**
     * @var string
     */
    private $joinLink;

    /**
     * @var NotificationSendAddress
     */
    private $from;

    /**
     * @var NotificationSendAddress[]
     */
    private $sendToDestinations;

    /**
     * @var NotificationSendAddress[]
     */
    private $replyToDestinations;

    /**
     * @var string
     */
    private $textBody;

    /**
     * @var string
     */
    private $htmlBody;

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function setMessageId(string $messageId): TelehealthNotificationSendEvent
    {
        $this->messageId = $messageId;
        return $this;
    }

    public function getPatient(): array
    {
        return $this->patient;
    }

    public function setPatient(array $patient): TelehealthNotificationSendEvent
    {
        $this->patient = $patient;
        return $this;
    }

    /**
     */
    public function getPid()
    {
        return $this->pid;
    }

    public function setPid($pid): TelehealthNotificationSendEvent
    {
        $this->pid = $pid;
        return $this;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function setSubject(string $subject): TelehealthNotificationSendEvent
    {
        $this->subject = $subject;
        return $this;
    }

    public function getJoinLink(): string
    {
        return $this->joinLink;
    }

    public function setJoinLink(string $joinLink): TelehealthNotificationSendEvent
    {
        $this->joinLink = $joinLink;
        return $this;
    }

    public function getFrom(): NotificationSendAddress
    {
        return $this->from;
    }

    /**
     * @param NotificationSendAddress $from
     */
    public function setFrom($destination, $name, $type = NotificationSendAddress::TYPE_EMAIL): TelehealthNotificationSendEvent
    {
        $this->from = new NotificationSendAddress($destination, $name, $type);
        return $this;
    }

    /**
     * @return NotificationSendAddress[]
     */
    public function getSendToDestinations(): array
    {
        return $this->sendToDestinations;
    }

    /**
     * @param NotificationSendAddress[] $sendToDestinations
     */
    public function setSendToDestinations(array $sendToDestinations): TelehealthNotificationSendEvent
    {
        $this->sendToDestinations = $sendToDestinations;
        return $this;
    }

    /**
     * @param string $type
     */
    public function addSendToDestination($destination, $name, $type = NotificationSendAddress::TYPE_EMAIL): TelehealthNotificationSendEvent
    {
        $this->sendToDestinations[] = new NotificationSendAddress($destination, $name, $type);
        return $this;
    }

    /**
     * @return NotificationSendAddress[]
     */
    public function getReplyToDestinations(): array
    {
        return $this->replyToDestinations;
    }

    /**
     * @param NotificationSendAddress[] $replyToDestinations
     */
    public function setReplyToDestinations(array $replyToDestinations): TelehealthNotificationSendEvent
    {
        $this->replyToDestinations = $replyToDestinations;
        return $this;
    }

    /**
     * @param string $type
     */
    public function addReplyToDestination($destination, $name, $type = NotificationSendAddress::TYPE_EMAIL): TelehealthNotificationSendEvent
    {
        $this->replyToDestinations[] = new NotificationSendAddress($destination, $name, $type);
        return $this;
    }

    public function getTextBody(): string
    {
        return $this->textBody;
    }

    public function setTextBody(string $textBody): TelehealthNotificationSendEvent
    {
        $this->textBody = $textBody;
        return $this;
    }

    public function getHtmlBody(): string
    {
        return $this->htmlBody;
    }

    public function setHtmlBody(string $htmlBody): TelehealthNotificationSendEvent
    {
        $this->htmlBody = $htmlBody;
        return $this;
    }
}
