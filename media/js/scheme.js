/**
 * Dark mode "Follow the site template" (1.3.16): many templates turn dark without marking the page
 * (no data-bs-theme / data-color-scheme "dark", which portal-scheme-template.css already follows).
 * This looks at what the template actually shows around the portal: the first background colour
 * behind it (or, when that is an image or transparent everywhere, the template's text colour). On a
 * dark background the portal root gets data-bt-dark, and portal-scheme-template.css turns it dark.
 * Checked again when the template switches (its own switch, Joomla's color-scheme event, the
 * device) and for content the page replaces itself (refresh.js, "bt:refreshed").
 * The report page (data-bt-report) always stays light.
 *
 * @license GNU General Public License version 2 or later
 */
(() => {
  'use strict';

  // "rgb(r, g, b)" / "rgba(r, g, b, a)" -> [r, g, b, a]; null when not a colour.
  const parse = (value) => {
    const m = /rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)/.exec(value || '');

    if (!m) {
      return null;
    }

    let a = m[4] === undefined ? 1 : parseFloat(m[4]);

    if (m[4] && m[4].endsWith('%')) {
      a /= 100;
    }

    return [Number(m[1]), Number(m[2]), Number(m[3]), a];
  };

  // WCAG relative luminance, 0 (black) to 1 (white).
  const luminance = ([r, g, b]) => {
    const c = [r, g, b].map((v) => {
      const s = v / 255;

      return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
  };

  // Is the template dark where the portal is? The first (mostly) opaque background colour of an
  // element around it decides; without one, light text means a dark page.
  const darkAround = (root) => {
    for (let el = root.parentElement; el; el = el.parentElement) {
      const bg = parse(getComputedStyle(el).backgroundColor);

      if (bg && bg[3] >= 0.5) {
        return luminance(bg) < 0.2;
      }
    }

    const text = parse(getComputedStyle(root.parentElement || document.documentElement).color);

    return text ? luminance(text) > 0.5 : false;
  };

  const apply = () => {
    document.querySelectorAll('[data-bt-root]:not([data-bt-report])').forEach((root) => {
      root.toggleAttribute('data-bt-dark', darkAround(root));
    });
  };

  apply();
  document.addEventListener('DOMContentLoaded', apply);
  window.addEventListener('load', apply);
  document.addEventListener('bt:refreshed', apply);
  document.addEventListener('joomla:color-scheme-change', apply);

  if (window.matchMedia) {
    const media = window.matchMedia('(prefers-color-scheme: dark)');

    if (media.addEventListener) {
      media.addEventListener('change', () => window.setTimeout(apply, 50));
    }
  }

  // The template's own dark/light switch: a class, style or data-* attribute on <html> or <body>.
  if (window.MutationObserver) {
    const observer = new MutationObserver(() => window.requestAnimationFrame(apply));

    [document.documentElement, document.body].forEach((el) => {
      if (el) {
        observer.observe(el, { attributes: true, attributeFilter: ['class', 'style', 'data-bs-theme', 'data-color-scheme', 'data-theme', 'data-mode'] });
      }
    });
  }
})();
