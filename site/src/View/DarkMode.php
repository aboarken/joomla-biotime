<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\View;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\WebAsset\WebAssetManager;

/**
 * Dark mode of the portal pages (Integration Settings → System → Dark mode, 1.3.15). The portal's
 * colours are light-dark() pairs (portal.css); this adds the stylesheet that says when they turn
 * dark: with the site template (portal-scheme-template.css, and scheme.js for templates that turn
 * dark without marking the page, 1.3.16) or with the device (portal-scheme-device.css). Off adds
 * none, so the pages stay light.
 */
final class DarkMode
{
    public static function use(WebAssetManager $assets, string $mode): void
    {
        $asset = self::asset($mode);

        if ($asset !== null) {
            $assets->useStyle($asset);
        }

        if ($mode === 'template') {
            $assets->useScript('com_biotime.scheme');
        }
    }

    /** The web asset for $mode (a Settings::DARK_MODES value); null for Off. */
    public static function asset(string $mode): ?string
    {
        return match ($mode) {
            'template', 'device' => 'com_biotime.portal.scheme.' . $mode,
            default              => null,
        };
    }
}
