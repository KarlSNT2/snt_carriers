<?php
/**
 * Notification des équipes en cas d'indisponibilité d'un web-service relais.
 *
 * - Envoie un mail à l'adresse configurée (BO), sinon l'email de la boutique.
 * - THROTTLE par provider : au plus un mail toutes les THROTTLE_SECONDS,
 *   pour éviter d'inonder la boîte pendant une panne prolongée.
 *
 * L'échec de recherche est TOUJOURS loggé ; le mail est un plus (best-effort).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RelayAlerter
{
    /** Fenêtre anti-spam entre deux mails pour un même provider (secondes). */
    const THROTTLE_SECONDS = 900; // 15 min

    /**
     * @param string $provider code provider (colissimo, ...)
     * @param string $message  message d'erreur technique
     * @param array  $context  contexte utile (postcode, country, id_carrier...)
     *
     * @return bool true si un mail a été envoyé
     */
    public static function notifyFailure($provider, $message, array $context = [])
    {
        $provider = strtolower((string) $provider);

        // Toujours tracer.
        PrestaShopLogger::addLog(
            '[snt_carriers] Recherche relais KO (' . $provider . ') : ' . $message
            . ' | ' . json_encode($context),
            3
        );

        // Throttle par provider.
        $tsKey = 'SNT_RELAY_ALERT_TS_' . strtoupper($provider);
        $last  = (int) Configuration::getGlobalValue($tsKey);
        $now   = time();
        if ($last && ($now - $last) < self::THROTTLE_SECONDS) {
            return false;
        }

        $to = Configuration::get('SNT_RELAY_ALERT_EMAIL');
        if (!$to) {
            $to = Configuration::get('PS_SHOP_EMAIL');
        }
        if (!$to || !Validate::isEmail($to)) {
            return false;
        }

        // On pose le timestamp AVANT l'envoi : même si le mail échoue, on ne réessaie
        // pas en boucle (le log reste la source de vérité).
        Configuration::updateGlobalValue($tsKey, $now);

        $idLang  = (int) Configuration::get('PS_LANG_DEFAULT');
        $tplDir  = _PS_MODULE_DIR_ . 'snt_carriers/mails/';
        $iso     = Language::getIsoById($idLang);
        $iso     = $iso ? strtolower($iso) : 'en';

        // Garde-fou : si le template mail est absent (dossier non uploadé, ISO différent),
        // on N'APPELLE PAS Mail::Send (qui émettrait une erreur PS polluant la réponse AJAX).
        // Le log ci-dessus reste la source de vérité.
        if (!is_file($tplDir . $iso . '/relay_alert.html') && !is_file($tplDir . 'en/relay_alert.html')) {
            return false;
        }

        try {
            Mail::Send(
                $idLang,
                'relay_alert',
                'Alerte : recherche point relais indisponible (' . $provider . ')',
                [
                    '{provider}' => $provider,
                    '{message}'  => (string) $message,
                    '{context}'  => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    '{date}'     => date('Y-m-d H:i:s'),
                    '{shop}'     => Configuration::get('PS_SHOP_NAME'),
                ],
                $to,
                null,
                null,
                null,
                null,
                null,
                false,
                _PS_MODULE_DIR_ . 'snt_carriers/mails/'
            );

            return true;
        } catch (Exception $e) {
            PrestaShopLogger::addLog('[snt_carriers] Échec envoi mail alerte relais : ' . $e->getMessage(), 3);

            return false;
        }
    }
}
