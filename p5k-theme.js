/*! p5k-theme.js — einheitlicher Hell/Dunkel-Schalter für alle eigenen Web-Oberflächen
 *
 * Erstellt von: Claude Code (Opus 5.5) · Stand: 16.11.2026
 * Kanonische Fassung: ~/KI-Projekte/tools/theme/p5k-theme.js — Kopien in den Projekten
 * werden mit `python3 "$HOME/KI-Projekte/tools/scripts/theme_sync.py"` abgeglichen.
 * Doku: ~/KI-Projekte/tools/theme/README.md
 *
 * Einbinden (im <head>, NICHT defer/async — sonst blitzt die Seite hell auf):
 *   script-Tag mit src="p5k-theme.js" (Beispiel in der README). Diese Datei darf das
 *   schließende Script-Tag nie enthalten: sie wird oft inline eingebettet.
 * Optional: data-class="dark" setzt zusätzlich diese Klasse auf <html> (für CSS mit .dark).
 * Optional: ein Element mit dem Attribut data-p5k-theme-toggle bestimmt, wo der Knopf sitzt;
 *           sonst erscheint er fest oben rechts.
 *
 * Verhalten: Ohne gespeicherte Wahl folgt die Seite der Systemeinstellung (und ändert sich mit ihr).
 * Ein Klick legt Hell oder Dunkel fest. Der Knopf zeigt das Ziel: im Hellmodus 🌙, im Dunkelmodus ☀.
 * <html data-theme="light|dark"> ist immer gesetzt. Die Wahl liegt in localStorage "p5k-theme"
 * und auf *.p5k.eu zusätzlich im Cookie "p5k-theme" (Domain .p5k.eu), damit sie über alle
 * Subdomains gilt. Bei jedem Wechsel feuert window das Ereignis "p5k-theme" (detail.theme).
 */
(function () {
  'use strict';
  var KEY = 'p5k-theme';
  var root = document.documentElement;
  var me = document.currentScript;
  var extraClass = me && me.getAttribute('data-class');
  var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  var onP5k = /(^|\.)p5k\.eu$/.test(location.hostname);

  function readCookie() {
    var m = document.cookie.match(/(?:^|;\s*)p5k-theme=(light|dark)/);
    return m ? m[1] : null;
  }
  function stored() {
    var v = onP5k ? readCookie() : null;
    if (!v) { try { v = localStorage.getItem(KEY); } catch (e) { v = null; } }
    return v === 'light' || v === 'dark' ? v : null;
  }
  function save(v) {
    try { localStorage.setItem(KEY, v); } catch (e) { /* privates Fenster */ }
    if (onP5k) {
      document.cookie = KEY + '=' + v + '; domain=.p5k.eu; path=/; max-age=31536000; SameSite=Lax' +
        (location.protocol === 'https:' ? '; Secure' : '');
    }
  }
  function system() { return mq && mq.matches ? 'dark' : 'light'; }
  function current() { return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }

  function apply(t) {
    root.setAttribute('data-theme', t);
    root.style.colorScheme = t;
    if (extraClass) root.classList.toggle(extraClass, t === 'dark');
    var meta = document.querySelector('meta[name="color-scheme"]');
    if (meta) meta.setAttribute('content', t);
    paint();
    try { window.dispatchEvent(new CustomEvent('p5k-theme', { detail: { theme: t } })); } catch (e) {}
  }

  var SUN = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="4.2"/><path d="M12 2.5v2.2M12 19.3v2.2M2.5 12h2.2M19.3 12h2.2M5.3 5.3l1.6 1.6M17.1 17.1l1.6 1.6M5.3 18.7l1.6-1.6M17.1 6.9l1.6-1.6"/></svg>';
  var MOON = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M20.5 14.3A8.5 8.5 0 0 1 9.7 3.5a8.5 8.5 0 1 0 10.8 10.8z"/></svg>';
  var btn = null;

  function paint() {
    if (!btn) return;
    var dark = current() === 'dark';
    btn.innerHTML = dark ? SUN : MOON;
    var label = dark ? 'Hellmodus einschalten' : 'Dunkelmodus einschalten';
    btn.title = label;
    btn.setAttribute('aria-label', label);
  }

  var CSS =
    'html .p5k-theme-btn.p5k-theme-btn{all:unset;box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center;' +
    'width:36px;height:36px;border-radius:50%;cursor:pointer;line-height:0;' +
    'color:#1f2937;background:rgba(255,255,255,.85);border:1px solid rgba(0,0,0,.15);' +
    'box-shadow:0 1px 3px rgba(0,0,0,.12);transition:background .15s,transform .15s}' +
    'html .p5k-theme-btn.p5k-theme-btn:hover{background:#fff;transform:scale(1.06)}' +
    'html .p5k-theme-btn.p5k-theme-btn:focus-visible{outline:2px solid #2563eb;outline-offset:2px}' +
    'html[data-theme="dark"] .p5k-theme-btn.p5k-theme-btn{color:#f3f4f6;background:rgba(31,41,55,.85);border-color:rgba(255,255,255,.18)}' +
    'html[data-theme="dark"] .p5k-theme-btn.p5k-theme-btn:hover{background:#374151}' +
    'html .p5k-theme-btn.p5k-theme-btn.p5k-fixed{position:fixed;top:12px;right:12px;z-index:2147483000}' +
    '@media (prefers-reduced-motion:reduce){html .p5k-theme-btn.p5k-theme-btn{transition:none;transform:none}}' +
    '@media print{.p5k-theme-btn{display:none!important}}';

  function mount() {
    if (btn) return;
    var st = document.createElement('style');
    st.id = 'p5k-theme-style';
    st.textContent = CSS;
    document.head.appendChild(st);
    btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'p5k-theme-btn';
    var slot = document.querySelector('[data-p5k-theme-toggle]');
    if (slot) { slot.appendChild(btn); } else { btn.className += ' p5k-fixed'; document.body.appendChild(btn); }
    btn.addEventListener('click', function () {
      var t = current() === 'dark' ? 'light' : 'dark';
      save(t);
      apply(t);
    });
    paint();
  }

  // Sofort anwenden, noch vor dem ersten Malen
  apply(stored() || system());
  if (mq) {
    var follow = function () { if (!stored()) apply(system()); };
    if (mq.addEventListener) mq.addEventListener('change', follow); else if (mq.addListener) mq.addListener(follow);
  }
  // Wahl in einem anderen Tab übernehmen
  window.addEventListener('storage', function (e) { if (e.key === KEY && (e.newValue === 'light' || e.newValue === 'dark')) apply(e.newValue); });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount); else mount();

  window.p5kTheme = {
    get: current,
    set: function (t) { if (t === 'light' || t === 'dark') { save(t); apply(t); } },
    toggle: function () { var t = current() === 'dark' ? 'light' : 'dark'; save(t); apply(t); }
  };
})();
