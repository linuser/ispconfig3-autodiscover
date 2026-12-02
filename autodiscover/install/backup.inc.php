<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Backup before install, uninstall and purge ("cli.php ... --no-backup" skips it):
 * ISPConfig directory, the extension's config, web server and PHP-FPM config, and a
 * dump of the local ISPConfig database. Kept in /var/backups/ispconfig-autodiscover
 * (root only, it holds passwords), the newest KEEP are kept.
 */

require_once __DIR__.'/journal.inc.php';
require_once __DIR__.'/installer.php';

class autodiscover_backup {

	const DIR = '/var/backups/ispconfig-autodiscover';
	const KEEP = 5;

	/** What gets archived: everything the extension touches, plus ISPConfig itself. */
	public static function candidates() {
		return array(
			'/usr/local/ispconfig',
			autodiscover_installer::CONF_DIR,
			'/etc/apache2', '/etc/httpd', '/etc/nginx',
			'/etc/php', '/etc/php-fpm.d', '/etc/php-fpm.conf',
			autodiscover_installer::CRON_FILE, autodiscover_installer::CRON_WRAPPER, autodiscover_installer::LOGROTATE,
		);
	}

	/** tar arguments (relative to /, temp files of the panel left out). */
	public static function tarCommand($target, $paths) {
		$cmd = 'tar -czf '.escapeshellarg($target).' --warning=no-file-changed --exclude=usr/local/ispconfig/interface/temp -C /';
		foreach($paths as $p) $cmd .= ' '.escapeshellarg(ltrim($p, '/'));
		return $cmd.' 2>&1';
	}

	/** Backup directories to delete, oldest first, so that $keep remain. */
	public static function expired($dirs, $keep) {
		$dirs = array_values(array_filter($dirs, function($d) { return (bool)preg_match('/^\d{8}-\d{6}$/', basename($d)); }));
		sort($dirs);
		return array_slice($dirs, 0, max(0, count($dirs) - $keep));
	}

	/**
	 * @param array $conf ISPConfig server config ($conf)
	 * @return array{ok: bool, dir: string, message: string}
	 */
	public static function run($conf) {
		$paths = array_values(array_filter(self::candidates(), 'file_exists'));
		if(!is_dir(self::DIR)) mkdir(self::DIR, 0700, true);
		chmod(self::DIR, 0700);

		// Room for it: the archive is gzipped (a fifth is typical), half the raw size plus the dump is plenty
		exec('du -sk '.implode(' ', array_map('escapeshellarg', $paths)).' 2>/dev/null', $du);
		$need = 0;
		foreach($du as $l) $need += (int)$l * 1024;
		$need = (int)($need / 2);
		$free = @disk_free_space(self::DIR);
		if($free !== false && $free < $need + 200 * 1024 * 1024) {
			return array('ok' => false, 'dir' => '', 'message' => 'not enough space in '.self::DIR.' ('.round($free / 1048576).' MB free, about '.round(($need + 200 * 1048576) / 1048576).' MB needed)');
		}

		$dir = self::DIR.'/'.autodiscover_journal::date('Ymd-His');
		if(is_dir($dir)) {
			sleep(1);
			$dir = self::DIR.'/'.autodiscover_journal::date('Ymd-His');
		}
		mkdir($dir, 0700);

		exec(self::tarCommand($dir.'/files.tar.gz', $paths), $out, $ret);
		// 1: a file changed while it was read (logs), still a usable archive
		if($ret > 1) return self::failed($dir, 'tar failed: '.implode(' ', array_slice($out, -3)));

		$db = self::dumpDatabase($conf, $dir.'/'.$conf['db_database'].'.sql.gz');
		if($db !== true) return self::failed($dir, $db);

		file_put_contents($dir.'/README.txt', "Backup of the autodiscover extension, ".autodiscover_journal::date('Y-m-d H:i:s')."\n\n"
			."files.tar.gz        ".implode(', ', $paths)."\n"
			.$conf['db_database'].".sql.gz  dump of the local ISPConfig database\n\n"
			."Restore (as root):\n"
			."  tar -xzf files.tar.gz -C /                          # all files, or name single paths\n"
			."  gunzip < ".$conf['db_database'].".sql.gz | mysql ".$conf['db_database']."\n"
			."  systemctl restart apache2 or nginx, and php-fpm\n");

		foreach(glob($dir.'/*') as $f) chmod($f, 0600);
		foreach(self::expired(glob(self::DIR.'/*', GLOB_ONLYDIR) ?: array(), self::KEEP) as $old) {
			exec('rm -rf '.escapeshellarg($old));
		}
		exec('du -sh '.escapeshellarg($dir).' 2>/dev/null', $size);
		return array('ok' => true, 'dir' => $dir, 'message' => 'backup in '.$dir.' ('.(isset($size[0]) ? preg_split('/\s+/', $size[0])[0] : '?').')');
	}

	/** A half-made backup is removed: it must not count as one of the kept ones. */
	private static function failed($dir, $message) {
		if(strpos($dir, self::DIR.'/') === 0 && preg_match('/^\d{8}-\d{6}$/', basename($dir))) exec('rm -rf '.escapeshellarg($dir));
		return array('ok' => false, 'dir' => '', 'message' => $message);
	}

	/**
	 * mysqldump of the local ISPConfig database; as MySQL root when mysql_clientdb.conf
	 * has it, else as the ISPConfig user (which may not lock tables).
	 * @return true|string error message
	 */
	private static function dumpDatabase($conf, $target) {
		$user = $conf['db_user'];
		$password = $conf['db_password'];
		$host = !empty($conf['db_host']) ? $conf['db_host'] : '';
		$clientdb = '/usr/local/ispconfig/server/lib/mysql_clientdb.conf';
		if(is_readable($clientdb)) {
			$clientdb_host = '';
			$clientdb_user = '';
			$clientdb_password = '';
			include $clientdb;
			if($clientdb_user != '') {
				$user = $clientdb_user;
				$password = $clientdb_password;
				if(!empty($clientdb_host)) $host = $clientdb_host;
			}
		}
		$defaults = tempnam(sys_get_temp_dir(), 'adbak');
		chmod($defaults, 0600);
		$q = function($v) { return '"'.str_replace(array('\\', '"'), array('\\\\', '\\"'), $v).'"'; };
		file_put_contents($defaults, "[client]\nuser=".$q($user)."\npassword=".$q($password)."\n"
			.($host != '' ? 'host='.$q($host)."\n" : '')
			.(!empty($conf['db_port']) ? 'port='.(int)$conf['db_port']."\n" : ''));
		$sql = $target.'.tmp';
		exec('mysqldump --defaults-extra-file='.escapeshellarg($defaults).' --single-transaction --skip-lock-tables --no-tablespaces '
			.escapeshellarg($conf['db_database']).' > '.escapeshellarg($sql).' 2>'.escapeshellarg($sql.'.err'), $out, $ret);
		unlink($defaults);
		$err = trim((string)@file_get_contents($sql.'.err'));
		@unlink($sql.'.err');
		if($ret != 0) {
			@unlink($sql);
			return 'mysqldump failed: '.substr($err, 0, 300);
		}
		exec('gzip -c '.escapeshellarg($sql).' > '.escapeshellarg($target), $out, $ret);
		unlink($sql);
		chmod($target, 0600);
		return $ret == 0 ? true : 'gzip failed';
	}
}
