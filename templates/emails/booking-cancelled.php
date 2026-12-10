<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Tee time cancelled: ' . $vars['date'] . ', ' . $vars['time'],
	'preheader' => 'Your ' . $vars['time'] . ' booking on ' . $vars['date'] . ' is cancelled.',
	'title'     => 'Booking cancelled',
	'intro'     => ! empty( $vars['intro'] ) ? $vars['intro'] : 'Your tee time is cancelled.',
	'card'      => true,
	'cta_url'   => $vars['url'],
	'cta_label' => 'Book another slot',
	'note'      => '',
);
