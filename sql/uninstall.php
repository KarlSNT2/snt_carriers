<?php
/**
 * Requêtes SQL de désinstallation du module snt_carriers.
 * Retourne un tableau de requêtes exécutées par Snt_Carriers::dropTable().
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

return [
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'snt_cart_relay`;',
];
