<?php
// Serveur MCP de Bank Moko (Streamable HTTP, sans session) : donne aux assistants les fiches Markdown du site.
// Lecture seule, sans clé, sans donnée personnelle. Les outils sont décrits dans src/data/mcp.ts.
declare(strict_types=1);

const TAILLE_MAX = 65536;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, MCP-Protocol-Version, Mcp-Session-Id');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

function envoyer(int $code, ?array $message = null): never
{
    http_response_code($code);
    if ($message !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['jsonrpc' => '2.0'] + $message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

function erreur(int $http, int $code, string $texte, string|int|float|null $id = null): never
{
    envoyer($http, ['id' => $id, 'error' => ['code' => $code, 'message' => $texte]]);
}

// Toute origine est acceptée : les réponses sont publiques et ne dépendent ni d'un cookie ni du visiteur.
$methodeHttp = $_SERVER['REQUEST_METHOD'] ?? '';
if ($methodeHttp === 'OPTIONS') envoyer(204);
if ($methodeHttp !== 'POST') {
    header('Allow: POST, OPTIONS');
    erreur(405, -32000, 'Serveur MCP : envoyez une requête POST. Présentation du site : https://bankmoko.com/llms.txt');
}

$config = json_decode((string) @file_get_contents(__DIR__ . '/mcp.json'), true);
if (!is_array($config)) erreur(500, -32603, 'Configuration indisponible.');

$version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '';
if ($version !== '' && !in_array($version, $config['versions'], true)) {
    erreur(400, -32000, 'Version du protocole non prise en charge. Versions acceptées : ' . implode(', ', $config['versions']));
}

$corps = (string) file_get_contents('php://input', false, null, 0, TAILLE_MAX + 1);
if (strlen($corps) > TAILLE_MAX) erreur(413, -32600, 'Requête trop longue.');
$requete = json_decode($corps, true, 32);
if ($requete === null) erreur(400, -32700, 'JSON illisible.');
if (!is_array($requete) || array_is_list($requete) || ($requete['jsonrpc'] ?? '') !== '2.0') erreur(400, -32600, 'Requête JSON-RPC 2.0 attendue.');

// Une notification ou une réponse n'attend pas de contenu.
if (!array_key_exists('id', $requete) || !isset($requete['method'])) envoyer(202);
$id = $requete['id'];
if (!is_string($id) && !is_int($id) && !is_float($id)) erreur(400, -32600, 'Identifiant de requête incorrect.');
$params = is_array($requete['params'] ?? null) ? $requete['params'] : [];

switch ($requete['method']) {
    case 'initialize':
        $voulue = $params['protocolVersion'] ?? '';
        envoyer(200, ['id' => $id, 'result' => [
            'protocolVersion' => in_array($voulue, $config['versions'], true) ? $voulue : $config['versions'][0],
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => $config['nom'], 'title' => $config['titre'], 'version' => $config['version']],
            'instructions' => $config['instructions'],
        ]]);
    case 'ping':
        envoyer(200, ['id' => $id, 'result' => new stdClass()]);
    case 'tools/list':
        envoyer(200, ['id' => $id, 'result' => ['tools' => array_column($config['outils'], 'outil')]]);
    case 'tools/call':
        foreach ($config['outils'] as $o) {
            if ($o['outil']['name'] !== ($params['name'] ?? null)) continue;
            $fichier = $o['fichier'];
            // Seule une valeur de la liste peut entrer dans le chemin du fichier.
            foreach ($o['outil']['inputSchema']['properties'] ?? [] as $nom => $regle) {
                $valeur = $params['arguments'][$nom] ?? null;
                if (!in_array($valeur, $regle['enum'], true)) {
                    envoyer(200, ['id' => $id, 'result' => ['isError' => true, 'content' => [
                        ['type' => 'text', 'text' => "Argument « $nom » incorrect. Valeurs possibles : " . implode(', ', $regle['enum'])],
                    ]]]);
                }
                $fichier = str_replace('{}', $valeur, $fichier);
            }
            $texte = @file_get_contents(__DIR__ . '/' . $fichier);
            if ($texte === false) erreur(200, -32603, 'Fiche indisponible pour le moment.', $id);
            envoyer(200, ['id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $texte]]]]);
        }
        erreur(200, -32602, 'Outil inconnu.', $id);
    default:
        erreur(200, -32601, 'Méthode inconnue.', $id);
}
