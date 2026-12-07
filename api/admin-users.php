<?php
// POST api/admin-users.php   (appelé par l'espace administrateur)
// Corps JSON : { idToken, action: "list" | "delete", uid? }
//   list   : tous les comptes clients (Firebase Authentication)
//   delete : supprime définitivement le compte, sa fiche client et révoque sa licence
// Réservé aux administrateurs : le jeton de connexion Firebase est vérifié,
// puis l'existence de admins/{UID} dans Firestore.
require __DIR__ . '/boot.php';

// L'espace admin est hébergé sur Firebase (autre adresse) : autorisation CORS
$projectId = cfg()['firebase']['project_id'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = ["https://$projectId.web.app", "https://$projectId.firebaseapp.com"];
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 600');
}
header('Vary: Origin');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_method('POST');
rate_limit('admin', 60, 60);

$in = read_json_body();
$action = (string) ($in['action'] ?? '');

try {
    $claims = verify_firebase_id_token((string) ($in['idToken'] ?? ''));
} catch (Throwable $e) {
    fail('Session administrateur invalide. Reconnectez-vous.', 401);
}

try {
    if (fs_get('admins/' . $claims['sub']) === null) fail('Accès réservé aux administrateurs.', 403);

    if ($action === 'list') {
        json_response(['users' => auth_list_users()]);
    }

    if ($action === 'delete') {
        $uid = (string) ($in['uid'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{1,128}$/', $uid)) fail('Compte invalide.');
        if ($uid === $claims['sub']) fail('Vous ne pouvez pas supprimer votre propre compte.');
        if (fs_get('admins/' . $uid) !== null) fail('Ce compte est un administrateur : il ne peut pas être supprimé ici.');

        $revoked = 0;
        foreach (fs_where('licenses', 'activatedUid', $uid) as [$key, $license]) {
            if (($license['status'] ?? '') !== 'revoked') {
                fs_update('licenses/' . $key, ['status' => 'revoked', 'note' => 'Compte client supprimé par l\'administrateur']);
                $revoked++;
            }
        }
        fs_delete('members/' . $uid);
        fs_delete('users/' . $uid);
        auth_delete_user($uid);

        json_response(['deleted' => true, 'revokedLicenses' => $revoked]);
    }

    fail('Action inconnue.');
} catch (Throwable $e) {
    log_error($e);
    fail('Opération impossible pour le moment : ' . mb_substr($e->getMessage(), 0, 200), 502);
}

// -------------------------------------------------------------
//  Vérification du jeton de connexion Firebase (RS256, clés publiques Google)
// -------------------------------------------------------------
function b64url_decode(string $data): string
{
    return (string) base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}

function securetoken_certs(bool $refresh = false): array
{
    $file = storage_path('securetoken-certs.json');
    if (!$refresh && is_file($file) && filemtime($file) > time() - 3600) {
        $certs = json_decode((string) file_get_contents($file), true);
        if (is_array($certs) && $certs) return $certs;
    }
    $res = http_request('GET', 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com');
    if ($res['status'] !== 200 || !is_array($res['json'])) throw new RuntimeException('Clés publiques Google indisponibles.');
    file_put_contents($file, json_encode($res['json']), LOCK_EX);
    return $res['json'];
}

function verify_firebase_id_token(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) throw new RuntimeException('Jeton mal formé.');
    [$h, $p, $s] = $parts;
    $header = json_decode(b64url_decode($h), true);
    $claims = json_decode(b64url_decode($p), true);
    if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256') throw new RuntimeException('Jeton mal formé.');

    $kid = (string) ($header['kid'] ?? '');
    $certs = securetoken_certs();
    if (!isset($certs[$kid])) $certs = securetoken_certs(true);
    if (!isset($certs[$kid])) throw new RuntimeException('Clé de signature inconnue.');
    $key = openssl_pkey_get_public($certs[$kid]);
    if ($key === false || openssl_verify("$h.$p", b64url_decode($s), $key, OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('Signature invalide.');
    }

    $projectId = cfg()['firebase']['project_id'];
    $now = time();
    if (($claims['aud'] ?? '') !== $projectId
        || ($claims['iss'] ?? '') !== 'https://securetoken.google.com/' . $projectId
        || (int) ($claims['exp'] ?? 0) < $now
        || (int) ($claims['iat'] ?? PHP_INT_MAX) > $now + 300
        || !is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
        throw new RuntimeException('Jeton expiré ou non valable pour ce projet.');
    }
    return $claims;
}

// -------------------------------------------------------------
//  Firebase Authentication (API Identity Toolkit, compte de service)
// -------------------------------------------------------------
function auth_api(string $method, string $path, ?array $body = null): array
{
    $url = 'https://identitytoolkit.googleapis.com/v1/projects/' . rawurlencode(cfg()['firebase']['project_id']) . $path;
    $res = http_request($method, $url, fs_headers(), $body === null ? null : json_encode($body));
    if ($res['status'] !== 200) {
        $msg = $res['json']['error']['message'] ?? substr($res['raw'], 0, 300);
        throw new RuntimeException('Firebase Auth (' . $res['status'] . ') : ' . $msg);
    }
    return $res['json'] ?? [];
}

function auth_list_users(): array
{
    $users = [];
    $pageToken = '';
    for ($page = 0; $page < 10; $page++) {
        $data = auth_api('GET', '/accounts:batchGet?maxResults=500' . ($pageToken !== '' ? '&nextPageToken=' . rawurlencode($pageToken) : ''));
        foreach ($data['users'] ?? [] as $u) {
            $providers = array_map(fn($p) => (string) ($p['providerId'] ?? ''), $u['providerUserInfo'] ?? []);
            $users[] = [
                'uid'         => (string) $u['localId'],
                'email'       => (string) ($u['email'] ?? ''),
                'name'        => (string) ($u['displayName'] ?? ''),
                'phone'       => (string) ($u['phoneNumber'] ?? ''),
                'google'      => in_array('google.com', $providers, true),
                'disabled'    => (bool) ($u['disabled'] ?? false),
                'createdAt'   => (int) ($u['createdAt'] ?? 0),
                'lastLoginAt' => (int) ($u['lastLoginAt'] ?? 0),
            ];
        }
        $pageToken = (string) ($data['nextPageToken'] ?? '');
        if ($pageToken === '' || empty($data['users'])) break;
    }
    return $users;
}

function auth_delete_user(string $uid): void
{
    try {
        auth_api('POST', '/accounts:delete', ['localId' => $uid]);
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'USER_NOT_FOUND')) throw $e; // déjà supprimé : rien à faire
    }
}
