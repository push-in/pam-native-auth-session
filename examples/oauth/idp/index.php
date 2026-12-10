<?php

declare(strict_types=1);

/*
 * A minimal OAuth 2.0 authorization server for the example and the plugin's
 * device tests. It is NOT a real identity provider: one fixed account, no
 * passwords, state in a directory. Run it on the computer the emulator or the
 * simulator runs on:
 *
 *   IDP_STATE=/tmp/idp php -S 0.0.0.0:8765 examples/oauth/idp/index.php
 *
 * GET  /authorize  a page with "Allow" and "Deny"; requires response_type=code,
 *                  client_id, redirect_uri, state and code_challenge_method=S256
 * POST /authorize  redirects to redirect_uri with code and state, or error=access_denied
 * POST /token      grant_type=authorization_code, code, redirect_uri, client_id and
 *                  code_verifier; the verifier must hash to the challenge (S256)
 * GET  /exchanges  the token exchanges so far, for the device tests to assert on
 */

const CLIENT_ID = 'pam-auth-session-example';
const ACCOUNT = 'dev@example.com';

$stateDir = getenv('IDP_STATE') ?: sys_get_temp_dir().'/pam-auth-session-idp';
is_dir($stateDir) || mkdir($stateDir, 0700, true);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('content-type: application/json');
    header('cache-control: no-store');
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** @return array<string, string> */
function authorizeRequest(array $source): array
{
    $request = [];
    foreach (['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method'] as $name) {
        $value = $source[$name] ?? '';
        if (!is_string($value) || $value === '') {
            respond(400, ['error' => 'invalid_request', 'error_description' => "{$name} is required"]);
        }
        $request[$name] = $value;
    }
    if ($request['response_type'] !== 'code' || $request['client_id'] !== CLIENT_ID || $request['code_challenge_method'] !== 'S256') {
        respond(400, ['error' => 'invalid_request', 'error_description' => 'code flow, this client and S256 only']);
    }
    if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $request['redirect_uri']) !== 1 || preg_match('/^https?:/i', $request['redirect_uri']) === 1) {
        respond(400, ['error' => 'invalid_request', 'error_description' => 'redirect_uri must be a custom scheme']);
    }

    return $request;
}

function redirect(string $uri, array $parameters): never
{
    http_response_code(302);
    header('location: '.$uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($parameters, encoding_type: PHP_QUERY_RFC3986));
    exit;
}

if ($path === '/authorize' && $method === 'GET') {
    $request = authorizeRequest($_GET);
    $fields = '';
    foreach ($request as $name => $value) {
        $fields .= '<input type="hidden" name="'.htmlspecialchars($name).'" value="'.htmlspecialchars($value).'">';
    }
    header('content-type: text/html; charset=utf-8');
    echo '<!doctype html><meta name="viewport" content="width=device-width"><title>Example sign-in</title>'
        .'<h1>Sign in to the example</h1><p>Continue as '.ACCOUNT.'?</p>'
        .'<form method="post" action="/authorize">'.$fields
        .'<button name="decision" value="allow" id="allow">Allow</button> '
        .'<button name="decision" value="deny" id="deny">Deny</button></form>';
    exit;
}

if ($path === '/authorize' && $method === 'POST') {
    $request = authorizeRequest($_POST);
    if (($_POST['decision'] ?? '') !== 'allow') {
        redirect($request['redirect_uri'], ['error' => 'access_denied', 'state' => $request['state']]);
    }
    $code = base64url(random_bytes(24));
    file_put_contents("{$stateDir}/code-".hash('sha256', $code), json_encode($request, JSON_THROW_ON_ERROR));
    redirect($request['redirect_uri'], ['code' => $code, 'state' => $request['state']]);
}

if ($path === '/token' && $method === 'POST') {
    $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
    $file = "{$stateDir}/code-".hash('sha256', $code);
    $granted = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if ($code !== '' && is_file($file)) {
        unlink($file); // One use only.
    }
    $verifier = is_string($_POST['code_verifier'] ?? null) ? $_POST['code_verifier'] : '';
    $checks = [
        'grant' => ($_POST['grant_type'] ?? '') === 'authorization_code',
        'code' => is_array($granted),
        'client' => is_array($granted) && ($_POST['client_id'] ?? '') === $granted['client_id'],
        'redirect' => is_array($granted) && ($_POST['redirect_uri'] ?? '') === $granted['redirect_uri'],
        'pkce' => is_array($granted) && strlen($verifier) >= 43 && strlen($verifier) <= 128
            && hash_equals($granted['code_challenge'], base64url(hash('sha256', $verifier, true))),
    ];
    file_put_contents("{$stateDir}/exchanges.log", json_encode($checks, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    if (in_array(false, $checks, true)) {
        respond(400, ['error' => 'invalid_grant', 'error_description' => implode(', ', array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok))).' failed']);
    }
    respond(200, ['access_token' => base64url(random_bytes(24)), 'token_type' => 'Bearer', 'expires_in' => 300, 'account' => ACCOUNT]);
}

if ($path === '/exchanges' && $method === 'GET') {
    $log = is_file("{$stateDir}/exchanges.log") ? (string) file_get_contents("{$stateDir}/exchanges.log") : '';
    respond(200, ['exchanges' => array_map(static fn (string $line): mixed => json_decode($line, true), array_values(array_filter(explode("\n", $log))))]);
}

respond(404, ['error' => 'not_found']);
