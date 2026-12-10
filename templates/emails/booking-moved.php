<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Tee time moved: ' . $vars['date'] . ', ' . $vars['time'],
	'preheader' => 'New time: ' . $vars['date'] . ' at ' . $vars['time'] . '.',
	'title'     => 'Your tee time moved',
	'intro'     => ! empty( $vars['intro'] ) ? $vars['intro'] : 'Your tee time has a new slot.',
	'card'      => true,
	'cta_url'   => $vars['url'],
	'cta_label' => 'View booking',
	'note'      => '',
);
