<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Certificate for signing Apple configuration profiles: a Let's Encrypt certificate
 * for public_host with an RSA key of its own (acme.sh keeps it next to the ECC TLS
 * certificate of the same name). The responder's pool group may read this key; the TLS
 * key stays root-only. acme.sh renews it and runs the reload command, which restores
 * the file permissions.
 */

require_once __DIR__.'/acme.inc.php';

class autodiscover_profile_signing {

	const ACME = '/root/.acme.sh/acme.sh';
	const WEBROOT = '/usr/local/ispconfig/interface/acme';

	/** Commands for acme.sh; RSA so every iOS/macOS version can verify the signature. */
	public static function commands($host, $dir, $group) {
		$key = $dir.'/profile.key';
		$reload = 'chgrp '.escapeshellarg($group).' '.escapeshellarg($key).' && chmod 640 '.escapeshellarg($key);
		return array(
			'issue' => escapeshellarg(self::ACME).' --issue --server letsencrypt --keylength 2048 -d '.escapeshellarg($host)
				.' -w '.escapeshellarg(self::WEBROOT).' 2>&1',
			'install' => escapeshellarg(self::ACME).' --install-cert -d '.escapeshellarg($host)
				.' --cert-file '.escapeshellarg($dir.'/profile.crt')
				.' --key-file '.escapeshellarg($key)
				.' --ca-file '.escapeshellarg($dir.'/chain.crt')
				.' --reloadcmd '.escapeshellarg($reload).' 2>&1',
		);
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	public static function run($host, $dir, $group) {
		if(!is_executable(self::ACME)) return array('ok' => false, 'message' => 'acme.sh not found at '.self::ACME);
		// ISPConfig keeps panel and website certificates in acme.sh, as RSA with older acme.sh versions
		if(autodiscover_acme::ownerOf($host, false, array($dir)) == 'foreign') {
			return array('ok' => false, 'message' => 'acme.sh already has an RSA certificate for '.$host.' that is used elsewhere (e.g. the panel); use a public_host of its own');
		}

		if(!is_dir($dir)) mkdir($dir, 0750, true);
		chown($dir, 'root');
		chgrp($dir, $group);
		chmod($dir, 0750);

		$cmd = self::commands($host, $dir, $group);
		// RSA certificates of acme.sh live in /root/.acme.sh/<host>/ (ECC ones in <host>_ecc/)
		if(!is_file('/root/.acme.sh/'.$host.'/'.$host.'.cer')) {
			exec($cmd['issue'], $out, $ret);
			if($ret != 0) return array('ok' => false, 'message' => 'acme.sh --issue failed: '.implode(' ', array_slice($out, -5)));
		}
		exec($cmd['install'], $out2, $ret2);
		if($ret2 != 0) return array('ok' => false, 'message' => 'acme.sh --install-cert failed: '.implode(' ', array_slice($out2, -5)));
		foreach(array('profile.crt', 'chain.crt') as $f) {
			chgrp($dir.'/'.$f, $group);
			chmod($dir.'/'.$f, 0640);
		}
		return array('ok' => true, 'message' => 'signing certificate for '.$host.' installed in '.$dir);
	}
}
