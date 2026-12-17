<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\View\Manager;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The columns the Manager Dashboard exports (1.3.39): the dates and the totals ticked in the
 * table's header (?cols[]=2026-11-02&cols[]=late …). Nothing sent, or nothing valid ticked: every
 * column, so a report is never empty.
 */
final class ExportColumns
{
    /** The totals after the dates, in order. */
    public const TOTALS = ['absence', 'late', 'early', 'total'];

    /**
     * @param string|array<mixed>|null $cols  what the form sent
     * @param list<string>             $dates the dates shown
     *
     * @return array{dates: list<string>, totals: list<string>}
     */
    public static function parse(string|array|null $cols, array $dates): array
    {
        if ($cols === null || $cols === '' || $cols === []) {
            return ['dates' => $dates, 'totals' => self::TOTALS];
        }

        $chosen = array_flip(array_filter(array_map(static fn ($c): string => \is_scalar($c) ? trim((string) $c) : '', (array) $cols), static fn (string $c): bool => $c !== ''));
        $keep   = array_values(array_filter($dates, static fn (string $d): bool => isset($chosen[$d])));
        $totals = array_values(array_filter(self::TOTALS, static fn (string $t): bool => isset($chosen[$t])));

        if ($keep === [] && $totals === []) {
            return ['dates' => $dates, 'totals' => self::TOTALS];
        }

        return ['dates' => $keep, 'totals' => $totals];
    }
}
