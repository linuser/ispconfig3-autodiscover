<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * ISPConfig 3.3 purges Let's Encrypt certificates it does not know: the weekly cron
 * 800-letsencrypt_cleanup revokes and deletes every acme.sh certificate whose serial
 * number is not used by an active website, unless one of its names matches the web
 * setting le_auto_cleanup_denylist ("Domains that should never be purged"; both the
 * purge and the revocation are on by default). The certificates of this extension
 * (TLS for an own public_host, the signing certificate, autoconfig.<domain>) are
 * exactly such certificates. So "enable" (also after "certs" and "signing") puts the
 * names on that list the way the panel does, and "check" verifies the list and asks
 * the CRL of the CA whether a certificate has been revoked (Let's Encrypt no longer
 * answers OCSP). The list helpers and the CRL parsing are pure and tested in tests/run.php.
 */

class autodiscover_le_cleanup {

	const SETTING = 'le_auto_cleanup_denylist';
	// per CRL; check runs before every install and daily, a server without outbound HTTP must not stall it
	const TIMEOUT = 5;
	// CRL shards of Let's Encrypt are a few hundred KB; anything near this is not a CRL
	const MAX_BYTES = 4194304;

	/** Patterns the list needs for the certificates this extension keeps in acme.sh. */
	public static function wanted($cfg, $hostname) {
		$want = array();
		// host names only: the list is an INI value, a comma or a glob would change its meaning (see unprotectedHost)
		$public_host = self::hostValid(isset($cfg['public_host']) ? $cfg['public_host'] : '') ? strtolower(trim((string)$cfg['public_host'])) : '';
		// TLS certificate of an own public_host; the signing certificate (RSA) is for public_host in any case
		if($public_host != '' && (strtolower($hostname) != $public_host || !empty($cfg['profile_signing']))) $want[] = $public_host;
		if(!empty($cfg['autoconfig_tls'])) $want[] = 'autoconfig.*';
		if(!empty($cfg['autodiscover_tls'])) $want[] = 'autodiscover.*';
		return $want;
	}

	/** A plain host name (what the list and acme.sh take). */
	public static function hostValid($host) {
		return (bool)preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/i', trim((string)$host));
	}

	/** public_host that wanted() had to leave out, '' if none: callers say so instead of staying silent. */
	public static function unprotectedHost($cfg) {
		$host = isset($cfg['public_host']) ? trim((string)$cfg['public_host']) : '';
		return ($host !== '' && !self::hostValid($host)) ? $host : '';
	}

	/** The list as ISPConfig stores it: comma separated globs, "[server_name]" stands for the server name. */
	public static function parse($list) {
		$out = array();
		foreach(explode(',', (string)$list) as $p) {
			$p = trim($p);
			if($p !== '' && !in_array($p, $out, true)) $out[] = $p;
		}
		return $out;
	}

	/** Is $name (a host name, or the glob autoconfig.* itself) protected by the list? Same matching as ISPConfig. */
	public static function covered($list, $name, $server_name = '') {
		foreach(self::parse($list) as $pattern) {
			if($pattern == '[server_name]') $pattern = (string)$server_name;
			if($pattern === '') continue;
			if(strcasecmp($pattern, $name) == 0) return true;
			if(strpos($name, '*') === false && fnmatch($pattern, $name, FNM_CASEFOLD)) return true;
		}
		return false;
	}

	/** Wanted patterns the list does not cover. */
	public static function missing($list, $wanted, $server_name = '') {
		$miss = array();
		foreach($wanted as $w) {
			if(!self::covered($list, $w, $server_name)) $miss[] = $w;
		}
		return $miss;
	}

	/** The list with the missing patterns appended, null when nothing is missing. */
	public static function merged($list, $wanted, $server_name = '') {
		$miss = self::missing($list, $wanted, $server_name);
		if(empty($miss)) return null;
		return implode(', ', array_merge(self::parse($list), $miss));
	}

	/** The list without the given patterns (purge), null when unchanged. */
	public static function without($list, $patterns) {
		$items = self::parse($list);
		$kept = array_values(array_filter($items, function($p) use ($patterns) {
			foreach($patterns as $x) if(strcasecmp($p, $x) == 0) return false;
			return true;
		}));
		return count($kept) == count($items) ? null : implode(', ', $kept);
	}

	/** The master database (where the panel keeps the server settings), the local one on the master itself. */
	private static function db() {
		global $app;
		return $app->dbmaster ? $app->dbmaster : $app->db;
	}

	/**
	 * Reads the web settings of this server from the master (where the panel keeps them).
	 * @return array{server_name: string, config: array}|null
	 */
	private static function settings() {
		global $app, $conf;
		$app->uses('ini_parser');
		$rec = self::db()->queryOneRecord("SELECT server_name, config FROM server WHERE server_id = ?", $conf['server_id']);
		if(!$rec) return null;
		$all = $app->ini_parser->parse_ini_string(stripslashes($rec['config']));
		if(!is_array($all)) return null;
		return array('server_name' => $rec['server_name'], 'config' => $all);
	}

	/**
	 * Changes the list in the web settings of this server, through the master and the
	 * datalog like the panel does (other servers get the record by sync).
	 * @param callable $change string list => string|null new list
	 * @return string|null|false the new list, null when nothing changed, false on failure
	 */
	private static function change($change) {
		// two enable runs (cron and an admin) must not race each other on the read-modify-write
		$lock_file = autodiscover_installer::CONF_DIR.'/.denylist.lock';
		$lock = is_dir(autodiscover_installer::CONF_DIR) ? @fopen($lock_file, 'c') : false;
		if($lock) { chmod($lock_file, 0600); flock($lock, LOCK_EX); }
		try {
			return self::changeLocked($change);
		} finally {
			if($lock) { flock($lock, LOCK_UN); fclose($lock); }
		}
	}

	private static function changeLocked($change) {
		global $app, $conf;
		// read right before writing: a panel save in between is kept
		$s = self::settings();
		if($s === null) return false;
		$all = $s['config'];
		$list = isset($all['web'][self::SETTING]) ? $all['web'][self::SETTING] : '';
		$new = $change($list, $s['server_name']);
		if($new === null) return null;
		$all['web'][self::SETTING] = $new;
		// datalogUpdate answers true even when the UPDATE failed (e.g. no right on server.config): read back
		self::db()->datalogUpdate('server', array('config' => $app->ini_parser->get_ini_string($all)), 'server_id', $conf['server_id']);
		$after = self::settings();
		if($after === null || !isset($after['config']['web'][self::SETTING]) || $after['config']['web'][self::SETTING] !== $new) return false;
		return $new;
	}

	/** Puts the wanted patterns on the list. */
	public static function protect($wanted) {
		if(empty($wanted)) return null;
		return self::change(function($list, $server_name) use ($wanted) {
			return self::merged($list, $wanted, $server_name);
		});
	}

	/** Takes the patterns off the list again (purge). */
	public static function release($patterns) {
		if(empty($patterns)) return null;
		return self::change(function($list) use ($patterns) {
			return self::without($list, $patterns);
		});
	}

	/**
	 * State of the list for check: what is wanted, what is missing, whether the purge is on.
	 * @return array{on: bool, wanted: array, missing: array}|null null when the settings cannot be read
	 */
	public static function state($cfg, $hostname) {
		$wanted = self::wanted($cfg, $hostname);
		if(empty($wanted)) return array('on' => false, 'wanted' => array(), 'missing' => array());
		$s = self::settings();
		if($s === null) return null;
		$web = isset($s['config']['web']) ? $s['config']['web'] : array();
		$list = isset($web[self::SETTING]) ? $web[self::SETTING] : '';
		return array(
			'on' => self::purgeOn($web),
			'wanted' => $wanted,
			'missing' => self::missing($list, $wanted, $s['server_name']),
		);
	}

	/** Is the purge on? Exactly like the cron of ISPConfig: a missing or empty value means 'n', anything but 'n' runs. */
	public static function purgeOn($web) {
		return !empty($web['le_auto_cleanup']) && $web['le_auto_cleanup'] != 'n';
	}

	/** Next Update of a CRL from "openssl crl -nextupdate" output as a timestamp, null if absent or unreadable. */
	public static function nextUpdate($text) {
		if(!preg_match('/^nextUpdate=(.+)$/m', (string)$text, $m)) return null;
		$t = strtotime(trim($m[1]));
		return $t === false ? null : $t;
	}

	/** URL of the CRL named in the certificate (crlDistributionPoints), '' if none. */
	public static function crlUrl($pem) {
		$cert = @openssl_x509_parse((string)$pem);
		if(!$cert || empty($cert['extensions']['crlDistributionPoints'])) return '';
		return self::crlUrlFromExtension($cert['extensions']['crlDistributionPoints']);
	}

	/** The first http(s) URI in the text of the extension as PHP returns it. */
	public static function crlUrlFromExtension($text) {
		return preg_match('/URI:(https?:\/\/[^\s,]+)/', (string)$text, $m) ? $m[1] : '';
	}

	/** Is the serial number (hex) listed in the output of "openssl crl -text"? */
	public static function serialInCrlText($text, $serial_hex) {
		$serial = ltrim(strtoupper(preg_replace('/[^0-9a-f]/i', '', (string)$serial_hex)), '0');
		if($serial === '') return false;
		return (bool)preg_match('/^\s*Serial Number:\s*0*'.preg_quote($serial, '/').'\s*$/mi', (string)$text);
	}

	/** All PEM certificate blocks in a string (a chain file holds several). */
	public static function pemBlocks($pem) {
		preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', (string)$pem, $m);
		return $m[0];
	}

	/** Fetches the CRL (DER or PEM) with a short timeout and a size limit; false when it cannot be read. */
	public static function fetch($url) {
		// only the URL the certificate names: no redirects (they could point anywhere, even at
		// this host), no other schemes, and a deadline for the whole transfer (a slow drip
		// must not hold the daily check or an install for hours)
		if(!preg_match('#^https?://#i', (string)$url)) return false;
		if(function_exists('curl_init')) {
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => 0,
				CURLOPT_CONNECTTIMEOUT => self::TIMEOUT, CURLOPT_TIMEOUT => self::TIMEOUT * 2,
				CURLOPT_MAXFILESIZE => self::MAX_BYTES, CURLOPT_USERAGENT => 'ispconfig-autodiscover-check',
			));
			$data = curl_exec($ch);
			$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			curl_close($ch);
			return ($data === false || $data === '' || $code != 200 || strlen($data) >= self::MAX_BYTES) ? false : $data;
		}
		$fh = @fopen($url, 'r', false, stream_context_create(self::fetchOptions()));
		if($fh === false) return false;
		stream_set_timeout($fh, self::TIMEOUT);
		$data = '';
		$deadline = time() + self::TIMEOUT * 2;
		while(!feof($fh) && strlen($data) < self::MAX_BYTES && time() < $deadline) {
			$chunk = fread($fh, 65536);
			if($chunk === false) break;
			$data .= $chunk;
			$meta = stream_get_meta_data($fh);
			if(!empty($meta['timed_out'])) { $data = ''; break; }
		}
		$done = feof($fh);
		fclose($fh);
		return ($data === '' || !$done || strlen($data) >= self::MAX_BYTES) ? false : $data;
	}

	/** Stream context options of fetch(): short timeout, no redirects. */
	public static function fetchOptions() {
		$http = array('timeout' => self::TIMEOUT, 'ignore_errors' => false, 'follow_location' => 0, 'max_redirects' => 0, 'user_agent' => 'ispconfig-autodiscover-check');
		return array('http' => $http, 'https' => $http);
	}

	/**
	 * Revocation state of a certificate according to the CRL of its CA. The CRL is only
	 * believed when its signature verifies against the issuer certificate, which has to be
	 * in the chain ($pem after the leaf, or $issuers): the URL is plain http.
	 * @param callable|null $fetch url => string|false (injectable for tests)
	 * @param string $issuers PEM with the issuer certificate(s) if not part of $pem
	 * @param int|null $now for tests
	 * @return array{state: string, msg: string} state ok, revoked or unknown
	 */
	public static function revocation($pem, $fetch = null, $issuers = '', $now = null) {
		$blocks = self::pemBlocks($pem);
		$cert = empty($blocks) ? false : @openssl_x509_parse($blocks[0]);
		if(!$cert || !isset($cert['serialNumberHex']) || $cert['serialNumberHex'] === '') return array('state' => 'unknown', 'msg' => 'certificate not readable');
		$url = self::crlUrl($blocks[0]);
		if($url == '') return array('state' => 'unknown', 'msg' => 'the certificate names no CRL');
		$chain = array_merge(array_slice($blocks, 1), self::pemBlocks($issuers));
		if(empty($chain)) return array('state' => 'unknown', 'msg' => 'issuer certificate missing in the file, the CRL cannot be verified');
		$data = $fetch ? $fetch($url) : self::fetch($url);
		if($data === false) return array('state' => 'unknown', 'msg' => 'CRL '.$url.' not reachable');
		$tmp = tempnam(sys_get_temp_dir(), 'crl');
		$ca = tempnam(sys_get_temp_dir(), 'crlca');
		file_put_contents($tmp, $data);
		file_put_contents($ca, implode("\n", $chain)."\n");
		// the format follows from the content, error texts differ between OpenSSL versions
		$form = strpos(ltrim($data), '-----BEGIN') === 0 ? 'PEM' : 'DER';
		$text = array();
		exec('openssl crl -inform '.$form.' -in '.escapeshellarg($tmp).' -CAfile '.escapeshellarg($ca).' -noout -nextupdate -text 2>&1', $text, $ret);
		$out = implode("\n", $text);
		$verified = $ret == 0 && strpos($out, 'verify OK') !== false;
		unlink($tmp);
		unlink($ca);
		if(!$verified) return array('state' => 'unknown', 'msg' => 'CRL '.$url.' not verifiable with the issuer certificate (unreadable or wrong signature)');
		// a genuine but old CRL from before a revocation would pass the signature check
		$next = self::nextUpdate($out);
		if($next === null || $next < ($now === null ? time() : $now)) {
			return array('state' => 'unknown', 'msg' => 'CRL '.$url.' is '.($next === null ? 'without Next Update' : 'stale (Next Update '.gmdate('Y-m-d H:i', $next).' UTC)').', an old copy?');
		}
		return self::serialInCrlText($out, $cert['serialNumberHex'])
			? array('state' => 'revoked', 'msg' => 'revoked according to '.$url.' (signature verified)')
			: array('state' => 'ok', 'msg' => 'not revoked ('.$url.')');
	}
}
