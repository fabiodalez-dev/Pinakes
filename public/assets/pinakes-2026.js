/*
 * Pinakes 2026 frontend behaviour, shared by every public page.
 *
 *  - Card tone: each card's panel is tinted from its cover's average colour,
 *    mixed towards white, as in the design. A cover from another origin taints
 *    the canvas; that card keeps the neutral default.
 *  - Wishlist hearts: signed in, a heart toggles the book in the wishlist
 *    through the same endpoint the book page uses; signed out, it leads to
 *    the login page. window.PK carries the state (see layout.php).
 *
 * Cards added later (the catalogue's AJAX refresh) are picked up through the
 * `pinakes:catalog-grid-updated` event and a MutationObserver.
 */
(function () {
  'use strict';
  var PK = window.PK || {};
  var wished = new Set((PK.wish || []).map(String));
  var canvas = null;
  var coverEncoder = typeof TextEncoder === 'function' ? new TextEncoder() : null;

  function placeholderTone(title) {
    if (!coverEncoder) return 0;
    var bytes = coverEncoder.encode(title.trim()), index = 0;
    for (var i = 0; i < bytes.length; i++) index = (index * 31 + bytes[i]) % 4;
    return index;
  }

  function blankCovers(root) {
    (root || document).querySelectorAll('.pk-book__blank').forEach(function (cover) {
      var title = cover.querySelector('.pk-book__blank-title');
      if (!title) return;
      if (!cover.dataset.pkCoverStyled) {
        cover.dataset.pkCoverStyled = '1';
        cover.classList.add('pk-book__blank--tone-' + placeholderTone(title.textContent));
      }
      var image = cover.parentElement.querySelector('img');
      var panel = cover.closest('.pk-card__panel');
      if (panel && !panel.dataset.pkBlankToned && (!image || image.classList.contains('is-missing'))) {
        panel.dataset.pkBlankToned = '1';
        panel.style.setProperty('--pk-tone', 'color-mix(in srgb, ' + getComputedStyle(cover).backgroundColor + ' 16%, white)');
      }
    });
  }

  function tone(img) {
    var panel = img.closest('[data-pk-tone-target]') || img.closest('.pk-card__panel');
    if (!panel || !img.naturalWidth) return;
    try {
      canvas = canvas || document.createElement('canvas');
      canvas.width = 8; canvas.height = 8;
      var ctx = canvas.getContext('2d', { willReadFrequently: true });
      ctx.drawImage(img, 0, 0, 8, 8);
      var d = ctx.getImageData(0, 0, 8, 8).data, r = 0, g = 0, b = 0, n = 0;
      for (var i = 0; i < d.length; i += 4) { r += d[i]; g += d[i + 1]; b += d[i + 2]; n++; }
      r = Math.round(r / n); g = Math.round(g / n); b = Math.round(b / n);
      var mix = function (c) { return Math.round(c * 0.16 + 255 * 0.84); };
      panel.style.setProperty('--pk-tone', 'rgb(' + mix(r) + ',' + mix(g) + ',' + mix(b) + ')');
    } catch (e) { /* cross-origin cover: keep the default tone */ }
  }

  function toneAll(root) {
    (root || document).querySelectorAll('img[data-pk-tone]').forEach(function (img) {
      if (img.dataset.pkToned) return;
      img.dataset.pkToned = '1';
      var missing = function () { img.classList.add('is-missing'); blankCovers(img.parentElement); };
      if (img.complete) {
        if (img.naturalWidth) tone(img); else missing();
      } else {
        img.addEventListener('load', function () { tone(img); }, { once: true });
        img.addEventListener('error', missing, { once: true });
      }
    });
  }

  // The state is carried by aria-pressed alone: the accessible name stays
  // "Aggiungi ai preferiti" (a toggle whose name flipped as well would be
  // announced as "Nei preferiti, not pressed"). Only the hover tooltip
  // follows the state.
  function paint(btn, on) {
    btn.classList.toggle('is-on', on);
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    if (PK.wishOff) btn.setAttribute('aria-label', PK.wishOff);
    var tip = on ? (PK.wishOn || '') : (PK.wishOff || '');
    if (tip) btn.title = tip;
  }

  function hearts(root) {
    (root || document).querySelectorAll('[data-pk-wish]').forEach(function (btn) {
      if (btn.dataset.pkBound) return;
      btn.dataset.pkBound = '1';
      paint(btn, wished.has(btn.dataset.pkWish));
    });
  }

  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-pk-wish]');
    if (!btn) return;
    ev.preventDefault();
    ev.stopPropagation();
    if (!PK.logged) {
      if (PK.login) window.location.href = PK.login;
      return;
    }
    var id = btn.dataset.pkWish;
    btn.disabled = true;
    fetch((window.BASE_PATH || '') + '/api/user/wishlist/toggle', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ csrf_token: PK.csrf || '', libro_id: id })
    }).then(function (r) { if (!r.ok) throw new Error('wishlist'); return r.json(); })
      .then(function (data) {
        var on = !!data.favorite;
        if (on) wished.add(id); else wished.delete(id);
        document.querySelectorAll('[data-pk-wish="' + id + '"]').forEach(function (b) { paint(b, on); });
        document.dispatchEvent(new CustomEvent('pinakes:wishlist-changed', { detail: { id: id, favorite: on } }));
      })
      .catch(function () {
        if (window.SwalApp && window.SwalApp.error) window.SwalApp.error(undefined, PK.wishError || '');
      })
      .finally(function () { btn.disabled = false; });
  });

  // Catalogue facets are links styled as checkboxes: tell assistive tech
  // they are toggle buttons and which ones are on, as the look does.
  function facetStates(root) {
    var opts = (root || document).querySelectorAll('.filter-options .filter-option');
    for (var i = 0; i < opts.length; i++) {
      var o = opts[i];
      if (o.tagName === 'A' && !o.hasAttribute('role')) o.setAttribute('role', 'button');
      o.setAttribute('aria-pressed', o.classList.contains('active') ? 'true' : 'false');
    }
  }
  // A link with role=button answers Space as well as Enter.
  document.addEventListener('keydown', function (ev) {
    var t = ev.target;
    if ((ev.key === ' ' || ev.key === 'Spacebar') && t && t.matches && t.matches('.filter-options a.filter-option[role="button"]')) {
      ev.preventDefault();
      t.click();
    }
  });

  function scan(root) { blankCovers(root); toneAll(root); hearts(root); facetStates(root); }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { scan(); });
  else scan();
  document.addEventListener('pinakes:catalog-grid-updated', function () { scan(); });
  if ('MutationObserver' in window) {
    // Many insertions in a row (a re-rendered grid, a third-party widget)
    // collapse into a single scan on the next frame.
    var pending = false;
    var flush = function () { pending = false; scan(); };
    new MutationObserver(function (list) {
      if (pending) return;
      for (var i = 0; i < list.length; i++) {
        if (list[i].addedNodes.length) {
          pending = true;
          if (window.requestAnimationFrame) window.requestAnimationFrame(flush); else setTimeout(flush, 16);
          return;
        }
      }
    }).observe(document.documentElement, { childList: true, subtree: true });
  }
  window.PinakesDesign = { scan: scan };
})();

/* Catalogue: facet finders filter their lists as you type (also
   after the AJAX refresh re-renders it), and Grid / List switches the view,
   remembered per visitor. */
(function () {
  'use strict';
  function applyFilter(input) {
    var list = document.getElementById(input.getAttribute('data-pk-filter-list'));
    if (!list) return;
    // A list the server already searched (accents, order of the words) is shown whole.
    var words = input.hasAttribute('data-pk-filter-remote') ? [] : fold(input.value).split(/[\s,]+/).filter(Boolean);
    list.querySelectorAll('.filter-option').forEach(function (opt) {
      var name = fold(optionName(opt));
      opt.classList.toggle('is-filtered-out', !words.every(function (word) { return name.indexOf(word) !== -1; }));
    });
    if (typeof window.updateFacetOverflowCue === 'function') window.updateFacetOverflowCue(list);
  }
  // Same reading as the server's search: every word, in any order, no accents.
  function fold(text) {
    return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  }
  // The name only: the option also holds its book count
  // (.count-badge), which must not match a typed number.
  function optionName(opt) {
    if (opt.title) return opt.title;
    var name = '';
    opt.childNodes.forEach(function (node) {
      if (node.nodeType === 1 && node.classList.contains('count-badge')) return;
      name += node.textContent;
    });
    return name;
  }
  document.addEventListener('input', function (ev) {
    if (ev.target.matches && ev.target.matches('[data-pk-filter-list]')) applyFilter(ev.target);
  });
  document.addEventListener('pinakes:catalog-grid-updated', function () {
    document.querySelectorAll('[data-pk-filter-list]').forEach(applyFilter);
  });

  // Facets are rebuilt after the grid-updated event, and also when "Cambia"
  // reopens a selected facet. Keep the finder applied to the new options in
  // both cases. Only observe children: changing their classes cannot loop.
  if ('MutationObserver' in window) {
    var observeFilterLists = function () {
      document.querySelectorAll('[data-pk-filter-list]').forEach(function (input) {
        var list = document.getElementById(input.getAttribute('data-pk-filter-list'));
        if (!list) return;
        new MutationObserver(function () { applyFilter(input); }).observe(list, { childList: true });
        applyFilter(input);
      });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', observeFilterLists);
    else observeFilterLists();
  }

  var KEY = 'pinakes-catalog-view';
  function setView(view) {
    var grid = document.getElementById('books-grid');
    if (!grid) return;
    grid.classList.toggle('is-list', view === 'list');
    grid.classList.toggle('is-shelf', view === 'shelf');
    var density = document.querySelector('.pk-density');
    if (density) density.hidden = view !== 'shelf';
    document.querySelectorAll('[data-pk-view]').forEach(function (b) {
      var on = b.getAttribute('data-pk-view') === view;
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    grid.dispatchEvent(new Event('pinakes:catalog-view-changed', { bubbles: true }));
  }
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest && ev.target.closest('[data-pk-view]');
    if (!b) return;
    var view = b.getAttribute('data-pk-view');
    setView(view);
    try { localStorage.setItem(KEY, view); } catch (e) { /* private mode */ }
  });
  function restore() {
    var view = 'grid';
    try { view = localStorage.getItem(KEY) || 'grid'; } catch (e) { /* private mode */ }
    var columns = document.getElementById('pk-columns');
    var grid = document.getElementById('books-grid');
    if (columns && grid) {
      function applyColumns() {
        grid.dataset.columns = columns.value;
        grid.dispatchEvent(new Event('pinakes:catalog-view-changed', { bubbles: true }));
      }
      try {
        var count = localStorage.getItem(KEY + '-columns');
        if (/^[4-8]$/.test(count)) columns.value = count;
      } catch (e) { /* storage disabled */ }
      applyColumns();
      columns.addEventListener('change', function () {
        applyColumns();
        try { localStorage.setItem(KEY + '-columns', columns.value); } catch (e) { /* storage disabled */ }
      });
      grid.addEventListener('click', function (event) {
        var card = event.target.closest('a[href]') && event.target.closest('[data-book-id]');
        if (!card || event.ctrlKey || event.metaKey || event.shiftKey) return;
        history.replaceState(Object.assign({}, history.state, { pkBook: card.dataset.bookId, pkY: window.scrollY }), '');
      });
      window.addEventListener('pageshow', function (event) {
        var state = history.state;
        var nav = performance.getEntriesByType('navigation')[0];
        if (!event.persisted && (!nav || nav.type !== 'back_forward')) return;
        if (!state || !/^\d+$/.test(state.pkBook)) return;
        var link = grid.querySelector('[data-book-id="' + state.pkBook + '"] a[href]:not([tabindex="-1"])');
        if (link) {
          link.focus({ preventScroll: true });
          window.scrollTo({ top: state.pkY, behavior: 'instant' });
        }
      });
    }
    if (view === 'list' || view === 'shelf') setView(view);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', restore); else restore();
})();

/* Facet totals follow the lists the catalogue script
   re-renders. */
(function () {
  'use strict';
  function recount() {
    document.querySelectorAll('[data-pk-count-of]').forEach(function (el) {
      var list = document.getElementById(el.getAttribute('data-pk-count-of'));
      if (!list) return;
      var all = list.querySelectorAll('.filter-option').length;
      var part = el.getAttribute('data-pk-count-label-part');
      // "N of M": N is what the finder leaves in sight.
      var n = part ? list.querySelectorAll('.filter-option:not(.is-filtered-out)').length : all;
      var label = (n === 1 && el.getAttribute('data-pk-count-label-one')) || el.getAttribute('data-pk-count-label') || '%d';
      var total = Math.max(all, Number(el.getAttribute('data-pk-count-total')) || 0);
      el.textContent = part && total > n ? part.replace('%1$d', String(n)).replace('%2$d', String(total)) : label.replace('%d', String(n));
      el.hidden = n === 0;
    });
  }
  document.addEventListener('pinakes:catalog-grid-updated', recount);
  if ('MutationObserver' in window) {
    var start = function () {
      document.querySelectorAll('[data-pk-count-of]').forEach(function (el) {
        var list = document.getElementById(el.getAttribute('data-pk-count-of'));
        if (list) new MutationObserver(recount).observe(list, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
      });
      recount();
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
  }
})();

/* Inline citation: style tabs (WAI-ARIA tabs: arrows, Home and End move
   between styles) and Copy, whose outcome is announced in the box's status
   region. */
(function () {
  'use strict';
  function tabsOf(box) { return Array.prototype.slice.call(box.querySelectorAll('[data-pk-cite-tab]')); }

  function select(tab, focus) {
    var box = tab.closest('[data-pk-cite]');
    if (!box) return;
    var key = tab.getAttribute('data-pk-cite-tab');
    tabsOf(box).forEach(function (t) {
      var on = t === tab;
      t.classList.toggle('is-active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.setAttribute('tabindex', on ? '0' : '-1');
    });
    box.querySelectorAll('[data-pk-cite-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-pk-cite-panel') !== key; });
    if (focus) tab.focus();
  }

  document.addEventListener('keydown', function (ev) {
    var tab = ev.target.closest && ev.target.closest('[data-pk-cite-tab]');
    if (!tab) return;
    var box = tab.closest('[data-pk-cite]');
    if (!box) return;
    var tabs = tabsOf(box), i = tabs.indexOf(tab), next = -1;
    if (ev.key === 'ArrowRight') next = (i + 1) % tabs.length;
    else if (ev.key === 'ArrowLeft') next = (i - 1 + tabs.length) % tabs.length;
    else if (ev.key === 'Home') next = 0;
    else if (ev.key === 'End') next = tabs.length - 1;
    if (next === -1) return;
    ev.preventDefault();
    select(tabs[next], true);
  });

  function announce(box, text, state) {
    var status = box && box.querySelector('[data-pk-cite-status]');
    if (!status) return;
    status.setAttribute('data-state', state);
    // Cleared first so the same message is announced again on a repeat click.
    status.textContent = '';
    setTimeout(function () { status.textContent = text; }, 50);
  }

  // Without the Clipboard API (or when it refuses), the citation is selected
  // so the reader can copy it by hand.
  function selectText(panel) {
    if (!panel || !window.getSelection || !document.createRange) return;
    var range = document.createRange();
    range.selectNodeContents(panel);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
  }

  document.addEventListener('click', function (ev) {
    var tab = ev.target.closest && ev.target.closest('[data-pk-cite-tab]');
    if (tab) { select(tab, false); return; }
    var copy = ev.target.closest && ev.target.closest('[data-pk-cite-copy]');
    if (!copy) return;
    var box = copy.closest('[data-pk-cite]');
    var panel = box ? box.querySelector('[data-pk-cite-panel]:not([hidden])') : null;
    var text = panel ? panel.getAttribute('data-pk-cite-text') || '' : '';
    var label = copy.querySelector('span');
    // The original label is kept once, so a second click while "Copiato" is
    // shown does not make "Copiato" the label to restore.
    if (label && !label.hasAttribute('data-pk-cite-label')) label.setAttribute('data-pk-cite-label', label.textContent);
    var original = label ? label.getAttribute('data-pk-cite-label') : '';
    var doneText = copy.getAttribute('data-pk-cite-done') || original;
    var done = function () {
      if (label) {
        label.textContent = doneText + ' ✓';
        clearTimeout(copy.pkCiteTimer);
        copy.pkCiteTimer = setTimeout(function () { label.textContent = original; }, 2000);
      }
      announce(box, doneText, 'ok');
    };
    var fail = function () {
      selectText(panel);
      announce(box, copy.getAttribute('data-pk-cite-fail') || '', 'error');
    };
    if (text !== '' && navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, fail);
    else fail();
  });
})();

/* Phone tab bar (frontend/partials/mobile-tabbar.php): shown from the first
   scroll on, hidden while the footer is in view; the favourites badge follows
   the hearts on the page. */
(function () {
  var bar = document.querySelector('[data-pk-tabbar]');
  if (!bar) return;
  var footer = document.querySelector('footer.footer');
  var scrolled = false, atFooter = false;

  function apply() {
    var on = scrolled && !atFooter;
    bar.classList.toggle('is-visible', on);
    document.body.classList.toggle('pk-tabbar-on', on);
    if (on) { bar.removeAttribute('inert'); bar.removeAttribute('aria-hidden'); }
    else { bar.setAttribute('inert', ''); bar.setAttribute('aria-hidden', 'true'); }
  }
  function onScroll() {
    if (!scrolled && window.scrollY > 24) { scrolled = true; apply(); window.removeEventListener('scroll', onScroll); }
  }
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();
  if (footer && 'IntersectionObserver' in window) {
    new IntersectionObserver(function (entries) {
      atFooter = entries[0].isIntersecting;
      apply();
    }).observe(footer);
  }

  var badge = bar.querySelector('[data-pk-wish-count]');
  if (badge) {
    var PK = window.PK || {};
    var ids = new Set((PK.wish || []).map(String));
    var render = function () {
      var n = ids.size;
      badge.textContent = n > 99 ? '99+' : String(n);
      badge.hidden = n === 0;
    };
    render();
    document.addEventListener('pinakes:wishlist-changed', function (e) {
      var d = e.detail || {};
      if (d.id === undefined) return;
      if (d.favorite) ids.add(String(d.id)); else ids.delete(String(d.id));
      render();
    });
  }
})();
