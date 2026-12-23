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

  var backups = document.getElementById('aib-file-backups');
  if (backups) {
    backups.querySelectorAll('.aib-diff-details').forEach(function (details) {
      var busy = false;
      var output = details.querySelector('[role=status]');
      details.addEventListener('toggle', async function () {
        if (!details.open) {
          output.textContent = '';
          return;
        }
        if (busy) return;
        busy = true;
        output.textContent = backups.dataset.loading;
        try {
          var response = await fetch(backups.dataset.url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            body: new URLSearchParams({
              action: 'ai_bridge_preview_backup', _wpnonce: backups.dataset.nonce, id: details.dataset.id
            })
          });
          var result = await response.json();
          if (!details.open) return;
          if (!response.ok || !result.success) {
            output.textContent = typeof result.data === 'string' ? result.data : backups.dataset.error;
          } else if (result.data.message) {
            output.textContent = result.data.message;
          } else {
            var pre = document.createElement('pre');
            pre.className = 'aib-diff';
            var kinds = { '+ ': 'add', '- ': 'del', '@@': 'hunk' };
            result.data.diff.split('\n').forEach(function (line) {
              var span = document.createElement('span');
              span.className = 'aib-diff-' + (kinds[line.slice(0, 2)] || 'ctx');
              span.textContent = line;
              pre.appendChild(span);
            });
            output.textContent = '';
            output.appendChild(pre);
          }
        } catch (error) {
          if (details.open) output.textContent = backups.dataset.error;
        } finally {
          busy = false;
        }
      });
    });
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
