// assets/maintenance_watch.js
// Détection AJAX du début / de la fin de la maintenance.
//  - Sur une page normale : si la maintenance démarre, mémorise l'URL courante puis redirige vers maintenance.php.
//  - Sur maintenance.php (<html data-fh-maintenance="page">) : si la maintenance se termine, ramène l'utilisateur
//    à l'URL mémorisée (jamais vers un autre domaine).
// En cas d'indisponibilité de l'endpoint : aucune redirection, nouvel essai avec délai croissant (max 60 s).
(function () {
  'use strict';
  if (window.__fhMaintenanceWatch) { return; }
  window.__fhMaintenanceWatch = true;
  if (!window.fetch) { return; }

  var RETURN_KEY = 'fh_maintenance_return';
  var onMaintenancePage = document.documentElement.getAttribute('data-fh-maintenance') === 'page';

  // Les URLs sont déduites de l'emplacement du script (assets/) : fonctionne à la racine ou en sous-dossier (WAMP)
  var scriptEl = document.currentScript || document.querySelector('script[src*="maintenance_watch.js"]');
  var siteBase;
  try { siteBase = new URL('../', scriptEl.src); } catch (e) { siteBase = new URL('./', location.href); }
  var statusUrl = new URL('maintenance_status.php', siteBase).href;
  var pageUrl = new URL('maintenance.php', siteBase).href;

  var nativeFetch = window.fetch.bind(window);

  // Chemin relatif au site uniquement (même origine, pas de //, pas d'antislash, pas de page de maintenance/login/logout)
  function safePath(u) {
    if (typeof u !== 'string' || u === '' || u.length > 2048) { return null; }
    if (/[\u0000-\u001f\u007f\\]/.test(u)) { return null; }
    if (u.charAt(0) !== '/' || u.charAt(1) === '/') { return null; }
    try {
      var p = new URL(u, location.origin);
      if (p.origin !== location.origin) { return null; }
      if (/\/(maintenance|maintenance_status|logout|login)\.php$/i.test(p.pathname)) { return null; }
      return p.pathname + p.search + p.hash;
    } catch (e) { return null; }
  }

  var redirecting = false;   // verrou : une seule redirection / sauvegarde d'URL à la fois
  var inFlight = false;
  var failures = 0;
  var timer = null;
  var BASE_DELAY = onMaintenancePage ? 5000 : 10000;
  var MAX_DELAY = 60000;

  // Sur une page normale, toute mémorisation précédente est obsolète
  if (!onMaintenancePage) {
    try { sessionStorage.removeItem(RETURN_KEY); } catch (e) {}
  }

  function goMaintenance() {
    if (redirecting || onMaintenancePage) { return; }
    redirecting = true;
    var current = safePath(location.pathname + location.search + location.hash);
    try {
      if (current) { sessionStorage.setItem(RETURN_KEY, current); }
      else { sessionStorage.removeItem(RETURN_KEY); }
    } catch (e) {}
    location.replace(pageUrl);
  }

  function leaveMaintenance() {
    if (redirecting || !onMaintenancePage) { return; }
    redirecting = true;
    var stored = null;
    try { stored = sessionStorage.getItem(RETURN_KEY); sessionStorage.removeItem(RETURN_KEY); } catch (e) {}
    var body = document.body;
    var target = safePath(stored)
      || safePath(body && body.getAttribute('data-return'))
      || safePath(body && body.getAttribute('data-home'))
      || '/';
    location.replace(target);
  }

  function schedule(delay) {
    clearTimeout(timer);
    timer = setTimeout(check, delay);
  }

  function check() {
    if (redirecting) { return; }
    if (document.hidden) { schedule(BASE_DELAY); return; } // reprise immédiate via visibilitychange
    if (inFlight) { return; }
    inFlight = true;

    var ctrl = window.AbortController ? new AbortController() : null;
    var abortTimer = ctrl ? setTimeout(function () { ctrl.abort(); }, 6000) : null;

    nativeFetch(statusUrl + '?t=' + Date.now(), {
      cache: 'no-store',
      credentials: 'same-origin',
      signal: ctrl ? ctrl.signal : undefined
    })
      .then(function (res) {
        if (!res.ok) { throw new Error('http ' + res.status); }
        return res.json();
      })
      .then(function (data) {
        if (!data || typeof data.maintenance !== 'boolean') { throw new Error('payload'); }
        failures = 0;
        if (data.maintenance) { goMaintenance(); } else { leaveMaintenance(); }
      })
      .catch(function () {
        failures++; // endpoint indisponible : on ne redirige jamais, on réessaie plus tard
      })
      .then(function () {
        inFlight = false;
        if (abortTimer) { clearTimeout(abortTimer); }
        if (!redirecting) { schedule(Math.min(MAX_DELAY, BASE_DELAY * Math.pow(2, failures))); }
      });
  }

  // Filet de sécurité : un appel AJAX de la page qui reçoit le 503 JSON de maintenance déclenche la redirection
  if (!onMaintenancePage) {
    window.fetch = function () {
      return nativeFetch.apply(window, arguments).then(function (res) {
        try {
          if (res && res.status === 503 && res.headers.get('Retry-After') !== null) {
            res.clone().json().then(function (d) {
              if (d && d.maintenance === true) { goMaintenance(); }
            }).catch(function () {});
          }
        } catch (e) {}
        return res;
      });
    };
  }

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && !redirecting) { schedule(0); }
  });
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted && !redirecting) { schedule(0); } // retour via bouton précédent (bfcache)
  });

  schedule(onMaintenancePage ? 2000 : BASE_DELAY);
})();
