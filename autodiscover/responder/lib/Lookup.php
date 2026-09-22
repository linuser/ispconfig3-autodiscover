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
 * Asks the ISPConfig remote JSON API via the read-only function
 * autodiscover_lookup() that this extension adds to the panel.
 */
final class RemoteApiLookup implements Lookup
{
    private ?string $session = null;

    public function __construct(private readonly array $cfg)
    {
    }

    public function find(string $email): ?MailAccount
    {
        $res = $this->call('autodiscover_lookup', ['email' => $email]);
        if (!is_array($res) || empty($res['active'])) {
            return null;
        }
        return new MailAccount(
            $email,
            (string) $res['domain'],
            (string) ($res['login'] ?: $email),
            (string) $res['host'],
            (string) $res['host'],
        );
    }

    private function call(string $method, array $params): mixed
    {
        if ($this->session === null) {
            $this->session = (string) $this->request('login', [
                'username' => $this->cfg['api_user'],
                'password' => $this->cfg['api_password'],
            ]);
        }
        return $this->request($method, ['session_id' => $this->session] + $params);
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
        if (!is_array($json) || ($json['code'] ?? '') !== 'ok') {
            throw new \RuntimeException('ISPConfig API error in ' . $method . ': ' . ($json['message'] ?? 'invalid response'));
        }
        return $json['response'];
    }
}

/**
 * Caches lookups (APCu when available, else files) so clients probing
 * several URLs in a row do not hit the panel API each time.
 */
final class CachedLookup implements Lookup
{
    public function __construct(
        private readonly Lookup $inner,
        private readonly int $ttl = 300,
        private readonly ?string $dir = null,
    ) {
    }

    public function find(string $email): ?MailAccount
    {
        $key = 'autodiscover_' . sha1(strtolower($email));

        if (function_exists('apcu_fetch') && apcu_enabled()) {
            $hit = apcu_fetch($key, $ok);
            if ($ok) {
                return $hit ?: null;
            }
            $acc = $this->inner->find($email);
            apcu_store($key, $acc ?? false, $this->ttl);
            return $acc;
        }

        $file = ($this->dir ?? sys_get_temp_dir()) . '/' . $key;
        if (is_file($file) && filemtime($file) > time() - $this->ttl) {
            $hit = @unserialize((string) file_get_contents($file), ['allowed_classes' => [MailAccount::class]]);
            return $hit instanceof MailAccount ? $hit : null;
        }
        $acc = $this->inner->find($email);
        @file_put_contents($file, serialize($acc), LOCK_EX);
        return $acc;
    }
}
