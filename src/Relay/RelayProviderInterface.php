<?php
/**
 * Contrat commun à tous les fournisseurs de recherche de points relais.
 *
 * Quel que soit le transporteur (Colissimo, Chronopost, GLS, UPS), la méthode
 * search() renvoie TOUJOURS le même format normalisé (voir specifiations.md §6) :
 *
 *   [
 *     [
 *       'id'         => 'FR-12345',
 *       'name'       => 'Tabac de la Gare',
 *       'address'    => '12 rue des Lilas',
 *       'zip'        => '75011',
 *       'city'       => 'Paris',
 *       'lat'        => 48.8566,
 *       'lng'        => 2.3522,
 *       'hours'      => [ ['day' => 'lundi', 'slots' => ['09:00-12:30','14:00-19:00']], ... ],
 *       'distance_m' => 320,
 *     ],
 *     ...
 *   ]
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

interface RelayProviderInterface
{
    /**
     * @param string $postcode Code postal de recherche
     * @param string $country  Code pays ISO-2 (ex. 'FR')
     * @param array  $opts     Options éventuelles (weight, city, ...)
     *
     * @return array liste de points relais normalisés (voir en-tête)
     *
     * @throws Exception en cas d'erreur réseau/API (le contrôleur la transforme en réponse d'erreur propre)
     */
    public function search($postcode, $country, array $opts = []);
}
