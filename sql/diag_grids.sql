-- =============================================================================
--  snt_carriers — Diagnostic installation des grilles tarifaires natives
-- =============================================================================
--  But : vérifier, pour Colissimo Domicile et Colissimo Relais, l'id_carrier
--        courant, s'il est supprimé, et surtout le NOMBRE de tranches / tarifs
--        réellement présents (nb_tranches / nb_tarifs = 0 => grille non appliquée).
--
--  AVANT DE LANCER : remplace le préfixe `ps_` par celui de ta base si différent.
-- =============================================================================

-- --- [1] État des transporteurs natifs (Domicile + Relais) ------------------
SELECT
  REPLACE(cfg.name, 'SNT_CARRIER_ID_', '')                                     AS code,
  cfg.value                                                                    AS id_carrier_config,
  c.id_carrier,
  c.name,
  c.deleted,
  c.active,
  c.shipping_method,                                                           -- 2 = poids
  c.range_behavior,                                                            -- 1 = masquer hors plage
  (SELECT COUNT(*) FROM ps_range_weight rw WHERE rw.id_carrier = c.id_carrier) AS nb_tranches,
  (SELECT COUNT(*) FROM ps_delivery d      WHERE d.id_carrier = c.id_carrier)  AS nb_tarifs
FROM ps_configuration cfg
LEFT JOIN ps_carrier c ON c.id_carrier = CAST(cfg.value AS UNSIGNED)
WHERE cfg.name IN ('SNT_CARRIER_ID_COLISSIMO_DOM', 'SNT_CARRIER_ID_COLISSIMO_RELAY');

-- --- [2] Toutes les clés de config du module (voir ce qui est réellement posé)
SELECT name, value
FROM ps_configuration
WHERE name LIKE 'SNT\_%'
ORDER BY name;

-- --- [3] Détail des tarifs de Colissimo Domicile (si nb_tarifs > 0) ----------
--      Vérifie les bornes de tranches + prix HT stockés par zone.
SELECT rw.delimiter1 AS de_kg, rw.delimiter2 AS a_kg, d.id_zone, z.name AS zone, d.price AS prix_ht
FROM ps_carrier c
JOIN ps_range_weight rw ON rw.id_carrier = c.id_carrier
LEFT JOIN ps_delivery d ON d.id_carrier = c.id_carrier AND d.id_range_weight = rw.id_range_weight
LEFT JOIN ps_zone z     ON z.id_zone = d.id_zone
WHERE c.id_carrier = (
    SELECT CAST(value AS UNSIGNED) FROM ps_configuration
    WHERE name = 'SNT_CARRIER_ID_COLISSIMO_DOM' LIMIT 1
)
ORDER BY rw.delimiter1 + 0, d.id_zone;

-- --- [4] Détail des tarifs de Colissimo Relais (si nb_tarifs > 0) ------------
SELECT rw.delimiter1 AS de_kg, rw.delimiter2 AS a_kg, d.id_zone, z.name AS zone, d.price AS prix_ht
FROM ps_carrier c
JOIN ps_range_weight rw ON rw.id_carrier = c.id_carrier
LEFT JOIN ps_delivery d ON d.id_carrier = c.id_carrier AND d.id_range_weight = rw.id_range_weight
LEFT JOIN ps_zone z     ON z.id_zone = d.id_zone
WHERE c.id_carrier = (
    SELECT CAST(value AS UNSIGNED) FROM ps_configuration
    WHERE name = 'SNT_CARRIER_ID_COLISSIMO_RELAY' LIMIT 1
)
ORDER BY rw.delimiter1 + 0, d.id_zone;
