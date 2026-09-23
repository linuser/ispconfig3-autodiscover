<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Shows what the responder returns for an address, requested the way the
 * client does it, but locally on this server.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('autodiscover');
if(!$app->auth->is_admin()) die('only allowed for administrators.');

$app->uses('tpl');

$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/preview.htm');

$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_preview.lng';
if(!is_file($lng_file)) $lng_file = 'lib/lang/en_preview.lng';
include $lng_file;
$app->tpl->setVar($wb);

$h = function($s) use ($app) { return $app->functions->htmlentities((string)$s); };

$public = json_decode((string)@file_get_contents('/etc/ispconfig-autodiscover/public.json'), true);
$public_host = is_array($public) && isset($public['public_host']) ? (string)$public['public_host'] : '';

// Input: form (POST) or link from the DNS page (?domain=)
$email = '';
if(isset($_POST['email']) && is_string($_POST['email'])) {
	$email = trim($_POST['email']);
} elseif(isset($_GET['domain']) && is_string($_GET['domain']) && preg_match('/^[a-z0-9.-]{1,253}$/i', $_GET['domain'])) {
	// Link from the DNS page: use a mailbox that exists (the responder only answers for those);
	// for an alias domain one of the target domain, with the alias domain as address
	$domain = strtolower($_GET['domain']);
	$alias = $app->db->queryOneRecord("SELECT destination FROM mail_forwarding WHERE source = ? AND type = 'aliasdomain' AND active = 'y'", '@'.$domain);
	$target = $alias ? strtolower(ltrim($alias['destination'], '@')) : $domain;
	$mailbox = $app->db->queryOneRecord("SELECT email FROM mail_user WHERE email LIKE ? ORDER BY email LIMIT 1", '%@'.addcslashes($target, '%_\\'));
	if($mailbox) $email = substr($mailbox['email'], 0, strrpos($mailbox['email'], '@')).'@'.$domain;
}
$client = isset($_POST['client']) && in_array($_POST['client'], array('thunderbird', 'android', 'outlook', 'apple'), true) ? $_POST['client'] : 'thunderbird';

$app->tpl->setVar('email', $h($email));
$options = '';
foreach(array('thunderbird' => 'Thunderbird', 'android' => 'Android (Thunderbird / K-9, Gmail, Samsung)', 'outlook' => 'Outlook', 'apple' => 'Apple Mail / iOS') as $value => $label) {
	$options .= '<option value="'.$value.'"'.($client == $value ? ' selected="selected"' : '').'>'.$label.'</option>';
}
$app->tpl->setVar('client_options', $options);
$app->tpl->setVar('is_outlook', $client == 'outlook' ? 1 : 0);
// Signed Apple profiles (cli.php signing)
$signing = is_array($public) && isset($public['profile_signing']) ? $public['profile_signing'] : array();
$app->tpl->setVar('profile_signed', !empty($signing['enabled']) && !empty($signing['subject']) ? 1 : 0);
$app->tpl->setVar('signed_by', isset($signing['subject']) ? $h($signing['subject']) : '');

if($email != '' && $public_host != '') {
	// Same validation idea as the responder: one @, host name characters only
	if(!preg_match('/^[a-z0-9.!#$%&\'*+\/=?^_`{|}~-]{1,64}@([a-z0-9-]{1,63}\.)+[a-z]{2,63}$/i', $email)) {
		$app->tpl->setVar('error', $h($wb['invalid_email_txt']));
	} else {
		$domain = strtolower(substr($email, strpos($email, '@') + 1));
		$res = autodiscover_preview_request($client, $email, $domain, $public_host);
		$app->tpl->setVar(array(
			'show_result' => 1,
			'request' => $h($res['request']),
			'status' => $h($res['status']),
			'status_ok' => $res['status'] == 200 ? 1 : 0,
			'content_type' => $h($res['content_type']),
			'body' => $h($res['body']),
			'error' => $h($res['error']),
			'foreign' => $res['status'] > 0 && !$res['from_responder'] ? $h(sprintf($wb['foreign_txt'], $res['scheme'], $res['host'])) : '',
			// Public link to the profile: download here, or send it to the user to open on the iPhone/Mac
			'apple_url' => $client == 'apple' && $res['status'] == 200 && $res['from_responder'] ? $h('https://'.$public_host.'/email.mobileconfig?email='.rawurlencode($email)) : '',
			// Manual setup page for apps without autoconfig (Gmail, Samsung Email, ...)
			'setup_url' => $client == 'android' && $res['status'] == 200 && $res['from_responder'] ? $h('https://'.$public_host.'/setup?email='.rawurlencode($email)) : '',
		));
		$app->tpl->setLoop('values', autodiscover_preview_values($client, $res['body'], $h));
	}
} elseif($public_host == '') {
	$app->tpl->setVar('error', $h($wb['no_config_txt']));
}

$app->tpl_defaults();
$app->tpl->pparse();

/** Requests the responder like the client, but connects to 127.0.0.1. */
function autodiscover_preview_request($client, $email, $domain, $public_host) {
	$ch = curl_init();
	$from_responder = false;
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$from_responder) {
			if(stripos($line, 'X-Autodiscover: responder') === 0) $from_responder = true;
			return strlen($line);
		});
	if($client == 'thunderbird' || $client == 'android') {
		// Thunderbird falls back to plain HTTP for autoconfig.<domain>; Thunderbird for
		// Android (K-9) does the same, but without the address (includeEmailAddress = false)
		$url = 'http://autoconfig.'.$domain.'/mail/config-v1.1.xml'.($client == 'thunderbird' ? '?emailaddress='.rawurlencode($email) : '');
		$opts[CURLOPT_RESOLVE] = array('autoconfig.'.$domain.':80:127.0.0.1');
		$request = 'GET '.$url;
	} elseif($client == 'outlook') {
		$url = 'https://'.$public_host.'/autodiscover/autodiscover.xml';
		$body = '<?xml version="1.0" encoding="utf-8"?><Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/requestschema/2006"><Request><EMailAddress>'.htmlspecialchars($email, ENT_XML1).'</EMailAddress><AcceptableResponseSchema>http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a</AcceptableResponseSchema></Request></Autodiscover>';
		$opts[CURLOPT_RESOLVE] = array($public_host.':443:127.0.0.1');
		$opts[CURLOPT_POST] = true;
		$opts[CURLOPT_POSTFIELDS] = $body;
		$opts[CURLOPT_HTTPHEADER] = array('Content-Type: text/xml');
		$request = 'POST '.$url."\n".$body;
	} else {
		$url = 'https://'.$public_host.'/email.mobileconfig?email='.rawurlencode($email);
		$opts[CURLOPT_RESOLVE] = array($public_host.':443:127.0.0.1');
		$request = 'GET '.$url;
	}
	$opts[CURLOPT_URL] = $url;
	curl_setopt_array($ch, $opts);
	$body = curl_exec($ch);
	$result = array(
		'request' => $request,
		'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
		'content_type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
		'body' => $body === false ? '' : (string)$body,
		'error' => $body === false ? curl_error($ch) : '',
		'from_responder' => $from_responder,
		'host' => parse_url($url, PHP_URL_HOST),
		'scheme' => parse_url($url, PHP_URL_SCHEME),
	);
	curl_close($ch);
	return $result;
}

/** The values a client takes from the answer: server, port, encryption, user name. */
function autodiscover_preview_values($client, $body, $h) {
	$values = array();
	libxml_use_internal_errors(true);
	$xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
	if(!$xml) return $values;

	if(($client == 'thunderbird' || $client == 'android') && isset($xml->emailProvider)) {
		foreach(array('incomingServer', 'outgoingServer') as $tag) {
			foreach($xml->emailProvider->$tag as $s) {
				$values[] = array('proto' => $h(strtoupper((string)$s['type'])), 'host' => $h($s->hostname), 'port' => $h($s->port), 'security' => $h($s->socketType), 'login' => $h($s->username));
			}
		}
	} elseif($client == 'outlook') {
		$xml->registerXPathNamespace('r', 'http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a');
		foreach($xml->xpath('//r:Protocol') ?: array() as $p) {
			$values[] = array('proto' => $h($p->Type), 'host' => $h($p->Server), 'port' => $h($p->Port), 'security' => (string)$p->SSL == 'on' ? 'SSL' : '', 'login' => $h($p->LoginName));
		}
	} elseif($client == 'apple' && isset($xml->dict->array->dict)) {
		$d = array();
		$keys = $xml->dict->array->dict->children();
		for($i = 0; $i < count($keys) - 1; $i++) {
			if($keys[$i]->getName() == 'key') $d[(string)$keys[$i]] = (string)$keys[$i + 1];
		}
		$values[] = array('proto' => 'IMAP', 'host' => $h(@$d['IncomingMailServerHostName']), 'port' => $h(@$d['IncomingMailServerPortNumber']), 'security' => 'SSL', 'login' => $h(@$d['IncomingMailServerUsername']));
		$values[] = array('proto' => 'SMTP', 'host' => $h(@$d['OutgoingMailServerHostName']), 'port' => $h(@$d['OutgoingMailServerPortNumber']), 'security' => 'SSL', 'login' => $h(@$d['OutgoingMailServerUsername']));
	}
	return $values;
}
