<?php
/**
 * Crée ou modifie un compte administrateur dans cjf_prive/comptes.json (hors du site et de Git).
 *
 *   php outils/changer_mot_de_passe.php --reprendre           reprend les comptes de l'ancien athletes.json
 *   php outils/changer_mot_de_passe.php <identifiant> [rôle]  change le mot de passe, ou crée le compte
 *
 * Le mot de passe est demandé au clavier : il n'apparaît ni dans la commande ni dans l'historique.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$racine = dirname(__DIR__);
$dossier = dirname($racine) . '/cjf_prive';
$fichier = $dossier . '/comptes.json';

function arreter(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$argument = $argv[1] ?? '';
if ($argument === '') {
    arreter('Usage : php outils/changer_mot_de_passe.php --reprendre | <identifiant> [rôle]');
}
if (!is_dir($dossier) && !mkdir($dossier, 0750, true)) {
    arreter("Impossible de créer $dossier");
}

$donnees = ['athletes' => []];
if (is_file($fichier)) {
    $donnees = json_decode((string) file_get_contents($fichier), true);
    if (!is_array($donnees) || !is_array($donnees['athletes'] ?? null)) {
        arreter("$fichier est illisible : rien n'a été modifié.");
    }
}

if ($argument === '--reprendre') {
    if ($donnees['athletes']) {
        arreter("$fichier contient déjà des comptes : rien n'a été modifié.");
    }
    $donnees = json_decode((string) @file_get_contents($racine . '/athletes.json'), true);
    if (!is_array($donnees) || empty($donnees['athletes'])) {
        arreter("Aucun compte trouvé dans $racine/athletes.json");
    }
    $fait = count($donnees['athletes']) . ' compte(s) repris. Changez maintenant chaque mot de passe : '
        . implode(', ', array_column($donnees['athletes'], 'identifiant'));
} else {
    fwrite(STDOUT, "Nouveau mot de passe pour « $argument » (12 caractères minimum) : ");
    $terminal = function_exists('posix_isatty') && posix_isatty(STDIN);
    if ($terminal) {
        shell_exec('stty -echo');
    }
    $motDePasse = rtrim((string) fgets(STDIN), "\r\n");
    if ($terminal) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }
    if (strlen($motDePasse) < 12) {
        arreter('Mot de passe trop court : rien n\'a été modifié.');
    }
    $hache = password_hash($motDePasse, PASSWORD_DEFAULT);
    $trouve = false;
    foreach ($donnees['athletes'] as &$compte) {
        if (($compte['identifiant'] ?? '') === $argument) {
            $compte['password'] = $hache;
            $trouve = true;
        }
    }
    unset($compte);
    if (!$trouve) {
        if (!isset($argv[2])) {
            arreter('Compte inconnu. Pour le créer, ajoutez son rôle (par exemple : admin).');
        }
        $donnees['athletes'][] = ['identifiant' => $argument, 'password' => $hache, 'role' => $argv[2]];
    }
    $fait = $trouve ? 'Mot de passe modifié.' : 'Compte créé.';
}

// Écriture dans un fichier temporaire puis remplacement, en gardant propriétaire et droits.
$temporaire = $fichier . '.tmp';
$json = json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
if ($json === false || file_put_contents($temporaire, $json . "\n") === false) {
    arreter("Impossible d'écrire dans $dossier");
}
chmod($temporaire, 0640);
$reference = is_file($fichier) ? $fichier : $dossier;
@chown($temporaire, fileowner($reference));
@chgrp($temporaire, filegroup($reference));
if (!rename($temporaire, $fichier)) {
    arreter("Impossible de remplacer $fichier");
}
fwrite(STDOUT, $fait . "\n");
