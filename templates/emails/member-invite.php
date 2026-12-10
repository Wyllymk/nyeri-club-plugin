<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Your ' . $vars['club'] . ' golf booking account',
	'preheader' => 'Your account is ready. Tap to sign in and book your first tee time.',
	'title'     => 'Welcome to ' . $vars['club'] . ' Golf',
	'intro'     => 'The club created your account. Book tee times from your phone, tablet or computer. Tap the button to sign in. You can add a password later from your profile.',
	'card'      => false,
	'cta_url'   => $vars['link'],
	'cta_label' => 'Open my account',
	'note'      => 'This link works once and expires in 3 days. After that, ask for a new sign in link on the login page.',
);
