<?php

// Stand-in for ISPConfig's /remote/json.php: login, logout, autodiscover_lookup.
// Behaves like ISPConfig: sessions are stored, logout deletes the session, an
// unknown session is a remote_fault. Run with: php -S 127.0.0.1:PORT tests/e2e/mock-api.php

header('Content-Type: application/json');
$method = array_key_first($_GET);
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$ok = fn($r) => print(json_encode(['code' => 'ok', 'message' => '', 'response' => $r]));
$fault = fn($m) => print(json_encode(['code' => 'remote_fault', 'message' => $m, 'response' => false]));

// State: number of logins (checked by the test) and the valid sessions
$state = getenv('MOCK_STATE') ?: sys_get_temp_dir() . '/autodiscover-mock-logins';
$sessions_file = $state . '.sessions';
$sessions = json_decode((string) @file_get_contents($sessions_file), true) ?: [];

if ($method === 'login') {
    file_put_contents($state, (string) ((int) @file_get_contents($state) + 1));
    if (($in['username'] ?? '') !== 'autodiscover' || ($in['password'] ?? '') !== 'secret') {
        $fault('The login failed. Username or password wrong.');
        return;
    }
    $id = bin2hex(random_bytes(8));
    $sessions[$id] = true;
    file_put_contents($sessions_file, json_encode($sessions));
    $ok($id);
    return;
}
if (!isset($sessions[$in['session_id'] ?? ''])) {
    $fault('The Session is expired or does not exist.');
    return;
}
if ($method === 'logout') {
    unset($sessions[$in['session_id']]);
    file_put_contents($sessions_file, json_encode($sessions));
    $ok(true);
    return;
}
if ($method === 'autodiscover_lookup') {
    [$local, $domain] = explode('@', strtolower($in['email']));
    // Like autodiscover_lookup: an address needs an existing mailbox, "%emailaddress%" only the domain
    $mailbox_ok = in_array($local, ['%emailaddress%', 'max', 'custom'], true);
    $ok($domain === 'kunde.de' && $mailbox_ok
        ? ['active' => true, 'domain' => 'kunde.de', 'host' => 'mx.hoster.tld', 'custom_login' => $local === 'custom' ? 'c-login' : '']
        : ['active' => false]);
    return;
}
print(json_encode(['code' => 'invalid_method', 'message' => 'no', 'response' => false]));
