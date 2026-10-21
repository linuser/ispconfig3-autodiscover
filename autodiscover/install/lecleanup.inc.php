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
	const TIMEOUT = 15;

	/** Patterns the list needs for the certificates this extension keeps in acme.sh. */
	public static function wanted($cfg, $hostname) {
		$want = array();
		$public_host = isset($cfg['public_host']) ? strtolower(trim((string)$cfg['public_host'])) : '';
		// TLS certificate of an own public_host; the signing certificate (RSA) is for public_host in any case
		if($public_host != '' && (strtolower($hostname) != $public_host || !empty($cfg['profile_signing']))) $want[] = $public_host;
		if(!empty($cfg['autoconfig_tls'])) $want[] = 'autoconfig.*';
		return $want;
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

	/**
	 * Reads the web settings of this server from the master (where the panel keeps them).
	 * @return array{server_name: string, config: array}|null
	 */
	private static function settings() {
		global $app, $conf;
		$app->uses('ini_parser');
		$db = $app->dbmaster ? $app->dbmaster : $app->db;
		$rec = $db->queryOneRecord("SELECT server_name, config FROM server WHERE server_id = ?", $conf['server_id']);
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
		global $app, $conf;
		$s = self::settings();
		if($s === null) return false;
		$all = $s['config'];
		$list = isset($all['web'][self::SETTING]) ? $all['web'][self::SETTING] : '';
		$new = $change($list, $s['server_name']);
		if($new === null) return null;
		$all['web'][self::SETTING] = $new;
		$db = $app->dbmaster ? $app->dbmaster : $app->db;
		$db->datalogUpdate('server', array('config' => $app->ini_parser->get_ini_string($all)), 'server_id', $conf['server_id']);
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
		$s = self::settings();
		if($s === null) return null;
		$web = isset($s['config']['web']) ? $s['config']['web'] : array();
		$list = isset($web[self::SETTING]) ? $web[self::SETTING] : '';
		return array(
			// default of ISPConfig: on
			'on' => !isset($web['le_auto_cleanup']) || $web['le_auto_cleanup'] != 'n',
			'wanted' => $wanted,
			'missing' => self::missing($list, $wanted, $s['server_name']),
		);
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

	/** Fetches the CRL (DER or PEM) with a short timeout; false when it cannot be read. */
	public static function fetch($url) {
		$ctx = stream_context_create(array('http' => array('timeout' => self::TIMEOUT, 'ignore_errors' => false), 'https' => array('timeout' => self::TIMEOUT)));
		$data = @file_get_contents($url, false, $ctx);
		return ($data === false || $data === '') ? false : $data;
	}

	/**
	 * Revocation state of a certificate according to the CRL of its CA.
	 * @param callable|null $fetch url => string|false (injectable for tests)
	 * @return array{state: string, msg: string} state ok, revoked or unknown
	 */
	public static function revocation($pem, $fetch = null) {
		$cert = @openssl_x509_parse((string)$pem);
		if(!$cert || !isset($cert['serialNumberHex']) || $cert['serialNumberHex'] === '') return array('state' => 'unknown', 'msg' => 'certificate not readable');
		$url = self::crlUrl($pem);
		if($url == '') return array('state' => 'unknown', 'msg' => 'the certificate names no CRL');
		$data = $fetch ? $fetch($url) : self::fetch($url);
		if($data === false) return array('state' => 'unknown', 'msg' => 'CRL '.$url.' not reachable');
		$tmp = tempnam(sys_get_temp_dir(), 'crl');
		file_put_contents($tmp, $data);
		$text = array();
		foreach(array('DER', 'PEM') as $form) {
			exec('openssl crl -inform '.$form.' -noout -text -in '.escapeshellarg($tmp).' 2>/dev/null', $text, $ret);
			if($ret == 0) break;
		}
		unlink($tmp);
		if($ret != 0) return array('state' => 'unknown', 'msg' => 'CRL '.$url.' not readable by openssl');
		return self::serialInCrlText(implode("\n", $text), $cert['serialNumberHex'])
			? array('state' => 'revoked', 'msg' => 'revoked according to '.$url)
			: array('state' => 'ok', 'msg' => 'not revoked ('.$url.')');
	}
}
