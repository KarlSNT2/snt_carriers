<?php
/**
 * Fournisseur RÉEL de points relais Colissimo — API Widget REST.
 *
 * Flux (identique au module Colissimo natif) :
 *   1) POST /widget-colissimo/rest/authenticate.rest  {login, password}  -> { token } (JWT ~30 min)
 *   2) GET  /widget-colissimo/rest/GetPointsRetraitGET.rest?data=base64(JSON{adresse,codePostal,ville,pays,filterRelay,token})
 *
 * Le token est mis en cache (Configuration) pour éviter une ré-auth à chaque recherche.
 * Credentials (login = n° de compte, password) lus depuis la config BO — jamais en dur.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class ColissimoRelayProvider implements RelayProviderInterface
{
    /** @var string login = n° de compte Colissimo */
    protected $login;
    /** @var string mot de passe API */
    protected $password;
    /** @var string base URL de l'API widget */
    protected $baseUrl;

    const DEFAULT_BASE = 'https://ws.colissimo.fr/widget-colissimo/rest';
    const TOKEN_TTL    = 1500; // 25 min (JWT valable ~30 min)

    public function __construct($login, $password, $baseUrl = null)
    {
        $this->login    = (string) $login;
        $this->password = (string) $password;
        // Rétro-compat : l'ancien champ "WSDL" pouvait contenir une URL ; on n'accepte
        // que si ça pointe vers le widget, sinon on force la base par défaut.
        $baseUrl = trim((string) $baseUrl);
        $this->baseUrl = ($baseUrl !== '' && strpos($baseUrl, 'widget-colissimo') !== false)
            ? rtrim($baseUrl, '/')
            : self::DEFAULT_BASE;
    }

    public function search($postcode, $country, array $opts = [])
    {
        if ($this->login === '' || $this->password === '') {
            throw new Exception('Credentials Colissimo manquants (config BO).');
        }

        $token = $this->getToken();

        $payload = [
            // NB : "addresse" avec double d — coquille de l'API Colissimo, à respecter tel quel.
            'addresse'          => isset($opts['address']) ? (string) $opts['address'] : '',
            'codePostal'        => (string) $postcode,
            'ville'             => isset($opts['city']) ? (string) $opts['city'] : '',
            'pays'              => strtoupper((string) $country),
            'dyPreparationTime' => 1,
            'filterRelay'       => 1,
            'token'             => $token,
        ];

        $url = $this->baseUrl . '/GetPointsRetraitGET.rest?data=' . urlencode(base64_encode(json_encode($payload)));
        $resp = $this->httpGet($url);

        $json = json_decode($resp, true);
        if (!is_array($json)) {
            throw new Exception('Réponse Colissimo illisible.');
        }
        // Le widget renvoie parfois errorCode/errorMessage.
        if (!empty($json['errorCode']) && (int) $json['errorCode'] !== 0) {
            $msg = isset($json['errorMessage']) ? $json['errorMessage'] : ('code ' . $json['errorCode']);
            throw new Exception('Colissimo : ' . $msg);
        }

        // La liste peut s'appeler différemment ou être au niveau racine selon la variante d'API.
        $list = null;
        foreach (['listePointRetraitAcheminement', 'listePointRetrait', 'points', 'pointRetraitAcheminement'] as $key) {
            if (isset($json[$key]) && is_array($json[$key])) {
                $list = $json[$key];
                break;
            }
        }
        if ($list === null) {
            // Liste éventuellement au top-level (tableau indexé de points).
            $list = (isset($json[0]) && is_array($json[0])) ? $json : [];
        }

        if (empty($list)) {
            // Diagnostic : on trace la requête envoyée + la structure de réponse.
            $sent = $payload;
            unset($sent['token']);
            PrestaShopLogger::addLog(
                '[snt_carriers] Colissimo 0 point. Envoyé: ' . json_encode($sent, JSON_UNESCAPED_UNICODE)
                . ' | Clés réponse: [' . implode(', ', array_keys($json)) . '] | '
                . Tools::substr($resp, 0, 800),
                1
            );
        }

        $points = [];
        foreach ($list as $p) {
            if (is_array($p)) {
                $points[] = $this->normalize($p);
            }
        }

        return $points;
    }

    /**
     * Récupère un token widget, avec cache Configuration (TTL ~25 min).
     */
    protected function getToken()
    {
        $cached = Configuration::get('SNT_COLISSIMO_TOKEN');
        $ts     = (int) Configuration::get('SNT_COLISSIMO_TOKEN_TS');
        if ($cached && (time() - $ts) < self::TOKEN_TTL) {
            return $cached;
        }

        $resp = $this->httpPostJson(
            $this->baseUrl . '/authenticate.rest',
            ['login' => $this->login, 'password' => $this->password]
        );
        $data = json_decode($resp, true);
        if (!is_array($data) || empty($data['token'])) {
            $msg = (is_array($data) && isset($data['messages'][0]['messageContent']))
                ? $data['messages'][0]['messageContent']
                : 'authentification échouée';
            throw new Exception('Colissimo auth : ' . $msg);
        }

        Configuration::updateValue('SNT_COLISSIMO_TOKEN', $data['token']);
        Configuration::updateValue('SNT_COLISSIMO_TOKEN_TS', time());

        return $data['token'];
    }

    /**
     * Mappe un point Colissimo (tableau JSON) vers le format normalisé.
     */
    protected function normalize(array $p)
    {
        $addr = trim(implode(' ', array_filter([
            isset($p['adresse1']) ? $p['adresse1'] : '',
            isset($p['adresse2']) ? $p['adresse2'] : '',
            isset($p['adresse3']) ? $p['adresse3'] : '',
        ])));

        return [
            'id'         => isset($p['identifiant']) ? (string) $p['identifiant'] : '',
            'name'       => isset($p['nom']) ? (string) $p['nom'] : '',
            'address'    => $addr,
            'zip'        => isset($p['codePostal']) ? (string) $p['codePostal'] : '',
            'city'       => isset($p['localite']) ? (string) $p['localite'] : '',
            'lat'        => isset($p['coordGeolocalisationLatitude']) ? $this->toFloat($p['coordGeolocalisationLatitude']) : null,
            'lng'        => isset($p['coordGeolocalisationLongitude']) ? $this->toFloat($p['coordGeolocalisationLongitude']) : null,
            'hours'      => $this->mapHours($p),
            'distance_m' => isset($p['distanceEnMetres']) ? (int) $p['distanceEnMetres'] : null,
        ];
    }

    protected function toFloat($v)
    {
        return (float) str_replace(',', '.', (string) $v);
    }

    /**
     * Horaires depuis les champs horairesOuverture<Jour> ("08:00-12:00 14:00-18:00" ; "00:00-00:00" = fermé).
     */
    protected function mapHours(array $p)
    {
        $days = [
            'lundi'    => 'horairesOuvertureLundi',
            'mardi'    => 'horairesOuvertureMardi',
            'mercredi' => 'horairesOuvertureMercredi',
            'jeudi'    => 'horairesOuvertureJeudi',
            'vendredi' => 'horairesOuvertureVendredi',
            'samedi'   => 'horairesOuvertureSamedi',
            'dimanche' => 'horairesOuvertureDimanche',
        ];

        $hours = [];
        foreach ($days as $label => $field) {
            $raw = isset($p[$field]) ? trim((string) $p[$field]) : '';
            $slots = [];
            if ($raw !== '') {
                foreach (preg_split('/\s+/', $raw) as $slot) {
                    $slot = trim($slot);
                    if ($slot !== '' && $slot !== '00:00-00:00') {
                        $slots[] = $slot;
                    }
                }
            }
            $hours[] = ['day' => $label, 'slots' => $slots];
        }

        return $hours;
    }

    /* ------------------------- HTTP (cURL) ------------------------- */

    protected function httpGet($url)
    {
        return $this->http($url, null);
    }

    protected function httpPostJson($url, array $body)
    {
        return $this->http($url, json_encode($body));
    }

    /**
     * @param string      $url
     * @param string|null $jsonBody null = GET, sinon POST JSON
     *
     * @return string corps de réponse
     *
     * @throws Exception réseau / HTTP >= 400
     */
    protected function http($url, $jsonBody)
    {
        if (!function_exists('curl_init')) {
            throw new Exception('Extension cURL indisponible.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Content-Type: application/json'],
        ]);
        if ($jsonBody !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        }

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            throw new Exception('cURL Colissimo : ' . $error);
        }
        if ($code >= 400) {
            throw new Exception('Colissimo HTTP ' . $code);
        }

        return (string) $body;
    }
}
