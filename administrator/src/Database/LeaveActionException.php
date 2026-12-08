<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Database;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * A leave action (1.3.19: approve, reject, cancel; 1.3.20: request) was refused before anything was changed. The
 * kind decides the message the employee sees; nothing personal is in it.
 */
final class LeaveActionException extends \RuntimeException
{
    /** The request does not exist, or is not the employee's (cancel) or not at their stage (decide). */
    public const NOT_FOUND = 'not_found';
    /** The request is no longer pending: decided, cancelled or revoked meanwhile. */
    public const NOT_PENDING = 'not_pending';
    /** The request has no stage waiting (no approval workflow): an administrator decides it in ZKBioTime. */
    public const NO_STAGE = 'no_stage';
    /** The stage the request is at is not one this employee approves. */
    public const NOT_YOUR_STAGE = 'not_your_stage';
    /** An approver never decides their own request. */
    public const OWN_REQUEST = 'own_request';
    /** A stage was already approved: the request can no longer be cancelled in the portal. */
    public const STARTED = 'started';
    /** A rejection needs a remark. */
    public const REMARK_REQUIRED = 'remark_required';
    /** The portal's database user may not record the decision (UPDATE not granted, see docs/DATABASE.md). */
    public const NOT_GRANTED = 'not_granted';

    /** Request Leave (1.3.20): the leave type is not one of ZKBioTime's leave types. */
    public const BAD_TYPE = 'bad_type';
    /** Request Leave: the dates or times are not valid (order, range, format). */
    public const BAD_DATES = 'bad_dates';
    /** Request Leave: the dates are all weekend days. */
    public const NO_WORKING_DAY = 'no_working_day';
    /** Request Leave: the employee already has a pending or approved leave at that time. */
    public const OVERLAP = 'overlap';

    /** Request Leave (1.3.21): a field that must be filled in is empty (dates, reason). */
    public const REQUIRED = 'required';
    /** Request Leave (1.3.21): the attachment is not a PDF, or was not received whole. */
    public const BAD_FILE = 'bad_file';
    /** Request Leave (1.3.21): the attachment is larger than 1 MB. */
    public const FILE_TOO_BIG = 'file_too_big';

    public const KINDS = [self::NOT_FOUND, self::NOT_PENDING, self::NO_STAGE, self::NOT_YOUR_STAGE, self::OWN_REQUEST, self::STARTED, self::REMARK_REQUIRED, self::NOT_GRANTED,
        self::BAD_TYPE, self::BAD_DATES, self::NO_WORKING_DAY, self::OVERLAP, self::REQUIRED, self::BAD_FILE, self::FILE_TOO_BIG];

    public function __construct(private readonly string $kind)
    {
        parent::__construct('Leave action refused: ' . $kind);
    }

    public function getKind(): string
    {
        return $this->kind;
    }
}
