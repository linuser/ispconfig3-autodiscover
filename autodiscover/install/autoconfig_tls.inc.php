<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * One Let's Encrypt certificate for autoconfig.<domain> (and, with autodiscover_tls,
 * autodiscover.<domain>) of all mail domains with
 * mailboxes, so clients can fetch the autoconfig over HTTPS (Thunderbird for
 * Android only trusts settings from HTTPS or from DNSSEC-signed MX lookups).
 *
 * Only names whose DNS points to this server go into the certificate, otherwise
 * Let's Encrypt refuses the whole order. The certificate is only issued again
 * when the set of names changes; renewals are done by the acme.sh cron.
 *
 * Static helpers are pure and covered by tests/run.php; run() does the work
 * (called by "cli.php certs" and a daily cron job).
 */

require_once __DIR__.'/acme.inc.php';

class autodiscover_autoconfig_tls {

	const ACME = autodiscover_acme::BIN;
	const WEBROOT = autodiscover_acme::WEBROOT;
	// Let's Encrypt allows 100 names per certificate
	const MAX_NAMES = 100;

	/**
	 * The host-name prefixes the shared certificate covers: autoconfig (Thunderbird) always,
	 * autodiscover (Outlook on the customer's own name, no redirect prompt) with autodiscover_tls.
	 */
	public static function prefixes($cfg) {
		$p = array();
		if(!empty($cfg['autoconfig_tls'])) $p[] = 'autoconfig';
		if(!empty($cfg['autodiscover_tls'])) $p[] = 'autodiscover';
		return $p;
	}

	/**
	 * <prefix>.<domain> for every active mail domain with mailboxes of its own
	 * (alias domains have none).
	 * @param array $domains     list of domain names (active mail domains)
	 * @param array $mailboxes   domain => number of mailboxes
	 * @param array $prefixes    see prefixes()
	 * @param string $exclude    public_host: it has a certificate and vhost of its own, a second
	 *                           copy would make nginx/apache report a conflicting server name
	 * @return array sorted, unique host names
	 */
	public static function wantedNames($domains, $mailboxes, $prefixes = array('autoconfig'), $exclude = '') {
		$names = array();
		$exclude = strtolower($exclude);
		foreach($domains as $domain) {
			$domain = strtolower($domain);
			if(empty($mailboxes[$domain])) continue;
			foreach($prefixes as $prefix) {
				if($prefix.'.'.$domain !== $exclude) $names[] = $prefix.'.'.$domain;
			}
		}
		$names = array_values(array_unique($names));
		sort($names);
		return $names;
	}

	/**
	 * Keeps the certificate under MAX_NAMES without splitting a domain: with two prefixes a plain
	 * alphabetical cut would drop every autodiscover.* name first ("autoconfig" sorts before it).
	 * Domains are taken in alphabetical order, all names of a domain or none.
	 * @return array{names: array, dropped: int} dropped = domains left out
	 */
	public static function capNames($names, $max = self::MAX_NAMES) {
		$by_domain = array();
		foreach($names as $n) {
			$by_domain[substr($n, strpos($n, '.') + 1)][] = $n;
		}
		ksort($by_domain);
		$kept = array();
		$dropped = 0;
		foreach($by_domain as $list) {
			if(count($kept) + count($list) > $max) { $dropped++; continue; }
			foreach($list as $n) $kept[] = $n;
		}
		sort($kept);
		return array('names' => $kept, 'dropped' => $dropped);
	}

	/**
	 * Names that resolve only to addresses of this server (all A/AAAA records).
	 * @param callable $resolve host => list of IP addresses
	 */
	public static function pointingHere($names, $resolve, $server_ips) {
		$here = array();
		foreach($names as $name) {
			$ips = $resolve($name);
			if(!empty($ips) && !array_diff($ips, $server_ips)) $here[] = $name;
		}
		return $here;
	}

	// written after a new certificate until enable has rewritten the vhost (names in the TLS block)
	const PENDING = 'autoconfig.pending';

	// Issues per window before a changed name set has to wait (Let's Encrypt: 50 per registered domain and week)
	const MAX_ISSUES = 5;
	const ISSUE_WINDOW_DAYS = 7;

	/** Timestamps from the autoconfig.issued file (one per line). */
	public static function issueTimes($text) {
		$t = array();
		foreach(preg_split('/\s+/', trim((string)$text)) as $v) if(ctype_digit($v)) $t[] = (int)$v;
		return $t;
	}

	/** Timestamps inside the window. */
	public static function recentIssues($times, $now) {
		return array_values(array_filter($times, function($t) use ($now) { return $t > $now - self::ISSUE_WINDOW_DAYS * 86400; }));
	}

	/** May another certificate be issued now? */
	public static function reissueAllowed($times, $now) {
		return count(self::recentIssues($times, $now)) < self::MAX_ISSUES;
	}

	/** DNS names in a PEM certificate (SAN, else CN), lowercase and sorted. */
	public static function certNames($pem) {
		$cert = @openssl_x509_parse($pem);
		if(!$cert) return array();
		$names = array();
		if(!empty($cert['extensions']['subjectAltName'])) {
			foreach(explode(',', $cert['extensions']['subjectAltName']) as $san) {
				$san = trim($san);
				if(stripos($san, 'DNS:') === 0) $names[] = strtolower(substr($san, 4));
			}
		} elseif(!empty($cert['subject']['CN'])) {
			$names[] = strtolower($cert['subject']['CN']);
		}
		sort($names);
		return $names;
	}

	/** acme.sh issue command for the names; the first name identifies the certificate in acme.sh. */
	public static function issueCommand($names) {
		// ECDSA explicitly: older acme.sh defaults to RSA, and --install-cert --ecc would then find nothing.
		// P-384 as Let's Encrypt recommends; acme.sh 3.1.8+ refuses ec-256 without --force (ISPConfig
		// 3.3.3p3 moved to ec-384 for the same reason) and moves an old P-256 key to P-384 at renewal.
		$cmd = escapeshellarg(self::ACME).' --issue --force --server letsencrypt --keylength ec-384 -w '.escapeshellarg(self::WEBROOT);
		foreach($names as $name) $cmd .= ' -d '.escapeshellarg($name);
		return $cmd.' 2>&1';
	}

	public static function installCommand($main, $cert, $key, $reload) {
		return escapeshellarg(self::ACME).' --install-cert --ecc -d '.escapeshellarg($main)
			.' --fullchain-file '.escapeshellarg($cert).' --key-file '.escapeshellarg($key)
			.' --reloadcmd '.escapeshellarg($reload).' 2>&1';
	}

	/**
	 * vhost block serving the autoconfig path over HTTPS for exactly these names.
	 * @param string $type nginx or apache
	 * @param array $vars {ROOT}, {FPM_SOCKET}, and for apache the PHP handler placeholders
	 */
	public static function vhostBlock($type, $names, $cert, $key, $vars) {
		// One server block per prefix: autoconfig.* answers only the Thunderbird paths,
		// autodiscover.* only the Outlook paths
		$paths = array(
			'autoconfig' => '^/(mail/config-v1\\.1\\.xml|\\.well-known/autoconfig/mail/config-v1\\.1\\.xml)$',
			'autodiscover' => '^/autodiscover/autodiscover\\.(xml|json(/.*)?)$',
		);
		$out = '';
		foreach($paths as $prefix => $path) {
			// The names end up in the web server config: host names only (label and TLD rules as in
			// AutodiscoverResponder::email(); the responder runs elsewhere, so the pattern is repeated)
			$mine = array_values(array_filter($names, function($n) use ($prefix) {
				return (bool)preg_match('/^'.$prefix.'\.([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $n);
			}));
			if(!empty($mine)) $out .= self::block($type, $prefix, $mine, $path, $cert, $key, $vars);
		}
		return $out;
	}

	private static function block($type, $prefix, $names, $path, $cert, $key, $vars) {
		if($type == 'nginx') {
			$block = "\n# ".$prefix.".<domain> over HTTPS, names from the certificate (cli.php certs)\n"
				."server {\n"
				."\tlisten 443 ssl;\n"
				."\tlisten [::]:443 ssl;\n"
				."\tserver_name ".implode(' ', $names).";\n\n"
				."\tssl_certificate ".$cert.";\n"
				."\tssl_certificate_key ".$key.";\n"
				."\tssl_protocols TLSv1.2 TLSv1.3;\n"
				."\tadd_header Strict-Transport-Security \"max-age=31536000\" always;\n\n"
				."\tlocation ~* ".$path." {\n"
				."\t\tinclude fastcgi_params;\n"
				."\t\tfastcgi_param SCRIPT_FILENAME {ROOT}/index.php;\n"
				."\t\tfastcgi_param HTTPS on;\n"
				."\t\tfastcgi_pass unix:{FPM_SOCKET};\n"
				."\t}\n\n"
				."\tlocation / {\n"
				."\t\treturn 404;\n"
				."\t}\n"
				."}\n";
		} else {
			$first = array_shift($names);
			$block = "\n# ".$prefix.".<domain> over HTTPS, names from the certificate (cli.php certs)\n"
				."<IfModule mod_ssl.c>\n"
				."<VirtualHost *:443>\n"
				."\tServerName ".$first."\n"
				.(!empty($names) ? "\tServerAlias ".implode(' ', $names)."\n" : '')
				."\tDocumentRoot {ROOT}\n\n"
				."\tSSLEngine On\n"
				."\tSSLProtocol All -SSLv3 -TLSv1 -TLSv1.1\n"
				."\tSSLCertificateFile ".$cert."\n"
				."\tSSLCertificateKeyFile ".$key."\n"
				."\t<IfModule mod_headers.c>\n\t\tHeader always set Strict-Transport-Security \"max-age=31536000\"\n\t</IfModule>\n\n"
				."\t<Directory {ROOT}>\n"
				."\t\tOptions -Indexes{EXEC_CGI}\n"
				."\t\tAllowOverride None\n"
				."\t\tRequire all granted\n"
				."{PHP_HANDLER_DIR}\n"
				."\t</Directory>\n"
				."{PHP_HANDLER_VHOST}\n\n"
				."\tRewriteEngine On\n"
				."\tRewriteCond %{REQUEST_URI} !".$path." [NC]\n"
				."\tRewriteRule ^ - [R=404,L]\n"
				."\tRewriteRule ^ /index.php [L]\n"
				."</VirtualHost>\n"
				."</IfModule>\n";
		}
		return strtr($block, $vars);
	}

	/**
	 * Which names the shared certificate should hold right now: wanted (mail domains with mailboxes,
	 * public_host left out), of those the ones pointing to this server, capped per domain.
	 * @param callable|null $resolve host => sorted IPs (tests inject one; default: DNS)
	 * @return array{names: array, dropped: int, server_ips: array}
	 */
	public static function coverage($db, $public_host, $prefixes, $resolve = null) {
		$domains = array();
		foreach($db->queryAllRecords("SELECT domain FROM mail_domain WHERE active = 'y'") as $r) $domains[] = $r['domain'];
		$mailboxes = array();
		foreach($db->queryAllRecords("SELECT SUBSTRING_INDEX(email, '@', -1) AS domain, COUNT(*) AS cnt FROM mail_user GROUP BY 1") as $r) {
			$mailboxes[strtolower($r['domain'])] = (int)$r['cnt'];
		}
		if($resolve === null) {
			$resolve = function($host) {
				$ips = array();
				foreach((@dns_get_record($host, DNS_A | DNS_AAAA) ?: array()) as $r) {
					$ips[] = isset($r['ip']) ? $r['ip'] : $r['ipv6'];
				}
				sort($ips);
				return $ips;
			};
		}
		$server_ips = $resolve($public_host);
		$here = self::pointingHere(self::wantedNames($domains, $mailboxes, $prefixes, $public_host), $resolve, $server_ips);
		$cap = self::capNames($here);
		return array('names' => $cap['names'], 'dropped' => $cap['dropped'], 'server_ips' => $server_ips);
	}

	/**
	 * Check line for the daily run: does the certificate hold every name that points here?
	 * @return array{level: string, message: string}
	 */
	public static function coverageState($wanted, $current, $dropped) {
		$missing = array_values(array_diff($wanted, $current));
		$msg = 'shared certificate: '.count($current).' names, '.count($wanted).' point to this server';
		if(empty($missing) && $dropped == 0) {
			return array('level' => 'ok', 'message' => $msg.(empty($wanted) ? ' (none yet)' : ', all covered'));
		}
		if(!empty($missing)) {
			$msg .= '; not in the certificate yet: '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ', +'.(count($missing) - 5) : '')
				.' (joins with the next daily certs run, or now: "cli.php certs"; until then clients get a certificate error on it)';
		}
		if($dropped > 0) $msg .= '; '.$dropped.' domains over the '.self::MAX_NAMES.'-name limit stay on the SRV/HTTP way';
		return array('level' => 'warn', 'message' => $msg);
	}

	/**
	 * Brings the certificate in line with the mail domains.
	 * @return array{changed: bool, ok: bool, names: array, message: string} ok = nothing went wrong (unchanged is fine)
	 */
	public static function run($db, $public_host, $ssl_dir, $reload_cmd, $prefixes = array('autoconfig')) {
		if(!is_executable(self::ACME)) {
			return array('changed' => false, 'ok' => false, 'names' => array(), 'message' => 'acme.sh not found at '.self::ACME);
		}

		$cap = self::coverage($db, $public_host, $prefixes);
		$names = $cap['names'];
		// Let's Encrypt allows 100 names per certificate; the ones over the limit are reported, not silently lost
		$over = $cap['dropped'] > 0 ? ' ('.$cap['dropped'].' domains over the '.self::MAX_NAMES.'-name limit left out)' : '';

		$cert = $ssl_dir.'/autoconfig.crt';
		$key = $ssl_dir.'/autoconfig.key';
		$main_file = $ssl_dir.'/autoconfig.main';
		$current = is_file($cert) ? self::certNames(file_get_contents($cert)) : array();

		if($names == $current) {
			return array('changed' => false, 'ok' => $over == '', 'names' => $names, 'message' => 'certificate up to date ('.count($names).' names)'.$over);
		}
		if(empty($names)) {
			return array('changed' => false, 'ok' => true, 'names' => $current, 'message' => 'no '.implode('/', $prefixes).'.<domain> points to this server yet');
		}

		// acme.sh keys the certificate by its first name; drop the old entry if that one is gone
		$old_main = is_file($main_file) ? trim(file_get_contents($main_file)) : '';
		$main = in_array($old_main, $names, true) ? $old_main : $names[0];
		// An autoconfig.<domain> (or autodiscover.<domain>) website in ISPConfig has an acme.sh entry of the same name
		if(autodiscover_acme::ownerOf($main, true, array($ssl_dir)) == 'foreign') {
			return array('changed' => false, 'ok' => false, 'names' => $current, 'message' => 'acme.sh already has a certificate for '.$main.' that is used elsewhere (a website?), not issued');
		}
		$ordered = array_merge(array($main), array_values(array_diff($names, array($main))));

		// Every change of the name set means acme.sh --issue --force; a client adding and
		// removing mail domains must not burn the Let's Encrypt limits for everyone
		$log_file = $ssl_dir.'/autoconfig.issued';
		$issued = self::issueTimes(is_file($log_file) ? file_get_contents($log_file) : '');
		if(!self::reissueAllowed($issued, time())) {
			return array('changed' => false, 'ok' => true, 'names' => $current, 'message' => 'names changed, but '.self::MAX_ISSUES.' certificates were issued in the last '.self::ISSUE_WINDOW_DAYS.' days: postponed (Let\'s Encrypt limits)');
		}

		exec(self::issueCommand($ordered), $out, $ret);
		if($ret != 0) {
			return array('changed' => false, 'ok' => false, 'names' => $current, 'message' => 'acme.sh --issue failed: '.implode(' ', array_slice($out, -5)));
		}
		if(!is_dir($ssl_dir)) mkdir($ssl_dir, 0700, true);
		exec(self::installCommand($main, $cert, $key, $reload_cmd), $out2, $ret2);
		if($ret2 != 0) {
			return array('changed' => false, 'ok' => false, 'names' => $current, 'message' => 'acme.sh --install-cert failed: '.implode(' ', array_slice($out2, -5)));
		}
		file_put_contents($main_file, $main."\n");
		file_put_contents($log_file, implode("\n", self::recentIssues(array_merge($issued, array(time())), time()))."\n");
		// the vhost still names the old set: enable rewrites it and clears this marker; if that fails,
		// the next certs run finds the certificate up to date but the marker still there and tries again
		file_put_contents($ssl_dir.'/'.self::PENDING, date('c')."\n");
		// only now the old acme.sh entry may go: the certificate on disk had kept renewing under it
		if($old_main != '' && $old_main != $main && autodiscover_acme::ownerOf($old_main, true, array($ssl_dir)) == 'ours') {
			exec(escapeshellarg(self::ACME).' --remove --ecc -d '.escapeshellarg($old_main).' 2>&1');
		}
		return array('changed' => true, 'ok' => $over == '', 'names' => $names, 'message' => 'certificate issued for '.count($names).' names'.$over);
	}
}
