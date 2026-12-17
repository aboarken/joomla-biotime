/**
 * Filter bars of the portal pages (forms marked data-bt-filters) have no Search button:
 *  - choosing an option in a list (month, year, status, health, location) applies it at once;
 *  - choosing a month or year clears the From and To dates;
 *  - a new month, year, From or To date clears the Status (the chosen card);
 *  - a date is applied when it is chosen in the date picker (datepicker.js) or cleared; without
 *    JavaScript it is typed as DD-MM-YYYY;
 *  - choosing a From date sets To one month on (the day before the same date next month, at most
 *    today, 1.3.14); choosing a To date keeps From.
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

  // DD-MM-YYYY (datepicker.js; "/" is still read) <-> Date.
  const pad = (n) => String(n).padStart(2, '0');
  const parseDate = (value) => {
    const m = /^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$/.exec(value.trim());
    const d = m ? new Date(Number(m[3]), Number(m[2]) - 1, Number(m[1])) : null;

    return d && d.getDate() === Number(m[1]) ? d : null;
  };
  const formatDate = (d) => `${pad(d.getDate())}-${pad(d.getMonth() + 1)}-${d.getFullYear()}`;

  // One month from $from: 01-11 -> 30-11, 05-11 -> 04-12; when next month has no such day
  // (31-01), its last day (28-02). Never after today.
  const monthOn = (from) => {
    const same = new Date(from.getFullYear(), from.getMonth() + 1, from.getDate());
    const end = same.getDate() === from.getDate()
      ? new Date(from.getFullYear(), from.getMonth() + 1, from.getDate() - 1)
      : new Date(from.getFullYear(), from.getMonth() + 2, 0);
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());

    return end > today ? today : end;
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

          // A new From date: To becomes one month on. A new To date keeps From.
          const to = field.name === 'from' ? form.querySelector('input[name="to"]') : null;
          const from = to ? parseDate(field.value) : null;

          if (from) {
            const end = monthOn(from);

            to.value = formatDate(end < from ? from : end);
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

  // Export columns (1.3.39): Select all / Unselect all tick or untick the checkbox above every
  // column of the Manager Dashboard's table. Without JavaScript the buttons stay hidden.
  const initColumns = () => {
    document.querySelectorAll('[data-bt-cols-bar]').forEach((bar) => {
      if (bar.dataset.btReady === '1') {
        return;
      }

      bar.dataset.btReady = '1';
      bar.hidden = false;
      bar.querySelectorAll('button[data-bt-cols]').forEach((button) => {
        button.addEventListener('click', () => {
          const on = button.dataset.btCols === 'all';

          document.querySelectorAll('input[name="cols[]"][form="bt-export-form"]').forEach((box) => {
            box.checked = on;
          });
        });
      });
    });
  };

  document.addEventListener('bt:refreshed', initColumns);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initColumns);
  } else {
    initColumns();
  }
})();
