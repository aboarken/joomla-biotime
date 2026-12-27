<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Audit;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Psr\Log\LoggerInterface;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;

final class DbAuditLog implements AuditLogInterface, AuditCounterInterface
{
    private const TABLE = '#__biotime_audit';

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly LoggerInterface $logger
    ) {
    }

    public function record(int $userId, string $action, string $result, string $detail = '', int $actorId = 0): void
    {
        $row = (object) [
            'user_id'  => max(0, $userId),
            'actor_id' => max(0, $actorId),
            'action'   => substr(preg_replace('/[^a-z0-9_.]/', '', $action) ?? '', 0, 50),
            'result'   => substr($result, 0, 20),
            // One line, no markup, anything that looks like a password removed.
            'detail'   => mb_substr(DbException::clean(strip_tags($detail)), 0, 250),
            'created'  => gmdate('Y-m-d H:i:s'),
        ];

        try {
            $this->db->insertObject(self::TABLE, $row);
        } catch (\Throwable) {
            $this->logger->error(\sprintf('Audit write failed for action %s, user %d', $row->action, $row->user_id));
        }
    }

    /**
     * Deletes the entries older than $before (1.3.51: the table was never emptied).
     *
     * @return int entries deleted
     */
    public function prune(\DateTimeImmutable $before): int
    {
        try {
            // bind() takes its value by reference: a variable, never an expression (PHP notice).
            $oldest = $before->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $query  = $this->db->createQuery()
                ->delete($this->db->quoteName(self::TABLE))
                ->where($this->db->quoteName('created') . ' < :before')
                ->bind(':before', $oldest);
            $this->db->setQuery($query)->execute();

            return (int) $this->db->getAffectedRows();
        } catch (\Throwable) {
            $this->logger->warning('Audit log: old entries could not be deleted');

            return 0;
        }
    }

    public function countSince(int $userId, string $action, \DateTimeImmutable $since, array $results): int
    {
        if ($results === []) {
            return 0;
        }

        $sinceUtc = $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('user_id') . ' = :uid')
            ->where($this->db->quoteName('action') . ' = :action')
            ->where($this->db->quoteName('created') . ' >= :since')
            ->whereIn($this->db->quoteName('result'), $results, ParameterType::STRING)
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':action', $action)
            ->bind(':since', $sinceUtc);

        return (int) $this->db->setQuery($query)->loadResult();
    }
}
