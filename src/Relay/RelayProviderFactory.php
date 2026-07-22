<?php
/**
 * Fabrique de fournisseurs de recherche relais.
 *
 * Sélectionne le bon provider selon le code (colissimo, chronopost, gls, ups)
 * et la config BO. En mode mock (SNT_RELAY_MOCK = 1) ou si un provider réel n'est
 * pas encore implémenté, retombe sur le MockRelayProvider.
 *
 * Credentials lus depuis ps_configuration — jamais en dur.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/RelayProviderInterface.php';
require_once __DIR__ . '/MockRelayProvider.php';
require_once __DIR__ . '/ColissimoRelayProvider.php';
require_once __DIR__ . '/ChronopostRelayProvider.php';

class RelayProviderFactory
{
    /** Providers connus (whitelist de sécurité pour le contrôleur front). */
    const KNOWN_PROVIDERS = ['colissimo', 'chronopost', 'gls', 'ups'];

    /**
     * @param string $provider code provider (colissimo, chronopost, ...)
     * @param array  $opts     contexte : ['s2s' => bool] pour Chronopost Shop2Shop
     *
     * @return RelayProviderInterface
     */
    public static function make($provider, array $opts = [])
    {
        $provider = strtolower(trim((string) $provider));

        if (!in_array($provider, self::KNOWN_PROVIDERS, true)) {
            throw new Exception('Provider relais inconnu : ' . $provider);
        }

        // Mode mock global -> tous les providers renvoient des points factices.
        if ((bool) Configuration::get('SNT_RELAY_MOCK')) {
            return new MockRelayProvider($provider);
        }

        switch ($provider) {
            case 'colissimo':
                $account = Configuration::get('SNT_COLISSIMO_ACCOUNT');
                $password = Configuration::get('SNT_COLISSIMO_PASSWORD');
                $wsdl = Configuration::get('SNT_COLISSIMO_WSDL');
                if ($account && $password) {
                    return new ColissimoRelayProvider($account, $password, $wsdl ?: null);
                }
                // Pas de fallback silencieux en prod : on échoue clairement pour que
                // l'erreur remonte (UX client + alerte équipes), au lieu de masquer l'indispo.
                throw new Exception('Credentials Colissimo non configurés (BO).');

            case 'chronopost':
                $wsdl = Configuration::get('SNT_CHRONOPOST_WSDL');
                if (!empty($opts['s2s'])) {
                    // Shop2Shop : compte 2Shop + type 'C'.
                    $account = Configuration::get('SNT_CHRONOPOST_S2S_ACCOUNT');
                    $password = Configuration::get('SNT_CHRONOPOST_S2S_PASSWORD');
                    if ($account && $password) {
                        return new ChronopostRelayProvider($account, $password, $wsdl ?: null, 'C');
                    }
                    throw new Exception('Credentials Chronopost Shop2Shop non configurés (BO).');
                }
                // Point Relais : compte SAS + type 'P'.
                $account = Configuration::get('SNT_CHRONOPOST_ACCOUNT');
                $password = Configuration::get('SNT_CHRONOPOST_PASSWORD');
                if ($account && $password) {
                    return new ChronopostRelayProvider($account, $password, $wsdl ?: null, 'P');
                }
                throw new Exception('Credentials Chronopost non configurés (BO).');

            default:
                // chronopost / gls / ups : providers réels pas encore implémentés.
                throw new Exception('Provider relais non implémenté : ' . $provider);
        }
    }
}
