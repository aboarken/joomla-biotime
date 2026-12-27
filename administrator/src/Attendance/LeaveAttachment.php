<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Attendance;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;

/**
 * The PDF an employee attaches to a leave request (1.3.21, Request Leave): optional, a PDF only
 * (the name ends in .pdf and the file starts as a PDF does), at most 1 MB.
 *
 *  - Its name is made plain: lower case, each run of other characters than a–z and 0–9 becomes
 *    one "-", then the date and time it was sent (1.3.22): "Ahmad Moussa Leave.pdf" →
 *    "ahmad-moussa-leave-08-12-2026-13-50-22.pdf". A name still taken (the same second) gets
 *    "-2", "-3" … before ".pdf".
 *  - It is kept in the folder of Integration Settings (Attachments folder, under the Joomla site),
 *    which the portal closes to the web (.htaccess, web.config, index.html): the files are only
 *    given by the portal, to the employee and the request's approvers.
 *  - ZKBioTime's att_leave.attachment holds "portal/<name>", so the portal's files are told apart
 *    from those ZKBioTime keeps on its own server ("att/leave/2026/11/ticket.pdf").
 */
final class LeaveAttachment
{
    public const MAX_BYTES = 1048576;

    /** Prefix of the portal's attachments in att_leave.attachment (varchar(100)). */
    public const PREFIX = 'portal/';

    public const DEFAULT_FOLDER = 'files/attendance';

    /**
     * Characters of a name before the date and time (1.3.22): "portal/" + 60 + "-08-12-2026-13-50-22"
     * + "-999" + ".pdf" = 95, within att_leave.attachment's 100.
     */
    private const NAME_MAX = 60;

    /** The date and time a file was sent, at the end of its name (1.3.22): "-08-12-2026-13-50-22". */
    private const STAMP = 'd-m-Y-H-i-s';

    /** Joomla's own folders, never the attachments folder (nor under them). */
    private const RESERVED = ['administrator', 'api', 'bin', 'cache', 'cli', 'components', 'includes', 'installation',
        'language', 'layouts', 'libraries', 'media', 'modules', 'plugins', 'templates', 'tmp', 'logs', 'vendor'];

    /** @var \Closure(string, string): bool */
    private \Closure $move;

    /**
     * @param (\Closure(string, string): bool)|null $move (uploaded file, target) => moved; injected for tests
     */
    private function __construct(public readonly string $tmpPath, public readonly string $name, ?\Closure $move = null)
    {
        $this->move = $move ?? static fn (string $from, string $to): bool => move_uploaded_file($from, $to);
    }

    /**
     * The file posted with the request (one entry of $_FILES); null when none was chosen.
     *
     * @param array<string, mixed> $file
     * @param \DateTimeInterface $at when it was sent, in the ZKBioTime server's time zone: added to its name
     * @param (\Closure(string, string): bool)|null $move
     *
     * @throws LeaveActionException BAD_FILE (not a PDF, not received) or FILE_TOO_BIG
     */
    public static function fromUpload(array $file, \DateTimeInterface $at, ?\Closure $move = null): ?self
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $name  = \is_string($file['name'] ?? null) ? $file['name'] : '';
        $tmp   = \is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';

        if ($error === UPLOAD_ERR_NO_FILE && $name === '') {
            return null;
        }

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new LeaveActionException(LeaveActionException::FILE_TOO_BIG);
        }

        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
            throw new LeaveActionException(LeaveActionException::BAD_FILE);
        }

        $size = (int) filesize($tmp);

        if ($size > self::MAX_BYTES) {
            throw new LeaveActionException(LeaveActionException::FILE_TOO_BIG);
        }

        if ($size < 5 || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf' || !self::isPdf($tmp)) {
            throw new LeaveActionException(LeaveActionException::BAD_FILE);
        }

        return new self($tmp, self::fileName($name, $at), $move);
    }

    /**
     * "Ahmad Moussa Leave.pdf" sent on 8 December 2026 at 13:50:22 →
     * "ahmad-moussa-leave-08-12-2026-13-50-22.pdf"; a name with no a–z or 0–9 → "attachment-…".
     */
    public static function fileName(string $original, \DateTimeInterface $at): string
    {
        $base = basename(str_replace('\\', '/', $original));
        $stem = preg_replace('/\.pdf$/i', '', $base) ?? '';
        $stem = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($stem)), '-');
        $stem = rtrim(substr($stem, 0, self::NAME_MAX), '-');

        return ($stem !== '' ? $stem : 'attachment') . '-' . $at->format(self::STAMP) . '.pdf';
    }

    /**
     * The folder setting made safe: "/" between parts, each part letters, digits, "_" or "-", one to
     * five parts, not one of Joomla's own folders. Null when it is not.
     */
    public static function folder(string $setting): ?string
    {
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', trim($setting))), static fn (string $p): bool => $p !== ''));

        if ($parts === [] || \count($parts) > 5 || \in_array(strtolower($parts[0]), self::RESERVED, true)) {
            return null;
        }

        foreach ($parts as $part) {
            if (preg_match('/^[A-Za-z0-9_-]{1,50}$/', $part) !== 1) {
                return null;
            }
        }

        return implode('/', $parts);
    }

    /**
     * Moves the file into the folder (made and closed to the web when needed) under a name not
     * yet taken there.
     *
     * @return string the value for att_leave.attachment: "portal/<name>"
     *
     * @throws \RuntimeException when the folder cannot be made or the file cannot be moved
     */
    public function store(string $directory): string
    {
        self::prepare($directory);

        $stem = substr($this->name, 0, -4);

        for ($n = 1; $n < 1000; $n++) {
            $name   = $n === 1 ? $this->name : $stem . '-' . $n . '.pdf';
            $target = $directory . '/' . $name;

            if (file_exists($target)) {
                continue;
            }

            if (!($this->move)($this->tmpPath, $target)) {
                throw new \RuntimeException('The attachment could not be saved.');
            }

            @chmod($target, 0644);

            return self::PREFIX . $name;
        }

        throw new \RuntimeException('The attachment could not be saved.');
    }

    /**
     * Where the files are kept (1.3.51, audit): a subfolder of the attachments folder with a name
     * nobody can guess (from the site's secret). .htaccess and web.config close the folder on
     * Apache and IIS only; on another web server (nginx) a file's address could be typed, its name
     * being the file's own name and the time it was sent. Without a secret: the folder itself.
     */
    public static function vault(string $directory, string $secret): string
    {
        return $secret === '' ? $directory : $directory . '/' . substr(hash_hmac('sha256', 'com_biotime.attachments', $secret), 0, 32);
    }

    /**
     * Where a stored file is: the vault, the folder itself (until 1.3.50), or another subfolder of
     * the same kind (the site's secret changed since, e.g. a copied site). Null when nowhere.
     */
    public static function locate(string $directory, string $vault, string $name): ?string
    {
        if (self::stored(self::PREFIX . $name) === null) {
            return null;
        }

        foreach ([$vault, $directory, ...(glob($directory . '/*', GLOB_ONLYDIR) ?: [])] as $folder) {
            if (($folder === $vault || $folder === $directory || preg_match('~/[0-9a-f]{32}$~', $folder) === 1) && is_file($folder . '/' . $name)) {
                return $folder . '/' . $name;
            }
        }

        return null;
    }

    /**
     * Moves the files kept in the attachments folder itself (until 1.3.50) into the vault.
     *
     * @return int files moved
     */
    public static function adopt(string $directory, string $vault): int
    {
        if ($vault === $directory || !is_dir($directory)) {
            return 0;
        }

        $moved = 0;

        foreach (glob($directory . '/*.pdf') ?: [] as $file) {
            if (self::stored(self::PREFIX . basename($file)) === null || !is_file($file)) {
                continue;
            }

            self::prepare($vault);

            if (!file_exists($vault . '/' . basename($file)) && @rename($file, $vault . '/' . basename($file))) {
                $moved++;
            }
        }

        return $moved;
    }

    /** The portal file's name in att_leave.attachment; null for ZKBioTime's own (or none). */
    public static function stored(?string $value): ?string
    {
        if ($value === null || !str_starts_with($value, self::PREFIX)) {
            return null;
        }

        $name = substr($value, \strlen(self::PREFIX));

        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.pdf$/', $name) === 1 ? $name : null;
    }

    /**
     * The name of a file the portal recorded for a request (LeaveAttachmentStore), which gives the
     * bare name ("<name>.pdf"); "portal/<name>.pdf" is read too. Null for anything else.
     * 1.3.53: only the second form was read, so a PDF kept in the portal alone (Integration
     * Settings, the default) could not be opened: its link answered "not found".
     */
    public static function kept(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::stored(str_starts_with($value, self::PREFIX) ? $value : self::PREFIX . $value);
    }

    /** Deletes a stored file (its request was not added). */
    public static function remove(string $directory, string $value): void
    {
        $name = self::stored($value);

        if ($name !== null && is_file($directory . '/' . $name)) {
            @unlink($directory . '/' . $name);
        }
    }

    /**
     * Makes the folder and closes it to the web: Apache (.htaccess), IIS (web.config) and a blank
     * index.html. Files already there are kept.
     *
     * @throws \RuntimeException
     */
    public static function prepare(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('The attachments folder could not be made.');
        }

        $files = [
            '.htaccess'  => "# Leave attachments (com_biotime): given by the portal only.\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- Leave attachments (com_biotime): given by the portal only. -->\n"
                . "<configuration>\n    <system.webServer>\n        <authorization>\n            <deny users=\"*\" />\n        </authorization>\n"
                . "        <security>\n            <requestFiltering>\n                <fileExtensions allowUnlisted=\"false\" />\n            </requestFiltering>\n        </security>\n"
                . "    </system.webServer>\n</configuration>\n",
            'index.html' => "<!DOCTYPE html><title></title>\n",
        ];

        foreach ($files as $file => $content) {
            if (!is_file($directory . '/' . $file) && @file_put_contents($directory . '/' . $file, $content) === false) {
                throw new \RuntimeException('The attachments folder could not be closed to the web.');
            }
        }
    }

    private static function isPdf(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = (string) fread($handle, 1024);
        fclose($handle);

        // "%PDF-" at the start (some writers put a few bytes before it, within the first 1 KB).
        return str_contains($head, '%PDF-');
    }
}
