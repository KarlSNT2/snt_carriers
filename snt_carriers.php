<?php
/**
 * SNT Carriers — module de provisioning des transporteurs SNT sur PrestaShop.
 *
 * Principe : PrestaShop = front. Le module ne calcule aucun tarif (délégué à ASC)
 * et n'appelle aucune API transporteur pendant le checkout/validation.
 *
 * Provisionne les transporteurs 'home' (domicile) et 'relay' (point relais) + page BO.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/CarrierProvisioner.php';
require_once __DIR__ . '/src/Relay/RelayProviderFactory.php';
require_once __DIR__ . '/src/RelayAddressMaterializer.php';

class Snt_Carriers extends Module
{
    /** Types de transporteurs provisionnés (home + relay). */
    const MVP_TYPES = ['home', 'relay'];

    /** Hooks enregistrés par le module. */
    const HOOKS = [
        'displayHeader',
        'displayCarrierExtraContent',
        'actionValidateOrder',
        'actionValidateStepComplete',
    ];

    public function __construct()
    {
        $this->name          = 'snt_carriers';
        $this->tab           = 'shipping_logistics';
        $this->version       = '0.8.0';
        $this->author        = 'SNT2';
        $this->need_instance = 0;
        $this->bootstrap     = true;

        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName      = $this->l('SNT Carriers');
        $this->description      = $this->l('Provisionne les transporteurs SNT de façon reproductible. MVP : domicile uniquement, activation depuis le BO. Les frais de port sont délégués à Advanced Shipping Cost.');
        $this->confirmUninstall = $this->l('Les transporteurs seront désactivés (soft-delete) pour préserver l\'historique des commandes. Continuer ?');
    }

    /**
     * @return array définitions transporteurs (config/carriers.php)
     */
    public function getCarrierDefs()
    {
        return require __DIR__ . '/config/carriers.php';
    }

    /**
     * Définitions provisionnées au stade courant (MVP : home only).
     *
     * @return array
     */
    public function getProvisionedDefs()
    {
        return array_values(array_filter($this->getCarrierDefs(), function ($def) {
            return in_array($def['type'], self::MVP_TYPES, true);
        }));
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        // Défauts config : mode mock activé par défaut (dev sans API réelle).
        if (Configuration::get('SNT_RELAY_MOCK') === false) {
            Configuration::updateValue('SNT_RELAY_MOCK', 1);
        }
        // Email d'alerte par défaut = email boutique.
        if (!Configuration::get('SNT_RELAY_ALERT_EMAIL')) {
            Configuration::updateValue('SNT_RELAY_ALERT_EMAIL', Configuration::get('PS_SHOP_EMAIL'));
        }

        $provisioner = new CarrierProvisioner($this);

        return $this->installTable()
            && $this->registerHook(self::HOOKS)
            && $provisioner->provisionAll($this->getProvisionedDefs());
    }

    public function uninstall()
    {
        $this->softDeleteCarriers();
        $this->dropTable();

        $keys = [
            'SNT_RELAY_MOCK', 'SNT_RELAY_ALERT_EMAIL',
            'SNT_COLISSIMO_ACCOUNT', 'SNT_COLISSIMO_PASSWORD', 'SNT_COLISSIMO_WSDL', 'SNT_COLISSIMO_TOKEN', 'SNT_COLISSIMO_TOKEN_TS',
            'SNT_CHRONOPOST_ACCOUNT', 'SNT_CHRONOPOST_PASSWORD', 'SNT_CHRONOPOST_WSDL',
            'SNT_CHRONOPOST_S2S_ACCOUNT', 'SNT_CHRONOPOST_S2S_PASSWORD',
        ];
        foreach (RelayProviderFactory::KNOWN_PROVIDERS as $p) {
            $keys[] = 'SNT_RELAY_ALERT_TS_' . strtoupper($p);
        }
        foreach ($keys as $key) {
            Configuration::deleteByName($key);
        }

        return parent::uninstall();
    }

    /**
     * Ré-exécutable à l'upgrade : la garde hash évite la prolifération de lignes carrier.
     */
    public function provision()
    {
        $provisioner = new CarrierProvisioner($this);

        return $provisioner->provisionAll($this->getProvisionedDefs());
    }

    /**
     * Crée les tables du module (sql/install.php).
     */
    protected function installTable()
    {
        $queries = require __DIR__ . '/sql/install.php';
        foreach ($queries as $q) {
            if (!Db::getInstance()->execute($q)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Supprime les tables du module (sql/uninstall.php).
     */
    protected function dropTable()
    {
        $queries = require __DIR__ . '/sql/uninstall.php';
        foreach ($queries as $q) {
            Db::getInstance()->execute($q);
        }

        return true;
    }

    /**
     * Soft-delete : on désactive et marque deleted=1 sans hard-delete,
     * pour préserver l'historique des commandes. On purge les clés Configuration.
     */
    protected function softDeleteCarriers()
    {
        foreach ($this->getCarrierDefs() as $def) {
            $code = strtoupper($def['code']);
            $id   = (int) Configuration::get('SNT_CARRIER_ID_' . $code);

            if ($id) {
                $carrier = new Carrier($id);
                if (Validate::isLoadedObject($carrier)) {
                    $carrier->active  = false;
                    $carrier->deleted = true;
                    $carrier->update();
                }
            }

            Configuration::deleteByName('SNT_CARRIER_ID_' . $code);
            Configuration::deleteByName('SNT_CARRIER_REF_' . $code);
            Configuration::deleteByName('SNT_CARRIER_HASH_' . $code);
        }
    }

    /**
     * Page de configuration BO : activation/désactivation par transporteur.
     */
    public function getContent()
    {
        $output = '';
        $defs   = $this->getProvisionedDefs();

        if (Tools::isSubmit('submitCarrierToggle')) {
            foreach ($defs as $def) {
                $id = (int) Configuration::get('SNT_CARRIER_ID_' . strtoupper($def['code']));
                if (!$id) {
                    continue;
                }
                $carrier = new Carrier($id);
                if (Validate::isLoadedObject($carrier)) {
                    $carrier->active = (bool) Tools::getValue('active_' . $def['code']);
                    $carrier->update();
                }
            }
            $output .= $this->displayConfirmation($this->l('Transporteurs mis à jour.'));
        }

        if (Tools::isSubmit('submitReprovision')) {
            $ok = $this->provision();
            $output .= $ok
                ? $this->displayConfirmation($this->l('Transporteurs re-provisionnés.'))
                : $this->displayWarning($this->l('Re-provisioning partiel : voir les logs PrestaShop.'));
        }

        if (Tools::isSubmit('submitRelaySettings')) {
            Configuration::updateValue('SNT_RELAY_MOCK', (bool) Tools::getValue('snt_relay_mock'));
            Configuration::updateValue('SNT_COLISSIMO_ACCOUNT', trim(Tools::getValue('snt_colissimo_account')));
            Configuration::updateValue('SNT_COLISSIMO_WSDL', trim(Tools::getValue('snt_colissimo_wsdl')));
            Configuration::updateValue('SNT_CHRONOPOST_ACCOUNT', trim(Tools::getValue('snt_chronopost_account')));
            Configuration::updateValue('SNT_CHRONOPOST_WSDL', trim(Tools::getValue('snt_chronopost_wsdl')));
            Configuration::updateValue('SNT_CHRONOPOST_S2S_ACCOUNT', trim(Tools::getValue('snt_chronopost_s2s_account')));
            // Les mots de passe ne sont mis à jour que s'ils sont renseignés (vide = inchangé).
            $pwd = Tools::getValue('snt_colissimo_password');
            if ($pwd !== '' && $pwd !== null) {
                Configuration::updateValue('SNT_COLISSIMO_PASSWORD', $pwd);
            }
            $pwdChrono = Tools::getValue('snt_chronopost_password');
            if ($pwdChrono !== '' && $pwdChrono !== null) {
                Configuration::updateValue('SNT_CHRONOPOST_PASSWORD', $pwdChrono);
            }
            $pwdChronoS2s = Tools::getValue('snt_chronopost_s2s_password');
            if ($pwdChronoS2s !== '' && $pwdChronoS2s !== null) {
                Configuration::updateValue('SNT_CHRONOPOST_S2S_PASSWORD', $pwdChronoS2s);
            }

            $alertEmail = trim(Tools::getValue('snt_relay_alert_email'));
            if ($alertEmail === '' || Validate::isEmail($alertEmail)) {
                Configuration::updateValue('SNT_RELAY_ALERT_EMAIL', $alertEmail);
                $output .= $this->displayConfirmation($this->l('Paramètres relais enregistrés.'));
            } else {
                $output .= $this->displayWarning($this->l('Email d\'alerte invalide : non enregistré. Autres paramètres sauvegardés.'));
            }
        }

        return $output . $this->renderConfigForm($defs);
    }

    /**
     * Construit le tableau de transporteurs + rendu du template BO.
     *
     * @param array $defs
     *
     * @return string
     */
    protected function renderConfigForm(array $defs)
    {
        $rows = [];
        foreach ($defs as $def) {
            $code    = strtoupper($def['code']);
            $id      = (int) Configuration::get('SNT_CARRIER_ID_' . $code);
            $idRef   = (int) Configuration::get('SNT_CARRIER_REF_' . $code);
            $carrier = $id ? new Carrier($id) : null;

            $rows[] = [
                'code'         => $def['code'],
                'name'         => $def['name'],
                'type'         => $def['type'],
                'provider'     => isset($def['provider']) ? $def['provider'] : '—',
                'zones'        => implode(', ', $def['zones']),
                'delay'        => $def['delay'],
                'id_carrier'   => $id,
                'id_reference' => $idRef,
                'provisioned'  => (bool) ($carrier && Validate::isLoadedObject($carrier) && !$carrier->deleted),
                'active'       => (bool) ($carrier && Validate::isLoadedObject($carrier) && $carrier->active),
            ];
        }

        $this->context->smarty->assign([
            'snt_rows'        => $rows,
            'snt_relay'       => [
                'mock'              => (bool) Configuration::get('SNT_RELAY_MOCK'),
                'colissimo_account' => Configuration::get('SNT_COLISSIMO_ACCOUNT'),
                'colissimo_wsdl'    => Configuration::get('SNT_COLISSIMO_WSDL'),
                'has_password'      => (bool) Configuration::get('SNT_COLISSIMO_PASSWORD'),
                'chrono_account'    => Configuration::get('SNT_CHRONOPOST_ACCOUNT'),
                'chrono_wsdl'       => Configuration::get('SNT_CHRONOPOST_WSDL'),
                'chrono_has_password' => (bool) Configuration::get('SNT_CHRONOPOST_PASSWORD'),
                'chrono_s2s_account'  => Configuration::get('SNT_CHRONOPOST_S2S_ACCOUNT'),
                'chrono_s2s_has_password' => (bool) Configuration::get('SNT_CHRONOPOST_S2S_PASSWORD'),
                'alert_email'       => Configuration::get('SNT_RELAY_ALERT_EMAIL'),
            ],
            'snt_form_action' => AdminController::$currentIndex . '&configure=' . $this->name
                . '&token=' . Tools::getAdminTokenLite('AdminModules'),
        ]);

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    /* ============================ HOOKS RELAIS ============================ */

    /**
     * Charge Leaflet + assets relais sur la page checkout, et injecte la config JS.
     */
    public function hookDisplayHeader($params)
    {
        if (!isset($this->context->controller->php_self) || $this->context->controller->php_self !== 'order') {
            return;
        }

        $this->context->controller->registerStylesheet(
            'leaflet-css',
            'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css',
            ['server' => 'remote', 'media' => 'all', 'priority' => 150]
        );
        $this->context->controller->registerJavascript(
            'leaflet-js',
            'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js',
            ['server' => 'remote', 'position' => 'bottom', 'priority' => 150]
        );
        $this->context->controller->registerStylesheet(
            'snt-relay-css',
            'modules/' . $this->name . '/views/css/relay-map.css'
        );
        $this->context->controller->registerJavascript(
            'snt-relay-js',
            'modules/' . $this->name . '/views/js/relay-map.js',
            ['position' => 'bottom', 'priority' => 200]
        );

        Media::addJsDef([
            'sntRelay' => [
                'searchUrl' => $this->context->link->getModuleLink($this->name, 'relay', [], true),
                'token'     => Tools::encrypt('snt_carriers/relay'), // même calcul que le contrôleur front
                'i18n'      => [
                    'postcode'    => $this->l('Code postal'),
                    'city'        => $this->l('Ville'),
                    'search'      => $this->l('Rechercher'),
                    'close'       => $this->l('Fermer'),
                    'loading'     => $this->l('Recherche…'),
                    'choose'      => $this->l('Choisir'),
                    'change'      => $this->l('Changer'),
                    'noResult'    => $this->l('Aucun point relais trouvé pour ce code postal.'),
                    'unavailable' => $this->l('Recherche indisponible. Choisissez un autre mode de livraison.'),
                    'badPostcode'   => $this->l('Code postal invalide.'),
                    'badPostcodeFr' => $this->l('Code postal invalide : 5 chiffres attendus.'),
                    'needInput'     => $this->l('Saisissez un code postal.'),
                    'saveError'   => $this->l('Impossible d\'enregistrer ce point relais.'),
                ],
            ],
        ]);
    }

    /**
     * Injecte le slot relais sous les transporteurs type=relay.
     */
    public function hookDisplayCarrierExtraContent($params)
    {
        $carrier = isset($params['carrier']) ? $params['carrier'] : null;
        $idCarrier = 0;
        if (is_array($carrier) && isset($carrier['id'])) {
            $idCarrier = (int) $carrier['id'];
        } elseif (is_object($carrier) && isset($carrier->id)) {
            $idCarrier = (int) $carrier->id;
        }
        if (!$idCarrier) {
            return '';
        }

        $def = $this->getDefByCarrierId($idCarrier);
        if (!$def || $def['type'] !== 'relay') {
            return ''; // rien pour les transporteurs domicile
        }

        $postcode = '';
        $country  = 'FR';
        $address  = '';
        $city     = '';
        $cart = $this->context->cart;
        if (Validate::isLoadedObject($cart) && $cart->id_address_delivery) {
            $addr = new Address((int) $cart->id_address_delivery);
            if (Validate::isLoadedObject($addr)) {
                $postcode = $addr->postcode;
                $address  = trim($addr->address1 . ' ' . $addr->address2);
                $city     = $addr->city;
                $iso = Country::getIsoById((int) $addr->id_country);
                if ($iso) {
                    $country = $iso;
                }
            }
        }

        $selected = false;
        if (Validate::isLoadedObject($cart)) {
            $row = Db::getInstance()->getRow('SELECT payload_json FROM `' . _DB_PREFIX_ . 'snt_cart_relay` WHERE id_cart = ' . (int) $cart->id);
            if ($row) {
                $p = json_decode($row['payload_json'], true);
                if (is_array($p)) {
                    $selected = $p;
                }
            }
        }

        $this->context->smarty->assign([
            'snt_code'       => $def['code'],
            'snt_provider'   => isset($def['provider']) ? $def['provider'] : '',
            'snt_id_carrier' => $idCarrier,
            'snt_postcode'   => $postcode,
            'snt_country'    => $country,
            'snt_address'    => $address,
            'snt_city'       => $city,
            'snt_selected'   => $selected,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/carrier_extra.tpl');
    }

    /**
     * Matérialise l'adresse relais à la validation de commande (aucun appel externe).
     */
    public function hookActionValidateOrder($params)
    {
        if (!isset($params['order'], $params['cart'])) {
            return;
        }
        try {
            RelayAddressMaterializer::materialize($params['order'], $params['cart']);
        } catch (Exception $e) {
            PrestaShopLogger::addLog('[snt_carriers] materialize KO : ' . $e->getMessage(), 3);
        }
    }

    /**
     * Validation serveur : relais obligatoire pour un transporteur type=relay.
     * (Le blocage JS n'est qu'un confort ; ceci est la vraie garde.)
     */
    public function hookActionValidateStepComplete($params)
    {
        if (empty($params['step']) || !is_object($params['step'])) {
            return;
        }
        if (stripos(get_class($params['step']), 'DeliveryStep') === false) {
            return;
        }

        $cart = $this->context->cart;
        if (!Validate::isLoadedObject($cart)) {
            return;
        }
        $def = $this->getDefByCarrierId((int) $cart->id_carrier);
        if (!$def || $def['type'] !== 'relay') {
            return;
        }

        $relay = Db::getInstance()->getValue('SELECT relay_id FROM `' . _DB_PREFIX_ . 'snt_cart_relay` WHERE id_cart = ' . (int) $cart->id);
        if (!$relay) {
            if (array_key_exists('completed', $params)) {
                $params['completed'] = false;
            }
            $this->context->controller->errors[] = $this->l('Veuillez choisir un point relais pour ce mode de livraison.');
        }
    }

    /**
     * Retrouve la définition (carriers.php) d'un transporteur à partir de son id_carrier courant.
     *
     * @return array|null
     */
    protected function getDefByCarrierId($idCarrier)
    {
        $idCarrier = (int) $idCarrier;
        if (!$idCarrier) {
            return null;
        }
        foreach ($this->getCarrierDefs() as $def) {
            if ((int) Configuration::get('SNT_CARRIER_ID_' . strtoupper($def['code'])) === $idCarrier) {
                return $def;
            }
        }

        return null;
    }
}
