<?php

declare(strict_types=1);

// Minimal test runner: php tests/run.php

require __DIR__ . '/../autodiscover/responder/lib/lookup.inc.php';
require __DIR__ . '/../autodiscover/responder/lib/responder.inc.php';

final class FakeLookup implements AutodiscoverLookup
{
    public array $calls = [];

    public function find(string $email): ?AutodiscoverMailAccount
    {
        $this->calls[] = $email;
        [$local, $domain] = explode('@', $email);
        if ($domain !== 'kunde.de') {
            return null;
        }
        return new AutodiscoverMailAccount($email, $domain, $local === 'custom' ? 'c-login' : $email, 'mx.hoster.tld', 'mx.hoster.tld');
    }
}

$cfg = require __DIR__ . '/../autodiscover/conf/config.sample.php';
$cfg['public_host'] = 'autodiscover.hoster.tld';
$lookup = new FakeLookup();
$r = new AutodiscoverResponder($lookup, $cfg);

$fail = 0;
$check = function (string $name, bool $ok) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
};
$xml = function (string $body): ?SimpleXMLElement {
    libxml_use_internal_errors(true);
    return simplexml_load_string($body) ?: null;
};
$tmpdir = function (int $mode): string {
    $d = sys_get_temp_dir() . '/adtest_' . bin2hex(random_bytes(4));
    mkdir($d);
    chmod($d, $mode);
    return $d;
};

echo "-- Thunderbird\n";
$res = $r->handle('GET', '/mail/config-v1.1.xml?emailaddress=Max@Kunde.de', ['emailaddress' => 'Max@Kunde.de'], '', 'autoconfig.kunde.de', true);
$doc = $xml($res->body);
$check('tb: 200 over https', $res->status === 200);
$check('tb: valid xml', $doc !== null);
$check('tb: imap host', (string) $doc?->emailProvider->incomingServer->hostname === 'mx.hoster.tld');
$check('tb: normalised login', (string) $doc?->emailProvider->incomingServer->username === 'max@kunde.de');
$check('tb: two smtp variants', count($doc?->emailProvider->outgoingServer ?? []) === 2);

$res = $r->handle('GET', '/.well-known/autoconfig/mail/config-v1.1.xml', [], '', 'autoconfig.kunde.de', true);
$doc = $xml($res->body);
$check('tb: domain-only via host uses placeholder', (string) $doc?->emailProvider->incomingServer->username === '%EMAILADDRESS%');

$res = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => 'x@fremd.de'], '', 'autoconfig.fremd.de', true);
$check('tb: unknown domain 404', $res->status === 404);

$res = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => '<script>@kunde.de'], '', 'x', true);
$check('tb: invalid address rejected', $res->status === 404);

echo "-- Outlook\n";
$req = '<?xml version="1.0"?><Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/requestschema/2006"><Request><EMailAddress>custom@kunde.de</EMailAddress><AcceptableResponseSchema>http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a</AcceptableResponseSchema></Request></Autodiscover>';
$res = $r->handle('POST', '/Autodiscover/Autodiscover.xml', [], $req, 'autodiscover.hoster.tld', true);
$doc = $xml($res->body);
$check('ol: 200', $res->status === 200);
$check('ol: valid xml', $doc !== null);
$check('ol: login from lookup', str_contains($res->body, '<LoginName>c-login</LoginName>'));
$check('ol: imap 993 ssl', str_contains($res->body, '<Port>993</Port>') && str_contains($res->body, '<SSL>on</SSL>'));
// POX schema of Microsoft: <Autodiscover xmlns=".../responseschema/2006"><Response xmlns=".../outlook/responseschema/2006a">
$check('ol: POX element is Response in the 2006a namespace, not AutodiscoverResponse', str_contains($res->body, '<Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a">')
    && str_contains($res->body, '</Response>') && !str_contains($res->body, 'AutodiscoverResponse')
    && $doc->children('http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a')->Response->Account->Protocol->Type == 'IMAP');

$res = $r->handle('GET', '/autodiscover/autodiscover.xml', [], '', 'x', true);
$check('ol: GET rejected', $res->status === 405);

$res = $r->handle('POST', '/autodiscover/autodiscover.xml', [], str_replace('custom@kunde.de', 'a@fremd.de', $req), 'x', true);
$check('ol: unknown domain gives error 600', str_contains($res->body, '<ErrorCode>600</ErrorCode>'));
$n_ph = count($lookup->calls);
$res = $r->handle('POST', '/autodiscover/autodiscover.xml', [], str_replace('custom@kunde.de', '%EMAILADDRESS%@kunde.de', $req), 'x', true);
$ph_ol = str_contains($res->body, '<ErrorCode>600</ErrorCode>');
$ph_apple = $r->handle('GET', '/email.mobileconfig', ['email' => '%EMAILADDRESS%@kunde.de'], '', 'x', true)->status;
$ph_setup = $r->handle('GET', '/setup', ['email' => '%emailaddress%@kunde.de'], '', 'autodiscover.hoster.tld', true)->body;
$ph_tb = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => '%EMAILADDRESS%@kunde.de'], '', 'x', true)->status;
$check('placeholder local part is no address: Outlook 600, Apple 404, setup without account, Thunderbird 404, no lookup', $ph_ol && $ph_apple === 404 && $ph_tb === 404
    && !str_contains($ph_setup, '%EMAILADDRESS%') && !str_contains($ph_setup, 'mx.hoster.tld') && count($lookup->calls) === $n_ph);
$check('placeholder still answers the domain-only Thunderbird request via the host name', $r->handle('GET', '/mail/config-v1.1.xml', [], '', 'autoconfig.kunde.de', true)->status === 200);
$check('ol: error answer also uses Response', str_contains($res->body, '<Response>') && !str_contains($res->body, 'AutodiscoverResponse'));
$req_ns = '<?xml version="1.0"?><a:Autodiscover xmlns:a="http://schemas.microsoft.com/exchange/autodiscover/outlook/requestschema/2006"><a:Request><a:EMailAddress xml:space="preserve"> custom@kunde.de </a:EMailAddress><a:AcceptableResponseSchema>http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a</a:AcceptableResponseSchema></a:Request></a:Autodiscover>';
$res = $r->handle('POST', '/autodiscover/autodiscover.xml', [], $req_ns, 'autodiscover.hoster.tld', true);
$check('ol: request with namespace prefix and attributes is understood', $res->status === 200 && str_contains($res->body, '<LoginName>c-login</LoginName>'));
$res = $r->handle('POST', '/autodiscover/autodiscover.xml', [], '<Autodiscover><Request><EMailAddressX>custom@kunde.de</EMailAddressX></Request></Autodiscover>', 'x', true);
$check('ol: a different element name is not mistaken for the address', str_contains($res->body, '<ErrorCode>600</ErrorCode>'));

$res = $r->handle('GET', '/autodiscover/autodiscover.json', ['Email' => 'max@kunde.de', 'Protocol' => 'AutodiscoverV1'], '', 'x', true);
$res = $r->handle('GET', '/autodiscover/autodiscover.json/v1.0/max%40kunde.de', ['Protocol' => 'AutodiscoverV1', 'RedirectCount' => '1'], '', 'x', true);
$check('ol v2: path form of current Outlook (…/v1.0/<address>) answered', $res->status === 200 && json_decode($res->body, true)['Url'] === 'https://autodiscover.hoster.tld/autodiscover/autodiscover.xml');
$check('ol v2: path form over http refused', $r->handle('GET', '/autodiscover/autodiscover.json/v1.0/max%40kunde.de', ['Protocol' => 'AutodiscoverV1'], '', 'x', false)->status === 403);
$check('ol v2: unknown sub path is not an address', $r->handle('GET', '/autodiscover/autodiscover.json/v2/x', ['Protocol' => 'AutodiscoverV1'], '', 'x', true)->status === 400);
$check('ol v2: points to v1', json_decode($res->body, true)['Url'] === 'https://autodiscover.hoster.tld/autodiscover/autodiscover.xml');

echo "-- Apple\n";
$res = $r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true);
$check('apple: 200 + valid plist', $res->status === 200 && $xml($res->body) !== null);
$check('apple: stable uuid', $res->body === $r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true)->body);

echo "-- Plain HTTP\n";
$n = count($lookup->calls);
$res = $r->handle('POST', '/autodiscover/autodiscover.xml', [], $req, 'autodiscover.kunde.de', false);
$check('http: outlook redirected to fixed https url', $res->status === 302
    && $res->headers['Location'] === 'https://autodiscover.hoster.tld/autodiscover/autodiscover.xml');
$res = $r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', false);
$check('http: apple profile refused', $res->status === 403);
$res = $r->handle('GET', '/autodiscover/autodiscover.json', ['Email' => 'max@kunde.de', 'Protocol' => 'AutodiscoverV1'], '', 'x', false);
$check('http: outlook v2 refused', $res->status === 403);
$check('http: refused requests do no lookup', count($lookup->calls) === $n);
$res = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => 'max@kunde.de'], '', 'autoconfig.kunde.de', false);
$check('http: thunderbird autoconfig refused by default (autoconfig_http off), no lookup', $res->status === 403 && count($lookup->calls) === $n);
$r_http = new AutodiscoverResponder($lookup, ['autoconfig_http' => true] + $cfg);
$res = $r_http->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => 'max@kunde.de'], '', 'autoconfig.kunde.de', false);
$check('http: thunderbird autoconfig answered only with autoconfig_http => true', $res->status === 200 && str_contains($res->body, '<incomingServer'));
$res = $r_http->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', false);
$check('http: autoconfig_http does not open the Apple profile over HTTP', $res->status === 403);

echo "-- Setup page (Android and other apps)\n";
$res = $r->handle('GET', '/setup', ['email' => "o'neil@kunde.de"], '', 'autodiscover.hoster.tld', true, 'de-DE,de;q=0.9');
$check('setup: 200 html', $res->status === 200 && str_starts_with($res->content_type, 'text/html'));
$check('setup: german by Accept-Language', str_contains($res->body, 'Posteingang (IMAP)') && str_contains($res->body, 'lang="de"'));
$check('setup: server, ports, login', str_contains($res->body, '<code>mx.hoster.tld</code>') && str_contains($res->body, '<code>993</code>')
    && str_contains($res->body, 'o&apos;neil@kunde.de'));
$check('setup: address escaped, no raw quote', !str_contains($res->body, "o'neil"));
$check('setup: strict CSP, no scripts', str_contains($res->headers['Content-Security-Policy'] ?? '', "default-src 'none'") && !str_contains($res->body, '<script'));
$check('setup: links the apple profile', str_contains($res->body, 'https://autodiscover.hoster.tld/email.mobileconfig?email=o%27neil%40kunde.de'));
$res = $r->handle('GET', '/setup', ['email' => 'max@kunde.de'], '', 'x', true, 'en-US');
$check('setup: english otherwise', str_contains($res->body, 'Incoming (IMAP)') && str_contains($res->body, 'lang="en"'));
$res = $r->handle('GET', '/setup', ['email' => 'max@kunde.de'], '', 'autoconfig.kunde.de', false);
$check('setup: http redirects to the fixed https host', $res->status === 302
    && $res->headers['Location'] === 'https://autodiscover.hoster.tld/setup?email=max%40kunde.de');
$res = $r->handle('GET', '/setup', ['email' => 'x@fremd.de'], '', 'x', true);
$check('setup: unknown domain 404', $res->status === 404);
$res = $r->handle('GET', '/setup', ['email' => ['x']], '', 'x', true);
$check('setup: array parameter 404', $res->status === 404);

echo "-- Apple profile from other browsers on iOS\n";
$ua = [
    'firefox_ios' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/132.0 Mobile/15E148 Safari/605.1.15',
    'chrome_ios' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0.6723.90 Mobile/15E148 Safari/604.1',
    'safari_ios' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
    'firefox_mac' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.0; rv:132.0) Gecko/20100101 Firefox/132.0',
];
$res = $r->handle('GET', '/email.mobileconfig', ['email' => "o'neil@kunde.de"], '', 'x', true, 'de-DE', $ua['firefox_ios']);
$check('ios firefox: html page instead of the profile', $res->status === 200 && str_starts_with($res->content_type, 'text/html'));
$android_ua = 'Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36';
$and = $r->handle('GET', '/email.mobileconfig?email=max@kunde.de', ['email' => 'max@kunde.de'], '', 'autodiscover.hoster.tld', true, '', $android_ua);
$check('android: profile link redirects to the setup page', $and->status === 302 && ($and->headers['Location'] ?? '') === 'https://autodiscover.hoster.tld/setup?email=max%40kunde.de');
$and = $r->handle('GET', '/email.mobileconfig?email=max@kunde.de&download=1', ['email' => 'max@kunde.de', 'download' => '1'], '', 'autodiscover.hoster.tld', true, '', $android_ua);
$check('android: download=1 still gets the profile', $and->status === 200 && str_contains($and->body, 'com.apple.mail.managed'));
$check('ios firefox: open-in-safari link', str_contains($res->body, 'href="x-safari-https://autodiscover.hoster.tld/email.mobileconfig?email=o%27neil%40kunde.de"'));
$check('ios firefox: download-anyway link', str_contains($res->body, 'email=o%27neil%40kunde.de&amp;download=1"'));
preg_match("/script-src 'nonce-([^']+)'/", $res->headers['Content-Security-Policy'] ?? '', $m);
$check('ios firefox: script only with the nonce of the CSP', !empty($m[1]) && str_contains($res->body, '<script nonce="' . $m[1] . '">')
    && substr_count($res->body, '<script') === 1);
$check('ios firefox: address escaped', !str_contains($res->body, "o'neil"));
$check('ios chrome: same page', str_starts_with($r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true, 'de', $ua['chrome_ios'])->content_type, 'text/html'));
$check('ios safari: the profile', str_starts_with($r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true, 'de', $ua['safari_ios'])->content_type, 'application/x-apple-aspen-config'));
$check('mac firefox: the profile', str_starts_with($r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true, 'de', $ua['firefox_mac'])->content_type, 'application/x-apple-aspen-config'));
$check('ios firefox with download=1: the profile', str_starts_with($r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de', 'download' => '1'], '', 'x', true, 'de', $ua['firefox_ios'])->content_type, 'application/x-apple-aspen-config'));
$check('ios firefox, unknown mailbox: still 404', $r->handle('GET', '/email.mobileconfig', ['email' => 'x@fremd.de'], '', 'x', true, 'de', $ua['firefox_ios'])->status === 404);

echo "-- Signed Apple profiles\n";
require_once __DIR__ . '/../autodiscover/responder/lib/signer.inc.php';
require_once __DIR__ . '/../autodiscover/responder/lib/ratelimit.inc.php';
echo "-- Rate limit\n";
$rl_store = new AutodiscoverStore($tmpdir(0700));
$rl = new AutodiscoverRateLimit($rl_store, [60 => 3, 3600 => 5], ['127.0.0.1']);
$t0 = 1800000040; // 40 s into a minute
$hits = array_map(fn($i) => $rl->hit('198.51.100.7', $t0 + $i), [0, 1, 2, 3]);
$check('rate: 3 per minute allowed, 4th gets 429 until the minute ends', $hits[0] === 0 && $hits[2] === 0 && $hits[3] === 17);
$check('rate: next minute allowed again', $rl->hit('198.51.100.7', $t0 + 25) === 0);
$check('rate: hourly limit counts across minutes', $rl->hit('198.51.100.7', $t0 + 26) > 60);
$check('rate: other address not affected', $rl->hit('198.51.100.8', $t0) === 0);
$check('rate: exempt address never limited', (function () use ($rl, $t0) { for ($i = 0; $i < 10; $i++) { if ($rl->hit('127.0.0.1', $t0) !== 0) return false; } return true; })());
$check('rate: IPv6 counts per /64, IPv4-mapped as IPv4', AutodiscoverRateLimit::clientKey('2001:db8:1:2::1') === AutodiscoverRateLimit::clientKey('2001:db8:1:2:ffff::9')
    && AutodiscoverRateLimit::clientKey('2001:db8:1:2::1') !== AutodiscoverRateLimit::clientKey('2001:db8:1:3::1')
    && AutodiscoverRateLimit::clientKey('::ffff:198.51.100.7') === AutodiscoverRateLimit::clientKey('198.51.100.7'));
$check('rate: invalid address not counted', AutodiscoverRateLimit::clientKey('') === null && $rl->hit('nope', $t0) === 0);
$check('rate: default on, [] turns it off, needs a store', AutodiscoverRateLimit::fromConfig([], $rl_store) !== null
    && AutodiscoverRateLimit::fromConfig(['rate_limit' => []], $rl_store) === null
    && AutodiscoverRateLimit::fromConfig([], new AutodiscoverStore(null)) === null);
$pd = $tmpdir(0700);
$ps = new AutodiscoverStore($pd);
$ps->set('rl_old_60', ['w' => 1, 'n' => 1], 60);
touch("$pd/rl_old_60", time() - 7200);
$ps->set('rl_new_60', ['w' => 1, 'n' => 1], 60);
$ps->set('session', 'x', -1);
touch("$pd/session", time() - 7200);
$ps->purgeExpired('rl_', 3600);
$check('store: purgeExpired removes only stale entries with the prefix (by mtime)', !is_file("$pd/rl_old_60") && is_file("$pd/rl_new_60") && is_file("$pd/session"));
$check('store: increment counts atomically and restarts after expiry', $ps->increment('rl_c', 60) === 1 && $ps->increment('rl_c', 60) === 2 && $ps->increment('rl_c', 60) === 3
    && (function () use ($ps, $pd) { file_put_contents("$pd/rl_c", json_encode(['expires' => time() - 1, 'value' => 9])); return $ps->increment('rl_c', 60) === 1; })());
// 20 processes hitting one counter at once: the total must be exact (flock)
$cmd = 'php -r ' . escapeshellarg('require ' . var_export(__DIR__ . '/../autodiscover/responder/lib/lookup.inc.php', true) . '; $s = new AutodiscoverStore(' . var_export($pd, true) . '); for ($i = 0; $i < 50; $i++) $s->increment("rl_par", 60);');
$procs = [];
for ($i = 0; $i < 20; $i++) $procs[] = proc_open($cmd, [], $pipes);
foreach ($procs as $pr) proc_close($pr);
$check('store: 20 parallel processes x 50 increments = exactly 1000', $ps->increment('rl_par', 60) === 1001);
$rl_mapped = new AutodiscoverRateLimit($rl_store, [60 => 1], ['127.0.0.1']);
$check('rate: exempt matches the IPv4-mapped form too', $rl_mapped->hit('::ffff:127.0.0.1', $t0) === 0 && $rl_mapped->hit('::ffff:127.0.0.1', $t0) === 0);

require_once __DIR__ . '/../autodiscover/install/profile_signing.inc.php';
$sd = $tmpdir(0700);
$cnf = $sd . '/openssl.cnf';
file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=keyCertSign,cRLSign\n[leaf]\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nsubjectAltName=DNS:autodiscover.hoster.tld\n");
$mk = function (string $cn, $signer_cert, $signer_key, string $ext) use ($cnf) {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => $cn], $key, ['config' => $cnf]);
    $crt = openssl_csr_sign($csr, $signer_cert, $signer_key ?? $key, 1, ['config' => $cnf, 'x509_extensions' => $ext], random_int(1, PHP_INT_MAX));
    openssl_x509_export($crt, $pem);
    openssl_pkey_export($key, $kpem);
    return [$pem, $kpem, $crt, $key];
};
[$root_pem, , $root_crt, $root_key] = $mk('Test Root', null, null, 'ca');
[$int_pem, , $int_crt, $int_key] = $mk('Test Intermediate', $root_crt, $root_key, 'ca');
[$leaf_pem, $leaf_key] = $mk('autodiscover.hoster.tld', $int_crt, $int_key, 'leaf');
file_put_contents($sd . '/profile.crt', $leaf_pem);
file_put_contents($sd . '/profile.key', $leaf_key);
file_put_contents($sd . '/chain.crt', $int_pem);
file_put_contents($sd . '/root.crt', $root_pem);
$signer = AutodiscoverSigner::fromConfig(['profile_signing' => true, 'signing_dir' => $sd], $sd);
$check('sign: signer usable with cert, key and tmp dir', $signer !== null);
$check('sign: off without profile_signing', AutodiscoverSigner::fromConfig(['signing_dir' => $sd], $sd) === null);
$check('sign: off without a private tmp dir', AutodiscoverSigner::fromConfig(['profile_signing' => true, 'signing_dir' => $sd], null) === null);
$check('sign: off with a shared tmp dir like /tmp', AutodiscoverSigner::fromConfig(['profile_signing' => true, 'signing_dir' => $sd], $tmpdir(01777)) === null);
$rs = new AutodiscoverResponder($lookup, $cfg, $signer);
$res = $rs->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true);
$check('sign: DER instead of plain XML', $res->status === 200 && $res->content_type === 'application/x-apple-aspen-config' && !str_starts_with($res->body, '<?xml'));
file_put_contents($sd . '/signed.der', $res->body);
$verified = openssl_cms_verify($sd . '/signed.der', 0, $sd . '/signer.pem', [$sd . '/root.crt'], null, $sd . '/content.xml', null, null, OPENSSL_ENCODING_DER);
$check('sign: signature verifies up to the root (intermediate included)', $verified === true);
$unsigned = $r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x', true)->body;
$check('sign: signed content is the same profile', $verified && file_get_contents($sd . '/content.xml') === $unsigned);
require_once __DIR__ . '/../autodiscover/interface/web/autodiscover/lib/page.inc.php';
$check('preview: plist unwrapped from the signed profile, unsigned passed through, junk empty',
    autodiscover_unwrap_profile(file_get_contents($sd . '/signed.der')) === file_get_contents($sd . '/content.xml')
    && autodiscover_unwrap_profile("<?xml version=\"1.0\"?><plist/>") === "<?xml version=\"1.0\"?><plist/>" && autodiscover_unwrap_profile("\x30\x82junk") === '' && autodiscover_unwrap_profile('') === '');
$check('sign: signer is the leaf certificate', $verified && str_contains((string) file_get_contents($sd . '/signer.pem'), trim(explode("\n", trim($leaf_pem))[1])));
$check('sign: no temp files left', count(glob($sd . '/plist*')) + count(glob($sd . '/signed*')) === 1);
$cmds = autodiscover_profile_signing::commands('autodiscover.hoster.tld', '/etc/x/signing', 'ispautodiscover');
$check('sign: acme.sh RSA certificate, own files, permissions restored on renewal', str_contains($cmds['issue'], '--keylength 2048')
    && !str_contains($cmds['install'], '--ecc') && str_contains($cmds['install'], '--reloadcmd')
    && str_contains($cmds['install'], 'chgrp') && str_contains($cmds['install'], 'ispautodiscover') && str_contains($cmds['install'], 'chmod 640') && str_contains($cmds['install'], "--key-file '/etc/x/signing/profile.key'"));

echo "-- Array parameters\n";
$res = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => ['max@kunde.de']], '', 'x', true);
$check('array emailaddress: 404, no TypeError', $res->status === 404);
$res = $r->handle('GET', '/email.mobileconfig', ['email' => ['a' => 'b']], '', 'x', true);
$check('array email: 404', $res->status === 404);
$res = $r->handle('GET', '/autodiscover/autodiscover.json', ['Email' => 'max@kunde.de', 'Protocol' => ['AutodiscoverV1']], '', 'x', true);
$check('array Protocol: 400', $res->status === 400);

echo "-- Cache store\n";
$shared = $tmpdir(01777);
$check('store: refuses world-writable dir like /tmp', !(new AutodiscoverStore($shared))->enabled());
$check('store: refuses /tmp itself', !(new AutodiscoverStore('/tmp'))->enabled());
$check('store: refuses missing dir', !(new AutodiscoverStore('/nonexistent/adtest'))->enabled());
$private = $tmpdir(0700);
$store = new AutodiscoverStore($private);
$check('store: accepts own 0700 dir', $store->enabled());
$store->set('k', ['a' => 1], 60);
$check('store: roundtrip', $store->get('k') === ['a' => 1]);
$check('store: file is 0600', (fileperms($private . '/k') & 0777) === 0600);
chmod($private . '/k', 0644);
$check('store: ignores entry readable by others', $store->get('k') === null);
file_put_contents($private . '/p', serialize(new AutodiscoverMailAccount('a@b.de', 'b.de', 'a', 'evil', 'evil')));
chmod($private . '/p', 0600);
$check('store: ignores serialized php (json only)', $store->get('p') === null);
$store->set('old', 1, -1);
$check('store: expired entry ignored', $store->get('old') === null);

$inner = new FakeLookup();
$cache = new AutodiscoverCachedLookup($inner, $store, 60);
$cache->find('max@kunde.de');
$cache->find('eva@kunde.de');
$check('cache: addresses always go to the API (mailbox check)', count($inner->calls) === 2);
$cache->find('%EMAILADDRESS%@kunde.de');
$acc = $cache->find('%EMAILADDRESS%@kunde.de');
$check('cache: requests without address cached per domain', count($inner->calls) === 3 && $acc?->domain === 'kunde.de');
$before = count(glob($private . '/*'));
foreach (['%EMAILADDRESS%@fremd.de', 'b@fremd.de', 'c@x' . bin2hex(random_bytes(3)) . '.de'] as $e) {
    $cache->find($e);
}
$check('cache: unknown domains are not stored', count(glob($private . '/*')) === $before);
$acc = $cache->find('custom@kunde.de');
$check('cache: custom login of an address passes through', $acc?->login === 'c-login');

echo "-- Remote API function\n";
require __DIR__ . '/stubs/ispconfig.php';
$api = new remoting_autodiscover();
$res = $api->autodiscover_lookup('s', 'Custom@Kunde.de');
$check('api: custom login returned separately', $res['custom_login'] === 'c-login' && !isset($res['login']));
$res = $api->autodiscover_lookup('s', 'max@kunde.de');
$check('api: no custom_login when login = address', $res['custom_login'] === '');
$check('api: host from server config', $res['host'] === 'mx.hoster.tld');
$check('api: unknown domain inactive', $api->autodiscover_lookup('s', 'x@fremd.de') === ['active' => false]);
$check('api: mail domain without mailboxes inactive', $api->autodiscover_lookup('s', 'x@nurweiterleitung.de') === ['active' => false]);
$check('api: mailbox that does not exist gets nothing', $api->autodiscover_lookup('s', 'gibtsnicht@kunde.de') === ['active' => false]);
$res = $api->autodiscover_lookup('s', '%EMAILADDRESS%@kunde.de');
$check('api: request without address gets the domain settings', $res['active'] === true && $res['custom_login'] === '');
$check('api: alias domain gets nothing (only real mailboxes)', $api->autodiscover_lookup('s', 'max@alias.de') === ['active' => false]
    && $api->autodiscover_lookup('s', '%EMAILADDRESS%@alias.de') === ['active' => false]);
$_SESSION['client_login'] = 1;
try {
    $api->autodiscover_lookup('s', 'max@kunde.de');
    $check('api: client login rejected', false);
} catch (SoapFault $e) {
    $check('api: client login rejected', $e->faultcode === 'permission_denied');
}
$_SESSION['client_login'] = 0;

echo "-- Installer: mail host + config\n";
if (!class_exists('extension_installer_base')) {
    eval('class extension_installer_base {}');
}
require __DIR__ . '/../autodiscover/install/installer.php';
$mkcert = function (string $cn, array $sans): string {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $conf = tempnam(sys_get_temp_dir(), 'adtest_');
    file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\n"
        . ($sans ? 'subjectAltName=' . implode(',', array_map(fn($n) => 'DNS:' . $n, $sans)) . "\n" : "basicConstraints=CA:FALSE\n"));
    $csr = openssl_csr_new(['commonName' => $cn], $key, ['config' => $conf, 'req_extensions' => 'ext']);
    $crt = openssl_csr_sign($csr, null, $key, 1, ['config' => $conf, 'x509_extensions' => 'ext']);
    openssl_x509_export($crt, $pem);
    unlink($conf);
    return $pem;
};
$check('self-signed: panel cert of the autoinstaller', autodiscover_installer::is_self_signed($mkcert('panel.hoster.tld', ['panel.hoster.tld'])));
$ca_key = openssl_pkey_new(['private_key_bits' => 2048]);
$ca_crt = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test CA'], $ca_key), null, $ca_key, 1);
$leaf_key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'panel.hoster.tld'], $leaf_key), $ca_crt, $ca_key, 1), $leaf_pem);
$check('self-signed: CA-issued cert is not', !autodiscover_installer::is_self_signed($leaf_pem));
$check('self-signed: garbage is not', !autodiscover_installer::is_self_signed('nope'));
$check('cert: hostname in SAN -> no mapping', autodiscover_installer::mail_host_from_cert('server.hoster.tld', $mkcert('server.hoster.tld', ['server.hoster.tld'])) === null);
$check('cert: other name -> mapped (nix -> mail)', autodiscover_installer::mail_host_from_cert('server.hoster.tld', $mkcert('mail.hoster.tld', ['mail.hoster.tld'])) === 'mail.hoster.tld');
$check('cert: wildcard covers hostname', autodiscover_installer::mail_host_from_cert('server.hoster.tld', $mkcert('*.hoster.tld', ['*.hoster.tld'])) === null);
$check('cert: wildcard covers one label only', autodiscover_installer::mail_host_from_cert('a.server.hoster.tld', $mkcert('*.hoster.tld', ['*.hoster.tld', 'mail.hoster.tld'])) === 'mail.hoster.tld');
$check('cert: case-insensitive', autodiscover_installer::mail_host_from_cert('SERVER.hoster.tld', $mkcert('x', ['server.HOSTER.tld'])) === null);
$check('cert: CN used without SAN', autodiscover_installer::mail_host_from_cert('server.hoster.tld', $mkcert('mail.hoster.tld', [])) === 'mail.hoster.tld');
$check('cert: garbage -> null', autodiscover_installer::mail_host_from_cert('server.hoster.tld', 'not a cert') === null);

$sample = file_get_contents(__DIR__ . '/../autodiscover/conf/config.sample.php');
$load = function (string $php): array {
    $f = tempnam(sys_get_temp_dir(), 'adtest_');
    file_put_contents($f, $php);
    $c = include $f;
    unlink($f);
    return $c;
};
$c = $load(autodiscover_installer::render_config($sample, 'server.hoster.tld', "p'w\\d", 'mail.hoster.tld'));
$check('config: valid php with values', $c['public_host'] === 'server.hoster.tld' && $c['api_password'] === "p'w\\d"
    && $c['api_url'] === 'https://server.hoster.tld:8080/remote/json.php' && $c['api_resolve'] === 'server.hoster.tld:8080:127.0.0.1');
$check('config: mail host mapping', $c['mail_hosts'] === ['server.hoster.tld' => 'mail.hoster.tld']);
$c = $load(autodiscover_installer::render_config($sample, 'mx.example.com', 'x'));
$check('config: no mapping when cert fits', $c['mail_hosts'] === [] && $c['expose_custom_login'] === false);

echo "-- Installer: PHP version of the responder pool\n";
$check('php: 8.1 ok, 8.4 ok', autodiscover_installer::php_version_ok('8.1') && autodiscover_installer::php_version_ok('8.4'));
$check('php: 7.4 and 8.0 refused', !autodiscover_installer::php_version_ok('7.4') && !autodiscover_installer::php_version_ok('8.0'));
$check('php: version from the FPM socket dir', autodiscover_installer::pool_php_version(['php_fpm_socket_dir' => '/var/lib/php8.4-fpm'], true) === '8.4');
$check('php: 7.4 socket dir detected', autodiscover_installer::pool_php_version(['php_fpm_socket_dir' => '/run/php7.4-fpm'], true) === '7.4');
// apachectl -S of AlmaLinux 10 (conf.d/ssl.conf takes the hostname) and Debian 13
$alma_s = "VirtualHost configuration:\n*:8081                 h.test (/etc/httpd/conf/sites-enabled/000-apps.vhost:9)\n"
    . "*:80                   h.test (/etc/httpd/conf/sites-enabled/000-ispconfig-autodiscover.vhost:5)\n*:443                  is a NameVirtualHost\n"
    . "         default server h.test (/etc/httpd/conf.d/ssl.conf:40)\n         port 443 namevhost h.test (/etc/httpd/conf.d/ssl.conf:40)\n"
    . "         port 443 namevhost h.test (/etc/httpd/conf/sites-enabled/000-ispconfig-autodiscover.vhost:36)\n";
$ours = '/etc/httpd/conf/sites-enabled/000-ispconfig-autodiscover.vhost';
$check('vhost: AlmaLinux ssl.conf default vhost wins for the hostname', autodiscover_installer::vhost_conflict('apache', $alma_s, 'h.test', $ours) === '/etc/httpd/conf.d/ssl.conf');
$check('vhost: own public_host not affected', autodiscover_installer::vhost_conflict('apache', $alma_s, 'autodiscover.h.test', $ours) === '');
$deb_s = "*:80                   is a NameVirtualHost\n         default server h.test (/etc/apache2/sites-enabled/000-default.conf:1)\n"
    . "         port 80 namevhost h.test (/etc/apache2/sites-enabled/000-default.conf:1)\n         port 80 namevhost h.test (/etc/apache2/sites-enabled/000-ispconfig-autodiscover.vhost:5)\n"
    . "                 wild alias autoconfig.*\n*:443                  h.test (/etc/apache2/sites-enabled/000-ispconfig-autodiscover.vhost:36)\n";
$check('vhost: Debian, ours first on 443 (port 80 default does not count)', autodiscover_installer::vhost_conflict('apache', $deb_s, 'h.test', '/etc/apache2/sites-enabled/000-ispconfig-autodiscover.vhost') === '');
$site_s = "*:443                  is a NameVirtualHost\n         port 443 namevhost site.test (/etc/apache2/sites-enabled/100-site.vhost:1)\n                 alias h.test\n"
    . "         port 443 namevhost h.test (/etc/apache2/sites-enabled/000-ispconfig-autodiscover.vhost:36)\n";
$check('vhost: website with the host as alias wins', autodiscover_installer::vhost_conflict('apache', $site_s, 'h.test', '/x') === '/etc/apache2/sites-enabled/100-site.vhost');
$check('vhost: nginx conflicting server name', autodiscover_installer::vhost_conflict('nginx', 'nginx: [warn] conflicting server name "h.test" on 0.0.0.0:443, ignored', 'h.test', '/x') !== ''
    && autodiscover_installer::vhost_conflict('nginx', 'nginx: the configuration file /etc/nginx/nginx.conf syntax is ok', 'h.test', '/x') === '');
$check('fpm: Debian from ISPConfig config', autodiscover_installer::fpm_setup(['php_fpm_socket_dir' => '/var/lib/php8.4-fpm', 'php_fpm_pool_dir' => '/etc/php/8.4/fpm/pool.d', 'php_fpm_init_script' => 'php8.4-fpm'])
    === ['socket_dir' => '/var/lib/php8.4-fpm', 'pool_dir' => '/etc/php/8.4/fpm/pool.d', 'service' => 'php8.4-fpm', 'binary' => 'php-fpm8.4']);
$check('fpm: AlmaLinux (socket dir without version, one PHP)', autodiscover_installer::fpm_setup(['php_fpm_socket_dir' => '/var/lib/php5-fpm', 'php_fpm_pool_dir' => '/etc/php-fpm.d', 'php_fpm_init_script' => 'php-fpm'])
    === ['socket_dir' => '/var/lib/php5-fpm', 'pool_dir' => '/etc/php-fpm.d', 'service' => 'php-fpm', 'binary' => 'php-fpm']);
$check('fpm: old config without pool dir and service', autodiscover_installer::fpm_setup(['php_fpm_socket_dir' => '/var/lib/php8.2-fpm'])['pool_dir'] === '/etc/php/8.2/fpm/pool.d');
$check('fpm: odd service name refused, nothing known -> null', autodiscover_installer::fpm_setup(['php_fpm_socket_dir' => '/x', 'php_fpm_pool_dir' => '/y', 'php_fpm_init_script' => 'php-fpm; reboot']) === null
    && autodiscover_installer::fpm_setup(['php_fpm_socket_dir' => '/var/lib/php5-fpm']) === null);
$check('php: fcgid binary asked with -v', autodiscover_installer::pool_php_version(['fastcgi_bin' => PHP_BINARY], false) === PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);

echo "-- autoconfig TLS certificate\n";
require_once __DIR__ . '/../autodiscover/install/autoconfig_tls.inc.php';
$at = 'autodiscover_autoconfig_tls';
$d0 = 1800000000;
$check('autoconfig: the pending marker is one name in certs, cli and the vhost writer', $at::PENDING === 'autoconfig.pending'
    && str_contains(file_get_contents(__DIR__ . '/../autodiscover/install/cli.php'), 'autodiscover_autoconfig_tls::PENDING')
    && str_contains(file_get_contents(__DIR__ . '/../autodiscover/install/installer.php'), "/ssl/autoconfig.pending')")
    && str_contains(file_get_contents(__DIR__ . '/../autodiscover/install/check.inc.php'), 'ssl/autoconfig.pending'));
$src_at = file_get_contents(__DIR__ . '/../autodiscover/install/autoconfig_tls.inc.php');
$check('autoconfig: the old acme.sh entry is removed only after --install-cert succeeded', strpos($src_at, "' --remove --ecc -d '") > strpos($src_at, 'self::installCommand($main'));
$check('autoconfig: reissue throttle (5 per 7 days), old entries fall out of the window, file format', $at::reissueAllowed([], $d0) && $at::reissueAllowed([$d0 - 86400, $d0 - 2 * 86400, $d0 - 3 * 86400, $d0 - 4 * 86400], $d0)
    && !$at::reissueAllowed([$d0 - 86400, $d0 - 2 * 86400, $d0 - 3 * 86400, $d0 - 4 * 86400, $d0 - 5 * 86400], $d0)
    && $at::reissueAllowed([$d0 - 8 * 86400, $d0 - 2 * 86400, $d0 - 3 * 86400, $d0 - 4 * 86400, $d0 - 5 * 86400], $d0)
    && $at::recentIssues($at::issueTimes("1799000000\n$d0\nx\n"), $d0) === [$d0] && $at::issueTimes('') === []);
$names = autodiscover_autoconfig_tls::wantedNames(['Kunde.de', 'ohnepostfach.de', 'alias.de', 'b.de'],
    ['kunde.de' => 3, 'b.de' => 1]);
$check('tls: only domains with mailboxes of their own, sorted', $names === ['autoconfig.b.de', 'autoconfig.kunde.de']);
$check('tls: public_host is never a shared name (own vhost and certificate)',
    autodiscover_autoconfig_tls::wantedNames(['hoster.tld', 'kunde.de'], ['hoster.tld' => 2, 'kunde.de' => 1], ['autoconfig', 'autodiscover'], 'Autodiscover.hoster.tld')
    === ['autoconfig.hoster.tld', 'autoconfig.kunde.de', 'autodiscover.kunde.de']);
$cap = autodiscover_autoconfig_tls::capNames(['autoconfig.a.de', 'autoconfig.b.de', 'autoconfig.c.de', 'autodiscover.a.de', 'autodiscover.b.de', 'autodiscover.c.de'], 4);
$check('tls: name cap keeps the names of a domain together, drops whole domains', $cap === ['names' => ['autoconfig.a.de', 'autoconfig.b.de', 'autodiscover.a.de', 'autodiscover.b.de'], 'dropped' => 1]);
$fakedb = new class { public function queryAllRecords($sql) {
    return str_contains($sql, 'mail_domain') ? [['domain' => 'kunde.de'], ['domain' => 'hoster.tld'], ['domain' => 'weg.de']] : [['domain' => 'kunde.de', 'cnt' => 2], ['domain' => 'hoster.tld', 'cnt' => 1]]; } };
$ips = ['autodiscover.hoster.tld' => ['203.0.113.10'], 'autoconfig.kunde.de' => ['203.0.113.10'], 'autodiscover.kunde.de' => ['203.0.113.10'], 'autoconfig.hoster.tld' => ['198.51.100.1']];
$cov = autodiscover_autoconfig_tls::coverage($fakedb, 'autodiscover.hoster.tld', ['autoconfig', 'autodiscover'], fn($h) => $ips[$h] ?? []);
$check('tls: coverage = names pointing here, public_host and foreign-pointing names left out', $cov['names'] === ['autoconfig.kunde.de', 'autodiscover.kunde.de'] && $cov['dropped'] === 0);
$st = autodiscover_autoconfig_tls::coverageState(['autoconfig.a.de', 'autodiscover.a.de'], ['autoconfig.a.de'], 0);
$check('tls: coverage state warns and names what the certificate lacks', $st['level'] === 'warn' && str_contains($st['message'], 'not in the certificate yet: autodiscover.a.de'));
$check('tls: coverage state ok when covered, warn on dropped domains', autodiscover_autoconfig_tls::coverageState(['autoconfig.a.de'], ['autoconfig.a.de'], 0)['level'] === 'ok'
    && autodiscover_autoconfig_tls::coverageState(['autoconfig.a.de'], ['autoconfig.a.de'], 3)['level'] === 'warn');
$check('tls: name cap leaves a small list alone', autodiscover_autoconfig_tls::capNames(['autoconfig.a.de'], 100) === ['names' => ['autoconfig.a.de'], 'dropped' => 0]);
$dns = ['autoconfig.alias.de' => ['203.0.113.10'], 'autoconfig.b.de' => ['198.51.100.7'], 'autoconfig.kunde.de' => ['203.0.113.10', '2001:db8::10']];
$here = autodiscover_autoconfig_tls::pointingHere($names, fn($n) => $dns[$n] ?? [], ['2001:db8::10', '203.0.113.10']);
$check('tls: only names pointing to this server', $here === ['autoconfig.kunde.de']);
$check('tls: unresolvable name left out', autodiscover_autoconfig_tls::pointingHere(['autoconfig.x.de'], fn($n) => [], ['203.0.113.10']) === []);
$check('tls: cert names from SAN, sorted', autodiscover_autoconfig_tls::certNames($mkcert('a', ['autoconfig.b.de', 'autoconfig.A.de'])) === ['autoconfig.a.de', 'autoconfig.b.de']);
$cmd = autodiscover_autoconfig_tls::issueCommand(['autoconfig.kunde.de', "autoconfig.x'y.de"]);
$check('tls: acme.sh arguments quoted', str_contains($cmd, "-d 'autoconfig.kunde.de'") && str_contains($cmd, "'autoconfig.x'\\''y.de'"));
$check('tls: P-384 key, the type acme.sh 3.1.8+ and ISPConfig 3.3.3p3 use', str_contains($cmd, '--keylength ec-384') && !str_contains($cmd, 'ec-256'));
$blk = autodiscover_autoconfig_tls::vhostBlock('nginx', ['autoconfig.a.de', 'autoconfig.b.de'], '/c.crt', '/c.key', ['{ROOT}' => '/r', '{FPM_SOCKET}' => '/s.sock']);
$check('tls: nginx block with exact names, no regex', str_contains($blk, 'server_name autoconfig.a.de autoconfig.b.de;') && !str_contains($blk, 'server_name ~'));
$check('tls: nginx block serves only the autoconfig path', str_contains($blk, 'config-v1\\.1\\.xml') && !str_contains($blk, 'mobileconfig') && str_contains($blk, 'fastcgi_pass unix:/s.sock;'));
$blk = autodiscover_autoconfig_tls::vhostBlock('apache', ['autoconfig.a.de', 'autoconfig.b.de'], '/c.crt', '/c.key', ['{ROOT}' => '/r'] + autodiscover_installer::apache_php_handler('fpm', '/s.sock'));
$check('tls: apache block ServerName + ServerAlias', str_contains($blk, 'ServerName autoconfig.a.de') && str_contains($blk, 'ServerAlias autoconfig.b.de'));
$blk = autodiscover_autoconfig_tls::vhostBlock('nginx', ['autoconfig.a.de', 'x; include /etc/passwd', 'autoconfig.b.de;evil', '*.de'], '/c.crt', '/c.key', ['{ROOT}' => '/r', '{FPM_SOCKET}' => '/s.sock']);
$check('tls: only valid host names reach the vhost', str_contains($blk, 'server_name autoconfig.a.de;') && !str_contains($blk, 'passwd') && !str_contains($blk, 'evil'));
$check('tls: no block without names', autodiscover_autoconfig_tls::vhostBlock('nginx', [], '/c', '/k', []) === '');
// autodiscover_tls: Outlook on the customer's own name, same certificate
$check('tls: prefixes from config', autodiscover_autoconfig_tls::prefixes(['autoconfig_tls' => true]) === ['autoconfig']
    && autodiscover_autoconfig_tls::prefixes(['autoconfig_tls' => true, 'autodiscover_tls' => true]) === ['autoconfig', 'autodiscover']
    && autodiscover_autoconfig_tls::prefixes(['autodiscover_tls' => true]) === ['autodiscover'] && autodiscover_autoconfig_tls::prefixes([]) === []);
$check('tls: wanted names for both prefixes, only domains with mailboxes', autodiscover_autoconfig_tls::wantedNames(['Kunde.de', 'leer.de'], ['kunde.de' => 1], ['autoconfig', 'autodiscover'])
    === ['autoconfig.kunde.de', 'autodiscover.kunde.de']);
$blk = autodiscover_autoconfig_tls::vhostBlock('nginx', ['autoconfig.a.de', 'autodiscover.a.de', 'autodiscover.b.de'], '/c.crt', '/c.key', ['{ROOT}' => '/r', '{FPM_SOCKET}' => '/s.sock']);
$check('tls: one nginx block per prefix, autodiscover names answer only the Outlook paths', substr_count($blk, 'server {') === 2
    && str_contains($blk, 'server_name autoconfig.a.de;') && str_contains($blk, 'server_name autodiscover.a.de autodiscover.b.de;')
    && preg_match('/server_name autodiscover\.a\.de autodiscover\.b\.de;.*?autodiscover\\\.\(xml\|json\(\/\.\*\)\?\)\$/s', $blk)
    && !preg_match('/server_name autodiscover\.a\.de.*?config-v1\\\.1\\\.xml.*?\n}\n/s', substr($blk, strpos($blk, 'server_name autodiscover'))));
$blk = autodiscover_autoconfig_tls::vhostBlock('apache', ['autodiscover.a.de'], '/c.crt', '/c.key', ['{ROOT}' => '/r'] + autodiscover_installer::apache_php_handler('fpm', '/s.sock'));
$check('tls: apache autodiscover block with Outlook paths only', str_contains($blk, 'ServerName autodiscover.a.de') && str_contains($blk, 'autodiscover\\.(xml|json(/.*)?)') && !str_contains($blk, 'config-v1'));
$check('tls: autodiscover names are ignored without the prefix in the certificate list', autodiscover_autoconfig_tls::vhostBlock('nginx', ['autodiscover.x; evil'], '/c', '/k', []) === '');

echo "-- Own PHP-FPM pool\n";
$pool = autodiscover_installer::pool_config('ispconfig-autodiscover', 'ispautodiscover', '/var/lib/php8.4-fpm/ispconfig-autodiscover.sock', 'www-data',
    ['/var/www/ispconfig-autodiscover', '/etc/ispconfig-autodiscover', '/var/lib/ispconfig-autodiscover']);
$check('pool: own user and group', str_contains($pool, "user = ispautodiscover\n") && str_contains($pool, "group = ispautodiscover\n"));
$check('pool: only the web server may use the socket', str_contains($pool, "listen.owner = ispautodiscover\nlisten.group = www-data\nlisten.mode = 0660"));
$check('pool: open_basedir limited to the responder paths', str_contains($pool, 'php_admin_value[open_basedir] = /var/www/ispconfig-autodiscover:/etc/ispconfig-autodiscover:/var/lib/ispconfig-autodiscover'));
$check('pool: no error display, no uploads, no url fopen', str_contains($pool, 'display_errors] = off') && str_contains($pool, 'file_uploads] = off') && str_contains($pool, 'allow_url_fopen] = off'));
// Syntax check with users that exist here (the real users exist on the server, where the installer runs php-fpm -t)
$me = posix_getpwuid(posix_geteuid())['name'];
$grp = posix_getgrgid(posix_getegid())['name'];
$tmp_pool = $tmpdir(0700) . '/pool.conf';
file_put_contents($tmp_pool, "[global]\nerror_log = /dev/null\n" . str_replace(["user = ispautodiscover\n", "group = ispautodiscover\n", "listen.owner = ispautodiscover\n", "= www-data\n"],
    ["user = $me\n", "group = $grp\n", "listen.owner = $me\n", "= $grp\n"],
    autodiscover_installer::pool_config('ispconfig-autodiscover', 'ispautodiscover', $tmp_pool . '.sock', 'www-data', ['/a'])));
// Debian names it php-fpm8.x; as root (CI container) php-fpm needs -R
$fpm_bin = getenv('PHP_FPM') ?: (glob('/usr/sbin/php-fpm*')[0] ?? 'php-fpm');
exec(escapeshellarg($fpm_bin) . ' -t -y ' . escapeshellarg($tmp_pool) . (posix_geteuid() === 0 ? ' -R' : '') . ' 2>&1', $o, $rc);
$check('pool: syntax accepted by php-fpm -t', $rc === 0);

echo "-- Removal (cli.php purge)\n";
require_once __DIR__ . '/../autodiscover/install/remove.inc.php';
$types = fn(array $steps) => array_map(fn($st) => $st[0] . ':' . $st[1] . ($st[2] ? ':' . $st[2] : ''), $steps);
$cd = '/etc/ispconfig-autodiscover';
$ours = "Le_Domain='x.de'\nLe_RealKeyPath='/etc/ispconfig-autodiscover/signing/profile.key'\n";
$panel = "Le_Domain='server.hoster.tld'\nLe_RealKeyPath='/usr/local/ispconfig/interface/ssl/ispserver.key'\n";
$dirs = ['/etc/ispconfig-autodiscover', '/etc/ispconfig-autodiscover/signing'];
$check('acme: entry with key in our dir is ours', autodiscover_acme::owner($ours, $dirs) === 'ours');
$check('acme: panel certificate (RSA, older acme.sh) is foreign', autodiscover_acme::owner($panel, $dirs) === 'foreign');
$check('acme: not installed anywhere is foreign', autodiscover_acme::owner("Le_Domain='x.de'\nLe_RealKeyPath=''\n", $dirs) === 'foreign');
$check('acme: prefix trick and .. are foreign', autodiscover_acme::owner("Le_RealKeyPath='/etc/ispconfig-autodiscover-evil/k'\n", $dirs) === 'foreign'
    && autodiscover_acme::owner("Le_RealKeyPath='/etc/ispconfig-autodiscover/../ssl/k'\n", $dirs) === 'foreign');
$check('acme: missing conf is none', autodiscover_acme::owner(false, $dirs) === 'none');
$plan = autodiscover_remove::plan(['public_host' => 'server.hoster.tld'], 'server.hoster.tld', $cd, fn($p) => true);
$check('purge: panel TLS certificate (ecc) never in the plan when public_host = hostname', !in_array('acme:server.hoster.tld:ecc', $types($plan), true));
$plan_ext = autodiscover_remove::plan(['signing_dir' => '/etc/ssl'], 'server.hoster.tld', $cd, fn($p) => true);
$check('purge: a signing_dir outside the config dir is never planned for deletion', !in_array('dir:/etc/ssl', $types($plan_ext), true));
$check('signing_dir: only below the config dir', autodiscover_installer::signing_dir(['signing_dir' => '/etc/ispconfig-autodiscover/signing/']) === '/etc/ispconfig-autodiscover/signing'
    && autodiscover_installer::signing_dir([]) === '/etc/ispconfig-autodiscover/signing'
    && autodiscover_installer::signing_dir(['signing_dir' => '/etc/ispconfig-autodiscover']) === null
    && autodiscover_installer::signing_dir(['signing_dir' => '/etc/ssl']) === null
    && autodiscover_installer::signing_dir(['signing_dir' => '/etc/ispconfig-autodiscover/../ssl']) === null
    && autodiscover_installer::signing_dir(['signing_dir' => '/etc/ispconfig-autodiscover-x/s']) === null);
$check('master db local: same rule everywhere (port counts)', autodiscover_installer::is_master_db_local(['dbmaster_host' => '']) === true
    && autodiscover_installer::is_master_db_local(['dbmaster_host' => 'h', 'db_host' => 'h', 'dbmaster_database' => 'd', 'db_database' => 'd', 'dbmaster_port' => 3306, 'db_port' => 3306]) === true
    && autodiscover_installer::is_master_db_local(['dbmaster_host' => 'h', 'db_host' => 'h', 'dbmaster_database' => 'd', 'db_database' => 'd', 'dbmaster_port' => 3307, 'db_port' => 3306]) === false);
$plan = autodiscover_remove::plan(['public_host' => 'autodiscover.hoster.tld', 'profile_signing' => true], 'server.hoster.tld', $cd,
    fn($p) => in_array($p, ["$cd/ssl/autodiscover.hoster.tld.crt", "$cd/signing/profile.crt", "$cd/ssl/autoconfig.main"], true));
$check('purge: own certificates (TLS ecc, signing rsa, autoconfig) removed from acme.sh',
    array_slice($types($plan), 0, 3) === ['acme:autodiscover.hoster.tld:ecc', 'acme:autodiscover.hoster.tld:rsa', 'acme:autoconfig.main:ecc']);
$check('purge: deny list entry, remote user, modules, uninstall, config dir', array_slice($types($plan), 3) === ['denylist:autodiscover.hoster.tld', 'remote_user:autodiscover', 'modules:autodiscover', 'uninstall:autodiscover', 'table:autodiscover_provision', 'dir:' . $cd]);
$check('purge: describe names the deny list entries', str_contains(autodiscover_remove::describe(['denylist', 'a.de,autoconfig.*', ''], $cd), 'a.de, autoconfig.* off the list'));
$check('purge: certificates first (they read the config dir), config dir last', $plan[0][0] === 'acme' && end($plan)[0] === 'dir');
$plan = autodiscover_remove::plan([], 'server.hoster.tld', $cd, fn($p) => false);
$check('purge: works without config', $types($plan) === ['remote_user:autodiscover', 'modules:autodiscover', 'uninstall:autodiscover', 'table:autodiscover_provision', 'dir:' . $cd]);
$check('purge: acme.sh remove quoted, ecc flag only for ecc', autodiscover_remove::acmeRemoveCommand('a.de', 'ecc') === "'/root/.acme.sh/acme.sh' --remove -d 'a.de' --ecc 2>&1"
    && !str_contains(autodiscover_remove::acmeRemoveCommand('a.de', 'rsa'), '--ecc'));
$outside = $tmpdir(0700);
autodiscover_remove::run(null, [['dir', $outside, ''], ['dir', '/etc/ispconfig-autodiscover/../passwd', '']], $cd, false);
$check('purge: never deletes directories outside /etc/ispconfig-autodiscover', is_dir($outside));

echo "-- DNS check: points to this server?\n";
require_once __DIR__ . '/../autodiscover/install/provision.inc.php';
require_once __DIR__ . '/../autodiscover/install/journal.inc.php';
require_once __DIR__ . '/../autodiscover/install/check.inc.php';
echo "-- Compatibility check\n";
$check('check: version keys incl. patch level', autodiscover_check::versionKey('3.3.2p1') === '3.3.2.1' && autodiscover_check::versionKey('3.3') === '3.3.0.0' && autodiscover_check::versionKey('x') === null);
$check('check: tested version ok, older 3.3 ok, newer warn, 3.2 fail', autodiscover_check::versionState('3.3.3p3') === 'ok' && autodiscover_check::versionState('3.3.2p1') === 'ok' && autodiscover_check::versionState('3.3.1') === 'ok'
    && autodiscover_check::versionState('3.3.3p4') === 'warn' && autodiscover_check::versionState('3.4') === 'warn'
    && autodiscover_check::versionState('3.2.12') === 'fail' && autodiscover_check::versionState('') === 'fail');
$full = autodiscover_check::schema();
$cfgtxt = "<?php\n\$conf['interface_modules_enabled'] = 'dashboard,mail,sites';\n\$conf['x'] = 1;\n";
$on = autodiscover_check::withModuleForNewClients($cfgtxt, true);
$check('check: client-access on/off edits only the modules line of config.inc.php, idempotent', $on === "<?php\n\$conf['interface_modules_enabled'] = 'dashboard,mail,sites,autodiscover';\n\$conf['x'] = 1;\n"
    && autodiscover_check::withModuleForNewClients($on, true) === null && autodiscover_check::withModuleForNewClients($on, false) === $cfgtxt
    && autodiscover_check::withModuleForNewClients($cfgtxt, false) === null && autodiscover_check::withModuleForNewClients('nothing', true) === null
    && autodiscover_check::withModuleForNewClients("\$conf['interface_modules_enabled'] = \"a,b\";", true) === "\$conf['interface_modules_enabled'] = \"a,b,autodiscover\";");
$cfg_file = $tmpdir(0700) . '/config.inc.php';
file_put_contents($cfg_file, $cfgtxt);
$r1 = autodiscover_check::setModuleForNewClients(true, $cfg_file);
$r2 = autodiscover_check::setModuleForNewClients(true, $cfg_file);
$check('check: setModuleForNewClients edits the file once, keeps a backup, passes php -l, second run is a no-op', $r1['changed'] && $r1['ok'] && str_contains(file_get_contents($cfg_file), ",autodiscover'")
    && count(glob($cfg_file . '.bak-autodiscover-*')) === 1 && file_get_contents(glob($cfg_file . '.bak-autodiscover-*')[0]) === $cfgtxt
    && (fileperms(glob($cfg_file . '.bak-autodiscover-*')[0]) & 0777) === 0600
    && !$r2['changed'] && $r2['ok'] && autodiscover_check::setModuleForNewClients(true, $cfg_file . '.missing')['ok'] === false);
$check('check: module for new clients read from interface config', autodiscover_check::newClientsGetModule("<?php\n\$conf['interface_modules_enabled'] = 'dashboard,mail,autodiscover';\n") === true
    && autodiscover_check::newClientsGetModule("\$conf['interface_modules_enabled'] = 'dashboard,mail,sites';") === false
    && autodiscover_check::newClientsGetModule("\$conf['interface_modules_enabled'] = 'autodiscoverx';") === false
    && autodiscover_check::newClientsGetModule('nothing') === null);
$now = 1800000000;
$k = openssl_pkey_new(['private_key_bits' => 2048]);
$crt = openssl_csr_sign(openssl_csr_new(['commonName' => 'x.test'], $k), null, $k, 30);
openssl_x509_export($crt, $pem30);
$exp = autodiscover_check::certExpiry($pem30);
$check('cert: 30 days left ok, 10 days warn, expired warn, garbage null', $exp['level'] === 'ok' && $exp['days'] >= 29
    && autodiscover_check::certExpiry($pem30, time() + 20 * 86400)['level'] === 'warn'
    && autodiscover_check::certExpiry($pem30, time() + 40 * 86400)['days'] < 0 && autodiscover_check::certExpiry($pem30, time() + 40 * 86400)['level'] === 'warn'
    && autodiscover_check::certExpiry('nope') === null);
$check('check: complete schema -> nothing missing', autodiscover_check::missingColumns($full) === []);
$less = $full; $less['mail_user'] = ['email']; unset($less['server_ip']);
$check('check: dropped column and table reported', autodiscover_check::missingColumns($less) === ['mail_user.login', 'server_ip.server_id', 'server_ip.ip_address']);
$res = [['id' => 'a', 'level' => 'ok', 'msg' => 'fine'], ['id' => 'b', 'level' => 'warn', 'msg' => 'hmm']];
$check('check: worst level and quiet output', autodiscover_check::worst($res) === 'warn' && autodiscover_check::worst([]) === 'ok'
    && autodiscover_check::worst(array_merge($res, [['id' => 'c', 'level' => 'fail', 'msg' => 'x']])) === 'fail'
    && autodiscover_check::format($res, true) === "  WARN  hmm\n" && str_contains(autodiscover_check::format($res), '  OK    fine'));
require_once __DIR__ . '/../autodiscover/install/lecleanup.inc.php';
$lc = 'autodiscover_le_cleanup';
$check('le cleanup: autodiscover.* protected with autodiscover_tls', $lc::wanted(['public_host' => 'mail.hoster.tld', 'autodiscover_tls' => true], 'mail.hoster.tld') === ['autodiscover.*']);
$check('le cleanup: wanted names (own public_host, signing, autoconfig)', $lc::wanted(['public_host' => 'autodiscover.h.tld', 'autoconfig_tls' => true], 'server.h.tld') === ['autodiscover.h.tld', 'autoconfig.*']
    && $lc::wanted(['public_host' => 'server.h.tld'], 'server.h.tld') === []
    && $lc::wanted(['public_host' => 'Server.h.tld', 'profile_signing' => true], 'server.h.tld') === ['server.h.tld']
    && $lc::wanted([], 'server.h.tld') === []);
$check('le cleanup: list matching like ISPConfig ([server_name], globs, case)', $lc::covered('[server_name], mail.*', 'server.h.tld', 'server.h.tld')
    && $lc::covered('[server_name]', 'SERVER.h.tld', 'server.h.tld') && $lc::covered('*.h.tld', 'autodiscover.h.tld')
    && !$lc::covered('*.h.tld', 'autoconfig.*') && $lc::covered('autoconfig.*', 'autoconfig.*')
    && !$lc::covered('[server_name]', 'autodiscover.h.tld', 'server.h.tld') && !$lc::covered('', 'a.b') && !$lc::covered('[server_name]', '', ''));
$check('le cleanup: merged appends only what is missing, keeps the rest', $lc::merged('[server_name]', ['autodiscover.h.tld', 'autoconfig.*'], 'server.h.tld') === '[server_name], autodiscover.h.tld, autoconfig.*'
    && $lc::merged('[server_name], autodiscover.h.tld, autoconfig.*', ['autodiscover.h.tld', 'autoconfig.*'], 'server.h.tld') === null
    && $lc::merged('', ['a.de'], '') === 'a.de' && $lc::missing(' x.de ,,y.de', ['x.de', 'z.de']) === ['z.de'] && $lc::parse(',a, a ,b') === ['a', 'b']);
$check('le cleanup: without removes only ours', $lc::without('[server_name], autodiscover.h.tld, autoconfig.*', ['autodiscover.h.tld', 'autoconfig.*']) === '[server_name]'
    && $lc::without('[server_name]', ['autodiscover.h.tld']) === null && $lc::without('a.de', ['A.DE']) === '');
$check('le cleanup: CRL url from the extension text, serial lookup in openssl output', $lc::crlUrlFromExtension("Full Name:\n  URI:http://ye1.c.lencr.org/4.crl\n") === 'http://ye1.c.lencr.org/4.crl'
    && $lc::crlUrlFromExtension('nothing') === ''
    && $lc::serialInCrlText("Revoked Certificates:\n    Serial Number: 058DD12F50C7B381781EC0131D3E01FE8603\n        Revocation Date: Sep 27 00:36:59 2026 GMT\n", '058dd12f50c7b381781ec0131d3e01fe8603')
    && $lc::serialInCrlText("    Serial Number: 058DD12F50C7B381781EC0131D3E01FE8603\n", '58DD12F50C7B381781EC0131D3E01FE8603')
    && !$lc::serialInCrlText("    Serial Number: 058DD12F50C7B381781EC0131D3E01FE8603\n", '8DD12F50C7B381781EC0131D3E01FE86') && !$lc::serialInCrlText('x', ''));
$fetched = 0;
$rev = $lc::revocation($pem30, function ($u) use (&$fetched) { $fetched++; return 'garbage'; });
$check('le cleanup: certificate without CRL is unknown (nothing fetched), garbage is never revoked', $rev['state'] === 'unknown' && $fetched === 0 && $lc::revocation('nope')['state'] === 'unknown');
$check('le cleanup: public_host with a comma or glob never reaches the INI list', $lc::wanted(['public_host' => 'a.de, *'], 'h') === [] && $lc::wanted(['public_host' => 'auto*.de'], 'h') === []);
// A small CA with the openssl CLI: leaf with CRL distribution point, revoked in a signed CRL
$cad = $tmpdir(0700);
$ca_key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$ca_crt = openssl_csr_sign(openssl_csr_new(['commonName' => 'test CA'], $ca_key), null, $ca_key, 2, [], 1);
openssl_x509_export($ca_crt, $ca_pem);
openssl_pkey_export($ca_key, $ca_key_pem);
file_put_contents("$cad/ca.crt", $ca_pem);
file_put_contents("$cad/ca.key", $ca_key_pem);
file_put_contents("$cad/ext.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[crl]\ncrlDistributionPoints=URI:http://crl.test/1.crl\n");
$leaf = fn($cn, $serial) => openssl_csr_sign(openssl_csr_new(['commonName' => $cn], $k, ['config' => "$cad/ext.cnf"]), $ca_crt, $ca_key, 1, ['config' => "$cad/ext.cnf", 'x509_extensions' => 'crl'], $serial);
openssl_x509_export($leaf('revoked.test', 0x1A2B), $pem_bad);
openssl_x509_export($leaf('fine.test', 0x1A2C), $pem_good);
file_put_contents("$cad/bad.crt", $pem_bad);
file_put_contents("$cad/index.txt", '');
file_put_contents("$cad/crlnumber", "01\n");
file_put_contents("$cad/ca.cnf", "[ca]\ndefault_ca=x\n[x]\ndatabase=$cad/index.txt\ncrlnumber=$cad/crlnumber\ndefault_md=sha256\ndefault_crl_days=1\nprivate_key=$cad/ca.key\ncertificate=$cad/ca.crt\n");
exec('openssl ca -config ' . escapeshellarg("$cad/ca.cnf") . ' -revoke ' . escapeshellarg("$cad/bad.crt") . ' 2>&1 && openssl ca -config ' . escapeshellarg("$cad/ca.cnf") . ' -gencrl -out ' . escapeshellarg("$cad/crl.pem") . ' 2>&1', $crl_out, $crl_ret);
$crl_pem = $crl_ret === 0 ? file_get_contents("$cad/crl.pem") : '';
$check('le cleanup: test CA could issue a CRL (openssl ca)', $crl_ret === 0 && str_contains($crl_pem, 'BEGIN X509 CRL'));
$serve = fn($body) => function ($u) use ($body) { return $u === 'http://crl.test/1.crl' ? $body : false; };
$check('le cleanup: CRL url read from the certificate', $lc::crlUrl($pem_good) === 'http://crl.test/1.crl');
$check('le cleanup: revoked serial found in a CRL whose signature verifies (chain in the file or passed separately)',
    $lc::revocation($pem_bad . "\n" . $ca_pem, $serve($crl_pem))['state'] === 'revoked'
    && $lc::revocation($pem_bad, $serve($crl_pem), $ca_pem)['state'] === 'revoked'
    && $lc::revocation($pem_good . "\n" . $ca_pem, $serve($crl_pem))['state'] === 'ok');
$other_key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'other CA'], $other_key), null, $other_key, 2, [], 2), $other_pem);
$rev = $lc::revocation($pem_bad . "\n" . $other_pem, $serve($crl_pem));
$check('le cleanup: a CRL that does not verify against the issuer is never believed (unknown, not revoked, not ok)',
    $rev['state'] === 'unknown' && str_contains($rev['msg'], 'not verifiable')
    && $lc::revocation($pem_bad . "\n" . $ca_pem, $serve('garbage'))['state'] === 'unknown'
    && $lc::revocation($pem_bad . "\n" . $ca_pem, fn($u) => false)['state'] === 'unknown');
$fetched = 0;
$rev = $lc::revocation($pem_bad, function ($u) use (&$fetched) { $fetched++; return 'x'; });
$check('le cleanup: without the issuer certificate nothing is fetched and the state is unknown', $rev['state'] === 'unknown' && $fetched === 0 && str_contains($rev['msg'], 'issuer'));
$check('le cleanup: purge is on only with an explicit y (missing key = off, like the ISPConfig cron)', $lc::purgeOn(['le_auto_cleanup' => 'y']) && !$lc::purgeOn(['le_auto_cleanup' => 'n']) && !$lc::purgeOn([]) && !$lc::purgeOn(['le_auto_cleanup' => '']));
$check('le cleanup: invalid public_host is named, not silently dropped', $lc::unprotectedHost(['public_host' => 'Autodiscover.hoster.tld.']) === 'Autodiscover.hoster.tld.'
    && $lc::unprotectedHost(['public_host' => 'autodiscover.hoster.tld']) === '' && $lc::unprotectedHost([]) === '' && $lc::hostValid('A.DE') && !$lc::hostValid('a..de') && !$lc::hostValid('a.de,b'));
$check('le cleanup: Next Update parsed from openssl output', abs($lc::nextUpdate("verify OK\nnextUpdate=Oct 24 08:16:14 2026 GMT\nlastUpdate=x") - gmmktime(8, 16, 14, 10, 24, 2026)) < 2
    && $lc::nextUpdate('verify OK') === null && $lc::nextUpdate('nextUpdate=garbage') === null);
$rev = $lc::revocation($pem_good . "\n" . $ca_pem, $serve($crl_pem), '', time() + 3 * 86400);
$check('le cleanup: a CRL past its Next Update is not believed (unknown, not ok)', $rev['state'] === 'unknown' && str_contains($rev['msg'], 'stale'));
// root -> intermediate -> leaf: the CRL is signed by the intermediate, the chain file holds intermediate and root
$int_key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
file_put_contents("$cad/int.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[ca_ext]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n");
$int_crt = openssl_csr_sign(openssl_csr_new(['commonName' => 'test intermediate'], $int_key, ['config' => "$cad/int.cnf"]), $ca_crt, $ca_key, 2, ['config' => "$cad/int.cnf", 'x509_extensions' => 'ca_ext'], 5);
openssl_x509_export($int_crt, $int_pem);
openssl_pkey_export($int_key, $int_key_pem);
file_put_contents("$cad/int.crt", $int_pem);
file_put_contents("$cad/int.key", $int_key_pem);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'leaf2.test'], $k, ['config' => "$cad/ext.cnf"]), $int_crt, $int_key, 1, ['config' => "$cad/ext.cnf", 'x509_extensions' => 'crl'], 0x2B2B), $pem_leaf2);
file_put_contents("$cad/leaf2.crt", $pem_leaf2);
file_put_contents("$cad/index2.txt", '');
file_put_contents("$cad/crlnumber2", "01\n");
file_put_contents("$cad/int-ca.cnf", "[ca]\ndefault_ca=x\n[x]\ndatabase=$cad/index2.txt\ncrlnumber=$cad/crlnumber2\ndefault_md=sha256\ndefault_crl_days=1\nprivate_key=$cad/int.key\ncertificate=$cad/int.crt\n");
exec('openssl ca -config ' . escapeshellarg("$cad/int-ca.cnf") . ' -revoke ' . escapeshellarg("$cad/leaf2.crt") . ' 2>&1 && openssl ca -config ' . escapeshellarg("$cad/int-ca.cnf") . ' -gencrl -out ' . escapeshellarg("$cad/crl2.pem") . ' 2>&1', $crl2_out, $crl2_ret);
$crl2_pem = $crl2_ret === 0 ? file_get_contents("$cad/crl2.pem") : '';
$check('le cleanup: chain with intermediate and root verifies the CRL of the intermediate; root alone does not', $crl2_ret === 0
    && $lc::revocation($pem_leaf2 . "\n" . $int_pem . "\n" . $ca_pem, $serve($crl2_pem))['state'] === 'revoked'
    && $lc::revocation($pem_leaf2 . "\n" . $ca_pem, $serve($crl2_pem))['state'] === 'unknown');
$fo = $lc::fetchOptions();
$check('le cleanup: CRL fetch follows no redirect and takes http(s) only', $fo['http']['follow_location'] === 0 && $fo['http']['max_redirects'] === 0 && $fo['https']['follow_location'] === 0
    && $lc::fetch('file:///etc/passwd') === false && $lc::fetch('ftp://x/') === false);
$check('le cleanup: pem blocks split a chain file', count($lc::pemBlocks($pem_bad . "\n" . $ca_pem)) === 2 && $lc::pemBlocks('x') === []);
echo "-- Root-only extension files (cron)\n";
$w = autodiscover_installer::cron_wrapper('/usr/local/ispconfig/extensions/autodiscover');
$check('cron wrapper: refuses symlinks, non-root owners and writable files before exec', str_starts_with($w, "#!/bin/sh\n")
    && str_contains($w, "dir='/usr/local/ispconfig/extensions/autodiscover'") && str_contains($w, '-L "$dir" ] || [ -L "$parent" ]')
    && str_contains($w, '-not -user root -o -perm -g+w -o -perm -o+w -o -type l') && str_contains($w, 'exit 1') && str_ends_with($w, 'exec /usr/bin/php "$dir/install/cli.php" "$@"' . "\n"));
$own = $tmpdir(0750);
mkdir("$own/install", 0750);
file_put_contents("$own/install/cli.php", 'x');
chmod("$own/install/cli.php", 0640);
$me = posix_geteuid();
$check('insecure paths: clean tree is clean', autodiscover_installer::insecure_paths($own, $me) === []);
file_put_contents("$own/install/x.php", 'x');
chmod("$own/install/x.php", 0664);
symlink('/etc/hostname', "$own/link");
$found = autodiscover_installer::insecure_paths($own, $me);
sort($found);
$check('insecure paths: group-writable file and symlink are found, nothing else', $found === ["$own/install/x.php", "$own/link"]);
$check('insecure paths: a tree of another user is entirely foreign', count(autodiscover_installer::insecure_paths($own, $me == 0 ? 1 : 0)) >= 3);

echo "-- Panel pages (rendered against a stand-in for ISPConfig, tests/render.php)\n";
$mod_dir = __DIR__ . '/../autodiscover/interface/web/autodiscover';
$tpl_names = function (string $html): array {
    $loops = [];
    $outside = preg_replace_callback('#<tmpl_loop\s+name=["\']([a-zA-Z_0-9]+)["\']>(.*?)</tmpl_loop>#s', function ($m) use (&$loops) { $loops[$m[1]] = $m[2]; return ' '; }, $html);
    $names = fn($s) => array_values(array_unique(preg_match_all('#tmpl_(?:var|if|unless|elseif)\s+name=["\']([a-zA-Z_0-9]+)#', $s, $mm) ? $mm[1] : []));
    return [$names($outside), array_map($names, $loops)];
};
$render = function (string $page, string $role, array $get = [], array $post = []) {
    exec('php ' . escapeshellarg(__DIR__ . '/render.php') . ' ' . escapeshellarg($page) . ' ' . escapeshellarg($role) . ' ' . escapeshellarg(json_encode($get)) . ' ' . escapeshellarg(json_encode($post)) . ' 2>&1', $out, $ret);
    $j = json_decode(implode("\n", $out), true);
    return is_array($j) ? $j : ['vars' => [], 'loops' => [], 'errors' => ['render.php exit ' . $ret . ': ' . substr(implode(' ', $out), 0, 200)], 'fatal' => null];
};
$page_cases = [
    'records' => [['admin', [], []], ['client', [], []], ['admin', ['domain' => 'kunde.test'], []], ['admin', ['orderby' => 'status'], ['search_domain' => 'kun', 'search_status' => 'notok', 'search_mailboxes' => 'all']]],
    'preview' => [['admin', [], []], ['client', [], ['client' => 'apple', 'email' => 'max@kunde.test']], ['admin', [], ['client' => 'outlook', 'email' => 'max@kunde.test']], ['admin', ['domain' => 'kunde.test'], []]],
    'info' => [['admin', [], []], ['client', [], []]],
];
$dynamic = fn(string $n) => preg_match('/^(ordered_|probe_|server_state_|check_)/', $n) || $n === 'globalsearch_noresults_text_txt';
foreach ($page_cases as $page => $cases) {
    $vars = $loops = $errors = [];
    foreach ($cases as [$role, $get, $post]) {
        $j = $render($page, $role, $get, $post);
        foreach ($j['vars'] as $v) $vars[$v] = true;
        foreach ((array) $j['loops'] as $name => $keys) $loops[$name] = array_unique(array_merge($loops[$name] ?? [], $keys));
        foreach ($j['errors'] as $e) $errors[] = "$role " . json_encode($get + $post) . ": $e";
        if ($j['fatal']) $errors[] = "$role: " . $j['fatal'];
    }
    $check("panel $page: renders in all " . count($cases) . " cases without warnings or errors", $errors === [], implode(' | ', array_slice($errors, 0, 3)));
    $wb = [];
    foreach (["$mod_dir/lib/lang/en.lng", "$mod_dir/lib/lang/en_$page.lng"] as $f) include $f;
    [$outside, $inloops] = $tpl_names(file_get_contents("$mod_dir/templates/$page.htm"));
    $missing = array_values(array_filter($outside, fn($n) => !isset($vars[$n]) && !isset($wb[$n]) && !isset($loops[$n]) && !$dynamic($n)));
    $check("panel $page: every template variable is set by the page or a language key", $missing === [], 'missing: ' . implode(', ', $missing));
    $src = file_get_contents("$mod_dir/$page.php");
    foreach ($inloops as $loop => $names) {
        if (empty($loops[$loop])) {
            // never filled in the stand-in (e.g. the preview's values need a live responder): at least set
            $check("panel $page: loop '$loop' is at least set somewhere in the page", str_contains($src, "setLoop('$loop'"));
            continue;
        }
        $miss = array_values(array_filter($names, fn($n) => !in_array($n, $loops[$loop], true) && !isset($wb[$n]) && !$dynamic($n)));
        $check("panel $page: loop '$loop' rows carry every name the template uses", $miss === [], 'missing: ' . implode(', ', $miss));
    }
    // and the German file has exactly the English keys
    $de = []; $en = [];
    $wb = []; include "$mod_dir/lib/lang/de_$page.lng"; $de = array_keys($wb);
    $wb = []; include "$mod_dir/lib/lang/en_$page.lng"; $en = array_keys($wb);
    $check("panel $page: de and en language files have the same keys", $de == $en, 'diff: ' . implode(', ', array_merge(array_diff($de, $en), array_diff($en, $de))));
}

require_once __DIR__ . '/../autodiscover/install/backup.inc.php';
echo "-- Backup and install log\n";
$tzd = $tmpdir(0700);
file_put_contents("$tzd/timezone", "Europe/Berlin\n");
symlink('/usr/share/zoneinfo/America/New_York', "$tzd/localtime");
$check('journal: system timezone from /etc/timezone, else /etc/localtime', autodiscover_journal::systemTimezone("$tzd/timezone", "$tzd/localtime") === 'Europe/Berlin'
    && autodiscover_journal::systemTimezone("$tzd/none", "$tzd/localtime") === 'America/New_York'
    && autodiscover_journal::systemTimezone("$tzd/none", "$tzd/none") === null);
$lr = autodiscover_installer::logrotate_config('/var/log/ispconfig-autodiscover.log');
$cron_pd = $tmpdir(0700);
$check('check: private dir only with right owner and 0700', autodiscover_check::privateDirOf($cron_pd, posix_getpwuid(posix_geteuid())['name']) === true
    && autodiscover_check::privateDirOf($tmpdir(0755), posix_getpwuid(posix_geteuid())['name']) === false
    && autodiscover_check::privateDirOf($cron_pd, 'nobody') === false && autodiscover_check::privateDirOf('/nonexistent', 'root') === false);
$check('logrotate: monthly, a year, compressed, root only', str_starts_with(explode("\n", $lr)[1], '/var/log/ispconfig-autodiscover.log {')
    && str_contains($lr, "\tmonthly\n") && str_contains($lr, "\trotate 12\n") && str_contains($lr, "\tcreate 0600 root root\n"));
$pd2 = $tmpdir(0700);
$check('pin: other server takes over the master certificate, removes it when empty', autodiscover_installer::sync_master_pin($pd2, ['api_ca' => 'PEM1']) !== '' && file_get_contents("$pd2/api-ca.crt") === 'PEM1'
    && autodiscover_installer::sync_master_pin($pd2, ['api_ca' => 'PEM1']) === ''
    && autodiscover_installer::sync_master_pin($pd2, ['api_ca' => '']) !== '' && !is_file("$pd2/api-ca.crt")
    && autodiscover_installer::sync_master_pin($pd2, false) === '');
$check('journal: time, action, one line', autodiscover_journal::line("vhost written\nsecond", 'install', 1790000000) === autodiscover_journal::date('Y-m-d H:i:s', 1790000000) . " [install] vhost written second\n");
$check('backup: keeps the newest 5, ignores other dirs', autodiscover_backup::expired(['/b/20260101-000000', '/b/20260103-000000', '/b/x', '/b/20260102-000000',
    '/b/20260104-000000', '/b/20260105-000000', '/b/20260106-000000', '/b/20260107-000000'], 5) === ['/b/20260101-000000', '/b/20260102-000000']);
$check('backup: nothing to delete below the limit', autodiscover_backup::expired(['/b/20260101-000000'], 5) === []);
$tc = autodiscover_backup::tarCommand('/b/x/files.tar.gz', ['/usr/local/ispconfig', "/etc/it's"]);
$check('backup: tar relative to /, paths quoted, panel temp left out', str_contains($tc, "-C / 'usr/local/ispconfig' 'etc/it'\''s'")
    && str_contains($tc, '--exclude=usr/local/ispconfig/interface/temp'));
$check('backup: covers ISPConfig, web server and PHP-FPM config of Debian and EL', !array_diff(['/usr/local/ispconfig', '/etc/apache2', '/etc/httpd', '/etc/nginx', '/etc/php', '/etc/php-fpm.d'], autodiscover_backup::candidates()));

$check('purge: provision table step comes right after uninstall', (function () use ($cd) {
    $t = array_map(fn($s) => $s[0], autodiscover_remove::plan([], 'server.hoster.tld', $cd, fn($p) => false));
    return array_search('table', $t) === array_search('uninstall', $t) + 1;
})());
$check('provision: user name per server', autodiscover_provision::username('7') === 'autodiscover_s7');
$check('provision: no remote user -> issue', autodiscover_provision::masterAction(false, false) === 'issue'
    && autodiscover_provision::masterAction(['api_password' => '', 'picked_up' => 99], false) === 'issue');
$check('provision: waiting or taken over -> keep', autodiscover_provision::masterAction(['api_password' => 'x', 'picked_up' => 0], true) === 'keep'
    && autodiscover_provision::masterAction(['api_password' => '', 'picked_up' => 99], true) === 'keep'
    && autodiscover_provision::masterAction(false, true) === 'keep');
$check('provision: request from the server -> issue', autodiscover_provision::masterAction(['api_password' => '', 'picked_up' => '0'], true) === 'issue');
$check('provision: IP list valid, unique, no loopback', autodiscover_provision::ipList(['10.0.0.2', ' 10.0.0.2', '127.0.0.1', '::1', 'x; drop', '2001:DB8::1', ''])
    === ['10.0.0.2', '2001:db8::1']);
$sample = file_get_contents(__DIR__ . '/../autodiscover/conf/config.sample.php');
$rendered = autodiscover_installer::render_config($sample, 'slave.hoster.tld', 'change-me');
$new = autodiscover_provision::setApiValues($rendered, 'https://master.hoster.tld:8080/remote/json.php', 'autodiscover_s2', "p'w\\");
$c = eval('?>' . $new);
$check('provision: config gets master URL, user, password; api_resolve off', $c['api_url'] === 'https://master.hoster.tld:8080/remote/json.php'
    && $c['api_user'] === 'autodiscover_s2' && $c['api_password'] === "p'w\\" && !isset($c['api_resolve']) && $c['public_host'] === 'slave.hoster.tld');
$check('provision: missing line -> null', autodiscover_provision::setApiValues("<?php return ['api_url' => 'x'];", 'a', 'b', 'c') === null);
$g = autodiscover_provision::grantStatements('dbispconfig', [['User' => 'ispcsrv2', 'Host' => '10.0.0.2'], ['User' => 'root', 'Host' => '%'],
    ['User' => 'ispcsrv3', 'Host' => "x' IDENTIFIED BY 'y"], ['User' => 'ispcsrv4', 'Host' => 'slave.hoster.tld']]);
$check('provision: grants only for ispcsrv<id>, only on the own-row view; table rights of 0.13.x revoked', $g === [
    "REVOKE SELECT, INSERT, UPDATE ON `dbispconfig`.`autodiscover_provision` FROM 'ispcsrv2'@'10.0.0.2'",
    "GRANT SELECT, INSERT, UPDATE ON `dbispconfig`.`autodiscover_provision_own` TO 'ispcsrv2'@'10.0.0.2'",
    "REVOKE SELECT, INSERT, UPDATE ON `dbispconfig`.`autodiscover_provision` FROM 'ispcsrv4'@'slave.hoster.tld'",
    "GRANT SELECT, INSERT, UPDATE ON `dbispconfig`.`autodiscover_provision_own` TO 'ispcsrv4'@'slave.hoster.tld'"]);
$stmts = autodiscover_provision::statements(file_get_contents(__DIR__ . '/../autodiscover/install/provision.sql'));
$check('provision: sql file holds the table and the own-row view with CHECK OPTION, comments dropped', count($stmts) === 2
    && str_starts_with($stmts[0], 'CREATE TABLE IF NOT EXISTS `autodiscover_provision`') && str_starts_with($stmts[1], 'CREATE OR REPLACE SQL SECURITY DEFINER VIEW `autodiscover_provision_own`')
    && str_contains($stmts[1], "SUBSTRING_INDEX(USER(), '@', 1), 8)") && str_ends_with($stmts[1], 'WITH CHECK OPTION') && !str_contains(implode('', $stmts), '--'));
$inst_src = file_get_contents(__DIR__ . '/../autodiscover/install/installer.php');
$check('provision: server code goes through sql() only (no inline statement on the view or the table)', substr_count($inst_src, 'autodiscover_provision::sql(') === 5
    && !preg_match('/dbmaster->query\\(["\'][^"\']*autodiscover_provision/', $inst_src) && !str_contains($inst_src, "autodiscover_provision::VIEW.'"));
$check('provision: statements as really sent (a wrong quote once turned them into literal text)',
    autodiscover_provision::sql('pick_up') === "UPDATE `autodiscover_provision_own` SET api_password = '', picked_up = ? WHERE server_id = ?"
    && autodiscover_provision::sql('request') === "UPDATE `autodiscover_provision_own` SET api_password = '', picked_up = 0 WHERE server_id = ?"
    && autodiscover_provision::sql('request_new') === "INSERT INTO `autodiscover_provision_own` (server_id) VALUES (?)"
    && autodiscover_provision::sql('row') === "SELECT * FROM `autodiscover_provision_own` WHERE server_id = ?"
    && autodiscover_provision::sql('ca') === "SELECT api_ca FROM `autodiscover_provision_own` WHERE server_id = ?"
    && (function () { try { autodiscover_provision::sql('x'); return false; } catch (InvalidArgumentException) { return true; } })());
$check('uninstall: secrets become root-only before the user goes', autodiscover_installer::secret_paths('/etc/ispconfig-autodiscover', '/etc/ispconfig-autodiscover/signing')
    === ['/etc/ispconfig-autodiscover' => 0700, '/etc/ispconfig-autodiscover/config.php' => 0600, '/etc/ispconfig-autodiscover/signing' => 0700,
        '/etc/ispconfig-autodiscover/signing/profile.key' => 0600, '/etc/ispconfig-autodiscover/signing/profile.crt' => 0600, '/etc/ispconfig-autodiscover/signing/chain.crt' => 0600]
    && autodiscover_installer::secret_paths('/etc/ispconfig-autodiscover', null) === ['/etc/ispconfig-autodiscover' => 0700, '/etc/ispconfig-autodiscover/config.php' => 0600]);
$check('provision: revoke statements for purge', autodiscover_provision::grantStatements('dbispconfig', [['User' => 'ispcsrv2', 'Host' => '10.0.0.2']], 'REVOKE')
    === ["REVOKE SELECT, INSERT, UPDATE ON `dbispconfig`.`autodiscover_provision` FROM 'ispcsrv2'@'10.0.0.2'",
        "REVOKE SELECT, INSERT, UPDATE ON `dbispconfig`.`autodiscover_provision_own` FROM 'ispcsrv2'@'10.0.0.2'"]);
$check('provision: password hash verifies', (function () { $h = autodiscover_provision::hash('secret'); return str_starts_with($h, '$6$') && crypt('secret', $h) === $h; })());
require __DIR__ . '/../autodiscover/interface/web/autodiscover/lib/servers.inc.php';
$check('servers: states for the info page', autodiscover_server_state(['api_password' => '', 'picked_up' => 5], true) === 'taken'
    && autodiscover_server_state(['api_password' => 'x', 'picked_up' => 0], true) === 'waiting'
    && autodiscover_server_state(['api_password' => '', 'picked_up' => '0'], true) === 'requested'
    && autodiscover_server_state(['api_password' => '', 'picked_up' => 5], false) === 'user_missing'
    && autodiscover_server_state(false, true) === 'manual' && autodiscover_server_state(false, false) === 'none');
require __DIR__ . '/../autodiscover/interface/web/autodiscover/lib/dns_check.inc.php';
$srv = fn(string $t, int $port, int $pri = 0, int $w = 0) => ['host' => 'x', 'type' => 'SRV', 'pri' => $pri, 'weight' => $w, 'port' => $port, 'target' => $t];
$check('srv: right target and port -> ok', autodiscover_eval_srv([$srv('server.hoster.tld', 443)], 'server.hoster.tld', 443)['state'] === 'ok');
$check('srv: trailing dot and case ignored', autodiscover_eval_srv([$srv('server.hoster.tld.', 443)], 'server.hoster.tld', 443)['state'] === 'ok');
$dr = autodiscover_eval_srv([$srv('autodiscover.outlook.com', 443, 10, 5)], 'server.hoster.tld', 443);
$check('srv: other target -> wrong, shows it', $dr['state'] === 'wrong' && $dr['found'] === '10 5 443 autodiscover.outlook.com.');
$check('srv: right target, wrong port -> wrong', autodiscover_eval_srv([$srv('server.hoster.tld', 80)], 'server.hoster.tld', 443)['state'] === 'wrong');
$check('srv: other name for the same server -> wrong (certificate)', autodiscover_eval_srv([$srv('mail.hoster.tld', 443)], 'server.hoster.tld', 443)['state'] === 'wrong');
$check('srv: a wrong record in the same (lowest) priority group -> wrong, both shown', autodiscover_eval_srv([$srv('old.example.com', 443), $srv('server.hoster.tld', 443)], 'server.hoster.tld', 443)['state'] === 'wrong'
    && str_contains(autodiscover_eval_srv([$srv('old.example.com', 443), $srv('server.hoster.tld', 443)], 'server.hoster.tld', 443)['found'], 'old.example.com.'));
$check('srv: priority decides: ours at the lowest priority -> ok, a leftover at a lower priority -> wrong', autodiscover_eval_srv([$srv('old.example.com', 443, 20, 0), $srv('server.hoster.tld', 443, 10, 0)], 'server.hoster.tld', 443)['state'] === 'ok'
    && autodiscover_eval_srv([$srv('autodiscover.outlook.com', 443, 0, 0), $srv('server.hoster.tld', 443, 10, 0)], 'server.hoster.tld', 443)['state'] === 'wrong');
$check('srv: none -> missing', autodiscover_eval_srv([], 'server.hoster.tld', 443)['state'] === 'missing');
$check('host: same ips -> ok', autodiscover_eval_host(['203.0.113.10'], ['203.0.113.10'])['state'] === 'ok');
$dr = autodiscover_eval_host(['1.2.3.4'], ['203.0.113.10'], 'webhost.example.com.');
$check('host: other ip -> wrong, shows cname and ip', $dr['state'] === 'wrong' && $dr['found'] === 'webhost.example.com. → 1.2.3.4');
$check('host: partly other ip -> wrong', autodiscover_eval_host(['203.0.113.10', '1.2.3.4'], ['203.0.113.10'])['state'] === 'wrong');
$check('host: none -> missing', autodiscover_eval_host([], ['203.0.113.10'])['state'] === 'missing');
$res = [
    ['name' => '_autodiscover._tcp', 'data' => 'SRV   0 0 443 server.hoster.tld.', 'required' => true, 'state' => 'wrong', 'found' => '0 0 443 other.de.'],
    ['name' => 'autoconfig', 'data' => 'CNAME server.hoster.tld.', 'required' => true, 'state' => 'ok', 'found' => ''],
    ['name' => '_imaps._tcp', 'data' => 'SRV   0 1 993 mail.hoster.tld.', 'required' => false, 'state' => 'missing', 'found' => ''],
];
$check('domain: a wrong required record -> wrong', autodiscover_domain_state($res) === 'wrong');
$res[0]['state'] = 'missing';
$check('domain: missing required record -> missing', autodiscover_domain_state($res) === 'missing');
$res[0]['state'] = 'ok';
$check('domain: optional missing does not matter -> ok', autodiscover_domain_state($res) === 'ok');
$res[0]['state'] = 'wrong';
$lines = autodiscover_zone_lines($res, 'ändern, aktuell');
$check('zone: wrong record gets a comment before the right line', $lines[0] === '; ändern, aktuell _autodiscover._tcp: 0 0 443 other.de.'
    && $lines[1] === '_autodiscover._tcp  IN SRV   0 0 443 server.hoster.tld.');
$check('zone: ok records left out, missing added', count($lines) === 3 && str_starts_with($lines[2], '_imaps._tcp'));
$tls = ['enabled' => true, 'prefixes' => ['autoconfig', 'autodiscover'], 'names' => ['autoconfig.kunde.de']];
$res = [['name' => 'autodiscover', 'state' => 'ok', 'required' => true, 'data' => 'CNAME h.', 'found' => ''], ['name' => 'autoconfig', 'state' => 'ok', 'required' => true, 'data' => 'CNAME h.', 'found' => ''], ['name' => '_autodiscover._tcp', 'state' => 'ok', 'required' => false, 'data' => 'SRV', 'found' => '']];
$marked = autodiscover_mark_cert_pending($res, 'Kunde.de', 'autodiscover.hoster.tld', $tls);
$check('pending: name correct in DNS but not in the certificate', $marked[0]['state'] === 'pending' && $marked[1]['state'] === 'ok' && $marked[2]['state'] === 'ok');
$check('pending: domain state pending, nothing to copy', autodiscover_domain_state($marked) === 'pending' && autodiscover_zone_lines($marked, 'c') === []);
$check('pending: public_host itself is never pending', autodiscover_mark_cert_pending([['name' => 'autodiscover', 'state' => 'ok', 'required' => true]], 'hoster.tld', 'autodiscover.hoster.tld', $tls)[0]['state'] === 'ok');
$check('pending: old public.json without prefixes changes nothing', autodiscover_mark_cert_pending($res, 'kunde.de', 'h', ['enabled' => true, 'names' => []]) === $res);
$check('pending: missing stays missing, wrong wins', autodiscover_domain_state([['name' => 'a', 'state' => 'pending', 'required' => true], ['name' => 'b', 'state' => 'missing', 'required' => true]]) === 'missing');

echo "-- Misc\n";
$check('unknown path 404', $r->handle('GET', '/index.php', [], '', 'x', true)->status === 404);
$check('email(): idn', AutodiscoverResponder::email('a@bücher.de') === 'a@xn--bcher-kva.de');
$check('email(): two @ rejected', AutodiscoverResponder::email('a@b@c.de') === null);
$check('email(): IDN TLD (xn--) accepted, non-transitional mapping', AutodiscoverResponder::email('Max@пример.рф') === 'max@xn--e1afmkfd.xn--p1ai'
    && AutodiscoverResponder::email('a@faß.de') === 'a@xn--fa-hia.de' && AutodiscoverResponder::email('a@example.xn--p1ai') === 'a@example.xn--p1ai'
    && AutodiscoverResponder::email('a@example.xn--') === null && AutodiscoverResponder::email('a@example.x1') === null);
$check('tls: autoconfig names with an IDN TLD stay in the vhost block', str_contains(autodiscover_autoconfig_tls::vhostBlock('nginx', ['autoconfig.example.xn--p1ai'], '/c', '/k', []), 'server_name autoconfig.example.xn--p1ai;')
    && str_contains(autodiscover_autoconfig_tls::vhostBlock('nginx', ['autoconfig.example.xn--p1ai'], '/c', '/k', []), 'Strict-Transport-Security'));

exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/adtest_*');
echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
