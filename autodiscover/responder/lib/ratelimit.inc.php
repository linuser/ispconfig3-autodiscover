<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

declare(strict_types=1);

/**
 * Requests per client address in fixed time windows. The responder tells whether a
 * mailbox exists, this keeps anyone from trying out addresses at scale. Done here and
 * not in the web server: Apache has no counterpart to nginx limit_req without extra
 * modules. Counters live in the store (the private cache dir).
 */
final class AutodiscoverRateLimit
{
	private const DEFAULT_LIMITS = [60 => 30, 3600 => 300];
	private const DEFAULT_EXEMPT = ['127.0.0.1', '::1'];

	/** @var list<string> exempt addresses as store keys (so ::ffff:127.0.0.1 matches 127.0.0.1) */
	private readonly array $exempt_keys;

	/**
	 * @param array<int,int> $limits window in seconds => maximum requests
	 * @param list<string> $exempt addresses that are never limited
	 */
	public function __construct(
		private readonly AutodiscoverStore $store,
		private readonly array $limits,
		array $exempt = [],
	) {
		$this->exempt_keys = array_values(array_filter(array_map([self::class, 'clientKey'], $exempt)));
	}

	/** Null when switched off (rate_limit => []) or without a store. */
	public static function fromConfig(array $cfg, AutodiscoverStore $store): ?self
	{
		$limits = [];
		foreach ((array) ($cfg['rate_limit'] ?? self::DEFAULT_LIMITS) as $seconds => $max) {
			if ((int) $seconds > 0 && (int) $max > 0) {
				$limits[(int) $seconds] = (int) $max;
			}
		}
		if ($limits === [] || !$store->enabled()) {
			return null;
		}
		return new self($store, $limits, array_map('strval', (array) ($cfg['rate_limit_exempt'] ?? self::DEFAULT_EXEMPT)));
	}

	/**
	 * Store key of a client: the IPv4 address, for IPv6 the /64 network (the smallest
	 * one a client usually gets, it could switch addresses within it). Null if invalid.
	 */
	public static function clientKey(string $ip): ?string
	{
		$bin = @inet_pton($ip);
		if ($bin === false) {
			return null;
		}
		if (strlen($bin) === 16) {
			// IPv4-mapped (::ffff:a.b.c.d) counts as the IPv4 address
			$bin = self::isV4Mapped($bin) ? substr($bin, 12) : substr($bin, 0, 8);
		}
		return 'rl_' . bin2hex($bin);
	}

	// An IPv6 holder has 65536 /64s in a /48: the /48 gets a second, coarser bucket of this many times the limit
	public const SITE_FACTOR = 16;

	/** Store key of the /48 of a native IPv6 address (null for IPv4 and IPv4-mapped addresses). */
	public static function siteKey(string $ip): ?string
	{
		$bin = @inet_pton($ip);
		if ($bin === false || strlen($bin) !== 16 || self::isV4Mapped($bin)) {
			return null;
		}
		return 'rl_' . bin2hex(substr($bin, 0, 6)) . 's';
	}

	/** ::ffff:a.b.c.d (16 bytes from inet_pton) */
	private static function isV4Mapped(string $bin): bool
	{
		return str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff");
	}

	/**
	 * Counts a request.
	 * @return int 0 when allowed, else seconds until the client may ask again
	 */
	public function hit(string $ip, ?int $now = null): int
	{
		$key = self::clientKey($ip);
		if ($key === null || in_array($key, $this->exempt_keys, true)) {
			return 0;
		}
		$now ??= time();
		$wait = 0;
		$site = self::siteKey($ip);
		foreach ($this->limits as $seconds => $max) {
			$window = intdiv($now, $seconds);
			$until = ($window + 1) * $seconds;
			// one counter per window, incremented atomically (parallel requests cannot slip past)
			$count = $this->store->increment($key . '_' . $seconds . '_' . $window, $until - $now);
			if ($count > $max) {
				if ($count === $max + 1) {
					error_log('autodiscover: rate limit reached for ' . $ip . ' (' . $max . ' requests in ' . $seconds . 's)');
				}
				$wait = max($wait, $until - $now);
			}
			// the whole /48 as well, so hopping through /64s does not multiply the quota without end
			if ($site !== null && $this->store->increment($site . '_' . $seconds . '_' . $window, $until - $now) > $max * self::SITE_FACTOR) {
				$wait = max($wait, $until - $now);
			}
		}
		// Counters of past windows would pile up in the cache dir
		if (random_int(1, 100) === 1) {
			$this->store->purgeExpired('rl_', max(array_keys($this->limits)));
		}
		return $wait;
	}
}
