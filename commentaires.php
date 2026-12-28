<?php
// Commentaires et « J'aime » des actualités.
// Un commentaire s'affiche aussitôt. Son auteur peut le modifier ou le supprimer depuis le même appareil.
// La rédaction reçoit une copie par e-mail, avec un lien pour le retirer si besoin.
// Les données sont gardées à côté du dossier public : le web n'y accède pas et la mise en ligne du site ne les efface pas.
declare(strict_types=1);

const DESTINATAIRE = 'contact@carnethebdo.com';
const EXPEDITEUR = 'noreply@bankmoko.com';
// Plusieurs abonnés d'un opérateur mobile partagent souvent la même adresse IP : ne pas descendre trop bas.
const COMMENTAIRES_PAR_HEURE = 20;
const AIMES_PAR_HEURE = 200;
const COMMENTAIRES_PAR_ARTICLE = 1000;
// Caractères de contrôle et caractères qui inversent le sens du texte.
const INTERDITS = '/[\x00-\x09\x0B-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

function repondre(int $code, array $donnees): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $code === 200] + $donnees, JSON_UNESCAPED_UNICODE);
    exit;
}

function page(int $code, string $html): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    // L'adresse de cette page contient un jeton : elle ne doit pas partir vers un autre site.
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>Retirer un commentaire | Bank Moko</title><body style="font:1rem/1.5 sans-serif;max-width:36rem;margin:2rem auto;padding:0 1rem;color:#1A1F26">'
        . '<h1 style="font-size:1.5rem;color:#0F2A44">Commentaire sur Bank Moko</h1>' . $html;
    exit;
}

function champ(string $nom, array $source): string
{
    $v = $source[$nom] ?? '';
    return is_string($v) ? trim($v) : '';
}

function longueur(string $t): int
{
    return preg_match_all('/./su', $t) ?: 0;
}

function dossier(): string
{
    $d = dirname((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) . '/bankmoko-donnees';
    if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) repondre(503, ['message' => 'Les commentaires sont indisponibles pour le moment.']);
    return $d;
}

/** Clé créée au hasard sur le serveur au premier usage. Elle n'est jamais dans le code ni dans le dépôt. */
function cle(): string
{
    $f = dossier() . '/cle';
    $verrou = @fopen($f . '.verrou', 'c');
    if (!$verrou || !flock($verrou, LOCK_EX)) repondre(503, ['message' => 'Les commentaires sont indisponibles pour le moment.']);
    if (!is_file($f)) {
        if (@file_put_contents($f, bin2hex(random_bytes(32))) !== 64) repondre(503, ['message' => 'Les commentaires sont indisponibles pour le moment.']);
        @chmod($f, 0600);
    }
    $cle = (string) file_get_contents($f);
    fclose($verrou);
    if (strlen($cle) !== 64) repondre(503, ['message' => 'Les commentaires sont indisponibles pour le moment.']);
    return $cle;
}

function jeton(string $article, string $id): string
{
    return hash_hmac('sha256', "moderer/$article/$id", cle());
}

function lire(string $article): array
{
    $f = dossier() . "/$article.json";
    if (!is_file($f)) return ['aimes' => [], 'commentaires' => []];
    $d = json_decode((string) file_get_contents($f), true);
    // Un fichier illisible ne doit pas être remplacé par un fichier vide.
    if (!is_array($d)) repondre(503, ['message' => 'Les commentaires sont indisponibles pour le moment.']);
    return $d;
}

/** Empreinte de l'auteur : le numéro secret gardé par son appareil n'est jamais enregistré tel quel. */
function auteur(string $visiteur): string
{
    return hash_hmac('sha256', "auteur/$visiteur", cle());
}

/** Un commentaire tel que tout le monde le voit, sans aucune donnée technique. */
function visible(array $c): array
{
    return ['id' => $c['id'], 'nom' => $c['nom'], 'texte' => $c['texte'], 'date' => $c['date'], 'modifie' => isset($c['modifie']), 'aimes' => count($c['aimes'])];
}

/** Contrôle le texte d'un commentaire et le renvoie nettoyé. */
function texte_valable(string $brut, string $nom = ''): string
{
    $texte = (string) preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $brut));
    if (longueur($texte) < 2 || longueur($texte) > 1000 || preg_match(INTERDITS, $texte)) repondre(422, ['message' => 'Écrivez un commentaire de 2 à 1 000 caractères.']);
    if (preg_match('~https?://|www\.~i', $nom . $texte)) repondre(422, ['message' => 'Les liens ne sont pas acceptés dans les commentaires.']);
    if (preg_match('/\d(?:[\s.\-]?\d){12,}/u', $nom . "\n" . $texte)) repondre(422, ['message' => 'Votre texte semble contenir un numéro de compte ou de carte. Retirez-le avant l’envoi.']);
    return $texte;
}

/** Copie à la rédaction. Si l'e-mail ne part pas, le commentaire reste en ligne. */
function prevenir(string $titre, string $article, string $id, string $nom, string $texte): void
{
    $lien = 'https://bankmoko.com/commentaires.php?' . http_build_query(['article' => $article, 'id' => $id, 'jeton' => jeton($article, $id)]);
    $corps = "$titre sur bankmoko.com\n\nArticle : https://bankmoko.com/actualites/$article/\nNom : $nom\n\n$texte\n\n"
        . "Ce commentaire est déjà en ligne : vous n'avez rien à faire.\nPour le retirer, ouvrez ce lien :\n$lien\n\nNe transférez pas cet e-mail : toute personne qui a le lien peut retirer le commentaire.\n";
    $envoye = @mail(DESTINATAIRE, 'Bank Moko : ' . ($titre === 'Commentaire modifié' ? 'commentaire modifie' : 'nouveau commentaire'), chunk_split(base64_encode($corps)), [
        'From' => 'Bank Moko <' . EXPEDITEUR . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=utf-8',
        'Content-Transfer-Encoding' => 'base64',
    ]);
    if (!$envoye) error_log("Bank Moko : e-mail non envoyé pour le commentaire $article/$id");
}

/** Modifie les données d'un article, une seule demande à la fois. */
function modifier(string $article, callable $action): mixed
{
    $f = dossier() . "/$article.json";
    $verrou = @fopen($f . '.verrou', 'c');
    if (!$verrou || !flock($verrou, LOCK_EX)) repondre(503, ['message' => 'Les commentaires sont indisponibles pour le moment.']);
    $d = lire($article);
    $resultat = $action($d);
    $texte = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (@file_put_contents($f . '.tmp', $texte) !== strlen($texte) || !@rename($f . '.tmp', $f)) {
        repondre(503, ['message' => 'L’enregistrement n’a pas abouti. Réessayez plus tard.']);
    }
    fclose($verrou);
    return $resultat;
}

function limiter(string $genre, int $maximum): void
{
    $d = sys_get_temp_dir() . '/bankmoko-' . $genre;
    if (!is_dir($d)) @mkdir($d, 0700, true);
    foreach (glob($d . '/*') ?: [] as $f) {
        if (@filemtime($f) < time() - 3600) @unlink($f);
    }
    $compteur = $d . '/' . hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', cle());
    if (is_file($compteur) && filesize($compteur) >= $maximum) repondre(429, ['message' => 'Vous avez fait beaucoup d’envois. Réessayez dans une heure.']);
    @file_put_contents($compteur, '.', FILE_APPEND | LOCK_EX);
}

function indice(array $commentaires, string $id): ?int
{
    foreach ($commentaires as $i => $c) if ($c['id'] === $id) return $i;
    return null;
}

$methode = $_SERVER['REQUEST_METHOD'] ?? '';
if ($methode !== 'GET' && $methode !== 'POST') {
    header('Allow: GET, POST');
    repondre(405, ['message' => 'Méthode non prévue.']);
}
$source = $methode === 'POST' ? $_POST : $_GET;

// L'article doit exister sur le site : on ne crée pas de fichier pour un nom inventé.
$article = champ('article', $source);
if (strlen($article) > 100 || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $article) || !is_file($_SERVER['DOCUMENT_ROOT'] . "/actualites/$article/index.html")) {
    repondre(404, ['message' => 'Article introuvable.']);
}
$id = champ('id', $source);
if ($id !== '' && !preg_match('/^[a-f0-9]{16}$/D', $id)) repondre(404, ['message' => 'Commentaire introuvable.']);

// Retrait par la rédaction, avec le lien signé reçu par e-mail.
// Ouvrir le lien ne change rien : il faut appuyer sur un bouton. Les messageries ouvrent parfois les liens toutes seules.
if (champ('jeton', $source) !== '') {
    if ($id === '' || !hash_equals(jeton($article, $id), champ('jeton', $source))) page(403, '<p>Ce lien n’est pas valable.</p>');
    $retour = '<p><a href="/actualites/' . $article . '/">Voir l’article</a></p>';
    if ($methode === 'POST') {
        $fait = modifier($article, function (array &$d) use ($id): bool {
            $i = indice($d['commentaires'], $id);
            if ($i !== null) array_splice($d['commentaires'], $i, 1);
            return $i !== null;
        });
        page(200, '<p><strong>' . ($fait ? 'Le commentaire est supprimé.' : 'Ce commentaire a déjà été supprimé.') . '</strong></p>' . $retour);
    }
    $d = lire($article);
    $i = indice($d['commentaires'], $id);
    if ($i === null) page(200, '<p><strong>Ce commentaire a déjà été supprimé.</strong></p>' . $retour);
    $c = $d['commentaires'][$i];
    $e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES);
    page(200, '<p>Article : ' . $e($article) . '</p>'
        . '<p><strong>' . $e($c['nom']) . '</strong></p><blockquote style="margin:0 0 1.5rem;padding:1rem;background:#E8F1F8;white-space:pre-wrap;overflow-wrap:anywhere">' . $e($c['texte']) . '</blockquote>'
        . '<form method="post" action="/commentaires.php"><input type="hidden" name="article" value="' . $article . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="jeton" value="' . $e(champ('jeton', $source)) . '">'
        . '<button style="font:inherit;min-height:48px;padding:0 1.5rem;border:0;border-radius:8px;color:#fff;background:#B5452F">Supprimer ce commentaire</button></form>' . $retour);
}

if ($methode === 'GET') {
    $d = lire($article);
    repondre(200, ['aimes' => count($d['aimes']), 'commentaires' => array_map(visible(...), $d['commentaires'])]);
}

// Envois : ils doivent venir de ce site.
$origine = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origine !== '' && parse_url($origine, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
    repondre(403, ['message' => 'Envoi refusé : utilisez les pages de bankmoko.com.']);
}

$action = champ('action', $source);
$visiteur = champ('visiteur', $source);
if (!preg_match('/^[a-f0-9]{32}$/D', $visiteur)) repondre(422, ['message' => 'Demande incomplète.']);

if ($action === 'aimer') {
    limiter('aimes', AIMES_PAR_HEURE);
    $qui = substr(hash_hmac('sha256', $visiteur, cle()), 0, 24);
    $aime = champ('aime', $source) === '1';
    $total = modifier($article, function (array &$d) use ($id, $qui, $aime): int {
        if ($id === '') $liste = &$d['aimes'];
        else {
            $i = indice($d['commentaires'], $id);
            if ($i === null) repondre(404, ['message' => 'Commentaire introuvable.']);
            $liste = &$d['commentaires'][$i]['aimes'];
        }
        $liste = array_values(array_diff($liste, [$qui]));
        if ($aime) $liste[] = $qui;
        return count($liste);
    });
    repondre(200, ['aimes' => $total]);
}

// Modifier ou supprimer : seulement par l'auteur, reconnu au numéro secret gardé par son appareil.
if ($action === 'modifier' || $action === 'supprimer') {
    $texte = $action === 'modifier' ? texte_valable(champ('texte', $source)) : '';
    if ($action === 'modifier') limiter('commentaires', COMMENTAIRES_PAR_HEURE);
    $c = modifier($article, function (array &$d) use ($id, $visiteur, $action, $texte): array {
        $i = indice($d['commentaires'], $id);
        if ($i === null) repondre(404, ['message' => 'Ce commentaire n’existe plus.']);
        if (!hash_equals($d['commentaires'][$i]['auteur'] ?? '', auteur($visiteur))) repondre(403, ['message' => 'Seul l’auteur peut changer ce commentaire, depuis le même appareil.']);
        if ($action === 'supprimer') return array_splice($d['commentaires'], $i, 1)[0];
        $d['commentaires'][$i] = ['texte' => $texte, 'modifie' => gmdate('Y-m-d\TH:i:s\Z')] + $d['commentaires'][$i];
        return $d['commentaires'][$i];
    });
    if ($action === 'supprimer') repondre(200, ['message' => 'Votre commentaire est supprimé.']);
    prevenir('Commentaire modifié', $article, $id, $c['nom'], $texte);
    repondre(200, ['message' => 'Votre commentaire est modifié.', 'commentaire' => visible($c)]);
}
if ($action !== 'commenter') repondre(422, ['message' => 'Demande incomplète.']);

$merci = 'Merci. Votre commentaire est publié.';
// Champ piège invisible, rempli seulement par les robots. On répond comme si tout allait bien.
if (champ('site_web', $source) !== '') repondre(200, ['message' => $merci]);
if ((int) champ('duree', $source) < 3) repondre(429, ['message' => 'Envoi trop rapide. Patientez quelques secondes, puis réessayez.']);

$nom = (string) preg_replace('/\s+/u', ' ', champ('nom', $source));
if (longueur($nom) < 2 || longueur($nom) > 40 || preg_match(INTERDITS, $nom)) repondre(422, ['message' => 'Indiquez un nom ou un pseudo, en 2 à 40 caractères.']);
$texte = texte_valable(champ('texte', $source), $nom);
limiter('commentaires', COMMENTAIRES_PAR_HEURE);

$c = ['id' => bin2hex(random_bytes(8)), 'nom' => $nom, 'texte' => $texte, 'date' => gmdate('Y-m-d\TH:i:s\Z'), 'auteur' => auteur($visiteur), 'aimes' => []];
modifier($article, function (array &$d) use ($c): void {
    if (count($d['commentaires']) >= COMMENTAIRES_PAR_ARTICLE) repondre(429, ['message' => 'Cet article ne reçoit plus de commentaires.']);
    $d['commentaires'][] = $c;
});
prevenir('Nouveau commentaire', $article, $c['id'], $nom, $texte);
repondre(200, ['message' => $merci, 'commentaire' => visible($c)]);
