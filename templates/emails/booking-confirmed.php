<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Tee time confirmed: ' . $vars['date'] . ', ' . $vars['time'],
	'preheader' => $vars['date'] . ' at ' . $vars['time'] . '. See your flight inside.',
	'title'     => 'You are booked',
	'intro'     => ! empty( $vars['intro'] ) ? $vars['intro'] : 'Your tee time is confirmed.',
	'card'      => true,
	'cta_url'   => $vars['url'],
	'cta_label' => 'View booking',
	'note'      => 'Plans changed? Cancel or move your slot from the booking page before the cut off. Cancel by ' . $vars['cancel_by'] . '.',
);
