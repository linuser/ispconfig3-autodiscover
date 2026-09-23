<?php

declare(strict_types=1);

namespace Autodiscover;

/**
 * Result of a lookup: where the mailbox of an address lives.
 */
final class MailAccount
{
    public function __construct(
        public readonly string $email,
        public readonly string $domain,
        public readonly string $login,
        public readonly string $imapHost,
        public readonly string $smtpHost,
    ) {
    }
}

interface Lookup
{
    /** Returns null when the domain is not an active ISPConfig mail domain. */
    public function find(string $email): ?MailAccount;
}

/**
 * Private key/value store for the lookup cache and the API session.
 *
 * Uses APCu when available, else files in a directory that must belong to
 * the PHP user and be closed to everyone else (0700). A shared directory
 * such as /tmp is refused: other local users could plant entries there.
 */
final class Store
{
    private bool $apcu;
    private ?string $dir = null;

    public function __construct(?string $dir)
    {
        $this->apcu = function_exists('apcu_fetch') && apcu_enabled();
        if (!$this->apcu && $dir !== null && self::isPrivateDir($dir)) {
            $this->dir = rtrim($dir, '/');
        }
    }

    public function enabled(): bool
    {
        return $this->apcu || $this->dir !== null;
    }

    public function get(string $key): mixed
    {
        if ($this->apcu) {
            $v = apcu_fetch('autodiscover_' . $key, $ok);
            return $ok ? $v : null;
        }
        if ($this->dir === null) {
            return null;
        }
        $file = $this->dir . '/' . $key;
        $st = @stat($file);
        if ($st === false || $st['uid'] !== self::euid() || ($st['mode'] & 0077) !== 0) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || ($data['expires'] ?? 0) < time()) {
            return null;
        }
        return $data['value'] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        if ($this->apcu) {
            apcu_store('autodiscover_' . $key, $value, $ttl);
            return;
        }
        if ($this->dir === null) {
            return;
        }
        $tmp = tempnam($this->dir, '.tmp');
        if ($tmp === false) {
            return;
        }
        chmod($tmp, 0600);
        file_put_contents($tmp, json_encode(['expires' => time() + $ttl, 'value' => $value]));
        rename($tmp, $this->dir . '/' . $key);
    }

    public function delete(string $key): void
    {
        if ($this->apcu) {
            apcu_delete('autodiscover_' . $key);
        } elseif ($this->dir !== null) {
            @unlink($this->dir . '/' . $key);
        }
    }

    private static function isPrivateDir(string $dir): bool
    {
        $st = @stat($dir);
        return $st !== false && is_dir($dir) && $st['uid'] === self::euid() && ($st['mode'] & 0077) === 0;
    }

    private static function euid(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
    }
}

/**
 * Asks the ISPConfig remote JSON API via the read-only function
 * autodiscover_lookup() that this extension adds to the panel.
 *
 * The API session is reused across requests (via the store), so a public
 * request does not cost a password hash and a new remote_session row.
 */
final class RemoteApiLookup implements Lookup
{
    private const SESSION_TTL = 1500; // ISPConfig expires remote sessions after 1800s

    private ?string $session = null;
    private bool $persisted = false;

    public function __construct(private readonly array $cfg, private readonly Store $store)
    {
    }

    public function __destruct()
    {
        // Without a store the session cannot be reused: end it right away
        if ($this->session !== null && !$this->persisted) {
            try {
                $this->request('logout', ['session_id' => $this->session]);
            } catch (\RuntimeException) {
            }
        }
    }

    public function find(string $email): ?MailAccount
    {
        $res = $this->call('autodiscover_lookup', ['email' => $email]);
        if (!is_array($res) || empty($res['active'])) {
            return null;
        }

        [$local] = explode('@', $email);
        $domain = (string) $res['domain'];
        // Alias domains log in with the address of the real domain
        $login = $local . '@' . $domain;
        // A custom login name is only published when explicitly allowed
        if (!empty($this->cfg['expose_custom_login']) && !empty($res['custom_login'])) {
            $login = (string) $res['custom_login'];
        }
        // The server's hostname is not always the name in the mail certificate
        $host = (string) $res['host'];
        $host = (string) ($this->cfg['mail_hosts'][$host] ?? $host);
        return new MailAccount($email, $domain, $login, $host, $host);
    }

    private function call(string $method, array $params): mixed
    {
        $reused = $this->session === null && ($this->session = $this->store->get('session')) !== null;
        // A session from the store is shared with later requests and must not be ended in __destruct
        $this->persisted = $this->persisted || $reused;
        if ($this->session === null) {
            $this->login();
        }
        try {
            return $this->request($method, ['session_id' => $this->session] + $params);
        } catch (RemoteFault $e) {
            if (!$reused) {
                throw $e;
            }
            // Stored session expired or was removed: log in once more
            $this->store->delete('session');
            $this->login();
            return $this->request($method, ['session_id' => $this->session] + $params);
        }
    }

    private function login(): void
    {
        $this->session = (string) $this->request('login', [
            'username' => $this->cfg['api_user'],
            'password' => $this->cfg['api_password'],
        ]);
        if ($this->store->enabled()) {
            $this->store->set('session', $this->session, self::SESSION_TTL);
            $this->persisted = true;
        }
    }

    private function request(string $method, array $body): mixed
    {
        $ch = curl_init(rtrim($this->cfg['api_url'], '?') . '?' . $method);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => (bool) ($this->cfg['api_verify_tls'] ?? true),
            CURLOPT_SSL_VERIFYHOST => ($this->cfg['api_verify_tls'] ?? true) ? 2 : 0,
        ];
        // Talk to the local panel while validating its certificate by name.
        if (!empty($this->cfg['api_resolve'])) {
            $opts[CURLOPT_RESOLVE] = [$this->cfg['api_resolve']];
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('ISPConfig API unreachable: ' . $err);
        }
        $json = json_decode((string) $raw, true);
        if (!is_array($json)) {
            throw new \RuntimeException('ISPConfig API: invalid response to ' . $method);
        }
        if (($json['code'] ?? '') !== 'ok') {
            throw new RemoteFault('ISPConfig API error in ' . $method . ': ' . ($json['message'] ?? ''));
        }
        return $json['response'];
    }
}

final class RemoteFault extends \RuntimeException
{
}

/**
 * Caches positive results per domain, so clients probing several URLs in a
 * row do not hit the panel API each time. Unknown domains and single
 * addresses are never stored, which keeps the cache bounded by the number
 * of hosted mail domains.
 */
final class CachedLookup implements Lookup
{
    public function __construct(
        private readonly Lookup $inner,
        private readonly Store $store,
        private readonly int $ttl = 300,
    ) {
    }

    public function find(string $email): ?MailAccount
    {
        [$local, $domain] = explode('@', $email);
        $key = 'domain_' . sha1($domain);

        $hit = $this->store->get($key);
        if (is_array($hit) && isset($hit['domain'], $hit['imap'], $hit['smtp'])) {
            return new MailAccount($email, $hit['domain'], $local . '@' . $hit['domain'], $hit['imap'], $hit['smtp']);
        }

        $acc = $this->inner->find($email);
        // Custom login names belong to one mailbox and must not be reused for others
        if ($acc !== null && $acc->login === $local . '@' . $acc->domain) {
            $this->store->set($key, ['domain' => $acc->domain, 'imap' => $acc->imapHost, 'smtp' => $acc->smtpHost], $this->ttl);
        }
        return $acc;
    }
}
