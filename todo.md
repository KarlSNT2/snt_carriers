# TODO — snt_carriers

## 🔒 Sécurité / robustesse (à faire une fois tous les modes de livraison fonctionnels)

### Contrôleur front `controllers/front/relay.php`
- [ ] **Rate-limiting** sur `search` (et `save`) — par IP et/ou session, TTL court.
      Objectif : empêcher d'utiliser le proxy comme open-proxy vers Colissimo/BAN
      (abus, coût, quotas API). Ex. : compteur en `Cache`/table, N req/min max.
- [ ] **Cache des résultats `search`** — clé `provider|postcode|country`, TTL ~15 min
      (spec §5.6). Absorbe les recherches répétées, allège Colissimo + BAN.
- [ ] **Durcir la validation `save`** — actuellement on vérifie que `payload.id == relay_id`.
      Idéalement re-valider que le point provient bien d'une recherche récente
      (ex. signer les points renvoyés par `search`, vérifier la signature au `save`)
      pour empêcher l'injection d'un point relais arbitraire dans `snt_cart_relay`.
- [ ] **Token CSRF** : on utilise `Tools::encrypt('snt_carriers/relay')` (statique).
      Envisager un vrai token lié à la session/panier plutôt qu'une valeur constante.

### Credentials transporteurs (BO)
- [ ] **Chiffrement du mot de passe API** stocké dans `ps_configuration`
      (aujourd'hui en clair). Au minimum, restreindre l'accès BO.
- [ ] Revoir la décision BO vs `.env` avant la prod (actuellement : BO, choix assumé).

### Geocoder BAN (`src/Relay/Geocoder.php`)
- [ ] **Timeout / disponibilité** : OK (3s/4s + dégradation gracieuse), mais surveiller
      la dépendance externe. Envisager un cache CP→ville (table) pour réduire les appels.
- [ ] Étendre la validation CP aux **pays ≠ FR** (formats EU) quand les relais EU
      seront activés (Andorre, Europe Z1/Z2…). Aujourd'hui : strict 5 chiffres FR seulement.

### RGPD / rétention
- [ ] **Purge `snt_cart_relay`** des paniers abandonnés / anciens (cron ou nettoyage
      à l'upgrade). Contient nom + adresse de points relais (données perso).
- [ ] Les `Address` relais (`deleted=1`) liées aux commandes : NE PAS purger
      (historique légal), mais documenter la rétention.

### Validation commande
- [ ] Confirmer que le hook `actionValidateStepComplete` bloque bien la validation
      quand un transporteur `relay` n'a pas de point choisi (dépend du passage de
      `completed` par référence selon la version PS). Ajouter un test réel.

### Divers
- [ ] Renommer le champ BO « WSDL » (devenu « base URL widget optionnelle », trompeur).
- [ ] Retirer / abaisser les logs de diagnostic Colissimo (`Colissimo 0 point…`) une fois
      l'intégration stabilisée (verbeux en prod).
- [ ] Charger **Leaflet en local** (bundle) plutôt que via CDN unpkg si la prod a une
      CSP stricte ou pour éviter la dépendance externe.

---

## 📦 Fonctionnel restant (avant la passe sécurité)
- [ ] Matérialisation `Address` relais `deleted=1` à `actionValidateOrder` → à valider en réel.
- [ ] Cycle complet commande relais → lecture par le connecteur ERP.
- [ ] Grilles natives restantes : chrono_dom (ASC ?), gls_relay, chrono_relay, chrono_s2s(_eu), ups_*, colissimo_om.
- [ ] Providers relais réels : Chronopost, GLS, UPS (aujourd'hui `throw` non implémenté).
