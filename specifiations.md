# Cahier des charges — Module PrestaShop `snt_carriers`

> **Note fichier :** ce document est nommé `specifiations.md` (coquille historique). À renommer en `specifications.md` à l'occasion.

## 0. Contexte & principe directeur

PrestaShop sert **quasi exclusivement de front**. La gestion des commandes, des transporteurs (au sens expédition) et la génération d'étiquettes vivent dans un **ERP externe**, alimenté par un **connecteur** qui interroge périodiquement PrestaShop (voir §7).

**Principe non négociable :** le module ne calcule jamais un tarif et n'appelle **aucune API transporteur pendant la validation du panier ni pendant la validation de commande**. Tout appel externe bloquant dans un flux critique (checkout, `actionValidateOrder`) est proscrit (retour d'expérience : ces appels curl bloquants provoquaient des **504 Gateway Timeout**).

Objectif : remplacer la constellation de modules transporteurs propriétaires (instables, incompatibles entre eux) par **un seul module in-house**, qui ne fait que :
1. **Provisionner** les transporteurs de façon reproductible, idempotente et versionnée (Gitea).
2. **Activer/désactiver** l'affichage front depuis le BO, par boutique (multistore).
3. **Collecter le point relais** via une **carte unifiée** (une seule instance Leaflet, pas N widgets propriétaires).
4. **Matérialiser** le point relais choisi comme une **adresse de livraison native** (`Address` en `deleted = 1`) portée par la commande.

**Le module ne pousse rien vers l'ERP.** C'est le **connecteur** (côté ERP/n8n) qui **tire** les commandes éligibles (voir §7). Presta reste passif : il expose la donnée (transporteur via `id_reference`, relais via l'adresse de livraison), le connecteur la consomme.

Le **calcul des frais de port est délégué au module Advanced Shipping Cost (ASC)** — poids volumétrique. Le module `snt_carriers` ne touche jamais au prix.

---

## 1. Périmètre

### 1.1 Transporteurs à provisionner

| Code             | Nom affiché                       | Type   | Provider relais | Zones     |
|------------------|-----------------------------------|--------|-----------------|-----------|
| `colissimo_dom`  | Colissimo Domicile                | home   | —               | fr        |
| `colissimo_relay`| Colissimo Point Relais            | relay  | colissimo       | fr        |
| `colissimo_om`   | Colissimo Outre-mer               | home   | —               | om        |
| `chrono_s2s`     | Chronopost Shop2Shop              | relay  | chronopost      | fr        |
| `chrono_s2s_eu`  | Chronopost Shop2Shop Europe       | relay  | chronopost      | eu        |
| `chrono_dom`     | Chronopost Domicile               | home   | —               | fr        |
| `chrono_relay`   | Chronopost Point Relais           | relay  | chronopost      | fr        |
| `gls_dom`        | GLS Domicile                      | home   | —               | fr, eu    |
| `gls_relay`      | GLS Point Relais                  | relay  | gls             | fr        |
| `ups_saver`      | UPS Express Saver                 | home   | —               | fr, eu    |
| `ups_saver_ap`   | UPS Express Saver Access Point    | relay  | ups             | fr, eu    |

Les transporteurs sont définis **en données** (`config/carriers.php`), jamais en dur dans le code. Ajouter un transporteur = ajouter une ligne + relancer `upgrade`.

### 1.2 Hors périmètre du module
- Calcul des FDP → **ASC**.
- Génération d'étiquettes, suivi, expédition → **ERP**.
- Transmission des commandes à l'ERP → **connecteur (pull)**, pas le module.
- Aucun credential transporteur stocké dans Presta (voir §6, archi relais proxifiée).

---

## 2. Contraintes techniques PrestaShop

- Cibles : **PrestaShop 1.7.8+ / 8.x** (préciser la version exacte du store lors de l'implémentation — cf. §9).
- **Multistore** : le module doit gérer l'association `carrier_shop` et l'état `active` par boutique.
- **Piège `id_reference`** : PrestaShop ne modifie **jamais** un transporteur en place. Toute mise à jour crée une **nouvelle ligne** `carrier` et bascule l'ancienne en `deleted = 1`, en conservant `id_reference` constant. → Toute la logique d'upsert doit résoudre le transporteur **par `id_reference`**, pas par `id_carrier`.
- **Garde d'idempotence (anti-prolifération) :** comme `Carrier::add()` crée systématiquement une nouvelle ligne, appeler l'upsert à chaque `upgrade` cloner­ait les 11 transporteurs à chaque montée de version (lignes zombies `deleted = 1`). → On stocke un **hash de la définition** par transporteur et on ne re-crée une ligne **que si la définition a réellement changé** (voir §5.2).
- On persiste **trois** clés de config par transporteur :
  - `SNT_CARRIER_REF_<CODE>` → `id_reference` (stable dans le temps). **C'est la clé de matching du connecteur ERP** (order.id_carrier → carrier.id_reference → code).
  - `SNT_CARRIER_ID_<CODE>` → `id_carrier` courant (rafraîchi à chaque upsert). Sert au BO et au front.
  - `SNT_CARRIER_HASH_<CODE>` → hash de la définition ayant produit la ligne courante (garde d'idempotence).

---

## 3. Compatibilité Advanced Shipping Cost (à valider en amont)

ASC prend la main sur le **calcul** du prix, mais PrestaShop n'affiche un transporteur au checkout que s'il est **éligible** (au moins une tranche `range` couvrant le panier). Deux cas possibles selon la version d'ASC :

- **Cas A (le plus fréquent)** — ASC override le prix mais laisse l'éligibilité native :
  → chaque transporteur doit avoir un **range attrape-tout `0 → ∞`** (méthode poids). Le prix stocké dans `delivery` est sans importance, ASC l'écrase.
  → `need_range = true`, `shipping_external = false`.
- **Cas B** — ASC est branché en `shipping_external` :
  → `shipping_external = true` et `external_module_name` = nom du module ASC.

**Action requise avant codage :** inspecter le code d'ASC pour trancher A vs B. **Défaut retenu : Cas A.**

Vérifier aussi que le poids volumétrique d'ASC dispose bien des dimensions produit (`width` / `height` / `depth`), sinon il retombe sur le poids réel.

---

## 4. Structure du module

```
snt_carriers/
├── snt_carriers.php                    # main class : install/uninstall/upgrade, hooks, getContent
├── config/
│   └── carriers.php                    # définition data-driven des 11 transporteurs
├── src/
│   ├── CarrierProvisioner.php          # upsert par id_reference + garde hash, zones, groupes, ranges, logo, multistore
│   ├── RelayClient.php                 # client HTTP générique vers endpoint n8n (recherche relais)
│   └── RelayAddressMaterializer.php    # crée l'Address deleted=1 du relais et l'associe à la commande
├── controllers/
│   └── front/
│       └── relay.php                   # AJAX : search (proxy n8n) + save (stockage snt_cart_relay)
├── views/
│   ├── templates/
│   │   ├── hook/carrier_extra.tpl      # slot injecté par displayCarrierExtraContent
│   │   └── admin/configure.tpl         # page BO : toggles activation
│   ├── js/
│   │   └── relay-map.js                # UNE instance Leaflet, re-parentée au change
│   ├── css/
│   │   └── relay-map.css
│   └── img/
│       └── <code>.png                  # logos sources (colissimo_dom.png, …)
├── sql/
│   ├── install.php
│   └── uninstall.php
└── logo.png
```

> **Changement vs v1 :** `ErpNotifier.php` est **supprimé** (plus de push). Ajout de `RelayAddressMaterializer.php` et du dossier `views/img/`.

---

## 5. Spécification fonctionnelle détaillée

### 5.1 `config/carriers.php`

```php
<?php
return [
    ['code' => 'colissimo_dom',   'name' => 'Colissimo Domicile',             'type' => 'home',  'zones' => ['fr'],        'delay' => '2 à 3 jours ouvrés'],
    ['code' => 'colissimo_relay', 'name' => 'Colissimo Point Relais',         'type' => 'relay', 'provider' => 'colissimo',  'zones' => ['fr'],        'delay' => '2 à 4 jours ouvrés'],
    ['code' => 'colissimo_om',    'name' => 'Colissimo Outre-mer',            'type' => 'home',  'zones' => ['om'],        'delay' => '5 à 8 jours ouvrés'],
    ['code' => 'chrono_s2s',      'name' => 'Chronopost Shop2Shop',           'type' => 'relay', 'provider' => 'chronopost', 'zones' => ['fr'],        'delay' => '2 à 3 jours ouvrés'],
    ['code' => 'chrono_s2s_eu',   'name' => 'Chronopost Shop2Shop Europe',    'type' => 'relay', 'provider' => 'chronopost', 'zones' => ['eu'],        'delay' => '3 à 5 jours ouvrés'],
    ['code' => 'chrono_dom',      'name' => 'Chronopost Domicile',            'type' => 'home',  'zones' => ['fr'],        'delay' => '24 à 48 h'],
    ['code' => 'chrono_relay',    'name' => 'Chronopost Point Relais',        'type' => 'relay', 'provider' => 'chronopost', 'zones' => ['fr'],        'delay' => '2 à 3 jours ouvrés'],
    ['code' => 'gls_dom',         'name' => 'GLS Domicile',                   'type' => 'home',  'zones' => ['fr','eu'],   'delay' => '2 à 3 jours ouvrés'],
    ['code' => 'gls_relay',       'name' => 'GLS Point Relais',               'type' => 'relay', 'provider' => 'gls',        'zones' => ['fr'],        'delay' => '2 à 4 jours ouvrés'],
    ['code' => 'ups_saver',       'name' => 'UPS Express Saver',              'type' => 'home',  'zones' => ['fr','eu'],   'delay' => '1 à 2 jours ouvrés'],
    ['code' => 'ups_saver_ap',    'name' => 'UPS Express Saver Access Point', 'type' => 'relay', 'provider' => 'ups',        'zones' => ['fr','eu'],   'delay' => '1 à 2 jours ouvrés'],
];
```

Les zones `fr` / `om` / `eu` sont mappées vers les `id_zone` PrestaShop (résolus par nom ou table de correspondance en config — cf. §9).

### 5.2 Provisioning — `CarrierProvisioner::upsert()`

Comportement attendu pour **chaque** transporteur, à l'install **et** à l'upgrade, **avec garde d'idempotence par hash** :

```php
protected function upsertCarrier(array $def)
{
    $CODE    = strtoupper($def['code']);
    $refKey  = 'SNT_CARRIER_REF_'  . $CODE;
    $idKey   = 'SNT_CARRIER_ID_'   . $CODE;
    $hashKey = 'SNT_CARRIER_HASH_' . $CODE;

    $idRef   = (int) Configuration::get($refKey);
    $idCur   = (int) Configuration::get($idKey);
    $newHash = md5(json_encode($def));                 // hash de la définition

    // --- Garde d'idempotence ---
    // Si la ligne courante existe, n'est pas supprimée, et la définition n'a pas changé
    // → on NE re-crée PAS de ligne carrier. On se contente de re-synchroniser
    //   zones/ranges/groupes/multistore (opérations idempotentes, pas de add()).
    if ($idCur && Configuration::get($hashKey) === $newHash) {
        $carrier = new Carrier($idCur);
        if (Validate::isLoadedObject($carrier) && !$carrier->deleted) {
            $this->syncCarrierAttributes($carrier, $def);  // zones, groupes, ranges, logo, shops
            return;
        }
    }

    // --- Création d'une nouvelle ligne (1er install OU définition modifiée) ---
    $carrier = new Carrier();
    $carrier->name                 = $def['name'];
    $carrier->id_reference         = $idRef ?: null;   // null au 1er install (voir null_values ci-dessous)
    $carrier->is_module            = true;
    $carrier->external_module_name = $this->name;
    $carrier->need_range           = true;
    $carrier->shipping_external    = false;            // true UNIQUEMENT si ASC = Cas B
    $carrier->shipping_method      = Carrier::SHIPPING_METHOD_WEIGHT;
    $carrier->range_behavior       = 0;                // 0 = applique la tranche existante (attrape-tout 0→∞ couvre tout)
    $carrier->active               = false;            // OFF par défaut, activé depuis le BO
    foreach (Language::getLanguages(true) as $l) {
        $carrier->delay[$l['id_lang']] = $def['delay'];
    }
    $carrier->add(true, true);                         // null_values = true → id_reference NULL persistable au 1er install

    if (!$idRef) {
        Configuration::updateValue($refKey, (int) $carrier->id);  // id_reference = id de la 1re ligne
    }
    Configuration::updateValue($idKey,   (int) $carrier->id);
    Configuration::updateValue($hashKey, $newHash);

    $this->syncCarrierAttributes($carrier, $def);
    // add() crée une nouvelle ligne à même id_reference ; PrestaShop bascule l'ancienne en deleted=1.
    // Le module ne supprime rien manuellement.
}

protected function syncCarrierAttributes(Carrier $carrier, array $def)
{
    $this->assignZones($carrier, $def['zones']);   // fr/om/eu -> id_zone
    $this->assignGroups($carrier);                 // tous groupes clients par défaut
    $this->addCatchAllRange($carrier);             // RangeWeight 0 → 100000 + delivery prix 0 par zone
    $this->copyLogo($carrier, $def['code']);       // views/img/<code>.png -> img/s/<id>.jpg
    $this->associateShops($carrier);               // carrier_shop (multistore)
}
```

Règles :
- **Garde hash** : re-création de ligne uniquement si la définition change ou si la ligne courante n'existe plus. Sur un `upgrade` sans changement de définition, **aucune** nouvelle ligne n'est créée.
- `addCatchAllRange()` crée un `RangeWeight` `0 → 100000` et insère une ligne `delivery` (prix 0) pour chaque zone assignée → garantit l'éligibilité même quand ASC écrasera le prix. Opération **idempotente** (vérifier l'existence avant insert).
- `add(true, true)` : `null_values = true` pour que `id_reference = null` soit bien persisté au premier install (sinon PS ne sauvegarde pas la valeur nulle).
- `uninstall()` : soft-delete des transporteurs (`deleted = 1`) + suppression des clés `Configuration` (`SNT_CARRIER_REF/ID/HASH_*`, endpoint/token n8n) + drop table `snt_cart_relay` (voir §5.6). **Ne pas** hard-delete les transporteurs pour préserver l'historique des commandes.

### 5.3 Page BO — activation/désactivation

`getContent()` liste les transporteurs provisionnés (via `SNT_CARRIER_ID_*`) avec un **switch par transporteur** mappé sur `carrier.active`. En multistore, l'état est géré via `carrier_shop` (contexte boutique courant).

```php
public function getContent()
{
    $defs = require _PS_MODULE_DIR_ . $this->name . '/config/carriers.php';

    if (Tools::isSubmit('submitCarrierToggle')) {
        foreach ($defs as $def) {
            $id = (int) Configuration::get('SNT_CARRIER_ID_' . strtoupper($def['code']));
            if ($id) {
                $c = new Carrier($id);
                $c->active = (bool) Tools::getValue('active_' . $def['code']);
                $c->update();
            }
        }
        return $this->displayConfirmation($this->l('Transporteurs mis à jour'))
             . $this->renderConfigForm($defs);
    }
    return $this->renderConfigForm($defs);
}
```

En complément des toggles, la page BO affiche aussi la **configuration n8n** (URL endpoint relais + token, cf. §6), en champs `Configuration`.

Le formulaire affiche : nom, code, type (home/relay), provider, zones, état actuel + switch. Aucune saisie de prix (délégué à ASC).

### 5.4 Injection front — `displayCarrierExtraContent`

Pour chaque transporteur `type = relay`, le hook injecte **un slot vide** (pas de carte à ce stade), enrichi des données nécessaires à l'auto-recherche :

```smarty
{* carrier_extra.tpl *}
<div class="snt-relay-slot"
     data-code="{$carrier_code}"
     data-provider="{$provider}"
     data-carrier-id="{$id_carrier}"
     data-postcode="{$delivery_postcode}"
     data-country="{$delivery_country_iso}">
  <button type="button" class="snt-relay-trigger">{l s='Choisir un point relais' mod='snt_carriers'}</button>
  <div class="snt-relay-selected" hidden></div>
</div>
```

- Le hook ne fait rien pour les transporteurs `type = home`.
- `data-postcode` / `data-country` sont pré-remplis avec le **code postal et le pays de l'adresse de livraison** en cours du panier → la carte auto-recherche sans saisie manuelle (le client peut néanmoins modifier le CP).

### 5.5 Carte unifiée — `relay-map.js`

**Exigence centrale :** une **seule** instance de carte Leaflet pour toute la page.

- Techno : **Leaflet + OSM tiles** (pas de widget propriétaire, look maison, aucun credential côté client). Leaflet est chargé via le hook `displayHeader` (JS + CSS).
- Lazy-init : la carte est instanciée **à la première ouverture** d'un sélecteur relais.
- Au `change` de transporteur relais : la même instance est **re-parentée** dans le slot du transporteur sélectionné (jamais N cartes).
- Le provider affiché suit le **transporteur choisi** ; la recherche est filtrée sur ce provider.
- Flux :
  1. À l'ouverture, la carte auto-recherche avec le **CP de l'adresse de livraison** (`data-postcode` / `data-country`). Le client peut modifier le CP.
  2. `POST controllers/front/relay.php?action=search` `{provider, postcode, country, id_carrier}`.
  3. Réponse **normalisée** (voir §6), affichée en liste + marqueurs.
  4. Sélection → `POST ?action=save` → stockage `snt_cart_relay`.
  5. Le point choisi s'affiche dans `.snt-relay-selected`.
- **Gestion d'erreur** (obligatoire) :
  - endpoint down / timeout / réponse invalide → message clair (« Recherche de points relais momentanément indisponible, réessayez »), bouton *réessayer*, **pas de crash JS**.
  - liste vide → message « Aucun point relais trouvé pour ce code postal ».
- **Validation** : le front bloque la validation tant qu'aucun relais n'est choisi pour un transporteur `relay` — **mais ce contrôle est aussi appliqué côté serveur** (§5.6), le JS n'est pas la source de vérité.

### 5.6 Contrôleur front, stockage panier & matérialisation adresse

#### Contrôleur `controllers/front/relay.php` — 2 actions AJAX

Protégées par **token front PrestaShop** (`Tools::getToken` / vérification), inputs strictement validés :

- `search` :
  - valide `provider` (whitelist des providers connus), `postcode` (regex), `country` (ISO), `id_carrier` (entier + appartient à un transporteur `relay` du module).
  - proxifie vers `RelayClient` (voir §6) et renvoie la liste normalisée.
  - **Cacheable** : clé = `provider|postcode|country`, stockage via le **cache PrestaShop** (`Cache::store`/`retrieve`) ou table dédiée, **TTL court (~15 min)**. Objectif : absorber les saisies répétées, alléger n8n.
  - **Rate-limiting** léger par IP/session pour éviter d'en faire un open-proxy vers n8n.
- `save` :
  - valide que le `relay_id` + `payload_json` correspondent bien à un point renvoyé par une recherche (anti-injection de payload arbitraire).
  - persiste dans `snt_cart_relay` (dernier choix gagne).

#### Table SQL (`sql/install.php`)

```sql
CREATE TABLE IF NOT EXISTS `PREFIX_snt_cart_relay` (
  `id_cart`      INT UNSIGNED NOT NULL,
  `id_shop`      INT UNSIGNED NOT NULL DEFAULT 1,
  `id_carrier`   INT UNSIGNED NOT NULL,
  `provider`     VARCHAR(32)  NOT NULL,
  `relay_id`     VARCHAR(64)  NOT NULL,
  `payload_json` TEXT         NOT NULL,   -- point relais normalisé complet (§6)
  `date_upd`     DATETIME     NOT NULL,
  PRIMARY KEY (`id_cart`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

- Un seul relais par panier (dernier choix gagne).
- `id_shop` ajouté pour cohérence multistore (le `id_cart` est déjà scopé boutique, mais on trace explicitement).

#### Matérialisation de l'adresse relais — `RelayAddressMaterializer` (hook `actionValidateOrder`)

**Décision d'archi :** le point relais choisi devient une **`Address` PrestaShop native `deleted = 1`**, associée à la commande. C'est cette adresse que le connecteur ERP lit (pas de push).

Comportement au hook `actionValidateOrder` :
1. Récupérer `snt_cart_relay` pour le `id_cart` de la commande.
2. Si le transporteur de la commande est `type = relay` **et** un relais existe → créer une `Address` :
   - `deleted = 1` (invisible du carnet d'adresses client),
   - `id_customer` = client de la commande,
   - `company` / `firstname` / `lastname` = nom du point relais + identité client (à préciser à l'implémentation),
   - `address1`, `postcode`, `city`, `id_country` = coordonnées du relais,
   - **`other` = `relay_id`** (préfixé du provider, ex. `colissimo:FR-12345`) → lu par le connecteur/CSV,
   - `phone_mobile` = mobile client (souvent requis pour SMS relais).
3. Assigner cette `Address` comme `id_address_delivery` de la commande (et de la ligne `order`/`cart` selon besoin PS).

**Validation serveur (anti-contournement JS)** : si le transporteur de la commande est `type = relay` et qu'aucun relais n'est enregistré dans `snt_cart_relay`, la validation est **refusée** (contrôle sur hook `actionValidateStepComplete` / `actionCarrierProcess` en amont, avec message d'erreur). Le blocage JS du §5.5 n'est qu'un confort UX.

**Aucun appel externe** dans ce hook : on ne fait que créer une `Address` locale.

---

## 6. Architecture recherche de points relais (DÉCISION D'ARCHI)

La recherche de relais appelle bien une API transporteur, **mais** déclenchée par le client (ouverture de la carte / saisie CP), en async, **hors flux de validation**, et cachable → aucun risque de 504 (contrairement au curl bloquant historique).

**Défaut retenu : proxifié via l'ERP/n8n.** Cohérent avec le principe « Presta = front, l'ERP possède la logique transporteur » :
- Presta tape **un seul** endpoint n8n : `POST /relay/search {provider, postcode, country}`.
- L'ERP (qui connaît déjà tous les transporteurs pour les étiquettes) fait la recherche et renvoie le **format normalisé**.
- **Zéro credential transporteur dans Presta**, une seule surface à maintenir.

`RelayClient` = simple client HTTP générique vers l'endpoint n8n (URL + token en `Configuration`, réglés dans la page BO §5.3). Timeout court, gestion d'erreur remontée au front (§5.5).

**Format de réponse normalisé (contrat n8n → Presta) :**

```json
{
  "points": [
    {
      "id": "FR-12345",
      "name": "Tabac de la Gare",
      "address": "12 rue des Lilas",
      "zip": "75011",
      "city": "Paris",
      "lat": 48.8566,
      "lng": 2.3522,
      "hours": [
        { "day": "lundi", "slots": ["09:00-12:30", "14:00-19:00"] }
      ],
      "distance_m": 320
    }
  ]
}
```

Quel que soit le provider (Colissimo / Chronopost / GLS / UPS), Presta reçoit toujours cette structure. Toute la logique de mapping par transporteur vit dans n8n/l'ERP.

**Variante rejetée (mais documentée) — recherche directe depuis Presta :** un `RelayProvider` par transporteur dans le module, avec les credentials + quirks des 4 API dans chaque store. Plus simple à déployer d'un bloc mais duplique credentials et maintenance sur chaque boutique. À n'envisager que si l'ERP ne peut pas exposer l'endpoint relais.

---

## 7. Transmission à l'ERP — modèle PULL par connecteur (pas de push)

**Le module ne pousse rien.** La transmission est assurée par un **connecteur** côté ERP/n8n, découplé du module :

1. Toutes les **3 minutes**, le connecteur récupère les commandes PrestaShop dans certains **statuts** (paiement accepté, en attente de virement bancaire, etc. — liste à figer avec l'ERP).
2. Pour chaque commande, il **identifie le transporteur** par comparaison dans n8n : lecture de `order.id_carrier` → `carrier.id_reference` (stable) → rapproché du mapping `SNT_CARRIER_REF_<CODE>`. **Le matching se fait sur `id_reference`, jamais sur `id_carrier` courant** (qui change à chaque re-création de ligne).
3. Le **point relais** est lu depuis l'**adresse de livraison** de la commande (l'`Address` `deleted = 1` matérialisée en §5.6), champ `other` = `provider:relay_id` + coordonnées.
4. Le connecteur génère un **fichier CSV d'import** poussé dans l'ERP.

Conséquences pour le module :
- **Garantir la stabilité de `id_reference`** (clé de matching) → d'où la garde hash du §5.2.
- **Exposer proprement** le mapping `SNT_CARRIER_REF_*` (lisible par le connecteur via `ps_configuration`).
- **Matérialiser fidèlement** le relais dans l'adresse de livraison (§5.6).
- **Aucune dépendance runtime** du checkout envers l'ERP → zéro risque de 504.

---

## 8. Sécurité, RGPD & résilience

- **Contrôleur front** : token PS obligatoire, whitelist provider, validation stricte des inputs (`postcode`, `country`, `id_carrier`), rate-limiting anti open-proxy.
- **`save`** : le payload enregistré doit correspondre à un point issu d'une recherche récente (pas de payload arbitraire).
- **RGPD** : `snt_cart_relay` et les `Address` relais contiennent des données (adresse d'un point relais). Prévoir une **purge** des lignes `snt_cart_relay` liées à des **paniers abandonnés / anciens** (cron ou nettoyage à l'install/upgrade). Les `Address` relais restent liées aux commandes (historique légal) et ne sont pas purgées.
- **Résilience** : n8n down n'impacte que la **recherche** de relais (dégradé, message UX) ; ni le checkout, ni la validation de commande, ni la transmission ERP (pull) ne dépendent d'un appel synchrone.

---

## 9. Hooks à enregistrer

| Hook | Rôle |
|------|------|
| `displayCarrierExtraContent` | injecte le slot relais (§5.4) |
| `displayHeader` | charge Leaflet (JS/CSS) + relay-map.js/css |
| `actionValidateOrder` | matérialise l'`Address` relais et l'associe à la commande (§5.6) |
| `actionCarrierProcess` / `actionValidateStepComplete` | validation serveur « relais obligatoire pour type=relay » (§5.6) |

(Liste à ajuster selon la version PS cible.)

---

## 10. Livrables attendus de Claude Code

1. Module `snt_carriers` complet et installable, conforme à l'arborescence §4.
2. `install()` / `uninstall()` / `upgrade` **idempotents**, respectant la logique `id_reference` **+ garde hash** (§2, §5.2).
3. Provisioning data-driven depuis `config/carriers.php` (§5.1).
4. Page BO avec toggles activation par transporteur, multistore-aware, + config n8n (§5.3).
5. Hook `displayCarrierExtraContent` + carte Leaflet unifiée single-instance, auto-recherche via CP livraison, gestion d'erreur (§5.4-5.5).
6. Contrôleur front AJAX `search`/`save` sécurisé + cache + table `snt_cart_relay` (§5.6, §8).
7. `RelayAddressMaterializer` : matérialisation `Address` relais `deleted=1` au `actionValidateOrder` + validation serveur du relais obligatoire (§5.6).
8. `RelayClient` (proxy n8n), endpoint + token en `Configuration` (§6).
9. **Aucun push ERP** dans le module (transmission = connecteur pull, §7). Aucun appel API transporteur pendant checkout/validation. Aucun calcul de prix (délégué à ASC).

---

## 11. Points à confirmer avant / pendant l'implémentation

- [ ] Version exacte de PrestaShop du/des store(s) cible(s).
- [ ] ASC : Cas A (override prix, éligibilité native) ou Cas B (`shipping_external`) — inspecter le code d'ASC.
- [ ] Dimensions produit (`width/height/depth`) renseignées pour le poids volumétrique ASC.
- [ ] Mapping `id_zone` PrestaShop pour `fr` / `om` / `eu`.
- [ ] Endpoint n8n `/relay/search` disponible côté ERP + format normalisé validé (§6).
- [ ] Confirmation archi relais : **proxifiée n8n** (défaut) vs directe.
- [ ] Liste **exacte des statuts** de commande consommés par le connecteur (§7).
- [ ] Champs `Address` relais : identité utilisée (nom du relais vs client), format de `other` (`provider:relay_id`), mobile requis.
- [ ] Politique de purge `snt_cart_relay` (délai, cron vs nettoyage upgrade).
```