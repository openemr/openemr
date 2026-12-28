<?php

/**
 * Stores portal messages. Each user has their own copy of a message in onsite_mail.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016-2017 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PortalMessageDelivery
{
    /**
     * @param SessionInterface $session whose login is recorded as the one that sent the message
     */
    public function __construct(private SessionInterface $session)
    {
    }

    /**
     * Stores the sender's and the recipient's copy, or neither.
     *
     * Takes the same arguments as sendMail(). $owner is the sender, and $status is for their copy.
     *
     * @return int|string 1 when both copies are stored, 'failed' when either user is missing
     */
    public function send(
        mixed $owner,
        mixed $note,
        mixed $title,
        mixed $to,
        mixed $noteid,
        mixed $sid,
        mixed $sn,
        mixed $rid,
        mixed $rn,
        mixed $status = 'New',
        mixed $replyid = ''
    ): int|string {
        // The mailbox reads treat these as no mailbox, so nobody could open the message.
        if (!$owner || !$rid) {
            return 'failed';
        }

        $title = $title ?: 'Unassigned';
        QueryUtils::inOuterTransaction(function () use ($owner, $note, $title, $to, $noteid, $sid, $sn, $rid, $rn, $status, $replyid): void {
            $senderCopyId = $this->storeCopy($owner, $note, '1', '1', $title, $to, '', $status, $noteid, $sid, $sn, $rid, $rn);
            $senderChain = self::existingChain($noteid) ?? $senderCopyId;
            $this->storeCopy($rid, $note, '1', '1', $title, $to, '', 'New', $noteid, $sid, $sn, $rid, $rn, $replyid, $senderChain);
        });

        return 1;
    }

    /**
     * Stores one user's copy.
     *
     * @param mixed $noteid the chain to join, or 0 to start one
     * @param mixed $replyid the chain in the recipient's mailbox that this replies to, if any
     * @param ?int $senderChain the chain of the sender's copy, which replies to the recipient's copy join
     * @return int the id of the stored row
     */
    public function storeCopy(
        mixed $owner,
        mixed $body,
        mixed $authorized,
        mixed $activity,
        mixed $title,
        mixed $assignedTo,
        mixed $datetime,
        mixed $status,
        mixed $noteid,
        mixed $sid,
        mixed $sn,
        mixed $rid,
        mixed $rn,
        mixed $replyid = 0,
        ?int $senderChain = null
    ): int {
        // The sender's copy starts its own chain. The recipient's copy joins the chain it replies to,
        // or starts its own and points replies at the sender's copy.
        $chainsFor = static fn(int $chain): array => match (true) {
            $owner === $sid => [$chain, $chain],
            (bool) $replyid => [$replyid, $senderChain ?? $chain],
            default => [$chain, $senderChain ?? $chain],
        };
        $chain = self::existingChain($noteid);
        $row = [
            $datetime ?: date('Y-m-d H:i:s'),
            $body,
            $owner,
            $this->session->get('portal_username') ?: $this->session->get('authUser'),
            $authorized,
            $status === 'Done' ? 0 : $activity,
            $title,
            $assignedTo,
            $status,
            $sid,
            $sn,
            $rid,
            $rn,
            ...$chainsFor($chain ?? 0),
        ];

        // A row left without its chain number would be archived along with every other such row.
        return QueryUtils::inOuterTransaction(static function () use ($row, $chain, $chainsFor): int {
            $id = QueryUtils::sqlInsert(
                <<<'SQL'
                INSERT INTO onsite_mail (
                    date,
                    body,
                    owner,
                    user,
                    groupname,
                    authorized,
                    activity,
                    title,
                    assigned_to,
                    message_status,
                    sender_id,
                    sender_name,
                    recipient_id,
                    recipient_name,
                    mail_chain,
                    reply_mail_chain
                )
                VALUES (?, ?, ?, ?, 'Default', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                SQL,
                $row
            );
            if ($chain === null) {
                // A new chain takes the row's own id, which isn't known until the row is inserted.
                QueryUtils::sqlStatementThrowException(
                    'UPDATE onsite_mail SET mail_chain = ?, reply_mail_chain = ? WHERE id = ?',
                    [...$chainsFor($id), $id]
                );
            }

            return $id;
        });
    }

    private static function existingChain(mixed $noteid): ?int
    {
        return is_numeric($noteid) && (int) $noteid > 0 ? (int) $noteid : null;
    }
}
