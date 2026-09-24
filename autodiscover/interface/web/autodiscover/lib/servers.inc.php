<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Multiserver status for the info page: have the other web servers taken over their
 * API credentials from the master (install/provision.inc.php)? Pure, see tests/run.php.
 */

/**
 * @param array|false $row  row of autodiscover_provision for the server
 * @param bool $user_exists remote user autodiscover_s<id> exists
 * @return string taken | waiting | requested | user_missing | manual | none
 */
function autodiscover_server_state($row, $user_exists) {
	if($row) {
		if($row['api_password'] !== '') return 'waiting';
		if((int)$row['picked_up'] === 0) return 'requested';
		return $user_exists ? 'taken' : 'user_missing';
	}
	// set up by hand or before the table existed
	return $user_exists ? 'manual' : 'none';
}
