<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Reminder: tee time ' . $vars['when'] . ' at ' . $vars['time'],
	'preheader' => 'Tee off ' . $vars['when'] . ' at ' . $vars['time'] . '.',
	'title'     => 'Tee off ' . $vars['when'] . ' at ' . $vars['time'],
	'intro'     => ! empty( $vars['intro'] ) ? $vars['intro'] : 'A reminder for your tee time.',
	'card'      => true,
	'cta_url'   => $vars['url'],
	'cta_label' => 'View booking',
	'note'      => '',
);
