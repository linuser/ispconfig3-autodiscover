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
		return date('Y-m-d H:i:s', $time === null ? time() : $time).($action != '' ? ' ['.$action.']' : '').' '.str_replace(array("\r", "\n"), ' ', $msg)."\n";
	}

	public static function write($msg) {
		$new = !is_file(self::FILE);
		@file_put_contents(self::FILE, self::line($msg, self::$action), FILE_APPEND | LOCK_EX);
		if($new) @chmod(self::FILE, 0600);
	}
}
