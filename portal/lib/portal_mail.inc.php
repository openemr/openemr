<?php

/**
 * This file contains functions for handling on-site portal mail.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2016-2017 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;

function addPortalMailboxMail(
    $owner,
    $newtext,
    $authorized = '0',
    $activity = '1',
    $title = 'Unassigned',
    $assigned_to = '',
    $datetime = '',
    $message_status = "New",
    $master_note = '0',
    $sid = '',
    $sn = '',
    $rid = '',
    $rn = '',
    $replyid = 0
): int {
    if (empty($datetime)) {
        $datetime = date('Y-m-d H:i:s');
    }

    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $user = $session->get('portal_username') ?: $session->get('authUser');
    // make inactive if set as Done
    if ($message_status == "Done") {
        $activity = 0;
    }

    $body = $newtext;
    $isSenderCopy = $owner == $sid;
    $startsChain = $master_note == '0';
    // The row's own id isn't known until it is inserted, so a new chain is numbered afterward.
    $noteId = !$startsChain && is_numeric($master_note) ? (int) $master_note : 0;
    // The sender's copy starts its own chain. The recipient's copy joins the chain it replies to, or
    // starts its own and points replies at the sender's copy.
    $chainsFor = static fn(int $noteId, int $senderCopyId): array => match (true) {
        $isSenderCopy => [$noteId, $noteId],
        (bool) $replyid => [$replyid, $noteId],
        default => [$noteId, $senderCopyId],
    };
    [$mailChain, $replyMailChain] = $chainsFor($noteId, $noteId - 1);

    // sqlInsert() exits on an error, which would skip the rollback of a caller's transaction.
    $id = QueryUtils::sqlInsert(
        "INSERT INTO onsite_mail (date, body, owner, user, groupname, " .
            "authorized, activity, title, assigned_to, message_status, mail_chain, sender_id, sender_name, recipient_id, recipient_name, reply_mail_chain) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,?)",
        [$datetime, $body, $owner, $user, 'Default', $authorized, $activity, $title, $assigned_to, $message_status, $mailChain, $sid, $sn, $rid, $rn, $replyMailChain]
    );

    if ($startsChain) {
        // The sender's copy is stored just before the recipient's.
        $senderCopyId = $isSenderCopy ? $id : QueryUtils::fetchSingleValue(
            'SELECT MAX(id) AS sender_copy_id FROM onsite_mail WHERE owner = ? AND sender_id = ? AND id < ?',
            'sender_copy_id',
            [$sid, $sid, $id]
        );
        [$mailChain, $replyMailChain] = $chainsFor($id, is_numeric($senderCopyId) ? (int) $senderCopyId : $id);
        QueryUtils::sqlStatementThrowException(
            'UPDATE onsite_mail SET mail_chain = ?, reply_mail_chain = ? WHERE id = ?',
            [$mailChain, $replyMailChain, $id]
        );
    }

    return $id;
}

function getPortalPatientDeleted($owner = '', $limit = '', $offset = 0, $search = ''): array
{
    $limitSql = "";
    $limitBind = [];
    if ($limit) {
        $limitSql = "LIMIT ? OFFSET ?";
        $limitBind = [(is_numeric($limit) ? (int) $limit : 0), (is_numeric($offset) ? (int) $offset : 0)];
    }

    $sql = "
	SELECT
	p.id,
	p.date,
	p.owner,
	p.user,
	p.title,
	p.body AS body,
	p.message_status,
	'Message' as `type`,
	p.sender_id,
	p.sender_name,
	p.recipient_id,
	p.recipient_name,
	p.mail_chain,
	p.reply_mail_chain
	FROM
	onsite_mail AS p
	WHERE p.deleted != 0 AND p.owner = ? AND p.recipient_id = ?
	$search
	ORDER BY `date` desc
	$limitSql
	";
    $all = [];
    $row = [];
    $data = [$owner,$owner];
    if ($search) {
        $data = [$owner,$owner,$owner];
    }
    array_push($data, ...$limitBind);

    $res = sqlStatement($sql, $data);
    for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
        $all[$iter] = $row;
    }

    return $all;
}

function getPortalPatientNotes($owner = '', $limit = '', $offset = 0, $search = ''): array
{
    $limitSql = "";
    $limitBind = [];
    if ($limit) {
        $limitSql = "LIMIT ? OFFSET ?";
        $limitBind = [(is_numeric($limit) ? (int) $limit : 0), (is_numeric($offset) ? (int) $offset : 0)];
    }

    $sql = "
	SELECT
	p.id,
	p.date,
	p.owner,
	p.user,
	p.title,
	p.body AS body,
	p.message_status,
	'Message' as `type`,
	p.sender_id,
	p.sender_name,
	p.recipient_id,
	p.recipient_name,
	p.mail_chain,
	p.reply_mail_chain
	FROM
	onsite_mail AS p
	WHERE p.deleted != 1 AND p.owner = ? AND p.recipient_id = ?
	$search
	ORDER BY `date` desc
	$limitSql
	";
    $all = [];
    $row = [];
    $data = [$owner,$owner];
    if ($search) {
        $data = [$owner,$owner,$owner];
    }
    array_push($data, ...$limitBind);

    $res = sqlStatement($sql, $data);
    for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
        $all[$iter] = $row;
    }

    return $all;
}

function getPortalPatientNotifications($owner = '', $limit = '', $offset = 0, $search = ''): array
{
    $limitSql = "";
    $limitBind = [];
    if ($limit) {
        $limitSql = "LIMIT ? OFFSET ?";
        $limitBind = [(is_numeric($limit) ? (int) $limit : 0), (is_numeric($offset) ? (int) $offset : 0)];
    }

    $sql = "
	SELECT
	pr.id,
	date_created AS `date`,
	'Patient Reminders' AS `user`,
	due_status AS title,
	CONCAT(lo.title, ':', lo2.title) AS body,
	'' as message_status,
	'Notification' as `type`
	FROM
	patient_reminders AS pr
	LEFT JOIN list_options AS lo
	ON lo.option_id = pr.category
	AND lo.list_id = 'rule_action_category'
	LEFT JOIN list_options AS lo2
	ON lo2.option_id = pr.item
	AND lo2.list_id = 'rule_action'
	WHERE pid = ?
	AND active = 1
	AND date_created > DATE_SUB(NOW(), INTERVAL 1 MONTH)
	$search
	ORDER BY `date` desc
	$limitSql
	";
    $data = [$owner];
    array_push($data, ...$limitBind);

    return QueryUtils::fetchRecords($sql, $data);
}

function getPortalPatientSentNotes($owner = '', $limit = '', $offset = 0, $search = ''): array
{
    $limitSql = "";
    $limitBind = [];
    if ($limit) {
        $limitSql = "LIMIT ? OFFSET ?";
        $limitBind = [(is_numeric($limit) ? (int) $limit : 0), (is_numeric($offset) ? (int) $offset : 0)];
    }

    $sql = "
	SELECT
	p.id,
	p.date,
	p.assigned_to,
	p.title,
	p.body,
	p.activity,
	p.message_status,
	'Message' as `type`,
	p.mail_chain,
	p.reply_mail_chain,
	p.owner,
	p.sender_id,
	p.sender_name,
	p.recipient_id,
	p.recipient_name
	FROM
	onsite_mail AS p
	WHERE p.sender_id = ?
	AND p.deleted != 1
	AND p.owner = ?
	AND p.message_status != 'Done'
	$search
	ORDER BY `date` desc
	$limitSql
	";
    $data = [$owner,$owner];
    array_push($data, ...$limitBind);

    return QueryUtils::fetchRecords($sql, $data);
}

function updatePortalMailMessageStatus($id, $message_status, $owner): void
{
    if ($message_status == "Done") {
        sqlStatement("update onsite_mail set message_status = ?, activity = '0' where id = ? and `owner` = ?", [$message_status, $id, $owner]);
    } elseif ($message_status == "Delete") {
        sqlStatement("update onsite_mail set message_status = ?, activity = '1', deleted = '1',delete_date = ? where (mail_chain = ? OR id = ?) and `owner` = ?", [$message_status, date('Y-m-d H:i:s'), $id, $id, $owner]);
    } else {
        sqlStatement("update onsite_mail set message_status = ?, activity = '1' where id = ? and `owner` = ?", [$message_status, $id, $owner]);
    }

    if ($message_status == "Delete") {
        // The UI archives a conversation by passing its mail_chain. Match the
        // update scope so audit logging does not dereference an empty result
        // after the archive itself has already succeeded.
        $senderName = '';
        $recipientName = '';
        try {
            $stats = QueryUtils::querySingleRow(
                "SELECT sender_name, recipient_name FROM onsite_mail " .
                "WHERE (mail_chain = ? OR id = ?) AND `owner` = ? " .
                "ORDER BY id DESC LIMIT 1",
                [$id, $id, $owner]
            );
            $senderName = $stats['sender_name'] ?? '';
            $recipientName = $stats['recipient_name'] ?? '';
        } catch (SqlQueryException) {
            // Archiving has already succeeded; optional audit context must not turn it into a 500 response.
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $by = $session->get('authUser') ?: $session->get('ptName');
        $loguser = $session->get('authUser') ?: $session->get('portal_username');
        $evt = "secure message soft delete by " . $by . " msg id: $id from " . $senderName . " to recipient: " . $recipientName;
        $log_from = '';
        $puser = null;
        if ($session->get('patient_portal_onsite_two')) {
            $log_from = 'patient-portal';
            $sessionPid = $session->get('pid');
            $puser = is_numeric($sessionPid) ? (int) $sessionPid : null;
        }
        EventAuditLogger::getInstance()->newEvent("delete", $loguser, 'Portal', 1, $evt, $puser, $log_from, '');
    }
}

/**
 * @return array|string|void
 */
function getMails($owner, $dotype, $nsrch, $nfsrch)
{
    if ($owner) {
        if ($dotype == "inbox") {
            if ($nsrch && $nfsrch) {
                $result_notes = getPortalPatientNotes($owner, '', '0', $nsrch);
                $result_notifications = getPortalPatientNotifications($owner, '', '0', $nfsrch);
                $result = array_merge($result_notes, $result_notifications);
            } else {
                $result_notes = getPortalPatientNotes($owner);
                $result_notifications = getPortalPatientNotifications($owner);
                $result = array_merge($result_notes, $result_notifications);
                // $result = $result_notes;
            }

            return $result;
        } elseif ($dotype == "sent") {
            return $nsrch ? getPortalPatientSentNotes($owner, '', '0', $nsrch) : getPortalPatientSentNotes($owner);
        } elseif ($dotype == "all") {
            $result = [];
            $result_notes = getPortalPatientNotes($owner, '', '0', "OR (p.deleted != 1 AND (p.owner = ?)) ");
            $result_notifications = getPortalPatientNotifications($owner);
            return array_merge($result_notes, $result_notifications);
        } elseif ($dotype == "deleted") {
            return getPortalPatientDeleted($owner, '', '0', "OR (p.deleted = 1 AND (p.owner = ?)) ");
        }
    } else {
        return 'failed';
    }
}

function sendMail($owner, $note, $title, $to, $noteid, $sid, $sn, $rid, $rn, $status = 'New', $replyid = ''): int|string
{
    if (!$title) {
        $title = 'Unassigned';
    }
    if ($owner) {
        addPortalMailboxMail($owner, $note, '1', '1', $title, $to, '', $status, $noteid, $sid, $sn, $rid, $rn, $replyid);
        return 1;
    }

    return 'failed';
}
