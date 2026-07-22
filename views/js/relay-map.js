/**
 * snt_carriers — carte relais unifiée.
 *
 * UNE seule instance Leaflet pour toute la page. Le conteneur #snt-relay-wrap
 * est créé une fois puis RE-PARENTÉ dans le slot du transporteur relais actif.
 * Config injectée via window.sntRelay (searchUrl, token, i18n).
 */
(function () {
    'use strict';

    var cfg = window.sntRelay || {};
    var i18n = cfg.i18n || {};

    var wrap = null;     // conteneur unique (détaché puis re-parenté)
    var map = null;      // instance Leaflet unique
    var markersLayer = null;
    var els = {};        // sous-éléments du wrap
    var current = { provider: '', idCarrier: 0, country: 'FR', slot: null };
    var lastPoints = [];
    var markers = []; // marqueurs Leaflet, indexés comme lastPoints (hors des objets point)

    function t(key, fallback) {
        return (i18n[key] !== undefined) ? i18n[key] : fallback;
    }

    /* --- Construction du conteneur unique (une seule fois) --- */
    function buildWrap() {
        if (wrap) { return; }
        wrap = document.createElement('div');
        wrap.id = 'snt-relay-wrap';
        wrap.hidden = true;
        wrap.innerHTML =
            '<div class="snt-relay-toolbar">' +
                '<input type="text" class="snt-relay-postcode" inputmode="numeric" placeholder="' + t('postcode', 'Code postal') + '">' +
                '<button type="button" class="snt-relay-search btn btn-secondary">' + t('search', 'Rechercher') + '</button>' +
                '<button type="button" class="snt-relay-close btn btn-link">' + t('close', 'Fermer') + '</button>' +
            '</div>' +
            '<div class="snt-relay-msg" hidden></div>' +
            '<div class="snt-relay-body">' +
                '<div class="snt-relay-list"></div>' +
                '<div class="snt-relay-map"></div>' +
            '</div>';

        els.postcode = wrap.querySelector('.snt-relay-postcode');
        els.searchBtn = wrap.querySelector('.snt-relay-search');
        els.closeBtn = wrap.querySelector('.snt-relay-close');
        els.msg = wrap.querySelector('.snt-relay-msg');
        els.list = wrap.querySelector('.snt-relay-list');
        els.mapDiv = wrap.querySelector('.snt-relay-map');

        els.searchBtn.addEventListener('click', function () { runSearch(); });
        els.postcode.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); runSearch(); }
        });
        // FR : on ne laisse saisir que des chiffres, max 5.
        els.postcode.addEventListener('input', function () {
            if (current.country === 'FR') {
                els.postcode.value = els.postcode.value.replace(/\D/g, '').slice(0, 5);
            }
        });
        els.closeBtn.addEventListener('click', function () { wrap.hidden = true; });
    }

    function ensureMap() {
        if (map) { return; }
        map = L.map(els.mapDiv).setView([46.6, 2.3], 5); // centre France
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap'
        }).addTo(map);
        markersLayer = L.layerGroup().addTo(map);
    }

    function showMsg(text, isError) {
        els.msg.textContent = text;
        els.msg.hidden = false;
        els.msg.classList.toggle('is-error', !!isError);
    }
    function clearMsg() { els.msg.hidden = true; els.msg.textContent = ''; }

    /* --- Ouverture depuis un slot : re-parentage de l'instance unique --- */
    function openForSlot(slot) {
        buildWrap();
        current.provider = slot.getAttribute('data-provider') || '';
        current.code = slot.getAttribute('data-code') || '';
        current.idCarrier = parseInt(slot.getAttribute('data-carrier-id'), 10) || 0;
        current.country = (slot.getAttribute('data-country') || 'FR').toUpperCase();
        current.address = slot.getAttribute('data-address') || '';
        current.city = slot.getAttribute('data-city') || '';
        current.initialPostcode = slot.getAttribute('data-postcode') || '';
        current.slot = slot;

        slot.appendChild(wrap);      // re-parente le MÊME wrap dans ce slot
        wrap.hidden = false;

        ensureMap();
        setTimeout(function () { map.invalidateSize(); }, 50);

        els.postcode.value = current.initialPostcode || els.postcode.value || '';
        if (els.postcode.value) { runSearch(); }
    }

    /* --- Recherche AJAX (par code postal ; la ville est déduite côté serveur) --- */
    function runSearch() {
        var postcode = (els.postcode.value || '').trim();
        // FR : exactement 5 chiffres. Autres pays : au moins 3 caractères.
        if (current.country === 'FR') {
            if (!/^\d{5}$/.test(postcode)) {
                showMsg(t('badPostcodeFr', 'Code postal invalide : 5 chiffres attendus.'), true);
                return;
            }
        } else if (postcode.length < 3) {
            showMsg(t('badPostcode', 'Saisissez un code postal valide.'), true);
            return;
        }
        clearMsg();
        els.list.innerHTML = '<div class="snt-relay-msg">' + t('loading', 'Recherche…') + '</div>';

        var body = new URLSearchParams();
        body.set('action', 'search');
        body.set('token', cfg.token || '');
        body.set('provider', current.provider);
        body.set('code', current.code);
        body.set('postcode', postcode);
        body.set('country', current.country);
        // Sur le CP de l'adresse de livraison, on envoie la ville + la rue connues
        // (meilleure précision) ; pour tout autre CP, le serveur déduit la ville (BAN).
        if (postcode === current.initialPostcode) {
            if (current.city) { body.set('city', current.city); }
            if (current.address) { body.set('address', current.address); }
        }

        fetch(cfg.searchUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
            credentials: 'same-origin'
        }).then(function (r) { return r.json().catch(function () { return { error: true }; }); })
          .then(function (data) {
              if (!data || data.error) {
                  els.list.innerHTML = '';
                  showMsg((data && data.message) || t('unavailable', 'Recherche indisponible. Choisissez un autre mode de livraison.'), true);
                  return;
              }
              renderPoints(data.points || []);
          })
          .catch(function () {
              els.list.innerHTML = '';
              showMsg(t('unavailable', 'Recherche indisponible. Choisissez un autre mode de livraison.'), true);
          });
    }

    function renderPoints(points) {
        lastPoints = points;
        markers = [];
        markersLayer.clearLayers();
        els.list.innerHTML = '';

        if (!points.length) {
            showMsg(t('noResult', 'Aucun point relais trouvé pour ce code postal.'), false);
            return;
        }
        clearMsg();

        var bounds = [];
        points.forEach(function (p, idx) {
            var item = document.createElement('div');
            item.className = 'snt-relay-item';
            item.setAttribute('data-idx', idx);
            var dist = (p.distance_m != null) ? (' · ' + Math.round(p.distance_m) + ' m') : '';
            item.innerHTML =
                '<div class="snt-relay-item-name">' + esc(p.name) + '</div>' +
                '<div>' + esc(p.address) + ', ' + esc(p.zip) + ' ' + esc(p.city) + '</div>' +
                '<div class="snt-relay-item-dist">' + esc(p.id) + dist + '</div>' +
                '<button type="button" class="snt-relay-item-choose btn btn-primary btn-sm">' + t('choose', 'Choisir') + '</button>';

            item.querySelector('.snt-relay-item-choose').addEventListener('click', function (e) {
                e.stopPropagation();
                choose(p);
            });
            item.addEventListener('click', function () { focusPoint(idx); });
            els.list.appendChild(item);

            if (p.lat != null && p.lng != null) {
                var m = L.marker([p.lat, p.lng]).addTo(markersLayer);
                m.bindPopup('<strong>' + esc(p.name) + '</strong><br>' + esc(p.address));
                m.on('click', function () { focusPoint(idx); });
                markers[idx] = m;
                bounds.push([p.lat, p.lng]);
            }
        });

        if (bounds.length) { map.fitBounds(bounds, { padding: [30, 30], maxZoom: 15 }); }
    }

    function focusPoint(idx) {
        var items = els.list.querySelectorAll('.snt-relay-item');
        items.forEach(function (it) { it.classList.remove('is-active'); });
        var el = els.list.querySelector('.snt-relay-item[data-idx="' + idx + '"]');
        if (el) { el.classList.add('is-active'); el.scrollIntoView({ block: 'nearest' }); }
        var p = lastPoints[idx];
        if (p && markers[idx]) { map.setView([p.lat, p.lng], 15); markers[idx].openPopup(); }
    }

    /* --- Sélection : save serveur + affichage --- */
    function choose(point) {
        var body = new URLSearchParams();
        body.set('action', 'save');
        body.set('token', cfg.token || '');
        body.set('provider', current.provider);
        body.set('relay_id', point.id);
        body.set('payload', JSON.stringify(point));

        fetch(cfg.searchUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
            credentials: 'same-origin'
        }).then(function (r) { return r.json().catch(function () { return { error: true }; }); })
          .then(function (data) {
              if (!data || data.error) {
                  showMsg((data && data.message) || t('saveError', 'Impossible d\'enregistrer ce point relais.'), true);
                  return;
              }
              showSelected(point);
              wrap.hidden = true;
          })
          .catch(function () { showMsg(t('saveError', 'Impossible d\'enregistrer ce point relais.'), true); });
    }

    function showSelected(point) {
        if (!current.slot) { return; }
        var box = current.slot.querySelector('.snt-relay-selected');
        if (!box) { return; }
        box.innerHTML =
            '<div class="snt-relay-selected-card">' +
                '<strong>' + esc(point.name) + '</strong><br>' +
                esc(point.address) + '<br>' +
                esc(point.zip) + ' ' + esc(point.city) +
                '<div><a href="#" class="snt-relay-change">' + t('change', 'Changer') + '</a></div>' +
            '</div>';
        box.hidden = false;
        var change = box.querySelector('.snt-relay-change');
        if (change) {
            change.addEventListener('click', function (e) {
                e.preventDefault();
                openForSlot(current.slot);
            });
        }
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* --- Délégation : survit aux re-rendus AJAX du checkout --- */
    document.addEventListener('click', function (e) {
        var trigger = e.target.closest ? e.target.closest('.snt-relay-trigger') : null;
        if (trigger) {
            e.preventDefault();
            var slot = trigger.closest('.snt-relay-slot');
            if (slot) { openForSlot(slot); }
        }
    });
})();
