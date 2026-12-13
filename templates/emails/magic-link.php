<?php
defined( 'ABSPATH' ) || exit;
return array(
	'subject'   => 'Your ' . $vars['club'] . ' sign in link',
	'preheader' => 'Tap the button to sign in. It expires in ' . $vars['minutes'] . ' minutes.',
	'title'     => 'Sign in to the ' . $vars['club'] . ' app',
	'intro'     => 'Tap the button to sign in. The link works once and expires in ' . $vars['minutes'] . ' minutes.',
	'card'      => false,
	'code'      => $vars['code'],
	'cta_url'   => $vars['link'],
	'cta_label' => 'Sign in',
	'note'      => 'You did not ask for this? Ignore this email. Nobody can sign in without the link or code.',
);
