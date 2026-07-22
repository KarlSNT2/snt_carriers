<?php
/**
 * Provisioning des transporteurs SNT.
 *
 * Points clés :
 *  - Résolution PAR id_reference (PrestaShop ne modifie jamais un carrier en place :
 *    toute maj crée une nouvelle ligne et bascule l'ancienne en deleted=1, à id_reference constant).
 *  - Garde d'idempotence par HASH : on ne re-crée une ligne carrier QUE si la définition
 *    a réellement changé -> évite la prolifération de lignes zombies à chaque upgrade.
 *
 * Clés Configuration par transporteur (<CODE> = strtoupper(code)) :
 *  - SNT_CARRIER_REF_<CODE>  : id_reference (stable) -> clé de matching du connecteur ERP
 *  - SNT_CARRIER_ID_<CODE>   : id_carrier courant (rafraîchi à chaque re-création)
 *  - SNT_CARRIER_HASH_<CODE> : hash de la définition ayant produit la ligne courante
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CarrierProvisioner
{
    /** @var Module */
    protected $module;

    /** @var array|null cache des grilles natives (config/grids.php) */
    protected $grids = null;

    /** Range attrape-tout : borne haute (kg) garantissant l'éligibilité quel que soit le panier. */
    const CATCH_ALL_MAX_WEIGHT = 100000;

    public function __construct(Module $module)
    {
        $this->module = $module;
    }

    /**
     * Provisionne un lot de définitions.
     *
     * @param array       $defs     définitions issues de config/carriers.php
     * @param string|null $onlyType filtre optionnel ('home' pour le MVP), null = tous
     *
     * @return bool true si tout s'est bien passé
     */
    public function provisionAll(array $defs, $onlyType = null)
    {
        $ok = true;
        foreach ($defs as $def) {
            if ($onlyType !== null && (!isset($def['type']) || $def['type'] !== $onlyType)) {
                continue;
            }
            try {
                $this->upsertCarrier($def);
            } catch (Exception $e) {
                $ok = false;
                $this->log('Upsert échoué pour ' . $def['code'] . ' : ' . $e->getMessage(), 3);
            }
        }

        return $ok;
    }

    /**
     * Upsert d'un transporteur avec garde d'idempotence par hash.
     */
    public function upsertCarrier(array $def)
    {
        $code    = strtoupper($def['code']);
        $refKey  = 'SNT_CARRIER_REF_' . $code;
        $idKey   = 'SNT_CARRIER_ID_' . $code;
        $hashKey = 'SNT_CARRIER_HASH_' . $code;

        $idRef   = (int) Configuration::get($refKey);
        $idCur   = (int) Configuration::get($idKey);
        $newHash = md5(json_encode($def));

        // --- Garde d'idempotence : définition inchangée + ligne courante valide -> resync seul.
        if ($idCur && Configuration::get($hashKey) === $newHash) {
            $existing = new Carrier($idCur);
            if (Validate::isLoadedObject($existing) && !$existing->deleted) {
                $this->syncCarrierAttributes($existing, $def);

                return;
            }
        }

        // --- Création d'une nouvelle ligne (1er install OU définition modifiée).
        $carrier = new Carrier();
        $carrier->name                 = $def['name'];
        $carrier->id_reference         = $idRef ?: null; // null au 1er install
        $carrier->is_module            = true;
        $carrier->external_module_name = $this->module->name;
        $carrier->need_range           = true;
        $carrier->shipping_external    = false; // true UNIQUEMENT si ASC branché en Cas B
        $carrier->shipping_handling    = false; // JAMAIS de frais de manutention (fausserait grille/ASC)
        $carrier->shipping_method      = Carrier::SHIPPING_METHOD_WEIGHT;
        $carrier->range_behavior       = 0;     // applique la tranche existante (l'attrape-tout couvre tout)
        $carrier->active               = false; // OFF par défaut, activé depuis le BO
        $carrier->deleted              = false;

        foreach (Language::getLanguages(true) as $lang) {
            $carrier->delay[$lang['id_lang']] = $def['delay'];
        }

        // null_values = true -> permet de persister id_reference NULL au 1er install.
        if (!$carrier->add(true, true)) {
            throw new Exception('Carrier::add a échoué');
        }

        if (!$idRef) {
            // 1er install : l'id_reference devient l'id de cette 1re ligne.
            Configuration::updateValue($refKey, (int) $carrier->id);
        }
        Configuration::updateValue($idKey, (int) $carrier->id);
        Configuration::updateValue($hashKey, $newHash);

        $this->syncCarrierAttributes($carrier, $def);
        // Note : PrestaShop bascule automatiquement l'ancienne ligne en deleted=1
        // via le mécanisme id_reference. Le module ne supprime rien manuellement.
    }

    /**
     * (Re)synchronise les attributs rattachés au carrier. Opérations idempotentes.
     */
    protected function syncCarrierAttributes(Carrier $carrier, array $def)
    {
        $zoneIds = $this->resolveZoneIds($def['zones']);
        $this->assignZones($carrier, $zoneIds);
        $this->assignGroups($carrier);

        // FDP natifs (grille réelle) OU range attrape-tout (prix délégué à ASC).
        $grid = !empty($def['native_fees']) ? $this->getGrid($def['code']) : null;
        if ($grid) {
            $this->applyNativeGrid($carrier, $grid);
        } else {
            if (!empty($def['native_fees'])) {
                $this->log('native_fees actif mais aucune grille pour ' . $def['code'] . ' — fallback range attrape-tout.', 2);
            }
            $this->addCatchAllRange($carrier, $zoneIds);
        }

        $this->applyCarrierSettings($carrier, $grid);
        $this->applyTax($carrier, $def);
        $this->copyLogo($carrier, $def['code']);
        $this->associateShops($carrier);
    }

    /**
     * Charge (paresseusement) la grille native d'un transporteur depuis config/grids.php.
     *
     * @return array|null
     */
    protected function getGrid($code)
    {
        if ($this->grids === null) {
            $file = _PS_MODULE_DIR_ . $this->module->name . '/config/grids.php';
            $this->grids = is_file($file) ? require $file : [];
        }

        return isset($this->grids[$code]) ? $this->grids[$code] : null;
    }

    /**
     * Applique une grille native : purge la grille existante puis recrée
     * les tranches de poids + les tarifs par zone. Idempotent (delete + insert).
     * Les transporteurs à grille native n'ont PAS de range attrape-tout.
     */
    protected function applyNativeGrid(Carrier $carrier, array $grid)
    {
        $idCarrier = (int) $carrier->id;
        $taxIncl   = !empty($grid['prices_tax_incl']);

        // Purge : delivery d'abord, puis les tranches (dont un éventuel attrape-tout hérité).
        Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'delivery` WHERE id_carrier = ' . $idCarrier);
        Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'range_weight` WHERE id_carrier = ' . $idCarrier);

        $rangeMap = []; // "from|to" => id_range_weight (partagé entre zones)

        foreach ($grid['grid'] as $zoneCode => $brackets) {
            $zoneIds = $this->resolveZoneIds([$zoneCode]);
            if (empty($zoneIds)) {
                $this->log('Grille : zone non résolue "' . $zoneCode . '" (carrier ' . $idCarrier . ')', 2);
                continue;
            }

            // Le transporteur doit couvrir ces zones pour être éligible (idempotent).
            foreach ($zoneIds as $idZone) {
                $this->addZoneOnce($carrier, (int) $idZone);
            }

            foreach ($brackets as $bracket) {
                $from  = (float) $bracket[0];
                $to    = (float) $bracket[1];
                $price = (float) $bracket[2];
                $key   = $from . '|' . $to;

                if (!isset($rangeMap[$key])) {
                    $range = new RangeWeight();
                    $range->id_carrier = $idCarrier;
                    $range->delimiter1 = (string) $from;
                    $range->delimiter2 = (string) $to;
                    $range->add();
                    $rangeMap[$key] = (int) $range->id;
                }

                $priceHt = $taxIncl ? round($price / 1.2, 6) : $price;

                foreach ($zoneIds as $idZone) {
                    Db::getInstance()->insert('delivery', [
                        'id_carrier'      => $idCarrier,
                        'id_range_price'  => 0,
                        'id_range_weight' => $rangeMap[$key],
                        'id_zone'         => (int) $idZone,
                        'price'           => $priceHt,
                    ]);
                }
            }
        }
    }

    /**
     * Force les réglages transporteur reproductibles (mise à jour EN PLACE, pas de nouvelle ligne) :
     *  - range_behavior : 0 = applique la dernière tranche, 1 = masque hors plage (piloté par la grille).
     *  - shipping_handling : TOUJOURS 0 (les frais de manutention fausseraient grille/ASC).
     * Couvre aussi les transporteurs existants non recréés (chemin de resync).
     */
    protected function applyCarrierSettings(Carrier $carrier, $grid)
    {
        $rb = ($grid && isset($grid['range_behavior'])) ? (int) $grid['range_behavior'] : 0;

        $dirty = false;
        if ((int) $carrier->range_behavior !== $rb) {
            $carrier->range_behavior = $rb;
            $dirty = true;
        }
        if ((int) $carrier->shipping_handling !== 0) {
            $carrier->shipping_handling = false;
            $dirty = true;
        }

        if ($dirty) {
            $carrier->update();
        }
    }

    /**
     * Applique la taxe sur le PORT (data-driven).
     * Résout le groupe de taxe par nom (ps_tax_rules_group) ou par id numérique.
     * Vide/absent -> aucune taxe. Nom introuvable -> log + on laisse sans taxe (pas de taxe erronée).
     */
    protected function applyTax(Carrier $carrier, array $def)
    {
        $tax = isset($def['tax']) ? trim((string) $def['tax']) : '';

        if ($tax === '') {
            $carrier->setTaxRulesGroup(0, true); // 0 = aucune taxe
            return;
        }

        $idGroup = ctype_digit($tax)
            ? (int) $tax
            : (int) Db::getInstance()->getValue(
                'SELECT id_tax_rules_group FROM `' . _DB_PREFIX_ . 'tax_rules_group`
                 WHERE name = "' . pSQL($tax) . '" AND deleted = 0'
            );

        if (!$idGroup) {
            $this->log('Groupe de taxe introuvable pour "' . $tax . '" (' . $def['code'] . ') — transporteur laissé sans taxe.', 2);
            $carrier->setTaxRulesGroup(0, true);
            return;
        }

        $carrier->setTaxRulesGroup($idGroup, true); // true = toutes les boutiques (multistore)
    }

    /**
     * Résout les codes de zones logiques (fr/om/eu) en id_zone PrestaShop.
     * Robuste : ignore silencieusement (avec log) les zones non résolues.
     *
     * @return int[] liste dédupliquée d'id_zone
     */
    public function resolveZoneIds(array $zoneCodes)
    {
        $ids = [];
        foreach ($zoneCodes as $code) {
            // Zone par id explicite (ex. grille : 23 = Andorre, 12 = Europe Zone 1).
            if (is_numeric($code)) {
                $ids[] = (int) $code;
                continue;
            }
            switch ($code) {
                case 'fr':
                    $ids[] = $this->zoneIdOfCountry('FR');
                    break;
                case 'eu':
                    $ids[] = $this->zoneIdByName('Europe');
                    break;
                case 'om':
                    // DOM/TOM : on collecte les zones des pays d'outre-mer présents.
                    foreach (['GP', 'MQ', 'GF', 'RE', 'YT', 'PM', 'NC', 'PF', 'WF', 'TF', 'BL', 'MF'] as $iso) {
                        $ids[] = $this->zoneIdOfCountry($iso);
                    }
                    break;
                default:
                    // Tolérance : on tente une résolution par nom de zone.
                    $ids[] = $this->zoneIdByName(ucfirst($code));
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));
        if (empty($ids)) {
            $this->log('Aucune zone résolue pour [' . implode(',', $zoneCodes) . ']', 2);
        }

        return $ids;
    }

    protected function zoneIdOfCountry($iso)
    {
        $idCountry = (int) Country::getByIso($iso);
        if (!$idCountry) {
            return 0;
        }

        return (int) Country::getIdZone($idCountry);
    }

    protected function zoneIdByName($name)
    {
        return (int) Zone::getIdByName($name);
    }

    /**
     * Assigne les zones au carrier.
     * IMPORTANT : Carrier::addZone() n'est PAS idempotent (INSERT simple -> 1062 sur doublon).
     * On passe par addZoneOnce() (INSERT IGNORE) pour supporter les re-provisioning.
     */
    protected function assignZones(Carrier $carrier, array $zoneIds)
    {
        foreach ($zoneIds as $idZone) {
            $this->addZoneOnce($carrier, (int) $idZone);
        }
    }

    /**
     * Assigne une zone au carrier de façon idempotente (INSERT IGNORE).
     */
    protected function addZoneOnce(Carrier $carrier, $idZone)
    {
        Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'carrier_zone` (id_carrier, id_zone)
             VALUES (' . (int) $carrier->id . ', ' . (int) $idZone . ')'
        );
    }

    /**
     * Assigne tous les groupes clients par défaut.
     */
    protected function assignGroups(Carrier $carrier)
    {
        $groups   = Group::getGroups((int) Context::getContext()->language->id);
        $groupIds = [];
        foreach ($groups as $group) {
            $groupIds[] = (int) $group['id_group'];
        }
        $carrier->setGroups($groupIds);
    }

    /**
     * Crée un RangeWeight 0 -> CATCH_ALL_MAX_WEIGHT et les lignes `delivery` (prix 0)
     * pour chaque zone -> garantit l'éligibilité même quand ASC écrasera le prix.
     * Idempotent : ne crée pas de doublon si la range/ligne existe déjà.
     */
    protected function addCatchAllRange(Carrier $carrier, array $zoneIds)
    {
        $idCarrier = (int) $carrier->id;

        // 1) RangeWeight attrape-tout (une seule par carrier).
        $idRange = (int) Db::getInstance()->getValue(
            'SELECT id_range_weight FROM `' . _DB_PREFIX_ . 'range_weight`
             WHERE id_carrier = ' . $idCarrier . '
               AND delimiter1 = 0 AND delimiter2 = ' . (int) self::CATCH_ALL_MAX_WEIGHT
        );

        if (!$idRange) {
            $range = new RangeWeight();
            $range->id_carrier = $idCarrier;
            $range->delimiter1 = '0';
            $range->delimiter2 = (string) self::CATCH_ALL_MAX_WEIGHT;
            $range->add();
            $idRange = (int) $range->id;
        }

        // 2) Ligne `delivery` prix 0 par zone (prix écrasé par ASC, ne sert qu'à l'éligibilité).
        foreach ($zoneIds as $idZone) {
            $idZone = (int) $idZone;
            $exists = (int) Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'delivery`
                 WHERE id_carrier = ' . $idCarrier . '
                   AND id_range_weight = ' . $idRange . '
                   AND id_zone = ' . $idZone
            );
            if (!$exists) {
                Db::getInstance()->insert('delivery', [
                    'id_carrier'      => $idCarrier,
                    'id_range_price'  => 0,
                    'id_range_weight' => $idRange,
                    'id_zone'         => $idZone,
                    'price'           => 0,
                ]);
            }
        }
    }

    /**
     * Copie le logo source views/img/<code>.png vers img/s/<id_carrier>.jpg.
     * Silencieux si le fichier source est absent (MVP : logos optionnels).
     */
    protected function copyLogo(Carrier $carrier, $code)
    {
        $src = _PS_MODULE_DIR_ . $this->module->name . '/views/img/' . $code . '.png';
        if (!is_file($src)) {
            return;
        }
        $dst = _PS_SHIP_IMG_DIR_ . '/' . (int) $carrier->id . '.jpg';
        @copy($src, $dst);
    }

    /**
     * Associe le carrier à toutes les boutiques (multistore).
     * Idempotent via INSERT IGNORE.
     */
    protected function associateShops(Carrier $carrier)
    {
        foreach (Shop::getShops(true, null, true) as $idShop) {
            Db::getInstance()->execute(
                'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'carrier_shop` (id_carrier, id_shop)
                 VALUES (' . (int) $carrier->id . ', ' . (int) $idShop . ')'
            );
        }
    }

    protected function log($message, $severity = 1)
    {
        PrestaShopLogger::addLog('[snt_carriers] ' . $message, $severity);
    }
}
