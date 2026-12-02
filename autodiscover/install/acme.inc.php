<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * acme.sh keeps one entry per first domain name and key type (<domain>/ for RSA,
 * <domain>_ecc/ for ECC). ISPConfig uses the same acme.sh for the panel and the
 * websites (RSA with older acme.sh versions), so an entry of the same name may
 * belong to ISPConfig. Entries are only issued over or removed when their key is
 * installed into a directory of this extension.
 */

class autodiscover_acme {

	const HOME = '/root/.acme.sh';
	const BIN = self::HOME.'/acme.sh';
	// http-01 challenges: the panel vhost serves /.well-known/acme-challenge from here
	const WEBROOT = '/usr/local/ispconfig/interface/acme';

	public static function confPath($domain, $ecc) {
		return self::HOME.'/'.$domain.($ecc ? '_ecc' : '').'/'.$domain.'.conf';
	}

	/** Le_RealKeyPath of an acme.sh domain conf ('' when not installed anywhere). */
	public static function keyPath($conf) {
		return preg_match("/^Le_RealKeyPath='([^']*)'\$/m", (string)$conf, $m) ? $m[1] : '';
	}

	/**
	 * 'none' (no entry), 'ours' (key installed into one of $dirs) or 'foreign'.
	 * @param string|false $conf content of the domain conf, false when missing
	 */
	public static function owner($conf, $dirs) {
		if($conf === false) return 'none';
		$key = self::keyPath($conf);
		foreach($dirs as $dir) {
			if($key !== '' && strpos($key, rtrim($dir, '/').'/') === 0 && strpos($key, '/../') === false) return 'ours';
		}
		return 'foreign';
	}

	public static function ownerOf($domain, $ecc, $dirs) {
		return self::owner(@file_get_contents(self::confPath($domain, $ecc)), $dirs);
	}
}
