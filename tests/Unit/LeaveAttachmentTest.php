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

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'spaces and dashes' => ['Ahmad Moussa -- 234.pdf', 'ahmad-moussa-234.pdf'];
        yield 'upper case' => ['Ahmad Moussa GDF2.pdf', 'ahmad-moussa-gdf2.pdf'];
        yield 'extension in capitals' => ['Medical_Report (1).PDF', 'medical-report-1.pdf'];
        yield 'a path from the browser' => ['C:\\Users\\a\\Desktop\\Note.pdf', 'note.pdf'];
        yield 'dots in the name' => ['note.v2.final.pdf', 'note-v2-final.pdf'];
        yield 'Arabic only' => ['تقرير طبي.pdf', 'attachment.pdf'];
        yield 'mixed' => ['تقرير Ahmad 12.pdf', 'ahmad-12.pdf'];
    }

    #[DataProvider('names')]
    public function testTheNameIsLowerCaseWithDashesOnly(string $original, string $expected): void
    {
        self::assertSame($expected, LeaveAttachment::fileName($original));
    }

    public function testALongNameIsShortenedToFitZKBioTimesColumn(): void
    {
        $name = LeaveAttachment::fileName(str_repeat('a', 200) . '.pdf');

        self::assertSame(64, \strlen($name));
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
        self::assertNull(LeaveAttachment::fromUpload([]));
        self::assertNull(LeaveAttachment::fromUpload(['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]));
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
            LeaveAttachment::fromUpload($this->upload($name, $content, $error));
            self::fail('accepted');
        } catch (LeaveActionException $e) {
            self::assertSame($kind, $e->getKind());
        }
    }

    public function testAPdfIsStoredUnderAFreeNameInAFolderClosedToTheWeb(): void
    {
        $move   = static fn (string $from, string $to): bool => rename($from, $to);
        $folder = $this->dir . '/files/attendance';

        $first = LeaveAttachment::fromUpload($this->upload('Ahmad Moussa -- 234.pdf', "%PDF-1.7\nbody"), $move);
        self::assertNotNull($first);
        self::assertSame('portal/ahmad-moussa-234.pdf', $first->store($folder));
        self::assertSame("%PDF-1.7\nbody", file_get_contents($folder . '/ahmad-moussa-234.pdf'));

        foreach (['.htaccess' => 'Require all denied', 'web.config' => '<deny users="*" />', 'index.html' => '<title>'] as $file => $text) {
            self::assertStringContainsString($text, (string) file_get_contents($folder . '/' . $file), $file);
        }

        // The same name again: "-2", then "-3"; the first file is kept.
        $second = LeaveAttachment::fromUpload($this->upload('AHMAD moussa 234.pdf', "%PDF-1.4\n"), $move);
        $third  = LeaveAttachment::fromUpload($this->upload('ahmad-moussa-234.pdf', "%PDF-1.4\n"), $move);
        self::assertSame(['portal/ahmad-moussa-234-2.pdf', 'portal/ahmad-moussa-234-3.pdf'], [$second?->store($folder), $third?->store($folder)]);
        self::assertSame("%PDF-1.7\nbody", file_get_contents($folder . '/ahmad-moussa-234.pdf'));

        // Removed again when the request was not added.
        LeaveAttachment::remove($folder, 'portal/ahmad-moussa-234-3.pdf');
        LeaveAttachment::remove($folder, 'portal/../.htaccess');
        self::assertFileDoesNotExist($folder . '/ahmad-moussa-234-3.pdf');
        self::assertFileExists($folder . '/.htaccess');
    }

    public function testAFileThatCannotBeMovedIsAnError(): void
    {
        $pdf = LeaveAttachment::fromUpload($this->upload('note.pdf', "%PDF-1.7\n"), static fn (): bool => false);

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
