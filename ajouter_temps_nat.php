<?php
include 'fonction.php';
require_once __DIR__ . '/bareme.php';
exiger_admin('Temps de natation');

$discipline = $_GET["discipline"] ?? 'triathle';
$nom_competition = $_GET["competition"] ?? '';
if (!competition_valide($discipline, $nom_competition)) {
    header('Location: ouvrir_competition.php');
    exit;
}
$q = 'discipline=' . urlencode($discipline) . '&competition=' . urlencode($nom_competition);

$fileName = "competitions/{$discipline}/{$nom_competition}/athletes.json";
if (!file_exists($fileName)) {
    header('Location: ajouter_athletes.php?' . $q);
    exit;
}

$athletes_data = json_decode(file_get_contents($fileName), true) ?: [];
$fige = ancien_bareme($athletes_data);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (($_POST['action'] ?? '') === 'recalculer') {
        recalculer_competition($athletes_data, $discipline);
    } elseif (!$fige && isset($_POST["temps_natation"])) {
        foreach ($_POST["temps_natation"] as $id => $saisie) {
            if (!isset($athletes_data['athletes'][$id])) continue;
            $athletes_data['athletes'][$id]['temps_natation_brut'] = strtolower(trim($saisie));
            $athletes_data['athletes'][$id]['penalite_nat'] = !empty($_POST['penalite'][$id]);
        }
        $athletes_data['bassin_50m'] = !empty($_POST['bassin_50m']);
        recalculer_competition($athletes_data, $discipline);
    } else {
        header('Location: ?' . $q);
        exit;
    }
    file_put_contents($fileName, json_encode($athletes_data, JSON_PRETTY_PRINT), LOCK_EX);
    header('Location: ?' . $q . '&success=1');
    exit;
}

// Vue par catégorie, chaque athlète gardant son identifiant
$grouped = [];
foreach ($athletes_data['athletes'] ?? [] as $id => $a) {
    $grouped[$a['categorie'] ?? 'Sans catégorie'][$id] = $a;
}

$cat_names = array_keys($grouped);
sort($cat_names, SORT_NATURAL | SORT_FLAG_CASE);


entete('Temps de natation : ' . $nom_competition);
navbar();
bandeau($nom_competition, 'Temps de natation par catégorie.', true);
echo "<section class='section section--serre'><div class='wrap'>";
echo "<p class='fil'><a href='compet.php'>Compétitions</a> / <a href='ajouter_athletes.php?$q'>Athlètes</a> / Temps de natation</p>";
if (isset($_GET['success'])) message_admin('Temps enregistrés.');
if (!$cat_names) echo "<div class='admin-panel'><p>Aucun athlète inscrit. <a href='ajouter_athletes.php?$q'>Ajouter des athlètes</a>.</p></div>";
if ($fige) message_ancien_bareme($q);
echo "<div class='tabs'>";
foreach ($cat_names as $cat) {
    $id = md5($cat);
    echo "<button class='tablink' data-id='$id'>".htmlspecialchars($cat)."</button>";
}
echo "</div>";

echo "<div id='tab-container'>";
foreach ($cat_names as $cat) {
    $id = md5($cat);
    echo "<div class='tabcontent' id='tab_$id' style='display:none;'>";
    echo "<div class='admin-panel'><h2 style='text-transform:capitalize'>".htmlspecialchars($cat)."</h2>";
    $b = bareme_natation($cat);
    echo "<p>" . $b['distance'] . " m — 250 points en " . e(ecrire_temps($b['ref'])) . ", " . $b['pts_seconde'] . " points par seconde.</p>";
    
    $title = 'Résultat Natation ' . $nom_competition;
    $titledoc = $title . " $cat";
    echo "<p class='boutons'>
            <a class='btn btn--contour btn--petit' href='download_cat_nat.php?discipline=".urlencode($discipline)."&file=".urlencode($fileName)."&title=".urlencode($title)."&titledoc=".urlencode($titledoc)."&cat=".urlencode($cat)."' target='_blank'>PDF de la catégorie</a>
            <a class='btn btn--contour btn--petit' href='download_cat_nat_csv.php?discipline=".urlencode($discipline)."&file=".urlencode($fileName)."&cat=".urlencode($cat)."' target='_blank'>CSV de la catégorie</a>
          </p>";

    echo "<form method='post' action='?$q'>";
    echo "<div class='tableau-conteneur'><table class='tableau saisie'><thead>
            <tr>
                <th>Nom</th>
                <th>Club</th>
                <th>Temps Natation</th>
                <th>Points Natation</th>
                <th>Différence Leader</th>
                <th>Saisie</th>
                <th>Pénalité (-10)</th>
            </tr></thead><tbody>";

    $rows = $grouped[$cat];
    uasort($rows, fn($a,$b)=>strcmp($b['nom'],$a['nom']));

    foreach ($rows as $id => $ath) {
        echo "<tr>
                <td>".htmlspecialchars($ath['nom'])."</td>
                <td>".htmlspecialchars($ath['club'] ?? '')."</td>
                <td>".e($ath['temps_natation'] ?? '')."</td>
                <td>".e($ath['points_nat'] ?? '')."</td>
                <td>".e($ath['diff_points_leader'] ?? '')."</td>
                <td>
                    <input type='text'
                           name='temps_natation[".e($id)."]'
                           value='".e($ath['temps_natation_brut'] ?? '')."'
                           placeholder=\"ex : 1'12''34 ou dns\">
                </td>
                <td><input type='checkbox' name='penalite[".e($id)."]' value='1'".(!empty($ath['penalite_nat']) ? ' checked' : '')." aria-label='Pénalité'></td>
            </tr>";
    }

    echo "</tbody></table></div>
          <p><label><input type='checkbox' name='bassin_50m' value='1'".(!empty($athletes_data['bassin_50m']) ? ' checked' : '')."> 100 m nagé en bassin de 50 m (+8 points au total, classements nationaux)</label></p>
          <div class='boutons' style='margin-top:18px'><button type='submit' class='w3-button'".($fige ? ' disabled' : '').">Enregistrer les temps de la catégorie</button></div>
          </form></div></div>";
}
echo "</div>";

echo "<script>
document.addEventListener('DOMContentLoaded', () => {
    const tabs = document.querySelectorAll('.tablink');
    const contents = document.querySelectorAll('.tabcontent');
    function showTab(id){
        contents.forEach(c=>c.style.display='none');
        tabs.forEach(t=>t.classList.remove('active'));
        document.getElementById('tab_'+id).style.display='block';
        document.querySelector('.tablink[data-id=\"'+id+'\"]').classList.add('active');
    }
    if(tabs.length){
        showTab(tabs[0].dataset.id);
        tabs.forEach(btn=>btn.addEventListener('click',()=>showTab(btn.dataset.id)));
    }
});
</script>";

$title = 'Résultat Natation ' . $nom_competition;
echo "<div class='boutons'>
    <a class='btn' href='ajouter_temps_lr.php?$q'>Saisir les temps de laser run</a>
    <a class='btn btn--contour' href='resultats.php?discipline=".urlencode($discipline)."&title=".urlencode($title)."&file=".urlencode($fileName)."'>Voir les résultats</a>
    <a class='btn btn--contour' href='download_nat.php?discipline=".urlencode($discipline)."&file=".urlencode($fileName)."&title=".urlencode($title)."' target='_blank'>PDF complet</a>
</div></div></section>";

footer();
