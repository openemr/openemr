/**
 * Open the layout statement from an encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

(function () {
  var node = document.getElementById('lbf-statements-toolbar');
  if (!node) {
    return;
  }
  var cfg;
  try {
    cfg = JSON.parse(node.getAttribute('data-config') || '');
  } catch (e) {
    return;
  }
  if (!cfg || !Array.isArray(cfg.items)) {
    return;
  }
  var label = cfg.label || '';
  cfg.items.forEach(function (item) {
    var holder = document.getElementById(item.holder);
    if (!holder) {
      return;
    }
    var bar = holder.querySelector('.form_header_controls');
    if (!bar || bar.querySelector('.lbf-stmt-btn')) {
      return;
    }
    var a = document.createElement('a');
    a.className = 'btn btn-text btn-sm lbf-stmt-btn';
    a.href = item.url;
    a.title = label;
    a.textContent = label;
    a.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
        return;
      }
      if (top.restoreSession) {
        top.restoreSession();
      }
      if (typeof top.navigateTab === 'function') {
        e.preventDefault();
        top.navigateTab(item.url, 'mod', function () {
          if (typeof top.activateTabByName === 'function') {
            top.activateTabByName('mod', true);
          }
        });
      }
    });
    bar.appendChild(a);
  });
})();
