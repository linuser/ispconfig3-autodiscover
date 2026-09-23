<?php

/*
 * Lists the DNS records each mail domain needs and checks whether they exist.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('autodiscover');
if(!$app->auth->is_admin()) die('only allowed for administrators.');

$app->uses('tpl,getconf');

$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/records.htm');

$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_records.lng';
if(!is_file($lng_file)) $lng_file = 'lib/lang/en_records.lng';
include $lng_file;
$app->tpl->setVar($wb);

// Written by the installer, readable by the panel (the full config holds the API password)
$public = json_decode((string)@file_get_contents('/etc/ispconfig-autodiscover/public.json'), true);
$public_host = is_array($public) && isset($public['public_host']) ? (string)$public['public_host'] : '';
$mail_hosts = is_array($public) && isset($public['mail_hosts']) && is_array($public['mail_hosts']) ? $public['mail_hosts'] : array();
$app->tpl->setVar('configured', $public_host != '' ? 1 : 0);

$rows = array();
if($public_host != '') {
	$public_ips = autodiscover_ips($public_host);
	$domains = $app->db->queryAllRecords("SELECT domain, server_id FROM mail_domain WHERE active = 'y' ORDER BY domain");
	$hosts = array();

	foreach($domains as $d) {
		$sid = $d['server_id'];
		if(!isset($hosts[$sid])) {
			$server = $app->getconf->get_server_config($sid, 'server');
			$hosts[$sid] = isset($mail_hosts[$server['hostname']]) ? $mail_hosts[$server['hostname']] : $server['hostname'];
		}
		$domain = $d['domain'];
		$mailhost = $hosts[$sid];

		$srv = @dns_get_record('_autodiscover._tcp.'.$domain, DNS_SRV) ?: array();
		$srv_ok = false;
		foreach($srv as $r) {
			if(strcasecmp(rtrim($r['target'], '.'), $public_host) == 0) $srv_ok = true;
		}
		$ac_ips = autodiscover_ips('autoconfig.'.$domain);
		$ac_ok = !empty($ac_ips) && !array_diff($ac_ips, $public_ips);

		$records = array(
			array('rr' => "_autodiscover._tcp.$domain. SRV 0 0 443 $public_host.", 'ok' => $srv_ok),
			array('rr' => "autoconfig.$domain. CNAME $public_host.", 'ok' => $ac_ok),
			array('rr' => "_imaps._tcp.$domain. SRV 0 1 993 $mailhost.", 'ok' => null),
			array('rr' => "_submissions._tcp.$domain. SRV 0 1 465 $mailhost.", 'ok' => null),
			array('rr' => "_submission._tcp.$domain. SRV 0 1 587 $mailhost.", 'ok' => null),
		);
		$lines = array();
		foreach($records as $r) {
			$state = $r['ok'] === null ? '' : ($r['ok'] ? ' ✔' : ' ✘');
			$lines[] = $app->functions->htmlentities($r['rr']).$state;
		}
		$rows[] = array(
			'domain' => $app->functions->htmlentities($domain),
			'records' => implode('<br>', $lines),
			'ok' => ($srv_ok && $ac_ok) ? 1 : 0,
		);
	}
}
$app->tpl->setLoop('records', $rows);

$app->tpl_defaults();
$app->tpl->pparse();

function autodiscover_ips($host) {
	$ips = array();
	foreach((@dns_get_record($host, DNS_A | DNS_AAAA) ?: array()) as $r) {
		$ips[] = isset($r['ip']) ? $r['ip'] : $r['ipv6'];
	}
	sort($ips);
	return $ips;
}
