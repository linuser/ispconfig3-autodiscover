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
 * modules. Counters live in the store (APCu or the private cache dir).
 */
final class AutodiscoverRateLimit
{
	private const DEFAULT_LIMITS = [60 => 30, 3600 => 300];
	private const DEFAULT_EXEMPT = ['127.0.0.1', '::1'];

	/**
	 * @param array<int,int> $limits window in seconds => maximum requests
	 * @param list<string> $exempt addresses that are never limited
	 */
	public function __construct(
		private readonly AutodiscoverStore $store,
		private readonly array $limits,
		private readonly array $exempt = [],
	) {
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
			$bin = str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") ? substr($bin, 12) : substr($bin, 0, 8);
		}
		return 'rl_' . bin2hex($bin);
	}

	/**
	 * Counts a request.
	 * @return int 0 when allowed, else seconds until the client may ask again
	 */
	public function hit(string $ip, ?int $now = null): int
	{
		$key = self::clientKey($ip);
		if ($key === null || in_array($ip, $this->exempt, true)) {
			return 0;
		}
		$now ??= time();
		$wait = 0;
		foreach ($this->limits as $seconds => $max) {
			$window = intdiv($now, $seconds);
			$until = ($window + 1) * $seconds;
			$entry = $this->store->get($key . '_' . $seconds);
			$count = is_array($entry) && ($entry['w'] ?? null) === $window ? (int) $entry['n'] + 1 : 1;
			$this->store->set($key . '_' . $seconds, ['w' => $window, 'n' => $count], $until - $now);
			if ($count > $max) {
				if ($count === $max + 1) {
					error_log('autodiscover: rate limit reached for ' . $ip . ' (' . $max . ' requests in ' . $seconds . 's)');
				}
				$wait = max($wait, $until - $now);
			}
		}
		// Counters of past windows would pile up in the cache dir (APCu expires them itself)
		if (random_int(1, 100) === 1) {
			$this->store->purgeExpired('rl_');
		}
		return $wait;
	}
}
