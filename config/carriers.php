<?php
/**
 * Définition data-driven des transporteurs SNT.
 *
 * Ajouter un transporteur = ajouter une ligne ici + relancer l'upgrade.
 * Ne JAMAIS définir un transporteur en dur dans le code.
 *
 * Champs :
 *  - code     : identifiant stable interne (sert de suffixe aux clés Configuration)
 *  - name     : nom affiché au front / BO
 *  - type     : 'home' (domicile) | 'relay' (point relais)
 *  - provider : (relay uniquement) fournisseur de la recherche relais
 *  - zones    : codes de zones logiques -> résolus en id_zone PrestaShop (voir CarrierProvisioner::resolveZoneIds)
 *  - delay    : délai de livraison affiché
 *  - tax      : nom (ou id) du groupe de règles de taxe appliqué au PORT.
 *               Résolu par nom dans ps_tax_rules_group. '' ou absent = aucune taxe.
 *               IMPORTANT : la taxe est data-driven ICI pour être ré-appliquée à chaque
 *               provisioning. Un réglage fait à la main dans le BO serait PERDU lors
 *               d'une re-création de transporteur (mécanisme id_reference).
 *
 * MVP : seul le type 'home' est provisionné (voir snt_carriers::MVP_TYPES).
 *       Les transporteurs 'relay' sont déjà déclarés ici pour la suite.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

// Groupe de taxe standard FR (20%) — appliqué à tous les transporteurs.
$fr20 = 'FR Taux standard (20%)';

return [
    ['code' => 'colissimo_dom',   'name' => 'Colissimo Domicile',             'type' => 'home',  'zones' => ['fr'],      'delay' => '2 à 3 jours ouvrés', 'tax' => $fr20, 'native_fees' => true],
    ['code' => 'colissimo_relay', 'name' => 'Colissimo Point Relais',         'type' => 'relay', 'provider' => 'colissimo',  'zones' => ['fr'],      'delay' => '2 à 4 jours ouvrés', 'tax' => $fr20, 'native_fees' => true],
    ['code' => 'colissimo_om',    'name' => 'Colissimo Outre-mer',            'type' => 'home',  'zones' => ['om'],      'delay' => '5 à 8 jours ouvrés', 'tax' => $fr20],
    ['code' => 'chrono_s2s',      'name' => 'Chronopost Shop2Shop',           'type' => 'relay', 'provider' => 'chronopost', 'zones' => ['fr'],      'delay' => '2 à 3 jours ouvrés', 'tax' => $fr20, 's2s' => true],
    ['code' => 'chrono_s2s_eu',   'name' => 'Chronopost Shop2Shop Europe',    'type' => 'relay', 'provider' => 'chronopost', 'zones' => ['eu'],      'delay' => '3 à 5 jours ouvrés', 'tax' => $fr20, 's2s' => true],
    ['code' => 'chrono_dom',      'name' => 'Chronopost Domicile',            'type' => 'home',  'zones' => ['fr'],      'delay' => '24 à 48 h',         'tax' => $fr20],
    ['code' => 'chrono_relay',    'name' => 'Chronopost Point Relais',        'type' => 'relay', 'provider' => 'chronopost', 'zones' => ['fr'],      'delay' => '2 à 3 jours ouvrés', 'tax' => $fr20],
    ['code' => 'gls_dom',         'name' => 'GLS Domicile',                   'type' => 'home',  'zones' => ['fr', 'eu'], 'delay' => '2 à 3 jours ouvrés', 'tax' => $fr20, 'native_fees' => true],
    ['code' => 'gls_relay',       'name' => 'GLS Point Relais',               'type' => 'relay', 'provider' => 'gls',        'zones' => ['fr'],      'delay' => '2 à 4 jours ouvrés', 'tax' => $fr20],
    ['code' => 'ups_saver',       'name' => 'UPS Express Saver',              'type' => 'home',  'zones' => ['fr', 'eu'], 'delay' => '1 à 2 jours ouvrés', 'tax' => $fr20],
    ['code' => 'ups_saver_ap',    'name' => 'UPS Express Saver Access Point', 'type' => 'relay', 'provider' => 'ups',        'zones' => ['fr', 'eu'], 'delay' => '1 à 2 jours ouvrés', 'tax' => $fr20],
];
