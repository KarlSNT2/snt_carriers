<?php
/**
 * Fournisseur FACTICE de points relais.
 *
 * Renvoie des points crédibles dérivés du code postal, au format normalisé,
 * pour développer et valider TOUTE la chaîne front (carte, sélection, adresse)
 * sans dépendre d'une API transporteur réelle.
 *
 * Activé quand la clé Configuration SNT_RELAY_MOCK = 1 (ou provider sans credentials).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MockRelayProvider implements RelayProviderInterface
{
    /** @var string libellé du provider mocké (pour varier les noms) */
    protected $providerLabel;

    public function __construct($providerLabel = 'relay')
    {
        $this->providerLabel = $providerLabel;
    }

    public function search($postcode, $country, array $opts = [])
    {
        $postcode = preg_replace('/\s+/', '', (string) $postcode);
        // Base géographique approximative (centre France) + décalage déterministe par CP.
        $seed = (float) (is_numeric($postcode) ? $postcode : 75000);
        $baseLat = 48.85 + (($seed % 100) - 50) / 500.0;
        $baseLng = 2.35 + ((floor($seed / 100) % 100) - 50) / 500.0;

        $samples = [
            ['Tabac de la Gare',   '12 rue des Lilas'],
            ['Presse du Centre',   '5 place du Marché'],
            ['Superette Bonjour',  '48 avenue de la République'],
            ['Point Relais Express', '3 boulevard Voltaire'],
            ['Librairie Papeterie', '27 rue Nationale'],
        ];

        $points = [];
        $i = 0;
        foreach ($samples as $s) {
            $points[] = [
                'id'         => strtoupper($country) . '-' . $postcode . '-' . ($i + 1),
                'name'       => $s[0],
                'address'    => $s[1],
                'zip'        => $postcode !== '' ? $postcode : '75011',
                'city'       => isset($opts['city']) && $opts['city'] !== '' ? $opts['city'] : 'Ville',
                'lat'        => round($baseLat + ($i * 0.004), 6),
                'lng'        => round($baseLng + ($i * 0.005), 6),
                'hours'      => [
                    ['day' => 'lundi',    'slots' => ['09:00-12:30', '14:00-19:00']],
                    ['day' => 'mardi',    'slots' => ['09:00-12:30', '14:00-19:00']],
                    ['day' => 'mercredi', 'slots' => ['09:00-12:30', '14:00-19:00']],
                    ['day' => 'jeudi',    'slots' => ['09:00-12:30', '14:00-19:00']],
                    ['day' => 'vendredi', 'slots' => ['09:00-12:30', '14:00-19:00']],
                    ['day' => 'samedi',   'slots' => ['09:00-12:30']],
                    ['day' => 'dimanche', 'slots' => []],
                ],
                'distance_m' => 150 + ($i * 220),
            ];
            $i++;
        }

        return $points;
    }
}
