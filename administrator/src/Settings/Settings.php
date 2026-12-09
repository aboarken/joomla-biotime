<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Settings;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Database\AttendanceReader;
use BiotimePortal\Component\Biotime\Administrator\Database\DbConfig;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Security\KeyVault;
use BiotimePortal\Component\Biotime\Administrator\Security\KeyVaultException;

/**
 * Immutable view of the settings stored in #__biotime_settings (name/value rows).
 *
 * Settings live in the component's own table, not in com_config params: com_config replaces all
 * params on save, and the database password must be encrypted before it is stored.
 */
final class Settings
{
    public const DEFAULT_CACHE_MINUTES = 5;
    public const MAX_CACHE_MINUTES     = 60;

    /** Longest wait before an unanswered leave request is revoked (1.3.26). */
    public const MAX_REVOKE_DAYS       = 365;

    public const DATE_FORMATS = ['Y-m-d', 'd-m-Y', 'm-d-Y', 'd.m.Y', 'd M Y'];
    public const TIME_FORMATS = ['H:i', 'H:i:s', 'h:i A'];

    /**
     * Dark mode of the portal pages (1.3.15): follow the site template (dark when <html> has
     * data-bs-theme or data-color-scheme "dark"), follow the visitor's device, or always light.
     */
    public const DARK_MODES = ['template', 'device', 'off'];

    public const DEFAULTS = [
        // Database connection and query timeouts (seconds)
        'connect_timeout'  => '5',
        'timeout'          => '30',
        // Employee mapping: the Joomla custom user field holding emp_code, then e-mail as fallback
        'match_field'      => 'employeeid',
        'auto_match'       => '1',
        // New users found by e-mail (1.0.19): 0 = wait for an administrator, 1 = approved at once
        'auto_approve_matches' => '0',
        // Weekend days, ISO weekdays (1 = Monday … 7 = Sunday), comma-separated: Friday and Saturday
        'weekend_days'     => '5,6',
        // ZKBioTime's own database (0.5.0), read by every portal page (1.0.0); '' = not set up
        'db_engine'        => '',
        'db_host'          => '',
        'db_port'          => '7496',
        // "IP" or "IP:port" the connection is opened to instead of the host (PostgreSQL), '' = direct
        'db_connect_via'   => '',
        'db_name'          => 'biotime',
        'db_user'          => '',
        'db_password_enc'  => '',
        'db_ssl'           => 'verify',
        'db_ca'            => '',
        // Unit of ZKBioTime's duration columns: auto, minutes or seconds
        'db_duration_unit' => 'auto',
        // ZKBioTime's pay codes that hold overtime (1.3.18), names or symbols, comma-separated
        'overtime_codes'   => 'Normal OT',
        // Leave actions in the portal (1.3.19): approve and reject in My Approvals, cancel in My
        // Leaves. Off by default: it needs UPDATE grants on two ZKBioTime tables (docs/DATABASE.md).
        'leave_actions'    => '0',
        // Request Leave on My Leaves (1.3.20): off by default, it adds rows to three ZKBioTime tables.
        'leave_requests'   => '0',
        // Folder of Request Leave's PDF attachments (1.3.21), under the Joomla site, closed to the web.
        'attachment_folder' => 'files/attendance',
        // Leave types Request Leave offers (1.3.21): ZKBioTime pay code ids, comma-separated; '' = all.
        'request_leave_types' => '',
        // Also write the attachment's name in ZKBioTime's leave (1.3.26): off, the portal keeps it.
        'attachment_to_zkbiotime' => '0',
        // Revoke pending leave requests with no approval action for this many days (1.3.26).
        'auto_revoke'      => '0',
        'auto_revoke_days' => '7',
        // System
        'detailed_log'     => '1',
        'cache_minutes'    => '5',
        'date_format'      => 'd-m-Y',
        'time_format'      => 'H:i',
        'dark_mode'        => 'template',
        'server_timezone'  => '',
        // Letterhead of the printed and PDF reports (1.0.11): logo (an image of the Media
        // Manager), a line of text on each side under it, the footer lines and the main colour
        'report_logo'         => '',
        'report_header_left'  => '',
        'report_header_right' => '',
        'report_footer'       => '',
        'report_color'        => '#1d3f74',
    ];

    /** Image types the report logo may be (1.0.11). */
    public const REPORT_LOGO_TYPES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'];

    /** Names never sent to the browser. */
    public const SECRET_NAMES = ['db_password_enc'];

    /** @param array<string, string> $values */
    public function __construct(private readonly array $values = [])
    {
    }

    public function get(string $name): string
    {
        return $this->values[$name] ?? self::DEFAULTS[$name] ?? '';
    }

    public function connectTimeout(): int
    {
        return max(1, min(60, $this->timeout(), (int) $this->get('connect_timeout')));
    }

    public function timeout(): int
    {
        return max(1, min(300, (int) $this->get('timeout')));
    }

    /** Name of the Joomla custom user field that holds the employee code; '' = not used. */
    public function matchField(): string
    {
        $name = $this->get('match_field');

        return preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $name) ? $name : '';
    }

    public function autoMatch(): bool
    {
        return $this->get('auto_match') !== '0';
    }

    /** New users found by e-mail are approved at once (1.0.19); otherwise they wait for an administrator. */
    public function autoApproveMatches(): bool
    {
        return $this->get('auto_approve_matches') === '1';
    }

    /** Database engine of the direct read: DbConfig::ENGINE_*, or '' when not used. */
    public function dbEngine(): string
    {
        $engine = $this->get('db_engine');

        return \in_array($engine, DbConfig::ENGINES, true) ? $engine : '';
    }

    /** @return array{0: string, 1: int} connect via: IP address and port (0 = the server's port) */
    public function dbVia(): array
    {
        $via = $this->get('db_connect_via');

        if ($via === '') {
            return ['', 0];
        }

        // Stored normalised by SettingsValidator: "IP", "IP:port" or "[IPv6]:port".
        if (preg_match('/^\[(.+)\]:(\d+)$/', $via, $m) || preg_match('/^([^:]+):(\d+)$/', $via, $m)) {
            return [$m[1], (int) $m[2]];
        }

        return [$via, 0];
    }

    /**
     * The portal pages can read the database: they need PostgreSQL (the queries are written for
     * it; SQL Server is only checked by Test Database).
     */
    public function readsDatabase(): bool
    {
        return $this->dbEngine() === DbConfig::ENGINE_PGSQL;
    }

    public function dbDurationUnit(): string
    {
        return \in_array($this->get('db_duration_unit'), AttendanceReader::UNITS, true) ? $this->get('db_duration_unit') : 'auto';
    }

    public function hasDbPassword(): bool
    {
        return $this->get('db_password_enc') !== '';
    }

    /**
     * The direct-read connection, with the password decrypted.
     *
     * @throws DbException NOT_CONFIGURED when it is off, incomplete or cannot be decrypted
     */
    public function dbConfig(KeyVault $vault): DbConfig
    {
        if ($this->dbEngine() === '' || $this->get('db_host') === '' || $this->get('db_user') === '' || !$this->hasDbPassword()) {
            throw new DbException(DbException::NOT_CONFIGURED, 'Database connection is not configured');
        }

        try {
            $password = $vault->decrypt($this->get('db_password_enc'), KeyVault::CONTEXT_DB_PASSWORD);

            return new DbConfig(
                $this->dbEngine(),
                $this->get('db_host'),
                (int) $this->get('db_port'),
                $this->get('db_name'),
                $this->get('db_user'),
                $password,
                $this->get('db_ssl'),
                $this->get('db_ca'),
                $this->connectTimeout(),
                $this->timeout(),
                ...$this->dbVia()
            );
        } catch (KeyVaultException | \InvalidArgumentException $e) {
            throw new DbException(DbException::NOT_CONFIGURED, 'Database settings are incomplete or cannot be decrypted', '', $e);
        }
    }

    public function detailedLog(): bool
    {
        return $this->get('detailed_log') !== '0';
    }

    /** Minutes read-only results are kept per user (0 = no cache). */
    public function cacheMinutes(): int
    {
        $value = $this->get('cache_minutes');

        return $value === '' ? self::DEFAULT_CACHE_MINUTES : max(0, min(self::MAX_CACHE_MINUTES, (int) $value));
    }

    public function cacheTtl(): int
    {
        return $this->cacheMinutes() * 60;
    }

    public function dateFormat(): string
    {
        // Formats saved before 1.3.12 with "/" are shown with "-" (05/11/2026 -> 05-11-2026).
        $format = strtr($this->get('date_format'), '/', '-');

        return \in_array($format, self::DATE_FORMATS, true) ? $format : 'd-m-Y';
    }

    /** Approve, reject and cancel leave requests in the portal (1.3.19); off by default. */
    public function leaveActions(): bool
    {
        return $this->get('leave_actions') === '1' && $this->readsDatabase();
    }

    /** Employees send leave requests from My Leaves (1.3.20); off by default. */
    public function leaveRequests(): bool
    {
        return $this->get('leave_requests') === '1' && $this->readsDatabase();
    }

    /**
     * Folder of Request Leave's PDF attachments (1.3.21), relative to the Joomla site; the
     * default when the stored one is not a safe folder.
     */
    public function attachmentFolder(): string
    {
        return \BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAttachment::folder($this->get('attachment_folder'))
            ?? \BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAttachment::DEFAULT_FOLDER;
    }

    /**
     * Whether ZKBioTime's leave also gets the attachment's name (1.3.26). Off: the PDF and the
     * link to its request stay in the portal only (ZKBioTime's own screen opens only images).
     */
    public function attachmentToZkbiotime(): bool
    {
        return $this->get('attachment_to_zkbiotime') === '1';
    }

    /**
     * Days after which a pending leave request with no approval action is revoked (1.3.26); 0:
     * never (off, or no ZKBioTime database).
     */
    public function autoRevokeDays(): int
    {
        if ($this->get('auto_revoke') !== '1' || !$this->readsDatabase()) {
            return 0;
        }

        $days = (int) $this->get('auto_revoke_days');

        return $days >= 1 && $days <= self::MAX_REVOKE_DAYS ? $days : 7;
    }

    /**
     * The leave types employees may choose in Request Leave (1.3.21): ZKBioTime's pay code ids, as
     * ticked in Integration Settings. Empty: every leave type.
     *
     * @return list<int>
     */
    public function requestLeaveTypes(): array
    {
        return self::parseIds($this->get('request_leave_types'));
    }

    /**
     * Whether Request Leave offers this leave type (1.3.21): every type when none is chosen.
     */
    public function offersLeaveType(int $payCodeId): bool
    {
        $types = $this->requestLeaveTypes();

        return $types === [] || \in_array($payCodeId, $types, true);
    }

    /**
     * Positive ids from "30,31" or ['30', '31'], without duplicates, in order; at most 100.
     *
     * @param string|array<mixed> $value
     *
     * @return list<int>
     */
    public static function parseIds(string|array $value): array
    {
        $ids = [];

        foreach (\is_array($value) ? $value : explode(',', $value) as $item) {
            $item = \is_scalar($item) ? trim((string) $item) : '';

            if (preg_match('/^[1-9]\d{0,9}$/', $item) === 1 && (int) $item <= 2147483647) {
                $ids[] = (int) $item;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return \array_slice($ids, 0, 100);
    }

    public function darkMode(): string
    {
        $mode = $this->get('dark_mode');

        return \in_array($mode, self::DARK_MODES, true) ? $mode : 'template';
    }

    public function timeFormat(): string
    {
        $format = $this->get('time_format');

        return \in_array($format, self::TIME_FORMATS, true) ? $format : 'H:i';
    }

    /** IANA time zone of the ZKBioTime server; '' = Joomla's server time zone. */
    public function serverTimezone(): string
    {
        $zone = $this->get('server_timezone');

        return \in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : '';
    }

    /**
     * Weekend days as ISO weekdays (1 = Monday … 7 = Sunday). A weekend day without punches is
     * shown as "Weekend" instead of "Absent". Default: Friday and Saturday.
     *
     * @return list<int>
     */
    /**
     * ZKBioTime's pay codes whose minutes are overtime (1.3.18): names or symbols as ZKBioTime
     * shows them, e.g. "Normal OT" or "Normal OT, Weekend OT"; matched exactly, ignoring case.
     *
     * @return list<string>
     */
    public function overtimeCodes(): array
    {
        return self::parseCodes($this->get('overtime_codes'));
    }

    /** @return list<string> at most 20 codes of at most 50 characters, without duplicates */
    public static function parseCodes(string $value): array
    {
        $codes = [];

        foreach (explode(',', $value) as $code) {
            $code = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $code));

            if ($code !== '' && mb_strlen($code) <= 50 && !\in_array(mb_strtolower($code), array_map('mb_strtolower', $codes), true)) {
                $codes[] = $code;
            }
        }

        return \array_slice($codes, 0, 20);
    }

    public function weekendDays(): array
    {
        return self::parseWeekdays($this->get('weekend_days'));
    }

    /**
     * @param string|list<string|int> $value "5,6" or a list of weekdays
     *
     * @return list<int>
     */
    public static function parseWeekdays(string|array $value): array
    {
        $list = \is_array($value) ? $value : explode(',', $value);
        $days = [];

        foreach ($list as $item) {
            $item = trim((string) $item);

            if (preg_match('/^[1-7]$/', $item)) {
                $days[] = (int) $item;
            }
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /**
     * Values safe to show in the form: no ciphertext.
     *
     * @return array<string, string>
     */
    public function toFormData(): array
    {
        $data = array_merge(self::DEFAULTS, $this->values);

        foreach (self::SECRET_NAMES as $name) {
            unset($data[$name]);
        }

        // Host and port are one field in the form, as the server URL.
        $data['db_server'] = $this->get('db_host') !== '' ? DbConfig::formatAddress($this->get('db_host'), (int) $this->get('db_port')) : '';
        unset($data['db_host'], $data['db_port']);

        return $data;
    }

    public function __debugInfo(): array
    {
        return $this->toFormData() + [
            'db_password_enc' => $this->hasDbPassword() ? '[set]' : '',
        ];
    }

    /**
     * Letterhead of the printed and PDF reports (1.0.11), as stored by SettingsValidator: the logo
     * (a path below images/, '' for none), the texts under it, the footer lines and the colour.
     *
     * @return array{logo: string, left: string, right: string, footer: list<string>, color: string}
     */
    public function letterhead(): array
    {
        $logo  = $this->get('report_logo');
        $color = $this->get('report_color');

        return [
            'logo'   => self::isReportLogo($logo) ? $logo : '',
            'left'   => $this->get('report_header_left'),
            'right'  => $this->get('report_header_right'),
            'footer' => array_values(array_filter(array_map('trim', explode("\n", $this->get('report_footer'))), static fn (string $l): bool => $l !== '')),
            'color'  => preg_match('/^#[0-9a-f]{6}\z/i', $color) ? strtolower($color) : self::DEFAULTS['report_color'],
        ];
    }

    /** A logo path the reports may show: an image file below the site's images/ folder. */
    public static function isReportLogo(string $path): bool
    {
        return (bool) preg_match('#^images/(?:[A-Za-z0-9 _().-]+/)*[A-Za-z0-9 _().-]+\.(?:' . implode('|', self::REPORT_LOGO_TYPES) . ')\z#i', $path)
            && !preg_match('#(^|/)\.\.?(/|$)#', $path);
    }
}
