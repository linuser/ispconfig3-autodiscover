<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Evaluation of the autodiscover DNS records. Pure functions on the results of
 * dns_get_record(), so they can be tested without DNS.
 *
 * State per record:
 *   ok      points to this server (right target and port)
 *   wrong   exists, but points elsewhere; 'found' says where
 *   missing does not exist
 */

/**
 * SRV record: the target must be exactly the expected host name (clients check
 * the certificate against it), the port must match. Clients use the lowest priority
 * first (RFC 2782), so only that group counts: a leftover "0 0 443 autodiscover.outlook.com"
 * next to our record with priority 10 sends Outlook to Microsoft.
 * @param array $records result of dns_get_record(..., DNS_SRV)
 */
function autodiscover_eval_srv($records, $target, $port) {
	$rows = array();
	foreach($records as $r) {
		if(!isset($r['target'], $r['port'])) continue;
		$t = strtolower(rtrim($r['target'], '.'));
		$rows[] = array(
			'pri' => isset($r['pri']) ? (int)$r['pri'] : 0,
			'text' => (isset($r['pri']) ? (int)$r['pri'] : 0).' '.(isset($r['weight']) ? (int)$r['weight'] : 0).' '.(int)$r['port'].' '.$t.'.',
			'ok' => $t == strtolower($target) && (int)$r['port'] == (int)$port,
		);
	}
	if(empty($rows)) return array('state' => 'missing', 'found' => '');
	$lowest = min(array_map(function($r) { return $r['pri']; }, $rows));
	$first = array_filter($rows, function($r) use ($lowest) { return $r['pri'] == $lowest; });
	$all_ok = count(array_filter($first, function($r) { return $r['ok']; })) == count($first);
	if($all_ok) return array('state' => 'ok', 'found' => '');
	return array('state' => 'wrong', 'found' => implode(', ', array_map(function($r) { return $r['text']; }, $rows)));
}

/**
 * autoconfig.<domain>: the certificate (autoconfig_tls) is for autoconfig.<domain> itself, so any target name is fine as long as it
 * resolves to the addresses of the public host (CNAME or A/AAAA).
 * @param array $ips addresses autoconfig.<domain> resolves to
 * @param array $public_ips addresses of the public host
 * @param string $cname CNAME target, if any (only for the message)
 */
function autodiscover_eval_host($ips, $public_ips, $cname = '') {
	if(empty($ips)) return array('state' => 'missing', 'found' => '');
	if(!empty($public_ips) && !array_diff($ips, $public_ips)) return array('state' => 'ok', 'found' => '');
	return array('state' => 'wrong', 'found' => ($cname != '' ? rtrim($cname, '.').'. → ' : '').implode(', ', $ips));
}

/** Overall state of a domain from its required records: ok, wrong or missing. */
function autodiscover_domain_state($results) {
	$state = 'ok';
	foreach($results as $r) {
		if(!$r['required']) continue;
		if($r['state'] == 'wrong') return 'wrong';
		if($r['state'] == 'missing') $state = 'missing';
		if($r['state'] == 'pending' && $state == 'ok') $state = 'pending';
	}
	return $state;
}

/**
 * Turns an "ok" autoconfig/autodiscover record into "pending" when the shared certificate is meant to
 * cover <name>.<domain> but does not yet (it joins with the next "cli.php certs" run). public_host
 * has a certificate of its own and is never part of the shared one.
 * @param array $tls autoconfig_tls from public.json: enabled, prefixes, names
 */
function autodiscover_mark_cert_pending($results, $domain, $public_host, $tls) {
	if(empty($tls['enabled']) || empty($tls['prefixes']) || !is_array($tls['prefixes'])) return $results;
	$names = isset($tls['names']) && is_array($tls['names']) ? $tls['names'] : array();
	foreach($results as $i => $r) {
		if($r['state'] != 'ok' || !in_array($r['name'], $tls['prefixes'], true)) continue;
		$host = $r['name'].'.'.strtolower($domain);
		if($host === strtolower($public_host)) continue;
		if(!in_array($host, $names, true)) $results[$i]['state'] = 'pending';
	}
	return $results;
}

/**
 * Zone file lines (names relative to the zone) for everything not ok. Wrong
 * records get a comment, since the old record has to be changed or removed.
 */
function autodiscover_zone_lines($results, $label_change) {
	$lines = array();
	foreach($results as $r) {
		// pending = DNS is right already, only the certificate lags: nothing to copy
		if($r['state'] == 'ok' || $r['state'] == 'pending') continue;
		if($r['state'] == 'wrong') $lines[] = '; '.$label_change.' '.$r['name'].': '.$r['found'];
		$lines[] = str_pad($r['name'], 20).'IN '.$r['data'];
	}
	return $lines;
}
