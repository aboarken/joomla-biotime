/**
 * Filter bars of the portal pages (forms marked data-bt-filters) have no Search button:
 *  - choosing an option in a list (month, year, status, health, location) applies it at once;
 *  - choosing a month or year clears the From and To dates;
 *  - a new month, year, From or To date clears the Status (the chosen card);
 *  - a date is applied when it is chosen in the date picker (datepicker.js) or cleared; without
 *    JavaScript it is typed as DD/MM/YYYY.
 * A filter change always starts again at page 1 (the form does not send "page").
 * Without JavaScript the bar's own "Show" button (hidden by this script) submits it.
 *
 * @license GNU General Public License version 2 or later
 */
(() => {
  'use strict';

  const submit = (form) => {
    if (form.dataset.btSubmitting === '1') {
      return;
    }

    form.dataset.btSubmitting = '1';
    form.setAttribute('aria-busy', 'true');

    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    } else {
      form.submit();
    }
  };

  // A new month, year or date starts again with every day: the chosen card (Status) is cleared.
  const resetStatus = (form) => {
    const status = form.querySelector('select[name="status"]');

    if (status) {
      status.value = '';
    }
  };

  const init = (form) => {
    form.querySelectorAll('.bt-toolbar-submit').forEach((el) => {
      el.hidden = true;
    });

    form.querySelectorAll('select').forEach((field) => {
      field.addEventListener('change', () => {
        // A month or year replaces the From – To dates (data-bt-range).
        if (field.name === 'mo' || field.name === 'y') {
          form.querySelectorAll('input[data-bt-range]').forEach((input) => {
            input.value = '';
          });
          resetStatus(form);
        }

        submit(form);
      });
    });

    form.querySelectorAll('input[pattern]').forEach((field) => {
      const initial = field.value;

      field.addEventListener('change', () => {
        if (field.value !== initial && (field.value === '' || field.checkValidity())) {
          if (field.name === 'from' || field.name === 'to') {
            resetStatus(form);
          }

          submit(form);
        }
      });
    });

    // Date picker fields (datepicker.js) use Enter to open the calendar.
    form.querySelectorAll('input:not([data-bt-datepicker])').forEach((input) => {
      input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.isComposing) {
          event.preventDefault();
          submit(form);
        }
      });
    });
  };

  // Each element once; again for the new content when the page updates itself (refresh.js, 1.2.6).
  const start = () => document.querySelectorAll('form[data-bt-filters]').forEach((el) => {
    if (el.dataset.btFiltersReady !== '1') {
      el.dataset.btFiltersReady = '1';
      init(el);
    }
  });

  document.addEventListener('bt:refreshed', start);

  // An open list of a filter is drawn by the browser above the whole page, also above the site's
  // menu, and no style can put the menu in front of it. When the pointer leaves the filter bar
  // (e.g. to open the site menu), the open list is closed, so it never covers the menu (1.3.9).
  document.addEventListener('mouseover', (event) => {
    const select = document.activeElement;
    const form = select && select.tagName === 'SELECT' ? select.closest('form[data-bt-filters]') : null;

    if (form && !form.contains(event.target)) {
      select.blur();
    }
  }, { passive: true });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
