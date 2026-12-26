<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAttachment;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Request Leave's PDF attachment (1.3.21): PDF only, at most 1 MB, a plain name, kept in a folder
 * closed to the web.
 */
final class LeaveAttachmentTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/bt-attach-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            foreach (glob($path . '/{,.}[!.,!..]*', GLOB_MARK | GLOB_BRACE) ?: [] as $item) {
                is_dir($item) ? $remove(rtrim($item, '/')) : unlink($item);
            }

            rmdir($path);
        };
        $remove($this->dir);
    }

    /** 8 December 2026, 13:50:22 in Riyadh: when the file was sent (1.3.22: at the end of its name). */
    private static function at(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-08 13:50:22', new \DateTimeZone('Asia/Riyadh'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'the example' => ['Ahmad Moussa Leave.pdf', 'ahmad-moussa-leave-08-12-2026-13-50-22.pdf'];
        yield 'spaces and dashes' => ['Ahmad Moussa -- 234.pdf', 'ahmad-moussa-234-08-12-2026-13-50-22.pdf'];
        yield 'upper case' => ['Ahmad Moussa GDF2.pdf', 'ahmad-moussa-gdf2-08-12-2026-13-50-22.pdf'];
        yield 'extension in capitals' => ['Medical_Report (1).PDF', 'medical-report-1-08-12-2026-13-50-22.pdf'];
        yield 'a path from the browser' => ['C:\\Users\\a\\Desktop\\Note.pdf', 'note-08-12-2026-13-50-22.pdf'];
        yield 'dots in the name' => ['note.v2.final.pdf', 'note-v2-final-08-12-2026-13-50-22.pdf'];
        yield 'Arabic only' => ['تقرير طبي.pdf', 'attachment-08-12-2026-13-50-22.pdf'];
        yield 'mixed' => ['تقرير Ahmad 12.pdf', 'ahmad-12-08-12-2026-13-50-22.pdf'];
    }

    #[DataProvider('names')]
    public function testTheNameIsLowerCaseWithDashesAndEndsWithWhenItWasSent(string $original, string $expected): void
    {
        self::assertSame($expected, LeaveAttachment::fileName($original, self::at()));
    }

    public function testALongNameIsShortenedToFitZKBioTimesColumn(): void
    {
        $name = LeaveAttachment::fileName(str_repeat('a', 200) . '.pdf', self::at());

        self::assertSame(84, \strlen($name), '60 characters, the date and time, ".pdf"');
        self::assertLessThanOrEqual(100, \strlen(LeaveAttachment::PREFIX . substr($name, 0, -4) . '-999.pdf'), 'att_leave.attachment is varchar(100)');
    }

    public function testTheFolderSettingIsAFolderUnderTheSiteOutsideJoomlasOwn(): void
    {
        self::assertSame('files/attendance', LeaveAttachment::folder('files/attendance'));
        self::assertSame('files/attendance', LeaveAttachment::folder(' \\files\\attendance\\ '), 'Windows slashes and spaces');
        self::assertSame('hr/leave_files/2026', LeaveAttachment::folder('/hr//leave_files/2026/'));

        foreach (['', '/', '../secret', 'files/../..', 'files/at tendance', 'administrator/x', 'Media', 'tmp', 'a/b/c/d/e/f', 'files/x.php'] as $bad) {
            self::assertNull(LeaveAttachment::folder($bad), $bad);
        }
    }

    private function upload(string $name, string $content, int $error = UPLOAD_ERR_OK): array
    {
        $tmp = $this->dir . '/upload-' . bin2hex(random_bytes(3));
        file_put_contents($tmp, $content);

        return ['name' => $name, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => $error, 'size' => \strlen($content)];
    }

    public function testNoFileChosenIsNoAttachment(): void
    {
        self::assertNull(LeaveAttachment::fromUpload([], self::at()));
        self::assertNull(LeaveAttachment::fromUpload(['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0], self::at()));
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function refused(): iterable
    {
        yield 'not .pdf' => [LeaveActionException::BAD_FILE, 'note.docx', "%PDF-1.7\n", UPLOAD_ERR_OK];
        yield 'a .pdf that is not a PDF' => [LeaveActionException::BAD_FILE, 'note.pdf', "<?php echo 1;\n", UPLOAD_ERR_OK];
        yield 'a .pdf.php' => [LeaveActionException::BAD_FILE, 'note.pdf.php', "%PDF-1.7\n", UPLOAD_ERR_OK];
        yield 'empty' => [LeaveActionException::BAD_FILE, 'note.pdf', '', UPLOAD_ERR_OK];
        yield 'cut off' => [LeaveActionException::BAD_FILE, 'note.pdf', "%PDF-1.7\n", UPLOAD_ERR_PARTIAL];
        yield 'over PHP\'s limit' => [LeaveActionException::FILE_TOO_BIG, 'note.pdf', '', UPLOAD_ERR_INI_SIZE];
        yield 'over 1 MB' => [LeaveActionException::FILE_TOO_BIG, 'note.pdf', "%PDF-1.7\n" . str_repeat('x', LeaveAttachment::MAX_BYTES), UPLOAD_ERR_OK];
    }

    #[DataProvider('refused')]
    public function testOnlyAPdfOfAtMostOneMegabyteIsAccepted(string $kind, string $name, string $content, int $error): void
    {
        try {
            LeaveAttachment::fromUpload($this->upload($name, $content, $error), self::at());
            self::fail('accepted');
        } catch (LeaveActionException $e) {
            self::assertSame($kind, $e->getKind());
        }
    }

    public function testAPdfIsStoredUnderAFreeNameInAFolderClosedToTheWeb(): void
    {
        $move   = static fn (string $from, string $to): bool => rename($from, $to);
        $folder = $this->dir . '/files/attendance';

        $first = LeaveAttachment::fromUpload($this->upload('Ahmad Moussa -- 234.pdf', "%PDF-1.7\nbody"), self::at(), $move);
        self::assertNotNull($first);
        self::assertSame('portal/ahmad-moussa-234-08-12-2026-13-50-22.pdf', $first->store($folder));
        self::assertSame("%PDF-1.7\nbody", file_get_contents($folder . '/ahmad-moussa-234-08-12-2026-13-50-22.pdf'));

        // A second later: another name.
        $later = LeaveAttachment::fromUpload($this->upload('Ahmad Moussa -- 234.pdf', "%PDF-1.7\n"), self::at()->modify('+1 second'), $move);
        self::assertSame('portal/ahmad-moussa-234-08-12-2026-13-50-23.pdf', $later?->store($folder));

        foreach (['.htaccess' => 'Require all denied', 'web.config' => '<deny users="*" />', 'index.html' => '<title>'] as $file => $text) {
            self::assertStringContainsString($text, (string) file_get_contents($folder . '/' . $file), $file);
        }

        // The same name in the same second: "-2", then "-3"; the first file is kept.
        $second = LeaveAttachment::fromUpload($this->upload('AHMAD moussa 234.pdf', "%PDF-1.4\n"), self::at(), $move);
        $third  = LeaveAttachment::fromUpload($this->upload('ahmad-moussa-234.pdf', "%PDF-1.4\n"), self::at(), $move);
        self::assertSame(['portal/ahmad-moussa-234-08-12-2026-13-50-22-2.pdf', 'portal/ahmad-moussa-234-08-12-2026-13-50-22-3.pdf'], [$second?->store($folder), $third?->store($folder)]);
        self::assertSame("%PDF-1.7\nbody", file_get_contents($folder . '/ahmad-moussa-234-08-12-2026-13-50-22.pdf'));

        // Removed again when the request was not added.
        LeaveAttachment::remove($folder, 'portal/ahmad-moussa-234-08-12-2026-13-50-22-3.pdf');
        LeaveAttachment::remove($folder, 'portal/../.htaccess');
        self::assertFileDoesNotExist($folder . '/ahmad-moussa-234-08-12-2026-13-50-22-3.pdf');
        self::assertFileExists($folder . '/.htaccess');
    }

    public function testFilesAreKeptInASubfolderNobodyCanGuess(): void
    {
        // 1.3.51 (audit): .htaccess and web.config do nothing on nginx; the subfolder's name comes
        // from the site's secret. Files of earlier versions are moved into it.
        $vault = LeaveAttachment::vault($this->dir, 'site-secret');
        self::assertMatchesRegularExpression('~^' . preg_quote($this->dir, '~') . '/[0-9a-f]{32}$~', $vault);
        self::assertSame($vault, LeaveAttachment::vault($this->dir, 'site-secret'), 'the same every time');
        self::assertNotSame($vault, LeaveAttachment::vault($this->dir, 'another-secret'));
        self::assertSame($this->dir, LeaveAttachment::vault($this->dir, ''), 'no secret: the folder itself');

        file_put_contents($this->dir . '/note-08-12-2026-13-50-22.pdf', '%PDF-1.4');
        file_put_contents($this->dir . '/Not Ours.pdf', '%PDF-1.4');
        self::assertSame(1, LeaveAttachment::adopt($this->dir, $vault));
        self::assertFileExists($vault . '/note-08-12-2026-13-50-22.pdf');
        self::assertFileDoesNotExist($this->dir . '/note-08-12-2026-13-50-22.pdf');
        self::assertFileExists($this->dir . '/Not Ours.pdf', 'only the portal\'s own files');
        self::assertFileExists($vault . '/.htaccess');
        self::assertFileExists($vault . '/index.html');
        self::assertSame(0, LeaveAttachment::adopt($this->dir, $vault), 'nothing left to move');

        // Found in the vault, in the folder itself, or in the subfolder of an earlier secret.
        $name = 'note-08-12-2026-13-50-22.pdf';
        self::assertSame($vault . '/' . $name, LeaveAttachment::locate($this->dir, $vault, $name));
        self::assertSame($vault . '/' . $name, LeaveAttachment::locate($this->dir, LeaveAttachment::vault($this->dir, 'new-secret'), $name), 'the secret changed');
        self::assertNull(LeaveAttachment::locate($this->dir, $vault, 'other-08-12-2026-13-50-22.pdf'));
        self::assertNull(LeaveAttachment::locate($this->dir, $vault, '../' . $name), 'only a stored file\'s name');
        unlink($this->dir . '/Not Ours.pdf');
    }

    public function testAFileThatCannotBeMovedIsAnError(): void
    {
        $pdf = LeaveAttachment::fromUpload($this->upload('note.pdf', "%PDF-1.7\n"), self::at(), static fn (): bool => false);

        $this->expectException(\RuntimeException::class);
        $pdf?->store($this->dir . '/files');
    }

    public function testOnlyThePortalsOwnFilesAreGiven(): void
    {
        self::assertSame('note-2.pdf', LeaveAttachment::stored('portal/note-2.pdf'));

        foreach ([null, '', 'att/leave/2026/11/ticket.pdf', 'portal/../config.php', 'portal/Note.pdf', 'portal/a/b.pdf', 'portal/x.pdf.php', 'portal/.htaccess'] as $value) {
            self::assertNull(LeaveAttachment::stored($value), (string) $value);
        }
    }
}
