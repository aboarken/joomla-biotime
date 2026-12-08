/**
 * Leave request details on My Leaves and My Approvals (1.3.21): each request's ID is a button that
 * opens and closes its details in the row under it (Left and Back, applied, reason, attachment,
 * remark). They start closed; without JavaScript they stay open and the ID does nothing. The row
 * itself stays (closed, it is only the line between two requests).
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

  // Each button once; again for the new content when the page updates itself (refresh.js).
  const start = () => document.querySelectorAll('button.bt-leave-id').forEach((el) => {
    if (el.dataset.btLeaveReady !== '1') {
      el.dataset.btLeaveReady = '1';
      init(el);
    }
  });

  document.addEventListener('bt:refreshed', start);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
