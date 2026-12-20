<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\View\Manager;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * How many employees the Manager Dashboard reads at once (1.3.6). 1.3.44: 600 for every period,
 * from one day to a whole year (until 1.3.43 it fell with the period: 300 for 31 days, 25 for a
 * year). With more, the manager chooses a department or an employee first. The page and the PDF
 * are given memory and time for the employees × days they read (ResourceLimit).
 */
final class TeamLimit
{
    public const EMPLOYEES = 600;

    /** Employees read at once from $from to $to (YYYY-MM-DD): EMPLOYEES, whatever the period. */
    public static function employees(string $from, string $to): int
    {
        return self::EMPLOYEES;
    }
}
