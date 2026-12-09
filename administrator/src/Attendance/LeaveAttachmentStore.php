<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Attendance;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Which request each Request Leave attachment belongs to (1.3.26), in the Joomla database
 * (#__biotime_leave_attachments). The portal keeps its PDFs itself: ZKBioTime's attachment
 * field only gets the file's name when Integration Settings asks for it (ZKBioTime's own screen
 * opens only images, and only from its own server).
 */
final class LeaveAttachmentStore
{
    private const TABLE = '#__biotime_leave_attachments';

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * Records the file sent with a request: "portal/<name>.pdf" as LeaveAttachment::store()
     * gives it. Anything else is ignored.
     */
    public function add(int $requestId, string $file, int $employeeId, ?\DateTimeInterface $at = null): void
    {
        if ($requestId <= 0 || LeaveAttachment::stored($file) === null) {
            return;
        }

        $row = (object) [
            'request_id'  => $requestId,
            'file'        => $file,
            'employee_id' => $employeeId,
            'created'     => ($at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ];

        $this->db->insertObject(self::TABLE, $row);
    }

    /** The file's name in the attachments folder, or null. */
    public function get(int $requestId): ?string
    {
        return $this->forRequests([$requestId])[$requestId] ?? null;
    }

    /**
     * The files of these requests, by request id (only those that have one).
     *
     * @param  list<int> $requestIds
     * @return array<int, string>
     */
    public function forRequests(array $requestIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $i): bool => $i > 0)));

        if ($ids === []) {
            return [];
        }

        $files = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $query = $this->db->createQuery()
                ->select($this->db->quoteName(['request_id', 'file']))
                ->from($this->db->quoteName(self::TABLE))
                ->whereIn($this->db->quoteName('request_id'), $chunk, ParameterType::INTEGER);

            foreach ($this->db->setQuery($query)->loadAssocList() as $row) {
                $name = LeaveAttachment::stored((string) $row['file']);

                if ($name !== null) {
                    $files[(int) $row['request_id']] = $name;
                }
            }
        }

        return $files;
    }

    /**
     * Gives each request listed its portal attachment: the name, and a download (portal_file).
     *
     * @param  list<array<string, mixed>> $requests
     * @return list<array<string, mixed>>
     */
    public function addTo(array $requests): array
    {
        $files = $this->forRequests(array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $requests));

        foreach ($requests as $i => $r) {
            $id = (int) ($r['id'] ?? 0);

            if (isset($files[$id])) {
                $requests[$i]['attachment']  = $files[$id];
                $requests[$i]['portal_file'] = true;
            }
        }

        return $requests;
    }
}
