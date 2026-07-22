<?php
/**
 * Contrôleur front AJAX du module snt_carriers.
 *
 *  - action=search : proxy vers le provider (Colissimo/... ou mock) -> points normalisés.
 *  - action=save   : persiste le point relais choisi dans snt_cart_relay (1 par panier).
 *
 * Sécurité : token léger (Tools::encrypt), whitelist provider, validation des entrées.
 * Aucun appel externe pendant la validation de commande — la recherche est déclenchée
 * par le client, en async, hors checkout.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'snt_carriers/src/Relay/RelayProviderFactory.php';
require_once _PS_MODULE_DIR_ . 'snt_carriers/src/Relay/Geocoder.php';
require_once _PS_MODULE_DIR_ . 'snt_carriers/src/RelayAlerter.php';

class Snt_carriersRelayModuleFrontController extends ModuleFrontController
{
    /** Jeton attendu (même calcul côté hook displayHeader). */
    public static function token()
    {
        return Tools::encrypt('snt_carriers/relay');
    }

    public function postProcess()
    {
        // Anti-CSRF léger.
        if (!hash_equals(self::token(), (string) Tools::getValue('token'))) {
            $this->json(['error' => true, 'message' => $this->trans('Session expirée, rechargez la page.', [], 'Modules.Sntcarriers.Shop')], 403);
        }

        $action = Tools::getValue('action');
        if ($action === 'search') {
            $this->processSearch();
        } elseif ($action === 'save') {
            $this->processSave();
        } else {
            $this->json(['error' => true, 'message' => 'Action inconnue.'], 400);
        }
    }

    protected function processSearch()
    {
        $provider = strtolower(trim((string) Tools::getValue('provider')));
        $postcode = Tools::substr(trim(preg_replace('/[^0-9A-Za-z \-]/', '', (string) Tools::getValue('postcode'))), 0, 10);
        $country  = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) Tools::getValue('country'))) ?: 'FR';
        $city     = Tools::substr((string) Tools::getValue('city'), 0, 64);
        $address  = Tools::substr((string) Tools::getValue('address'), 0, 128);

        if (!in_array($provider, RelayProviderFactory::KNOWN_PROVIDERS, true)) {
            $this->json(['error' => true, 'message' => $this->clientError()], 400);
        }
        // FR : on exige un vrai code postal à 5 chiffres (sauf si une ville est fournie,
        // ex. recherche initiale depuis l'adresse de livraison). Bloque lettres / 6 chiffres.
        if ($country === 'FR' && Tools::strlen($city) < 2 && !preg_match('/^\d{5}$/', $postcode)) {
            $this->json(['error' => true, 'message' => $this->trans('Code postal invalide : saisissez 5 chiffres.', [], 'Modules.Sntcarriers.Shop')], 400);
        }
        if (Tools::strlen($postcode) < 2 && Tools::strlen($city) < 2) {
            $this->json(['error' => true, 'message' => $this->trans('Saisissez un code postal.', [], 'Modules.Sntcarriers.Shop')], 400);
        }
        list($postcode, $city) = Geocoder::complete($postcode, $city, $country);
        if (Tools::strlen($postcode) < 3) {
            $this->json(['error' => true, 'message' => $this->trans('Localité introuvable, vérifiez le code postal.', [], 'Modules.Sntcarriers.Shop')], 400);
        }

        // Contexte transporteur (ex. Chronopost Shop2Shop = compte + type différents).
        $code = strtolower(preg_replace('/[^a-z0-9_]/i', '', (string) Tools::getValue('code')));
        $opts = [];
        if ($code !== '') {
            $defs = include _PS_MODULE_DIR_ . 'snt_carriers/config/carriers.php';
            if (is_array($defs)) {
                foreach ($defs as $d) {
                    if ($d['code'] === $code) {
                        $opts['s2s'] = !empty($d['s2s']);
                        break;
                    }
                }
            }
        }

        try {
            $providerObj = RelayProviderFactory::make($provider, $opts);
            $points = $providerObj->search($postcode, $country, ['city' => $city, 'address' => $address]);
        } catch (Exception $e) {
            // Log + alerte équipes (throttlée), puis message client invitant à changer de mode.
            RelayAlerter::notifyFailure($provider, $e->getMessage(), [
                'postcode' => $postcode,
                'country'  => $country,
            ]);
            $this->json(['error' => true, 'message' => $this->clientError()], 502);
        }

        $this->json(['error' => false, 'points' => array_values($points)]);
    }

    protected function processSave()
    {
        $provider = strtolower(trim((string) Tools::getValue('provider')));
        $relayId  = Tools::substr(trim((string) Tools::getValue('relay_id')), 0, 64);
        $payload  = (string) Tools::getValue('payload');

        if (!in_array($provider, RelayProviderFactory::KNOWN_PROVIDERS, true) || $relayId === '') {
            $this->json(['error' => true, 'message' => $this->trans('Point relais invalide.', [], 'Modules.Sntcarriers.Shop')], 400);
        }

        $point = json_decode($payload, true);
        if (!is_array($point) || !isset($point['id']) || (string) $point['id'] !== $relayId) {
            $this->json(['error' => true, 'message' => $this->trans('Point relais invalide.', [], 'Modules.Sntcarriers.Shop')], 400);
        }

        $cart = $this->context->cart;
        if (!Validate::isLoadedObject($cart)) {
            $this->json(['error' => true, 'message' => $this->trans('Panier introuvable.', [], 'Modules.Sntcarriers.Shop')], 400);
        }

        Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'snt_cart_relay`
                (id_cart, id_shop, id_carrier, provider, relay_id, payload_json, date_upd)
             VALUES (
                ' . (int) $cart->id . ',
                ' . (int) $this->context->shop->id . ',
                ' . (int) $cart->id_carrier . ',
                "' . pSQL($provider) . '",
                "' . pSQL($relayId) . '",
                "' . pSQL(json_encode($point), true) . '",
                NOW()
             )
             ON DUPLICATE KEY UPDATE
                id_carrier   = ' . (int) $cart->id_carrier . ',
                provider     = "' . pSQL($provider) . '",
                relay_id     = "' . pSQL($relayId) . '",
                payload_json = "' . pSQL(json_encode($point), true) . '",
                date_upd     = NOW()'
        );

        $this->json(['error' => false, 'saved' => true, 'point' => $point]);
    }

    protected function clientError()
    {
        return $this->trans(
            'La recherche de points relais est momentanément indisponible. Merci de choisir un autre mode de livraison.',
            [],
            'Modules.Sntcarriers.Shop'
        );
    }

    /**
     * Renvoie une réponse JSON et arrête l'exécution.
     */
    protected function json(array $data, $httpCode = 200)
    {
        if (function_exists('http_response_code')) {
            http_response_code($httpCode);
        }
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }
}
