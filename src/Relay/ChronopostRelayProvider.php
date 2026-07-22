<?php
/**
 * Fournisseur RÉEL de points relais Chronopost — web-service SOAP recherchePointChronopost.
 *
 *   WSDL par défaut : https://ws.chronopost.fr/recherchebt-ws-cxf/PointRelaisServiceWS?wsdl
 *   Méthode         : recherchePointChronopost
 *
 * Credentials (n° de compte + mot de passe) lus depuis la config BO — jamais en dur.
 * Réponse mappée d'après un appel réel (typeDePoint "P", listePointRelais[]).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class ChronopostRelayProvider implements RelayProviderInterface
{
    /** @var string n° de compte Chronopost */
    protected $account;
    /** @var string mot de passe API */
    protected $password;
    /** @var string */
    protected $wsdl;
    /** @var string type de point : 'P' = Point Relais, 'C' = Shop2Shop/ToShop */
    protected $type;

    const DEFAULT_WSDL = 'https://ws.chronopost.fr/recherchebt-ws-cxf/PointRelaisServiceWS?wsdl';

    /** Jours Chronopost : 1 = lundi … 7 = dimanche. */
    protected static $days = [
        1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi',
        5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche',
    ];

    public function __construct($account, $password, $wsdl = null, $type = 'P')
    {
        $this->account  = (string) $account;
        $this->password = (string) $password;
        $this->wsdl     = $wsdl ? (string) $wsdl : self::DEFAULT_WSDL;
        $this->type     = ($type === 'C') ? 'C' : 'P';
    }

    public function search($postcode, $country, array $opts = [])
    {
        if ($this->account === '' || $this->password === '') {
            throw new Exception('Credentials Chronopost manquants (config BO).');
        }
        if (!class_exists('SoapClient')) {
            throw new Exception('Extension PHP SOAP indisponible sur ce serveur.');
        }

        $client = new SoapClient($this->wsdl, [
            'connection_timeout' => 8,
            'cache_wsdl'         => WSDL_CACHE_MEMORY,
            'trace'              => false,
            'exceptions'         => true,
        ]);

        // Contrat aligné sur le module Chronopost natif (getPointRelais2).
        $countryCode = strtoupper((string) $country);
        $request = [
            'accountNumber'      => $this->account,
            'password'           => $this->password,
            'address'            => isset($opts['address']) ? Tools::substr((string) $opts['address'], 0, 60) : '',
            'zipCode'            => (string) $postcode,
            'city'               => isset($opts['city']) ? (string) $opts['city'] : '',
            'countryCode'        => $countryCode,
            'type'               => $this->type, // 'P' = Point Relais, 'C' = Shop2Shop
            'service'            => 'L',    // valeur exigée par le WS (cf. module natif)
            'weight'             => isset($opts['weight']) ? (int) $opts['weight'] : 0,
            'shippingDate'       => date('d/m/Y'),
            'maxPointChronopost' => 20,
            'maxDistanceSearch'  => 40,
            'holidayTolerant'    => 1,
        ];

        // FR / FX / MC -> WS national ; autres pays -> WS international.
        $method = in_array($countryCode, ['FR', 'FX', 'MC'], true)
            ? 'recherchePointChronopost'
            : 'recherchePointChronopostInter';

        try {
            $response = $client->$method($request);
        } catch (SoapFault $e) {
            throw new Exception('Chronopost SOAP fault : ' . $e->getMessage());
        }

        $return = isset($response->return) ? $response->return : null;
        if (!$return) {
            throw new Exception('Réponse Chronopost vide.');
        }
        if (isset($return->errorCode) && (int) $return->errorCode !== 0) {
            $msg = isset($return->errorMessage) ? $return->errorMessage : ('code ' . $return->errorCode);
            // Diagnostic : on trace la requête envoyée (sans le mot de passe) pour ajuster vite.
            $dbg = $request;
            unset($dbg['password']);
            PrestaShopLogger::addLog(
                '[snt_carriers] Chronopost erreur "' . $msg . '" — requête: ' . json_encode($dbg, JSON_UNESCAPED_UNICODE),
                2
            );
            throw new Exception('Chronopost : ' . $msg);
        }

        $list = isset($return->listePointRelais) ? $return->listePointRelais : [];
        if (is_object($list)) {
            $list = [$list]; // un seul point -> objet, pas tableau
        }

        $points = [];
        foreach ((array) $list as $p) {
            $points[] = $this->normalize($p);
        }

        return $points;
    }

    protected function normalize($p)
    {
        $addr = trim(implode(' ', array_filter([
            isset($p->adresse1) ? $p->adresse1 : '',
            isset($p->adresse2) ? $p->adresse2 : '',
            isset($p->adresse3) ? $p->adresse3 : '',
        ])));

        return [
            'id'         => isset($p->identifiant) ? (string) $p->identifiant : '',
            'name'       => isset($p->nom) ? (string) $p->nom : '',
            'address'    => $addr,
            'zip'        => isset($p->codePostal) ? (string) $p->codePostal : '',
            'city'       => isset($p->localite) ? (string) $p->localite : '',
            'lat'        => isset($p->coordGeolocalisationLatitude) ? $this->toFloat($p->coordGeolocalisationLatitude) : null,
            'lng'        => isset($p->coordGeolocalisationLongitude) ? $this->toFloat($p->coordGeolocalisationLongitude) : null,
            'hours'      => $this->mapHours($p),
            'distance_m' => isset($p->distanceEnMetre) ? (int) $p->distanceEnMetre : null,
        ];
    }

    protected function toFloat($v)
    {
        return (float) str_replace(',', '.', (string) $v);
    }

    /**
     * Reconstruit les horaires depuis listeHoraireOuverture (jour + horairesAsString).
     * Renvoyé trié du lundi au dimanche.
     */
    protected function mapHours($p)
    {
        $raw = isset($p->listeHoraireOuverture) ? $p->listeHoraireOuverture : [];
        if (is_object($raw)) {
            $raw = [$raw];
        }

        $byDay = [];
        foreach ((array) $raw as $h) {
            $jour = isset($h->jour) ? (int) $h->jour : 0;
            if (!isset(self::$days[$jour])) {
                continue;
            }
            $slots = [];
            $str = isset($h->horairesAsString) ? trim((string) $h->horairesAsString) : '';
            if ($str !== '') {
                foreach (preg_split('/\s+/', $str) as $slot) {
                    $slot = trim($slot);
                    if ($slot !== '' && $slot !== '00:00-00:00') {
                        $slots[] = $slot;
                    }
                }
            }
            $byDay[$jour] = $slots;
        }

        $hours = [];
        foreach (self::$days as $num => $label) {
            $hours[] = ['day' => $label, 'slots' => isset($byDay[$num]) ? $byDay[$num] : []];
        }

        return $hours;
    }
}
