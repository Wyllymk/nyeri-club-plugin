<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Your ' . $vars['club'] . ' golf admin account',
	'preheader' => 'Your staff account is ready.',
	'title'     => 'Your staff account is ready',
	'intro'     => 'The club added you as ' . ( $vars['title'] ?: 'golf admin' ) . '. You manage the tee sheet, members and settings. Tap the button to sign in.',
	'card'      => false,
	'cta_url'   => $vars['link'],
	'cta_label' => 'Open staff area',
	'note'      => 'This link works once and expires in 3 days. After that, ask for a new sign in link on the login page.',
);
