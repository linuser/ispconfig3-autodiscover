<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * What the installer did, step by step: /var/log/ispconfig-autodiscover.log (root only).
 * ISPConfig's own log keeps only errors by default (log_priority 2), this one keeps
 * every change the extension makes to the server.
 */

class autodiscover_journal {

	const FILE = '/var/log/ispconfig-autodiscover.log';

	/** Current action, set by cli.php (install, enable, purge, ...) or the framework call. */
	public static $action = '';

	public static function line($msg, $action = '', $time = null) {
		return self::date('Y-m-d H:i:s', $time).($action != '' ? ' ['.$action.']' : '').' '.str_replace(array("\r", "\n"), ' ', $msg)."\n";
	}

	/**
	 * Local time of the server. PHP on the command line often has no timezone set and
	 * falls back to UTC, while logs and file times of the system use local time.
	 */
	public static function date($format, $time = null) {
		$d = new DateTime('@'.($time === null ? time() : (int)$time));
		$tz = self::systemTimezone();
		if($tz !== null) $d->setTimezone(new DateTimeZone($tz));
		return $d->format($format);
	}

	/** Timezone of the system (/etc/timezone, else the target of /etc/localtime), null if unknown. */
	public static function systemTimezone($etc_timezone = '/etc/timezone', $localtime = '/etc/localtime') {
		$candidates = array(trim((string)@file_get_contents($etc_timezone)));
		$link = @readlink($localtime);
		if($link !== false && preg_match('#zoneinfo/(.+)$#', $link, $m)) $candidates[] = $m[1];
		foreach($candidates as $tz) {
			if($tz != '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) return $tz;
		}
		return null;
	}

	public static function write($msg) {
		$new = !is_file(self::FILE);
		@file_put_contents(self::FILE, self::line($msg, self::$action), FILE_APPEND | LOCK_EX);
		if($new) @chmod(self::FILE, 0600);
	}
}
