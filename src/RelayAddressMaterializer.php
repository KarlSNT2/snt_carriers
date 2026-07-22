<?php
/**
 * Matérialise le point relais choisi en une Address PrestaShop deleted=1,
 * et l'affecte comme adresse de livraison de la commande.
 *
 * Appelé au hook actionValidateOrder. Aucun appel externe (juste une Address locale).
 * L'ERP lit ensuite cette adresse (champ `other` = provider:relay_id).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RelayAddressMaterializer
{
    /**
     * @param Order $order
     * @param Cart  $cart
     *
     * @return bool true si une adresse relais a été créée et affectée
     */
    public static function materialize(Order $order, Cart $cart)
    {
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'snt_cart_relay` WHERE id_cart = ' . (int) $cart->id
        );
        if (!$row) {
            return false; // pas de relais pour ce panier (transporteur domicile, ou rien choisi)
        }

        $point = json_decode($row['payload_json'], true);
        if (!is_array($point)) {
            PrestaShopLogger::addLog('[snt_carriers] payload relais invalide (cart ' . (int) $cart->id . ')', 3);

            return false;
        }

        // Adresse d'origine (pour récupérer identité / téléphone / pays).
        $origin = new Address((int) $order->id_address_delivery);
        $customer = new Customer((int) $order->id_customer);

        $address = new Address();
        $address->id_customer   = (int) $order->id_customer;
        $address->id_country     = (int) $origin->id_country ?: (int) Configuration::get('PS_COUNTRY_DEFAULT');
        $address->alias          = 'Point relais';
        $address->company        = Tools::substr((string) (isset($point['name']) ? $point['name'] : 'Point relais'), 0, 255);
        $address->lastname       = $customer->lastname ?: ($origin->lastname ?: 'Client');
        $address->firstname      = $customer->firstname ?: ($origin->firstname ?: 'Client');
        $address->address1       = Tools::substr((string) (isset($point['address']) ? $point['address'] : ''), 0, 128);
        $address->postcode       = (string) (isset($point['zip']) ? $point['zip'] : $origin->postcode);
        $address->city           = (string) (isset($point['city']) ? $point['city'] : $origin->city);
        $address->phone          = $origin->phone;
        $address->phone_mobile   = $origin->phone_mobile;
        // `other` = provider:relay_id -> lu par le connecteur ERP.
        $address->other          = Tools::substr($row['provider'] . ':' . $row['relay_id'], 0, 300);
        $address->deleted        = true; // invisible du carnet client

        if (!$address->add()) {
            PrestaShopLogger::addLog('[snt_carriers] Échec création Address relais (cart ' . (int) $cart->id . ')', 3);

            return false;
        }

        // Affecte l'adresse relais comme adresse de livraison de la commande.
        $order->id_address_delivery = (int) $address->id;
        $order->update();

        // Propage aussi sur les order_carrier / order_invoice si présents (best-effort).
        Db::getInstance()->update('orders', ['id_address_delivery' => (int) $address->id], 'id_order = ' . (int) $order->id);

        PrestaShopLogger::addLog(
            '[snt_carriers] Adresse relais matérialisée (order ' . (int) $order->id
            . ', address ' . (int) $address->id . ', ' . $row['provider'] . ':' . $row['relay_id'] . ')',
            1
        );

        return true;
    }
}
