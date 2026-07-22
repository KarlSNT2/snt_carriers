-- =============================================================================
--  snt_carriers — Réplication des frais de port natifs d'un transporteur à un autre
-- =============================================================================
--
--  CONTEXTE
--  --------
--  Colissimo Domicile est une EXCEPTION : ses FDP sont gérés dans le transporteur
--  natif PrestaShop (tranches de poids/prix + table `delivery`), pas via ASC.
--  Ce script recopie cette grille tarifaire d'un transporteur SOURCE vers un
--  transporteur CIBLE, en remappant proprement les id_range_* (auto-incrément).
--
--  RÉSOLUTION DES id_carrier
--  -------------------------
--  On résout les transporteurs par leur CODE via les clés `SNT_CARRIER_ID_<CODE>`
--  écrites par le module (= id_carrier COURANT, mis à jour à chaque re-provision).
--  -> pas besoin de connaître l'id_carrier, et ça suit les re-créations PrestaShop.
--
--  AVANT DE LANCER
--  ---------------
--  1. Remplace le préfixe `ps_` par celui de ta base si différent.
--  2. Ajuste @src_code / @dst_code (voir codes dans config/carriers.php, en MAJ).
--  3. FAIS UN BACKUP. Le script SUPPRIME la grille existante de la cible.
--  4. Exécute d'abord le bloc [1] (vérification) seul, contrôle les id, puis le reste.
--
--  ⚠️  IMPORTANT — conflit avec le range attrape-tout du module
--  ------------------------------------------------------------
--  Le module crée pour chaque transporteur un range attrape-tout 0 → 100000 (prix 0)
--  pour l'éligibilité ASC. Après réplication, la CIBLE porte la vraie grille : NE PAS
--  relancer le provisioning/sync sur elle, sinon le module ré-ajoute le range 0→100000
--  qui CHEVAUCHERAIT tes tranches (grille invalide côté PrestaShop).
--  -> Traite les transporteurs "FDP natifs" comme gérés à la main après ce script.
--  (Une option "native_fees" côté module peut supprimer ce risque : voir avec l'équipe.)
-- =============================================================================

-- --- Paramètres -------------------------------------------------------------
SET @src_code := 'COLISSIMO_DOM';   -- SOURCE (grille de référence)
SET @dst_code := 'CHRONO_DOM';      -- CIBLE  (reçoit la copie)
SET @copy_zones  := 1;              -- 1 = recopier aussi les zones couvertes
SET @copy_config := 1;              -- 1 = recopier shipping_method / range_behavior / is_free

-- --- Résolution des id_carrier courants -------------------------------------
SET @src := (
  SELECT CAST(value AS UNSIGNED) FROM ps_configuration
  WHERE name = CONCAT('SNT_CARRIER_ID_', @src_code)
  ORDER BY (id_shop IS NULL) DESC, id_shop ASC LIMIT 1
);
SET @dst := (
  SELECT CAST(value AS UNSIGNED) FROM ps_configuration
  WHERE name = CONCAT('SNT_CARRIER_ID_', @dst_code)
  ORDER BY (id_shop IS NULL) DESC, id_shop ASC LIMIT 1
);

-- =============================================================================
-- [1] VÉRIFICATION — exécute CE bloc seul d'abord, contrôle avant d'aller plus loin
-- =============================================================================
SELECT
  @src AS id_carrier_source,
  @dst AS id_carrier_cible,
  (SELECT name FROM ps_carrier WHERE id_carrier = @src) AS nom_source,
  (SELECT name FROM ps_carrier WHERE id_carrier = @dst) AS nom_cible,
  (SELECT COUNT(*) FROM ps_range_weight WHERE id_carrier = @src) AS ranges_poids_source,
  (SELECT COUNT(*) FROM ps_range_price  WHERE id_carrier = @src) AS ranges_prix_source,
  (SELECT COUNT(*) FROM ps_delivery     WHERE id_carrier = @src) AS lignes_delivery_source;
-- -> @src et @dst doivent être NON NULL et différents. Sinon, STOP.

-- =============================================================================
-- [2] RÉPLICATION — transaction (n'exécuter qu'après avoir validé le bloc [1])
-- =============================================================================
START TRANSACTION;

-- 2.1 Purge de la grille existante de la CIBLE (y compris le range attrape-tout du module)
DELETE FROM ps_delivery     WHERE id_carrier = @dst;
DELETE FROM ps_range_weight WHERE id_carrier = @dst;
DELETE FROM ps_range_price  WHERE id_carrier = @dst;

-- 2.2 Zones couvertes (optionnel)
--     Nécessaire si la cible ne couvre pas déjà les mêmes zones que les lignes delivery.
DELETE FROM ps_carrier_zone WHERE id_carrier = @dst AND @copy_zones = 1;
INSERT INTO ps_carrier_zone (id_carrier, id_zone)
SELECT @dst, id_zone
FROM ps_carrier_zone
WHERE id_carrier = @src AND @copy_zones = 1;

-- 2.3 Copie des tranches (nouveaux id auto-incrément côté cible)
INSERT INTO ps_range_weight (id_carrier, delimiter1, delimiter2)
SELECT @dst, delimiter1, delimiter2
FROM ps_range_weight
WHERE id_carrier = @src;

INSERT INTO ps_range_price (id_carrier, delimiter1, delimiter2)
SELECT @dst, delimiter1, delimiter2
FROM ps_range_price
WHERE id_carrier = @src;

-- 2.4 Copie des tarifs, en REMAPPANT les id de tranches via les bornes (delimiter1/2)
--     Gère indifféremment les grilles par poids OU par prix (la tranche inutilisée = 0).
INSERT INTO ps_delivery
  (id_carrier, id_range_price, id_range_weight, id_zone, id_shop, id_shop_group, price)
SELECT
  @dst,
  COALESCE(nrp.id_range_price, 0),
  COALESCE(nrw.id_range_weight, 0),
  d.id_zone,
  d.id_shop,
  d.id_shop_group,
  d.price
FROM ps_delivery d
LEFT JOIN ps_range_weight orw
       ON orw.id_range_weight = d.id_range_weight AND orw.id_carrier = @src
LEFT JOIN ps_range_price  orp
       ON orp.id_range_price  = d.id_range_price  AND orp.id_carrier = @src
LEFT JOIN ps_range_weight nrw
       ON nrw.id_carrier = @dst
      AND nrw.delimiter1 = orw.delimiter1
      AND nrw.delimiter2 = orw.delimiter2
LEFT JOIN ps_range_price  nrp
       ON nrp.id_carrier = @dst
      AND nrp.delimiter1 = orp.delimiter1
      AND nrp.delimiter2 = orp.delimiter2
WHERE d.id_carrier = @src;

-- 2.5 Copie de la configuration tarifaire du transporteur (optionnel)
UPDATE ps_carrier dst
JOIN ps_carrier src ON src.id_carrier = @src
SET dst.shipping_method   = src.shipping_method,
    dst.range_behavior    = src.range_behavior,
    dst.is_free           = src.is_free,
    dst.need_range        = src.need_range,
    dst.shipping_external = src.shipping_external
WHERE dst.id_carrier = @dst AND @copy_config = 1;

-- =============================================================================
-- [3] CONTRÔLE post-copie (dans la même transaction, avant COMMIT)
-- =============================================================================
SELECT
  (SELECT COUNT(*) FROM ps_range_weight WHERE id_carrier = @src) AS rw_src,
  (SELECT COUNT(*) FROM ps_range_weight WHERE id_carrier = @dst) AS rw_dst,
  (SELECT COUNT(*) FROM ps_range_price  WHERE id_carrier = @src) AS rp_src,
  (SELECT COUNT(*) FROM ps_range_price  WHERE id_carrier = @dst) AS rp_dst,
  (SELECT COUNT(*) FROM ps_delivery     WHERE id_carrier = @src) AS dl_src,
  (SELECT COUNT(*) FROM ps_delivery     WHERE id_carrier = @dst) AS dl_dst;
-- -> les compteurs src / dst doivent être IDENTIQUES.

-- Si tout est bon :
COMMIT;
-- Sinon :
-- ROLLBACK;
