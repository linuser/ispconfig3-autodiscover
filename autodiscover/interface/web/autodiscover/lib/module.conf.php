<?php

$module['name'] = 'autodiscover';
$module['title'] = 'Autodiscover';
$module['template'] = 'module.tpl.htm';
$module['startpage'] = 'autodiscover/records.php';
$module['tab_width'] = '';
$module['order'] = '85';
$module['icon'] = 'icon icon-email';

$items = array();
$items[] = array(
	'title' => 'DNS records',
	'target' => 'content',
	'link' => 'autodiscover/records.php',
	'html_id' => 'autodiscover_records'
);

$module['nav'][] = array(
	'title' => 'Autodiscover',
	'open' => 1,
	'items' => $items
);
unset($items);
