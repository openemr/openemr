/**
 * Place the layout editor's extra-field panel inside the viewport.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

function oeLayoutExtPlace(panel, anchor, viewportWidth, topOf) {
    // Never widen the panel past the viewport. A floor of 240px pushed it off a narrow screen.
    var width = viewportWidth;
    panel.style.width = Math.min(750, width) + 'px';
    panel.style.maxWidth = width + 'px';
    panel.style.boxSizing = 'border-box';
    panel.style.overflow = 'auto';
    var scrollX = window.pageXOffset || document.documentElement.scrollLeft || 0;
    var x = scrollX + width - panel.offsetWidth;
    if (x < scrollX) {
        x = scrollX;
    }
    var y = topOf(anchor) + anchor.offsetHeight;
    var viewH = window.innerHeight || document.body.clientHeight;
    var scrollY = window.pageYOffset || document.documentElement.scrollTop || 0;
    var bar = document.querySelector('.fixed-top');
    var clearance = 8;
    if (bar) {
        clearance = Math.max(8, Math.round(bar.getBoundingClientRect().bottom) + 8);
    }
    // Keep the height inside the space below the toolbar.
    var available = Math.max(0, viewH - clearance - 8);
    if (panel.getAttribute('data-oe-z') === null) {
        panel.setAttribute('data-oe-z', panel.style.zIndex || '');
    }
    if (available < 120) {
        // Too little room below the toolbar to use the panel. Lay it over the toolbar
        // inside the viewport instead of pushing it off screen.
        clearance = 8;
        available = Math.max(0, viewH - clearance - 8);
        panel.style.zIndex = '1040';
    } else {
        panel.style.zIndex = panel.getAttribute('data-oe-z');
    }
    panel.style.maxHeight = available + 'px';
    var panelH = panel.offsetHeight || 200;
    if (y + panelH > scrollY + viewH - 8) {
        y = Math.max(scrollY + clearance, scrollY + viewH - 8 - panelH);
    }
    if (y < scrollY + clearance) {
        y = scrollY + clearance;
    }
    return { x: x, y: y };
}
