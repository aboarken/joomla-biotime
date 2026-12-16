/**
 * Leave request details on My Leaves, My Approvals and the Leaves Dashboard (1.3.21; again since
 * 1.3.37): each request's ID is a button that opens and closes its details in the row under it
 * (punches, applied, reason, attachment, decision remark). They start closed; without JavaScript
 * they stay open and the ID does nothing. The row itself stays (closed, it is only the line
 * between two requests). The Request Leave form's
 * Whole days / Specific time choice and attachment check, below.
 *
 * @license GNU General Public License version 2 or later
 */
(() => {
  'use strict';

  const init = (button) => {
    const details = document.getElementById(button.getAttribute('aria-controls') || '');

    if (!details) {
      return;
    }

    const show = (open) => {
      details.hidden = !open;
      button.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    show(false);
    button.addEventListener('click', () => show(details.hidden));
  };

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

  // Each button and form once; again for the new content when the page updates itself (refresh.js).
  const start = () => {
    document.querySelectorAll('button.bt-leave-id').forEach((el) => {
      if (el.dataset.btLeaveReady !== '1') {
        el.dataset.btLeaveReady = '1';
        init(el);
      }
    });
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
