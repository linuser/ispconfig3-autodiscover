<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

declare(strict_types=1);

/**
 * Result of a lookup: where the mailbox of an address lives.
 */
final class AutodiscoverMailAccount
{
	public function __construct(
		public readonly string $email,
		public readonly string $domain,
		public readonly string $login,
		public readonly string $imap_host,
		public readonly string $smtp_host,
	) {
	}
}

interface AutodiscoverLookup
{
	/** Returns null when the domain is not an active ISPConfig mail domain. */
	public function find(string $email): ?AutodiscoverMailAccount;
}

/**
 * Private key/value store for the lookup cache, the API session and the rate limit
 * counters: files in a directory that belongs to the PHP user alone (0700). A shared
 * directory such as /tmp is refused, other local users could plant entries there.
 * Never APCu: its shared memory belongs to the PHP-FPM master process and is inherited
 * by the workers of every pool, so any customer website with PHP on the same server
 * could plant cached mail settings, read the API session or reset the rate limit.
 */
final class AutodiscoverStore
{
	private ?string $dir = null;

	public function __construct(?string $dir)
	{
		if ($dir !== null && self::isPrivateDir($dir)) {
			$this->dir = rtrim($dir, '/');
		}
	}

	public function enabled(): bool
	{
		return $this->dir !== null;
	}

	public function get(string $key): mixed
	{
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
		if ($this->dir === null) {
			return;
		}
		$tmp = tempnam($this->dir, '.tmp');
		// tempnam falls back to the system temp dir when $dir is not writable: never put the
		// session id or cached settings there
		if ($tmp === false || realpath(dirname($tmp)) !== realpath($this->dir)) {
			if ($tmp !== false) {
				@unlink($tmp);
			}
			return;
		}
		chmod($tmp, 0600);
		file_put_contents($tmp, json_encode(['expires' => time() + $ttl, 'value' => $value]));
		rename($tmp, $this->dir . '/' . $key);
	}

	public function delete(string $key): void
	{
		if ($this->dir !== null) {
			@unlink($this->dir . '/' . $key);
		}
	}

	/**
	 * Adds one to a counter and returns the new value; atomic, so parallel requests
	 * cannot slip past a limit (flock on the counter file).
	 * A counter that does not exist yet starts at 1 and lives $ttl seconds.
	 */
	public function increment(string $key, int $ttl): int
	{
		if ($this->dir === null) {
			return 1;
		}
		$file = $this->dir . '/' . $key;
		$fh = @fopen($file, 'c+');
		if ($fh === false) {
			return 1;
		}
		try {
			if (!flock($fh, LOCK_EX)) {
				return 1;
			}
			@chmod($file, 0600);
			$data = json_decode((string) stream_get_contents($fh), true);
			$n = is_array($data) && ($data['expires'] ?? 0) >= time() ? (int) $data['value'] + 1 : 1;
			ftruncate($fh, 0);
			rewind($fh);
			fwrite($fh, json_encode(['expires' => time() + $ttl, 'value' => $n]));
			fflush($fh);
			flock($fh, LOCK_UN);
			return $n;
		} finally {
			fclose($fh);
		}
	}

	/**
	 * Deletes entries with this key prefix that were not touched for $max_age seconds.
	 * Judged by mtime, not by content, so a counter that is renewed between look and
	 * unlink is not lost.
	 */
	public function purgeExpired(string $prefix, int $max_age): void
	{
		if ($this->dir === null) {
			return;
		}
		$cutoff = time() - $max_age;
		foreach (glob($this->dir . '/' . $prefix . '*') ?: [] as $file) {
			$mtime = @filemtime($file);
			if ($mtime !== false && $mtime < $cutoff) {
				@unlink($file);
			}
		}
	}

	public static function isPrivateDir(string $dir): bool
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
final class AutodiscoverRemoteApiLookup implements AutodiscoverLookup
{
	private const SESSION_TTL = 1500; // ISPConfig expires remote sessions after 1800s

	private ?string $session = null;
	private bool $persisted = false;

	public function __construct(private readonly array $cfg, private readonly AutodiscoverStore $store)
	{
	}

	public function __destruct()
	{
		// Without a store the session cannot be reused: end it right away
		if ($this->session !== null && !$this->persisted) {
			try {
				$this->request('logout', ['session_id' => $this->session]);
			} catch (RuntimeException) {
			}
		}
	}

	public function find(string $email): ?AutodiscoverMailAccount
	{
		$res = $this->call('autodiscover_lookup', ['email' => $email]);
		if (!is_array($res) || empty($res['active'])) {
			return null;
		}

		[$local] = explode('@', $email);
		$domain = (string) $res['domain'];
		$login = $local . '@' . $domain;
		// A custom login name is only published when explicitly allowed
		if (!empty($this->cfg['expose_custom_login']) && !empty($res['custom_login'])) {
			$login = (string) $res['custom_login'];
		}
		// The server's hostname is not always the name in the mail certificate
		$host = (string) $res['host'];
		$host = (string) ($this->cfg['mail_hosts'][$host] ?? $host);
		return new AutodiscoverMailAccount($email, $domain, $login, $host, $host);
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
		} catch (AutodiscoverRemoteFault $e) {
			if (!$reused) {
				throw $e;
			}
			// Stored session expired or was removed: log in once more. Only drop the stored id if it
			// is still the one that failed; a parallel request may have stored a fresh session already.
			if ($this->store->get('session') === $this->session) {
				$this->store->delete('session');
			}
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
		// Self-signed panel certificate: pinned by the installer (only this certificate is trusted)
		$ca = (string) ($this->cfg['api_ca'] ?? '/etc/ispconfig-autodiscover/api-ca.crt');
		$pinned = $ca !== '' && is_readable($ca);
		curl_setopt_array($ch, $opts + ($pinned ? [CURLOPT_CAINFO => $ca] : []));
		$raw = curl_exec($ch);
		// The panel may have a trusted certificate by now (the daily check updates the pin):
		// once more with the system CAs, the certificate is still verified
		if ($raw === false && $pinned && in_array(curl_errno($ch), [35, 51, 58, 60, 77, 83, 90, 91], true)) {
			$ch = curl_init(rtrim($this->cfg['api_url'], '?') . '?' . $method);
			curl_setopt_array($ch, $opts);
			$raw = curl_exec($ch);
		}
		$err = curl_error($ch);

		if ($raw === false) {
			throw new RuntimeException('ISPConfig API unreachable: ' . $err);
		}
		$json = json_decode((string) $raw, true);
		if (!is_array($json)) {
			throw new RuntimeException('ISPConfig API: invalid response to ' . $method);
		}
		if (($json['code'] ?? '') !== 'ok') {
			throw new AutodiscoverRemoteFault('ISPConfig API error in ' . $method . ': ' . ($json['message'] ?? ''));
		}
		return $json['response'];
	}
}

final class AutodiscoverRemoteFault extends RuntimeException
{
}

/**
 * Caches the answer to requests without an address ("%EMAILADDRESS%@domain",
 * e.g. from Thunderbird for Android) per domain. Requests with an address always
 * go to the API, which checks that the mailbox exists. Only hosted domains are
 * stored, so the cache is bounded by the number of mail domains.
 */
final class AutodiscoverCachedLookup implements AutodiscoverLookup
{
	public function __construct(
		private readonly AutodiscoverLookup $inner,
		private readonly AutodiscoverStore $store,
		private readonly int $ttl = 300,
	) {
	}

	public function find(string $email): ?AutodiscoverMailAccount
	{
		[$local, $domain] = explode('@', $email);
		if ($local !== '%EMAILADDRESS%') {
			return $this->inner->find($email);
		}

		$key = 'domain_' . sha1($domain);
		$hit = $this->store->get($key);
		if (is_array($hit) && isset($hit['domain'], $hit['imap'], $hit['smtp'])) {
			return new AutodiscoverMailAccount($email, $hit['domain'], $local . '@' . $hit['domain'], $hit['imap'], $hit['smtp']);
		}

		$acc = $this->inner->find($email);
		if ($acc !== null) {
			$this->store->set($key, ['domain' => $acc->domain, 'imap' => $acc->imap_host, 'smtp' => $acc->smtp_host], $this->ttl);
		}
		return $acc;
	}
}
