<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Support;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * PHP's regular expression limit (pcre.backtrack_limit) for a portal page (1.3.35).
 *
 * After a page is made, Joomla runs regular expressions over all of it (the SEF plugin's links,
 * e-mail cloaking). A long page, such as the Manager Dashboard for several months of a team, can
 * pass PHP's default limit of 1 000 000; Joomla then stops with "PHP regular expression limit
 * reached (pcre.backtrack_limit)". The limit is raised for the request of a portal page only,
 * never lowered.
 */
final class RegexLimit
{
    /** Enough for a year of a large team on one page. */
    public const PAGE = 50_000_000;

    /**
     * Raises pcre.backtrack_limit to at least $limit for this request.
     *
     * @return int the limit now in force
     */
    public static function atLeast(int $limit = self::PAGE): int
    {
        $current = (int) ini_get('pcre.backtrack_limit');

        if ($current >= $limit) {
            return $current;
        }

        return ini_set('pcre.backtrack_limit', (string) $limit) === false ? $current : $limit;
    }
}
