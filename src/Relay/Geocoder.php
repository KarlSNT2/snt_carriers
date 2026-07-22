<?php
/**
 * Géocodeur léger basé sur la Base Adresse Nationale (BAN) — https://api-adresse.data.gouv.fr
 * Gratuit, sans clé. Utilisé UNIQUEMENT pour compléter CP <-> ville avant la recherche relais
 * (ex. Colissimo exige la ville ; on la déduit du code postal, et inversement).
 *
 * Dégradation gracieuse : en cas d'échec réseau, on renvoie les entrées telles quelles.
 * FR uniquement (la BAN ne couvre que la France).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Geocoder
{
    const BASE = 'https://api-adresse.data.gouv.fr/search/';

    /** Score BAN minimal accepté (en dessous = match flou peu fiable, ignoré). */
    const MIN_SCORE = 0.4;

    /**
     * Complète le couple (postcode, city) en interrogeant la BAN si l'un manque.
     *
     * @return array [postcode, city] complété au mieux
     */
    public static function complete($postcode, $city, $country = 'FR')
    {
        $postcode = trim((string) $postcode);
        $city     = trim((string) $city);
        $country  = strtoupper((string) $country);

        // Rien à faire : hors FR, ou déjà complet, ou tout vide.
        if ($country !== 'FR' || ($postcode !== '' && $city !== '') || ($postcode === '' && $city === '')) {
            return [$postcode, $city];
        }

        $query = $postcode !== '' ? $postcode : $city;
        $props = self::query($query);
        if (!$props) {
            return [$postcode, $city];
        }

        // Anti-match-flou : on ignore un résultat au score trop faible (ex. lettres au hasard).
        if (isset($props['score']) && (float) $props['score'] < self::MIN_SCORE) {
            return [$postcode, $city];
        }
        // Recherche par CP : le CP retourné doit correspondre, sinon la BAN a dérivé
        // vers une autre commune -> on ne complète pas la ville (Colissimo renverra 0,
        // ce qui est honnête, plutôt que des relais dans une ville sans rapport).
        if ($postcode !== '' && !empty($props['postcode']) && (string) $props['postcode'] !== $postcode) {
            return [$postcode, $city];
        }

        if ($postcode === '' && !empty($props['postcode'])) {
            $postcode = (string) $props['postcode'];
        }
        if ($city === '' && !empty($props['city'])) {
            $city = (string) $props['city'];
        } elseif ($city === '' && !empty($props['name'])) {
            $city = (string) $props['name'];
        }

        return [$postcode, $city];
    }

    /**
     * @param string $q terme de recherche (CP ou ville)
     *
     * @return array|null properties du meilleur résultat, ou null
     *
     * NB : pas de filtre type=municipality — il renvoie [] pour certains CP
     * (ex. 76100 Rouen). La requête simple retourne city + postcode de façon fiable.
     */
    protected static function query($q)
    {
        if (!function_exists('curl_init') || $q === '') {
            return null;
        }

        $url = self::BASE . '?' . http_build_query(['q' => $q, 'limit' => 1]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $ok   = !curl_errno($ch) && (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) < 400;
        curl_close($ch);

        if (!$ok || !$body) {
            return null;
        }

        $json = json_decode($body, true);
        if (!is_array($json) || empty($json['features'][0]['properties'])) {
            return null;
        }

        return $json['features'][0]['properties'];
    }
}
