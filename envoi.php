<?php
// Reçoit les formulaires « Signaler une erreur » et « Newsletter » et les envoie par e-mail à la rédaction.
// Aucune donnée n'est enregistrée sur le serveur, sauf un compteur d'envois par adresse IP hachée.
declare(strict_types=1);

const DESTINATAIRE = 'contact@carnethebdo.com';
const EXPEDITEUR = 'noreply@bankmoko.com';
// Plusieurs abonnés d'un opérateur mobile partagent souvent la même adresse IP : ne pas descendre trop bas.
const ENVOIS_PAR_HEURE = 20;

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

function repondre(int $code, string $message): void
{
    http_response_code($code);
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $code === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>Envoi | Bank Moko</title><body style="font:1rem/1.5 sans-serif;max-width:36rem;margin:3rem auto;padding:0 1rem">'
            . '<p>' . htmlspecialchars($message) . '</p><p><a href="/">Retour à l’accueil</a></p>';
    }
    exit;
}

function champ(string $nom): string
{
    $v = $_POST[$nom] ?? '';
    return is_string($v) ? trim($v) : '';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    repondre(405, 'Utilisez les formulaires du site.');
}

// Anti-spam 1 : le formulaire doit venir de ce site.
$origine = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origine !== '' && parse_url($origine, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
    repondre(403, 'Envoi refusé : le formulaire doit être rempli sur bankmoko.com.');
}

// Anti-spam 2 : champ piège invisible, rempli seulement par les robots. On répond comme si tout allait bien.
if (champ('site_web') !== '') {
    repondre(200, 'Merci, votre message est envoyé.');
}

// Anti-spam 3 : un formulaire rempli en moins de 3 secondes ne vient pas d'une personne.
$duree = champ('duree');
if ($duree !== '' && (int) $duree < 3) {
    repondre(429, 'Envoi trop rapide. Patientez quelques secondes, puis réessayez.');
}

// Validation : la même que dans la page, refaite ici car celle du navigateur se contourne.
$newsletter = champ('formulaire') === 'newsletter';
if ($newsletter) {
    $email = champ('email');
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) repondre(422, 'Indiquez une adresse e-mail complète, par exemple nom@exemple.com.');
} else {
    $banque = champ('banque');
    $produit = champ('produit');
    $valeur = champ('valeur');
    $justificatif = champ('justificatif');
    $fiche = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';
    $longueur = static fn (string $t): int => preg_match_all('/./su', $t) ?: 0;
    if (strlen($banque) > 60 || !preg_match($fiche, $banque)) repondre(422, 'Choisissez une banque.');
    if (strlen($produit) > 60 || !preg_match($fiche, $produit)) repondre(422, 'Choisissez un produit.');
    if ($longueur($valeur) < 1 || $longueur($valeur) > 200) repondre(422, 'Indiquez la valeur constatée, en 200 caractères au plus.');
    if ($longueur($justificatif) < 10 || $longueur($justificatif) > 1000) repondre(422, 'Décrivez le justificatif, en 10 à 1 000 caractères.');
    if (preg_match_all('~https?://~i', $valeur . ' ' . $justificatif) > 2) repondre(422, 'Indiquez deux liens au plus.');
}

// Anti-spam 4 : nombre d'envois limité par connexion et par heure.
$dossier = sys_get_temp_dir() . '/bankmoko-envois';
if (!is_dir($dossier)) @mkdir($dossier, 0700, true);
foreach (glob($dossier . '/*') ?: [] as $f) {
    if (filemtime($f) < time() - 3600) @unlink($f);
}
$compteur = $dossier . '/' . hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . __FILE__);
$envois = is_file($compteur) ? (int) filesize($compteur) : 0;
if ($envois >= ENVOIS_PAR_HEURE) {
    repondre(429, 'Vous avez envoyé plusieurs messages. Réessayez dans une heure.');
}
@file_put_contents($compteur, '.', FILE_APPEND | LOCK_EX);

$corps = ($newsletter
    ? "Nouvel abonnement à la newsletter de Bank Moko\n\nAdresse : $email\n\n"
    : "Signalement reçu sur bankmoko.com\n\nBanque : $banque\nProduit : $produit\nValeur constatée : $valeur\n\nJustificatif :\n$justificatif\n\n")
    . 'Reçu le ' . gmdate('d/m/Y à H:i') . " (heure UTC)\n";
$entetes = [
    'From' => 'Bank Moko <' . EXPEDITEUR . '>',
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=utf-8',
    'Content-Transfer-Encoding' => 'base64',
];
$sujet = $newsletter ? 'Bank Moko : abonnement newsletter' : "Bank Moko : erreur signalee ($banque, $produit)";
if (!@mail(DESTINATAIRE, $sujet, chunk_split(base64_encode($corps)), $entetes)) {
    repondre(500, 'L’envoi n’a pas abouti. Écrivez à ' . DESTINATAIRE . '.');
}
repondre(200, $newsletter ? 'Merci, votre demande d’abonnement est enregistrée.' : 'Merci, votre signalement est envoyé. Nous vérifions avant de corriger.');
