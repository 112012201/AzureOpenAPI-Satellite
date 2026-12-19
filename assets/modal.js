/* ==========================================================================
   Shared modal motion + pagination for the announcement and cookie dialogs.

   Both dialogs animate like the node-latency tip: the primary-colour sheet
   fades in from below, wipes vertically to reveal the content; closing is the
   reverse (colour sweeps over the content, then the panel fades out). The CSS
   in assets/app.css owns the 420ms keyframes; this file adds the state classes
   and waits the same 420ms before hiding.

   Oversized content is split into viewport-fitting pages by measured height.
   Page controls only appear when there is more than one page, and turning a
   page uses a vertical surface/submerge transition.
   ========================================================================== */
(function (window, document) {
  'use strict';

  var MOTION_MS = 420; // 120ms fade/rise + 300ms colour sweep in app.css
  var PAGE_SETTLE_MS = 240; // longest page-turn keyframe (220ms) + one frame
  var REDUCED = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

  function toArray(list) {
    var out = [];
    for (var i = 0; i < list.length; i++) { out.push(list[i]); }
    return out;
  }

  function isHeading(node) {
    return !!(node && node.nodeType === 1 && /^H[1-6]$/.test(node.tagName));
  }

  function Pager(root) {
    var content = root ? root.querySelector('[data-modal-content]') : null;
    var nav = root ? root.querySelector('[data-pager]') : null;
    if (!content || !nav) { return; }
    this.ok = true;
    this.root = root;
    this.content = content;
    this.nav = nav;
    this.prev = nav.querySelector('[data-pager-prev]');
    this.next = nav.querySelector('[data-pager-next]');
    this.status = nav.querySelector('[data-pager-status]');
    this.blocks = [];
    for (var i = 0; i < content.childNodes.length; i++) {
      var node = content.childNodes[i];
      if (node.nodeType === 1 || (node.nodeType === 3 && /\S/.test(node.nodeValue || ''))) {
        this.blocks.push(node);
      }
    }
    this.pagesHost = null;
    this.pages = [];
    this.index = 0;
    this.busy = false;
    this.timer = null;
    var self = this;
    if (this.prev) {
      this.prev.addEventListener('click', function () { self.go(self.index - 1); });
    }
    if (this.next) {
      this.next.addEventListener('click', function () { self.go(self.index + 1); });
    }
  }

  Pager.prototype.visible = function () {
    if (!this.ok || this.root.hasAttribute('hidden')) { return false; }
    return this.content.clientHeight > 0;
  };

  Pager.prototype.layout = function () {
    if (!this.visible()) { return; }
    var content = this.content;
    var i;
    if (this.timer !== null) { window.clearTimeout(this.timer); this.timer = null; }
    this.busy = false;
    this.index = 0;
    this.pages = [];
    // Keep the pager in flow while measuring: when it appears on a paged modal it
    // takes height from the panel, and measuring without it made pages overflow.
    this.nav.removeAttribute('hidden');
    for (i = 0; i < this.blocks.length; i++) { content.appendChild(this.blocks[i]); }
    if (this.pagesHost && this.pagesHost.parentNode) { this.pagesHost.parentNode.removeChild(this.pagesHost); }
    this.pagesHost = null;
    content.classList.remove('is-paged');
    content.style.height = '';

    // Measure the real available body height while all blocks are in normal flow.
    var overflow = content.scrollHeight > content.clientHeight + 1;
    var available = content.clientHeight;
    var host = document.createElement('div');
    host.className = 'modal-pages';
    this.pagesHost = host;
    content.appendChild(host);
    if (overflow) {
      content.classList.add('is-paged');
      content.style.height = available + 'px';
    }

    // Keep headings with the block that follows, so a page never ends on an
    // orphaned heading such as '二、风险提示'.
    var groups = [];
    for (i = 0; i < this.blocks.length; i++) {
      var block = this.blocks[i];
      if (isHeading(block)) {
        var group = [block];
        while (i + 1 < this.blocks.length && isHeading(this.blocks[i + 1])) {
          i++;
          group.push(this.blocks[i]);
        }
        if (i + 1 < this.blocks.length) {
          i++;
          group.push(this.blocks[i]);
        }
        groups.push(group);
      } else {
        groups.push([block]);
      }
    }
    var page = document.createElement('div');
    page.className = 'modal-page';
    host.appendChild(page);
    for (i = 0; i < groups.length; i++) {
      var groupNodes = groups[i];
      var g;
      for (g = 0; g < groupNodes.length; g++) { page.appendChild(groupNodes[g]); }
      if (overflow && page.childNodes.length > groupNodes.length && page.scrollHeight > page.clientHeight + 1) {
        for (g = 0; g < groupNodes.length; g++) { page.removeChild(groupNodes[g]); }
        page = document.createElement('div');
        page.className = 'modal-page';
        host.appendChild(page);
        for (g = 0; g < groupNodes.length; g++) { page.appendChild(groupNodes[g]); }
      }
    }
    this.pages = toArray(host.querySelectorAll('.modal-page'));
    if (this.pages.length < 2) {
      content.classList.remove('is-paged');
      content.style.height = '';
      this.pages = [];
      this.nav.setAttribute('hidden', 'hidden');
      return;
    }
    for (i = 1; i < this.pages.length; i++) { this.pages[i].hidden = true; }
    this.update();
  };

  Pager.prototype.update = function () {
    if (this.status) { this.status.textContent = (this.index + 1) + ' / ' + this.pages.length; }
    if (this.prev) { this.prev.disabled = this.index <= 0; }
    if (this.next) { this.next.disabled = this.index >= this.pages.length - 1; }
  };

  Pager.prototype.go = function (index) {
    if (!this.ok || this.busy || index < 0 || index >= this.pages.length || index === this.index) { return; }
    var from = this.pages[this.index];
    var to = this.pages[index];
    var back = index < this.index;
    this.index = index;
    this.update();
    if (!this.pagesHost) { return; }
    if (REDUCED) {
      from.hidden = true;
      to.hidden = false;
      return;
    }
    this.busy = true;
    if (back) { this.pagesHost.classList.add('is-back'); } else { this.pagesHost.classList.remove('is-back'); }
    to.hidden = false;
    to.classList.remove('modal-page--leave');
    to.classList.add('modal-page--enter');
    from.classList.remove('modal-page--enter');
    from.classList.add('modal-page--leave');
    var self = this;
    this.timer = window.setTimeout(function () {
      self.timer = null;
      self.busy = false;
      from.hidden = true;
      from.classList.remove('modal-page--leave');
      to.classList.remove('modal-page--enter');
      self.pagesHost.classList.remove('is-back');
    }, PAGE_SETTLE_MS);
  };

  window.SatApiModal = {
    motionMs: MOTION_MS,
    reducedMotion: REDUCED
  };
  window.SatApiPager = {
    create: function (root) {
      var pager = new Pager(root);
      return pager.ok ? pager : null;
    }
  };
}(window, document));
