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
 * the certificate against it), the port must match.
 * @param array $records result of dns_get_record(..., DNS_SRV)
 */
function autodiscover_eval_srv($records, $target, $port) {
	$found = array();
	foreach($records as $r) {
		if(!isset($r['target'], $r['port'])) continue;
		$t = strtolower(rtrim($r['target'], '.'));
		if($t == strtolower($target) && (int)$r['port'] == (int)$port) {
			return array('state' => 'ok', 'found' => '');
		}
		$found[] = (isset($r['pri']) ? $r['pri'] : 0).' '.(isset($r['weight']) ? $r['weight'] : 0).' '.(int)$r['port'].' '.$t.'.';
	}
	if(empty($found)) return array('state' => 'missing', 'found' => '');
	return array('state' => 'wrong', 'found' => implode(', ', $found));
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
	}
	return $state;
}

/**
 * Zone file lines (names relative to the zone) for everything not ok. Wrong
 * records get a comment, since the old record has to be changed or removed.
 */
function autodiscover_zone_lines($results, $label_change) {
	$lines = array();
	foreach($results as $r) {
		if($r['state'] == 'ok') continue;
		if($r['state'] == 'wrong') $lines[] = '; '.$label_change.' '.$r['name'].': '.$r['found'];
		$lines[] = str_pad($r['name'], 20).'IN '.$r['data'];
	}
	return $lines;
}
