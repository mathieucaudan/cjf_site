<?php
/* =====================================================================
   Barèmes FFPM — Règlement national 2026/2027
   Triathlé (natation + laser run) et laser run.
   Seul endroit du site où les points sont calculés.
   ===================================================================== */

const BAREME_VERSION = '2026-2027';

/** Retard maximal appliqué au départ du laser run (handicap start), en secondes. */
const HANDICAP_MAX = 90;

/** Pénalité de faux départ (ou autre faute) en natation, en points. */
const PENALITE_NATATION = 10;

/** Bonus des classements nationaux quand le 100 m est nagé en bassin de 50 m. */
const BONUS_BASSIN_50M = 8;

/** Catégorie d'âge sans le genre : « u13 garcons » → « u13 ». */
function groupe_age($categorie)
{
    return strtok(strtolower(trim((string) $categorie)), ' ') ?: '';
}

/**
 * Natation (règlement p. 21) : distance, temps valant 250 points (en centièmes)
 * et nombre de points par seconde.
 */
function bareme_natation($categorie)
{
    switch (groupe_age($categorie)) {
        case 'u9':
        case 'u11':
        case 'm60':
        case 'm70':
        case 'para':
            return ['distance' => 50, 'ref' => 4500, 'pts_seconde' => 2];
        case 'u13':
        case 'm40':
        case 'm50':
            // « Natation 3 points la seconde pour les U13, Master 40 & 50 »
            return ['distance' => 100, 'ref' => 7000, 'pts_seconde' => 3];
        default: // u15, u17, u19, u22, senior, open
            return ['distance' => 100, 'ref' => 7000, 'pts_seconde' => 5];
    }
}

/**
 * Laser run : temps valant 500 points, en secondes. La référence suit la distance
 * courue, qui diffère entre le triathlé (p. 21) et le laser run seul (p. 20)
 * pour les Masters 70 et le para.
 */
function reference_laser_run($categorie, $discipline)
{
    $age = groupe_age($categorie);
    if ($age === 'm70') return $discipline === 'triathle' ? 320 : 240;
    if ($age === 'para') return $discipline === 'triathle' ? 240 : 320;
    $refs = [
        'u9' => 240, 'u11' => 240, 'u13' => 320, 'u15' => 460, 'u17' => 630,
        'u19' => 800, 'u22' => 800, 'senior' => 800, 'open' => 800,
        'm40' => 460, 'm50' => 460, 'm60' => 320,
    ];
    return $refs[$age] ?? 800;
}

/**
 * Lit un temps saisi (1'12''34, 41''31, 4'56, 4'56''2) et le renvoie
 * en centièmes de seconde, ou null si le format est invalide.
 */
function lire_temps($saisie)
{
    $t = str_replace(['’', '′', '"', '″'], ["'", "'", "''", "''"], trim((string) $saisie));
    if (preg_match("/^(\d+)'([0-5]?\d)(?:''(\d{1,2}))?$/", $t, $m)) {
        $min = (int) $m[1];
        $sec = (int) $m[2];
        $frac = $m[3] ?? '';
    } elseif (preg_match("/^(\d{1,3})''(\d{1,2})$/", $t, $m)) {
        $min = 0;
        $sec = (int) $m[1];
        $frac = $m[2];
    } else {
        return null;
    }
    // « 5 » après les secondes vaut 50 centièmes, « 05 » en vaut 5.
    return ($min * 60 + $sec) * 100 + (int) str_pad($frac, 2, '0');
}

/** Temps en centièmes → 4'05''30. */
function ecrire_temps($centiemes)
{
    return sprintf("%d'%02d''%02d", intdiv($centiemes, 6000), intdiv($centiemes, 100) % 60, $centiemes % 100);
}

/**
 * Points de natation. Un point est perdu (ou gagné) par tranche entière, comme
 * dans les tables UIPM : de 1'10''00 à 1'10''19 = 250, 1'10''20 = 249.
 */
function points_natation($centiemes, $categorie, $penalite = false)
{
    $b = bareme_natation($categorie);
    $points = 250 - (int) floor(($centiemes - $b['ref']) * $b['pts_seconde'] / 100);
    if ($penalite) $points -= PENALITE_NATATION;
    return max($points, 0);
}

/** Points de laser run : 1 point par seconde entière autour de la référence. */
function points_laser_run($centiemes, $categorie, $discipline)
{
    $ref = reference_laser_run($categorie, $discipline) * 100;
    return max(500 - (int) floor(($centiemes - $ref) / 100), 0);
}

/**
 * Vrai si la compétition a des points calculés avec l'ancien barème :
 * ses résultats ne doivent pas changer sans une demande explicite.
 */
function ancien_bareme($data)
{
    if (($data['bareme'] ?? null) === BAREME_VERSION) return false;
    foreach ($data['athletes'] ?? [] as $a) {
        if (isset($a['points_nat']) || isset($a['points_lr'])) return true;
    }
    return false;
}

/**
 * Recalcule toute la compétition à partir des temps saisis : points de natation,
 * écart au premier de la catégorie (handicap start), points de laser run, total.
 */
function recalculer_competition(array &$data, $discipline)
{
    if (!isset($data['athletes'])) return;
    $data['bareme'] = BAREME_VERSION;
    $bassin50 = !empty($data['bassin_50m']);

    // 1. Natation
    $premier = []; // meilleurs points de natation par catégorie
    foreach ($data['athletes'] as &$a) {
        unset($a['temps_natation'], $a['points_nat'], $a['diff_points_leader'], $a['bonus_bassin']);
        $brut = strtolower(trim($a['temps_natation_brut'] ?? ''));
        if ($discipline !== 'triathle' || $brut === '') continue;

        $cat = $a['categorie'] ?? '';
        $cs = lire_temps($brut);
        if ($brut === 'dns' || $brut === 'dnf') {
            $a['temps_natation'] = $brut;
            $a['points_nat'] = 0;
        } elseif ($cs === null) {
            $a['temps_natation'] = 'format invalide';
            $a['points_nat'] = 0;
        } else {
            $a['temps_natation'] = ecrire_temps($cs);
            $a['points_nat'] = points_natation($cs, $cat, !empty($a['penalite_nat']));
            if ($bassin50 && bareme_natation($cat)['distance'] === 100) {
                $a['bonus_bassin'] = BONUS_BASSIN_50M;
            }
        }
        $premier[$cat] = max($premier[$cat] ?? 0, $a['points_nat']);
    }
    unset($a);

    // 2. Laser run et total
    foreach ($data['athletes'] as &$a) {
        unset($a['temps_laser_run'], $a['points_lr'], $a['total']);
        $cat = $a['categorie'] ?? '';
        if (isset($a['points_nat'])) {
            $a['diff_points_leader'] = $premier[$cat] - $a['points_nat'];
        }

        $brut = strtolower(trim($a['temps_laser_run_brut'] ?? ''));
        if ($brut !== '') {
            $cs = lire_temps($brut);
            if ($brut === 'dns' || $brut === 'dnf') {
                $a['temps_laser_run'] = $brut;
                $a['points_lr'] = 0;
            } elseif ($cs === null) {
                $a['temps_laser_run'] = 'format invalide';
                $a['points_lr'] = 0;
            } else {
                // En triathlé le temps saisi part du premier départ : on retire le handicap.
                $retard = min($a['diff_points_leader'] ?? 0, HANDICAP_MAX);
                $cs = max($cs - $retard * 100, 0);
                $a['temps_laser_run'] = ecrire_temps($cs);
                $a['points_lr'] = points_laser_run($cs, $cat, $discipline);
            }
        }

        if (isset($a['points_nat']) || isset($a['points_lr'])) {
            $a['total'] = ($a['points_nat'] ?? 0) + ($a['points_lr'] ?? 0) + ($a['bonus_bassin'] ?? 0);
        }
    }
    unset($a);
}

/** Classe des athlètes : par total décroissant, puis par nom. */
function classer(array $athletes)
{
    usort($athletes, fn($a, $b) => [$b['total'] ?? -1, $a['nom'] ?? ''] <=> [$a['total'] ?? -1, $b['nom'] ?? '']);
    return $athletes;
}
