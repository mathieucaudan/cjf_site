<?php
/* =====================================================================
   Import d'athlètes depuis un fichier CSV (nom, prénom, club, catégorie).
   Les lignes valides sont ajoutées, les autres sont renvoyées avec la raison.
   ===================================================================== */
header('Content-Type: application/json');
require_once __DIR__ . '/../session.php';

function reponse($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    reponse(['ok' => false, 'error' => 'Non autorisé'], 403);
}
if (!csrf_valide()) {
    reponse(['ok' => false, 'error' => 'Session expirée : rechargez la page.'], 403);
}

$discipline = $_POST['discipline'] ?? '';
$competition = $_POST['competition'] ?? '';
if (!competition_valide($discipline, $competition)) {
    reponse(['ok' => false, 'error' => 'Compétition inconnue']);
}

if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
    reponse(['ok' => false, 'error' => 'Aucun fichier reçu ou fichier trop volumineux.']);
}
if ($_FILES['csv']['size'] > 1024 * 1024) {
    reponse(['ok' => false, 'error' => 'Fichier trop volumineux (1 Mo maximum).']);
}

$contenu = file_get_contents($_FILES['csv']['tmp_name']);
if ($contenu === false || trim($contenu) === '') {
    reponse(['ok' => false, 'error' => 'Le fichier est vide.']);
}

/* ---------- Lecture du CSV ---------- */

// BOM UTF-8 et encodage : Excel français enregistre souvent en Windows-1252.
$contenu = preg_replace('/^\xEF\xBB\xBF/', '', $contenu);
if (!mb_check_encoding($contenu, 'UTF-8')) {
    $contenu = mb_convert_encoding($contenu, 'UTF-8', 'Windows-1252');
}

// Séparateur : celui qui apparaît le plus dans la première ligne (; , ou tabulation).
$premiere = strtok($contenu, "\r\n");
$separateur = ';';
$max = -1;
foreach ([';', ',', "\t"] as $s) {
    $n = substr_count((string) $premiere, $s);
    if ($n > $max) {
        $max = $n;
        $separateur = $s;
    }
}

$lignes = [];
$flux = fopen('php://temp', 'r+');
fwrite($flux, $contenu);
rewind($flux);
while (($ligne = fgetcsv($flux, 0, $separateur, '"', '')) !== false) {
    if ($ligne === [null] || count(array_filter($ligne, fn($c) => trim((string) $c) !== '')) === 0) {
        continue; // ligne vide
    }
    $lignes[] = array_map(fn($c) => trim((string) $c), $ligne);
    if (count($lignes) > 2001) {
        reponse(['ok' => false, 'error' => 'Trop de lignes (2000 maximum par import).']);
    }
}
fclose($flux);

if (!$lignes) {
    reponse(['ok' => false, 'error' => 'Aucune ligne exploitable dans le fichier.']);
}

/* ---------- Outils de normalisation ---------- */

/** Minuscules, sans accents, espaces simplifiés. */
function simplifier($texte)
{
    $texte = mb_strtolower(trim($texte), 'UTF-8');
    $texte = strtr($texte, [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'œ' => 'oe', 'æ' => 'ae',
    ]);
    $texte = preg_replace('/[^a-z0-9]+/', ' ', $texte);
    return trim($texte);
}

$categories_valides = [
    'u9 garcons', 'u9 filles', 'u11 garcons', 'u11 filles', 'u13 garcons', 'u13 filles', 'u15 garcons', 'u15 filles',
    'u17 hommes', 'u17 femmes', 'u19 hommes', 'u19 femmes', 'u22 hommes', 'u22 femmes', 'senior hommes', 'senior femmes',
    'm40 hommes', 'm40 femmes', 'm50 hommes', 'm50 femmes', 'm60 hommes', 'm60 femmes', 'm70 hommes', 'm70 femmes',
    'para hommes', 'para femmes', 'open hommes', 'open femmes',
];

/** Renvoie la catégorie du site (« senior hommes ») ou null si elle n'est pas reconnue. */
function normaliser_categorie($texte, $valides)
{
    $c = simplifier($texte);
    $c = preg_replace('/\bmaster\s*(\d+)/', 'm$1', $c);
    $c = preg_replace('/\bm\s+(\d+)/', 'm$1', $c);
    $c = preg_replace('/\bseniors?\b/', 'senior', $c);
    $c = preg_replace('/\b(garcon|garcons)\b/', 'garcons', $c);
    $c = preg_replace('/\b(fille|filles)\b/', 'filles', $c);
    $c = preg_replace('/\b(homme|hommes|messieurs?|masculin|h)\b/', 'hommes', $c);
    $c = preg_replace('/\b(femme|femmes|dames?|feminin|feminines?|f)\b/', 'femmes', $c);
    $c = trim(preg_replace('/\s+/', ' ', $c));
    return in_array($c, $valides, true) ? $c : null;
}

/** Colonne trouvée à partir de l'en-tête, ou null. */
function colonne($entete, $noms)
{
    foreach ($entete as $i => $titre) {
        if (in_array(simplifier($titre), $noms, true)) {
            return $i;
        }
    }
    return null;
}

/* ---------- Repérage des colonnes ---------- */

$entete = $lignes[0];
$i_nom = colonne($entete, ['nom', 'nom de famille']);
$i_prenom = colonne($entete, ['prenom', 'prenoms']);
$i_club = colonne($entete, ['club', 'equipe', 'structure']);
$i_cat = colonne($entete, ['categorie', 'cat', 'categories']);

if ($i_nom !== null && $i_prenom !== null && $i_club !== null && $i_cat !== null) {
    array_shift($lignes); // l'en-tête est reconnu
    $debut = 2;           // numéro de la première ligne de données dans le fichier
} else {
    // Pas d'en-tête reconnu : ordre attendu nom ; prénom ; club ; catégorie.
    [$i_nom, $i_prenom, $i_club, $i_cat] = [0, 1, 2, 3];
    $debut = 1;
    if (count($entete) < 4) {
        reponse(['ok' => false, 'error' => 'Colonnes attendues : nom, prénom, club, catégorie.']);
    }
}

/* ---------- Validation des lignes ---------- */

$a_ajouter = [];
$refuses = [];
foreach ($lignes as $k => $l) {
    $numero = $k + $debut;
    $nom = $l[$i_nom] ?? '';
    $prenom = $l[$i_prenom] ?? '';
    $club = $l[$i_club] ?? '';
    $cat_brute = $l[$i_cat] ?? '';

    if ($nom === '' || $prenom === '' || $club === '' || $cat_brute === '') {
        $refuses[] = ['ligne' => $numero, 'raison' => 'champ manquant'];
        continue;
    }
    $cat = normaliser_categorie($cat_brute, $categories_valides);
    if ($cat === null) {
        $refuses[] = ['ligne' => $numero, 'raison' => 'catégorie inconnue « ' . $cat_brute . ' »'];
        continue;
    }
    // Même présentation que la saisie manuelle : « Prénom NOM ».
    $a_ajouter[] = [
        'ligne' => $numero,
        'nom' => $prenom . ' ' . mb_strtoupper($nom, 'UTF-8'),
        'club' => $club,
        'categorie' => $cat,
    ];
}

/* ---------- Écriture (verrou exclusif, comme add_athlete.php) ---------- */

$file = __DIR__ . "/../competitions/$discipline/$competition/athletes.json";
if (!file_exists($file)) {
    file_put_contents($file, json_encode(['athletes' => []], JSON_PRETTY_PRINT));
}

$ajoutes = 0;
$doublons = [];
$fp = fopen($file, 'c+');
if (!$fp || !flock($fp, LOCK_EX)) {
    reponse(['ok' => false, 'error' => 'Impossible d\'écrire dans la liste des athlètes.'], 500);
}
$data = json_decode(stream_get_contents($fp) ?: '', true);
if (!is_array($data)) {
    $data = ['athletes' => []];
}
if (!isset($data['athletes']) || !is_array($data['athletes'])) {
    $data['athletes'] = [];
}

// Clé de dédoublonnage : nom + catégorie, sans casse ni accents.
$connus = [];
foreach ($data['athletes'] as $a) {
    $connus[simplifier(html_entity_decode($a['nom'] ?? '', ENT_QUOTES)) . '|' . ($a['categorie'] ?? '')] = true;
}

foreach ($a_ajouter as $a) {
    $cle = simplifier($a['nom']) . '|' . $a['categorie'];
    if (isset($connus[$cle])) {
        $doublons[] = ['ligne' => $a['ligne'], 'raison' => 'déjà inscrit : ' . $a['nom']];
        continue;
    }
    $connus[$cle] = true;
    $data['athletes'][uniqid('a', true)] = [
        'nom' => htmlspecialchars($a['nom'], ENT_QUOTES),
        'club' => htmlspecialchars($a['club'], ENT_QUOTES),
        'categorie' => $a['categorie'],
    ];
    $ajoutes++;
}

if ($ajoutes > 0) {
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
    fflush($fp);
}
flock($fp, LOCK_UN);
fclose($fp);

reponse([
    'ok' => true,
    'ajoutes' => $ajoutes,
    'doublons' => $doublons,
    'refuses' => $refuses,
]);
