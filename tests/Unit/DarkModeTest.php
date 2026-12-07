<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Settings\Settings;
use BiotimePortal\Component\Biotime\Site\View\DarkMode;
use PHPUnit\Framework\TestCase;

/**
 * 1.3.15: dark mode of the portal pages. Every colour is a light-dark() pair in portal.css, and
 * Integration Settings → System → Dark mode picks the stylesheet that turns them dark.
 */
final class DarkModeTest extends TestCase
{
    private static function css(string $file): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2) . '/media/css/' . $file);
    }

    /** Light mode must look exactly as before: each pair's light colour is the colour used before. */
    public function testEveryLightValueIsTheColourUsedBefore(): void
    {
        $css   = self::css('portal.css');
        $start = strpos($css, '@supports (color: light-dark(#000, #fff))');
        self::assertNotFalse($start);
        $light = substr($css, 0, $start);
        $dark  = substr($css, $start);

        // Tokens on [data-bt-root].
        self::assertSame(1, preg_match('/\[data-bt-root\] \{(.*?)\n\}/s', $light, $root));
        self::assertSame(1, preg_match('/\[data-bt-root\] \{(.*?)\n  \}/s', $dark, $darkRoot));
        preg_match_all('/(--bt-[a-z0-9-]+):\s*light-dark\((.+?), (#[0-9a-f]{6})\);/', $darkRoot[1], $pairs, PREG_SET_ORDER);
        self::assertGreaterThan(25, \count($pairs));

        foreach ($pairs as [, $name, $before]) {
            self::assertMatchesRegularExpression('/' . preg_quote($name . ': ' . $before . ';', '/') . '/', $root[1], $name);
        }

        // Tones.
        preg_match_all('/\.bt-tone-([a-z]+) \{ --bt-tone: (#[0-9a-f]{6}); --bt-tone-soft: (#[0-9a-f]{6}); \}/', $light, $tones, PREG_SET_ORDER);
        self::assertCount(22, $tones);

        foreach ($tones as [, $name, $strong, $soft]) {
            self::assertStringContainsString(
                '.bt-tone-' . $name . ' { --bt-tone: light-dark(' . $strong . ', ',
                $dark,
                $name
            );
            self::assertMatchesRegularExpression('/\.bt-tone-' . $name . ' \{[^}]*--bt-tone-soft: light-dark\(' . $soft . ', #[0-9a-f]{6}\);/', $dark, $name . ' soft');
        }

        // Chart colours: the light value is the attribute's own colour.
        preg_match_all('/svg \[(fill|stroke)="(#[0-9a-f]{6})"\] \{ (fill|stroke): light-dark\((#[0-9a-f]{6}), #[0-9a-f]{6}\); \}/', $dark, $charts, PREG_SET_ORDER);
        self::assertNotEmpty($charts);

        foreach ($charts as [, $attr, $colour, $property, $before]) {
            self::assertSame($attr, $property);
            self::assertSame($colour, $before);
        }
    }

    /** No colour on the portal pages is left out of dark mode (the report page keeps its own). */
    public function testScreenRulesUseTokensNotFixedColours(): void
    {
        $css    = self::css('portal.css');
        $report = strpos($css, '/* Export PDF of the Manager Dashboard');
        $end    = strpos($css, '/* My Leaves and My Approvals');
        self::assertNotFalse($report);
        self::assertNotFalse($end);
        $start  = strpos($css, '/* Page heading row');
        $screen = substr($css, $start, $report - $start) . substr($css, $end, strpos($css, '/* The report\'s own page') - $end)
            . substr($css, strpos($css, '/* Page opened with older data'), strpos($css, '/*' . "\n" . ' * Dark mode') - strpos($css, '/* Page opened with older data'));

        // Allowed: white text on the primary buttons, shadows (rgba) and the field icon (data: URI).
        $screen = (string) preg_replace(['/color: #fff;/', '/rgba\([^)]*\)/', '/url\("data:[^"]*"\)/'], '', $screen);
        self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,6}\b/', $screen);
    }

    public function testTheReportAndThePrintStayLight(): void
    {
        foreach (['portal-scheme-template.css', 'portal-scheme-device.css'] as $file) {
            $css = self::css($file);
            self::assertStringContainsString('[data-bt-root]:not([data-bt-report])', $css, $file);
            self::assertStringContainsString('@supports (color: light-dark(#000, #fff))', $css, $file);
            self::assertStringContainsString('color-scheme: dark;', $css, $file);
        }

        self::assertStringContainsString('prefers-color-scheme: dark', self::css('portal-scheme-device.css'));
        self::assertStringContainsString(':is([data-bs-theme="dark"], [data-color-scheme="dark"])', self::css('portal-scheme-template.css'));
        // 1.3.16: templates that turn dark without marking the page (scheme.js sets data-bt-dark).
        self::assertStringContainsString('[data-bt-root][data-bt-dark]:not([data-bt-report])', self::css('portal-scheme-template.css'));
        $js = self::css('../js/scheme.js');
        self::assertStringContainsString("'[data-bt-root]:not([data-bt-report])'", $js, 'the report page is never marked dark');
        self::assertStringContainsString("toggleAttribute('data-bt-dark'", $js);
        // Light by default, also when the template's own color-scheme is dark and Dark mode is Off.
        self::assertMatchesRegularExpression('/\[data-bt-root\] \{[^}]*color-scheme: light;/s', self::css('portal.css'));
    }

    public function testTheSettingChoosesTheStylesheet(): void
    {
        self::assertSame('com_biotime.portal.scheme.template', DarkMode::asset('template'));
        self::assertSame('com_biotime.portal.scheme.device', DarkMode::asset('device'));
        self::assertNull(DarkMode::asset('off'));

        self::assertSame('template', (new Settings())->darkMode(), 'default: follow the site template');
        self::assertSame('device', (new Settings(['dark_mode' => 'device']))->darkMode());
        self::assertSame('off', (new Settings(['dark_mode' => 'off']))->darkMode());
        self::assertSame('template', (new Settings(['dark_mode' => 'night']))->darkMode());

        $assets = json_decode(self::css('../joomla.asset.json'), true, 512, JSON_THROW_ON_ERROR);
        $names  = array_column($assets['assets'], null, 'name');

        foreach (['template', 'device'] as $mode) {
            self::assertSame(['com_biotime.portal'], $names[DarkMode::asset($mode)]['dependencies'] ?? null, $mode);
        }

        self::assertSame('script', $names['com_biotime.scheme']['type'] ?? null, 'scheme.js (Follow the site template)');
    }
}
