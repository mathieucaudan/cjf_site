<?php
include 'fonction.php';
require_once __DIR__ . '/bareme.php';
exiger_admin('Temps de laser run');

$discipline = $_GET["discipline"] ?? null;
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
    } elseif (!$fige && isset($_POST["temps_laser_run"])) {
        foreach ($_POST["temps_laser_run"] as $id => $saisie) {
            if (!isset($athletes_data['athletes'][$id])) continue;
            $athletes_data['athletes'][$id]['temps_laser_run_brut'] = strtolower(trim($saisie));
        }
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

// tri et ordre d’affichage des catégories
$cat_names = array_keys($grouped);
sort($cat_names, SORT_NATURAL | SORT_FLAG_CASE);




entete('Temps de laser run : ' . $nom_competition);
navbar();
bandeau($nom_competition, 'Temps de laser run par catégorie.', true);
echo "<section class='section section--serre'><div class='wrap'>";
echo "<p class='fil'><a href='compet.php'>Compétitions</a> / <a href='ajouter_athletes.php?$q'>Athlètes</a> / Temps de laser run</p>";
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
    echo "<p>500 points en " . e(ecrire_temps(reference_laser_run($cat, $discipline) * 100)) . ", 1 point par seconde.</p>";

    $title = 'Résultat ' . ucfirst($discipline) . ' - ' . $nom_competition;
    $titledoc = "$title $cat";
    echo "<p><a class='btn btn--contour btn--petit' href='download_cat_lr.php?discipline=".urlencode($discipline)."&file=".urlencode($fileName)."&title=".urlencode($title)."&titledoc=".urlencode($titledoc)."&cat=".urlencode($cat)."' target='_blank'>PDF de la catégorie</a></p>";

    echo "<form method='post' action='?$q'>";
    echo "<div class='tableau-conteneur'><table class='tableau saisie'><thead>
            <tr>
                <th>Nom</th>
                <th>Club</th>";
    if ($discipline === 'triathle') echo "<th>Temps Natation</th><th>Points Natation</th>";
    echo "      <th>Temps Laser Run</th>
                <th>Points Laser Run</th>
                <th>Total</th>
                <th>Saisie</th>
            </tr></thead><tbody>";

    // Tri affichage alphabétique par nom (comme avant)
    $rows = $grouped[$cat];
    uasort($rows, fn($a,$b)=>strcmp($a['nom'],$b['nom']));

    foreach ($rows as $id => $ath) {
        echo "<tr>
                <td>".htmlspecialchars($ath['nom'])."</td>
                <td>".htmlspecialchars($ath['club'] ?? '')."</td>";
        if ($discipline === 'triathle') {
            echo "<td>".e($ath['temps_natation_brut'] ?? '')."</td>
                  <td>".e($ath['points_nat'] ?? '')."</td>";
        }
        echo "  <td>".e($ath['temps_laser_run'] ?? '')."</td>
                <td>".e($ath['points_lr'] ?? '')."</td>
                <td>".e($ath['total'] ?? '')."</td>
                <td>
                    <input type='text'
                           name='temps_laser_run[".e($id)."]'
                           value='".htmlspecialchars($ath['temps_laser_run_brut'] ?? '')."'
                           placeholder=\"ex : 2'34 ou dns\">
                </td>
            </tr>";
    }
    echo "</tbody></table></div>";

    echo "<div class='boutons' style='margin-top:18px'><button type='submit' class='w3-button'".($fige ? ' disabled' : '').">Enregistrer les temps de la catégorie</button></div>";
    echo "</form>";
    echo "</div></div>";
}
echo "</div>"; // tab-container

// JS des onglets (un seul visible, vert pour l'actif)
echo "<script>
document.addEventListener('DOMContentLoaded', () => {
    const tabs = document.querySelectorAll('.tablink');
    const contents = document.querySelectorAll('.tabcontent');
    function showTab(id){
        contents.forEach(c=>c.style.display='none');
        tabs.forEach(t=>t.classList.remove('active'));
        const el = document.getElementById('tab_'+id);
        if (el) el.style.display='block';
        const btn = document.querySelector('.tablink[data-id=\"'+id+'\"]');
        if (btn) btn.classList.add('active');
    }
    if(tabs.length){
        showTab(tabs[0].dataset.id);
        tabs.forEach(btn=>btn.addEventListener('click',()=>showTab(btn.dataset.id)));
    }
});
</script>";

$title = 'Résultat ' . ucfirst($discipline) . ' - ' . $nom_competition;
echo "<div class='boutons'>
    <a class='btn' href='resultats.php?discipline=".urlencode($discipline)."&title=".urlencode($title)."&file=".urlencode($fileName)."'>Voir les résultats</a>
    <a class='btn btn--contour' href='download_lr.php?discipline=".urlencode($discipline)."&file=".urlencode($fileName)."&title=".urlencode($title)."' target='_blank'>PDF complet</a>
    <a class='btn btn--contour' href='ouvrir_competition.php?discipline=".urlencode($discipline)."'>Retour aux compétitions</a>
</div></div></section>";

footer();
