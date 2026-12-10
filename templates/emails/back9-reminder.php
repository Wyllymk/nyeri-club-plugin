<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Back 9 at ' . $vars['time'],
	'preheader' => 'Your back 9 starts at ' . $vars['time'] . '.',
	'title'     => 'Back 9 at ' . $vars['time'],
	'intro'     => 'Your back 9 starts soon.',
	'card'      => false,
	'cta_url'   => $vars['url'],
	'cta_label' => 'View booking',
	'note'      => '',
);
