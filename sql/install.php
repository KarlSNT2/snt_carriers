<?php
/**
 * Requêtes SQL d'installation du module snt_carriers.
 * Retourne un tableau de requêtes exécutées par Snt_Carriers::installTable().
 *
 * Table snt_cart_relay : un seul point relais par panier (dernier choix gagne).
 * Le payload normalisé complet est conservé pour matérialiser l'Address à la commande.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

return [
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'snt_cart_relay` (
        `id_cart`      INT UNSIGNED NOT NULL,
        `id_shop`      INT UNSIGNED NOT NULL DEFAULT 1,
        `id_carrier`   INT UNSIGNED NOT NULL,
        `provider`     VARCHAR(32)  NOT NULL,
        `relay_id`     VARCHAR(64)  NOT NULL,
        `payload_json` TEXT         NOT NULL,
        `date_upd`     DATETIME     NOT NULL,
        PRIMARY KEY (`id_cart`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4;',
];
