<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Your ' . $vars['club'] . ' staff account',
	'preheader' => 'Your staff account is ready.',
	'title'     => 'Your staff account is ready',
	'intro'     => 'The club added you as ' . ( $vars['title'] ?: 'club admin' ) . '. You manage tee times, guests, the front desk, members and settings. Tap the button to sign in.',
	'card'      => false,
	'cta_url'   => $vars['link'],
	'cta_label' => 'Open staff area',
	'note'      => 'This link works once and expires in 3 days. After that, ask for a new sign in link on the login page.',
);
