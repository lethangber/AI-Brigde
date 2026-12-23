(function () {
  'use strict';

  function purgeForeignNotices() {
    var root = document.getElementById('wpbody-content');
    if (!root) return;
    var nodes = root.querySelectorAll('.notice, .updated, .error, .update-nag, .e-notice, #message');
    nodes.forEach(function (node) {
      if (!node.classList.contains('aib-notice') && !node.closest('.aib-notice')) {
        node.remove();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', purgeForeignNotices);
  } else {
    purgeForeignNotices();
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.getAttribute) return;
    var message = form.getAttribute('data-confirm');
    if (message && !window.confirm(message)) {
      event.preventDefault();
    }
  });
})();
