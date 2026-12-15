/**
 * The Request Leave form on My Leaves: the Whole day / Specific time choice and the attachment
 * check. (1.3.21 to 1.3.29 also opened a request's details from its Leave ID; since 1.3.30 every
 * detail is shown on the request's card.)
 *
 * @license GNU General Public License version 2 or later
 */
(() => {
  'use strict';

  /*
   * Request Leave (1.3.21): Whole days shows From and To date; Specific time shows one date and
   * both times. The other choice's fields are hidden and disabled (not required, not sent). The
   * attachment is checked as soon as it is chosen: a .pdf of at most 1 MB.
   */
  const initForm = (form) => {
    const parts = form.querySelectorAll('[data-bt-span]');
    const radios = form.querySelectorAll('input[name="span"]');

    const show = () => {
      const chosen = form.querySelector('input[name="span"]:checked');
      const mode = chosen ? chosen.value : 'days';

      parts.forEach((part) => {
        const off = part.dataset.btSpan !== mode;
        part.hidden = off;
        part.querySelectorAll('input, select, textarea').forEach((field) => {
          field.disabled = off;
        });
      });
    };

    radios.forEach((radio) => radio.addEventListener('change', show));
    show();

    const file = form.querySelector('input[type="file"][name="attachment"]');

    if (file) {
      file.addEventListener('change', () => {
        const chosen = file.files && file.files[0];
        let problem = '';

        if (chosen) {
          if (!/\.pdf$/i.test(chosen.name)) {
            problem = file.dataset.badFile || 'PDF only';
          } else if (chosen.size > Number(file.dataset.max || 1048576)) {
            problem = file.dataset.tooBig || 'Too big';
          }
        }

        file.setCustomValidity(problem);

        if (problem !== '') {
          file.reportValidity();
        }
      });
    }
  };

  // Each form once; again for the new content when the page updates itself (refresh.js).
  const start = () => {
    document.querySelectorAll('form.bt-request-form').forEach((el) => {
      if (el.dataset.btLeaveReady !== '1') {
        el.dataset.btLeaveReady = '1';
        initForm(el);
      }
    });
  };

  document.addEventListener('bt:refreshed', start);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
