/*! inc-ui.js -- Comportamiento minimo del sistema de diseno INCConnection Plus (vanilla, sin dependencias)
 *  Se activa solo con atributos data-inc="...". Nada se ejecuta si no estan en el HTML.
 *    data-inc="sidebar-toggle"          colapsa / expande el menu lateral (recuerda el estado)
 *    data-inc="menu-toggle"             abre el menu lateral en movil
 *    data-inc="accordion"               FAQ: abre una y cierra las demas de su grupo
 *    data-inc="modal-open" data-target="#id" / data-inc="modal-close" / Escape / clic fuera
 *    data-inc="dropdown" con [data-inc-toggle] dentro
 *    data-inc="chips"                   grupo de chips con seleccion unica
 *    data-inc="launch"                  boton cohete: animacion de despegue
 *    .inc-stagger > *                   asigna --i para la entrada escalonada
 *    .inc-on-scroll                     entrada al aparecer en pantalla
 *  API:  IncUI.toast.success('Guardado', { description: '...', duration: 4000 })  (info | warning | error)
 */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var store = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} } };

  /* ---- Sidebar ------------------------------------------------------------------ */
  function initSidebar() {
    var app = $('.inc-app'); if (!app) return;
    if (store.get('inc-sidebar-collapsed') === '1') app.classList.add('is-collapsed');
    $$('[data-inc="sidebar-toggle"]').forEach(function (b) {
      b.addEventListener('click', function () {
        var c = app.classList.toggle('is-collapsed'); store.set('inc-sidebar-collapsed', c ? '1' : '0');
        var use = b.querySelector('use'); if (use) use.setAttribute('href', c ? '#inc-i-chevron-right' : '#inc-i-chevron-left');
      });
    });
    $$('[data-inc="menu-toggle"]').forEach(function (b) { b.addEventListener('click', function () { app.classList.toggle('is-menu-open'); }); });
  }

  /* ---- Acordeon / FAQ ---------------------------------------------------------------- */
  function initAccordion() {
    document.addEventListener('click', function (e) {
      var item = e.target.closest('[data-inc="accordion"]'); if (!item) return;
      var group = item.closest('.inc-faq') || document, open = !item.classList.contains('is-open');
      if (group.hasAttribute && group.getAttribute('data-multiple') == null) $$('[data-inc="accordion"].is-open', group).forEach(function (o) { o.classList.remove('is-open'); o.setAttribute('aria-expanded', 'false'); });
      item.classList.toggle('is-open', open); item.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  /* ---- Modal ---------------------------------------------------------------------------- */
  function openModal(m) { if (!m) return; m.hidden = false; m._prev = document.activeElement; var f = $('button, [href], input', m); if (f) f.focus(); }
  function closeModal(m) { if (!m) return; m.hidden = true; if (m._prev && m._prev.focus) m._prev.focus(); }
  function initModal() {
    document.addEventListener('click', function (e) {
      var o = e.target.closest('[data-inc="modal-open"]'); if (o) { e.preventDefault(); openModal($(o.getAttribute('data-target'))); return; }
      var c = e.target.closest('[data-inc="modal-close"]'); if (c) { closeModal(c.closest('[data-inc="modal"]')); return; }
      if (e.target.matches && e.target.matches('[data-inc="modal"]')) closeModal(e.target);
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') $$('[data-inc="modal"]:not([hidden])').forEach(closeModal); });
  }

  /* ---- Dropdown --------------------------------------------------------------------------- */
  function initDropdown() {
    document.addEventListener('click', function (e) {
      var t = e.target.closest('[data-inc-toggle]');
      $$('[data-inc="dropdown"].is-open').forEach(function (d) { if (!t || !d.contains(t)) d.classList.remove('is-open'); });
      if (t) { var d = t.closest('[data-inc="dropdown"]'); if (d) { d.classList.toggle('is-open'); var m = $('.inc-dropdown', d); if (m) m.hidden = !d.classList.contains('is-open'); } }
    });
  }

  /* ---- Chips ------------------------------------------------------------------------------- */
  function initChips() {
    document.addEventListener('click', function (e) {
      var c = e.target.closest('[data-inc="chips"] .inc-chip'); if (!c) return;
      $$('.inc-chip', c.parentElement).forEach(function (x) { x.classList.toggle('is-active', x === c); });
    });
  }

  /* ---- Cohete ----------------------------------------------------------------------------- */
  function initLaunch() {
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-inc="launch"]'); if (!b || b.classList.contains('is-launching')) return;
      b.classList.add('is-launching'); setTimeout(function () { b.classList.remove('is-launching'); }, 2000);
    });
  }

  /* ---- Entradas ------------------------------------------------------------------------------- */
  function initMotion() {
    $$('.inc-stagger').forEach(function (p) { Array.prototype.forEach.call(p.children, function (c, i) { c.style.setProperty('--i', i); }); });
    var els = $$('.inc-on-scroll'); if (!els.length) return;
    if (!('IntersectionObserver' in window)) { els.forEach(function (e) { e.classList.add('is-visible'); }); return; }
    var io = new IntersectionObserver(function (en) { en.forEach(function (x) { if (x.isIntersecting) { x.target.classList.add('is-visible'); io.unobserve(x.target); } }); }, { threshold: 0.12 });
    els.forEach(function (e) { io.observe(e); });
  }

  /* ---- Toast ------------------------------------------------------------------------------------ */
  var ICONS = { success: 'circle-check', info: 'info', warning: 'triangle-alert', error: 'circle-x' };
  function stack() { var s = $('.inc-toast-stack'); if (!s) { s = document.createElement('div'); s.className = 'inc-toast-stack inc-scope'; s.setAttribute('aria-live', 'polite'); document.body.appendChild(s); } return s; }
  function toast(type, title, opts) {
    opts = opts || {};
    var t = document.createElement('div'); t.className = 'inc-toast inc-toast--' + type; t.setAttribute('role', 'status');
    var icon = '<svg class="inc-icon inc-icon--sm" aria-hidden="true"><use href="#inc-i-' + ICONS[type] + '"></use></svg>';
    var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
    t.innerHTML = '<span class="inc-toast__icon">' + icon + '</span><div class="inc-toast__content"><div class="inc-toast__title">' + esc(title) + '</div>' + (opts.description ? '<div class="inc-toast__desc">' + esc(opts.description) + '</div>' : '') + '</div>';
    stack().appendChild(t);
    var ms = opts.duration || (type === 'error' ? 5000 : 4000);
    setTimeout(function () { t.classList.add('is-leaving'); setTimeout(function () { t.remove(); }, 300); }, ms);
    return t;
  }
  var api = { toast: { success: function (a, b) { return toast('success', a, b); }, info: function (a, b) { return toast('info', a, b); }, warning: function (a, b) { return toast('warning', a, b); }, error: function (a, b) { return toast('error', a, b); } }, openModal: openModal, closeModal: closeModal };
  window.IncUI = api;

  function init() { initSidebar(); initAccordion(); initModal(); initDropdown(); initChips(); initLaunch(); initMotion(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
