<?php
/**
 * Email shell. Table layout and inline styles so Gmail, Outlook and phone clients render it the same.
 * Variables: $e (title, intro, card, cta_url, cta_label, note, preheader), $vars.
 */
defined( 'ABSPATH' ) || exit;

$logo   = esc_url( \NCA\Core\Branding::logo_url( 'medium' ) );
$club   = esc_html( $vars['club'] );
$phone  = ! empty( $vars['support_phone'] ) ? esc_html( $vars['support_phone'] ) : '';
$ink    = '#0f172a';
$muted  = '#64748b';
$blue   = '#1d8fe1';
$green  = '#3fae49';
$line   = '#e2e8f0';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title><?php echo esc_html( $e['subject'] ); ?></title>
</head>
<body style="margin:0;padding:0;background:#eef5fb;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#eef5fb;"><?php echo esc_html( $e['preheader'] ?? '' ); ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef5fb;">
<tr><td align="center" style="padding:28px 14px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">
		<tr><td align="center" style="padding:0 6px 18px 6px;font-family:Arial,Helvetica,sans-serif;text-align:center;">
			<img src="<?php echo $logo; ?>" width="64" height="64" alt="<?php echo $club; ?>" style="display:block;margin:0 auto;border-radius:32px;border:0;object-fit:contain;">
			<div style="margin-top:10px;font-size:18px;font-weight:700;color:<?php echo $ink; ?>;text-align:center;"><?php echo $club; ?></div>
		</td></tr>
		<tr><td style="background:#ffffff;border-radius:20px;border:1px solid <?php echo $line; ?>;padding:0;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
				<tr><td style="height:6px;background:<?php echo $blue; ?>;border-radius:20px 20px 0 0;font-size:0;line-height:0;">&nbsp;</td></tr>
				<tr><td style="padding:30px 30px 8px 30px;font-family:Arial,Helvetica,sans-serif;">
					<?php if ( ! empty( $vars['name'] ) ) : ?>
						<div style="font-size:14px;color:<?php echo $muted; ?>;margin:0 0 6px 0;">Hi <?php echo esc_html( $vars['name'] ); ?>,</div>
					<?php endif; ?>
					<h1 style="margin:0 0 10px 0;font-size:26px;line-height:32px;color:<?php echo $ink; ?>;font-weight:700;"><?php echo esc_html( $e['title'] ); ?></h1>
					<p style="margin:0;font-size:16px;line-height:25px;color:#334155;"><?php echo esc_html( $e['intro'] ); ?></p>
				</td></tr>

				<?php if ( ! empty( $e['card'] ) ) : ?>
				<tr><td style="padding:18px 30px 6px 30px;">
					<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f9fe;border:1px solid #d7e8f7;border-radius:16px;">
						<tr><td style="padding:20px 22px 6px 22px;font-family:Arial,Helvetica,sans-serif;">
							<div style="font-size:13px;color:<?php echo $muted; ?>;">Tee time</div>
							<div style="font-size:30px;line-height:36px;font-weight:700;color:<?php echo $ink; ?>;"><?php echo esc_html( $vars['time'] ); ?></div>
							<div style="font-size:15px;color:#334155;padding-top:2px;"><?php echo esc_html( $vars['date_long'] ); ?></div>
						</td></tr>
						<tr><td style="padding:14px 22px 4px 22px;font-family:Arial,Helvetica,sans-serif;">
							<div style="font-size:13px;color:<?php echo $muted; ?>;padding-bottom:6px;"><?php echo esc_html( $vars['nine'] ); ?> players</div>
							<?php foreach ( (array) ( $vars['players'] ?? array() ) as $pl ) : ?>
								<div style="font-size:15px;color:<?php echo $ink; ?>;padding:3px 0;">
									<?php echo esc_html( $pl['name'] ); ?>
									<?php if ( ! empty( $pl['reciprocal'] ) ) : ?>
										<span style="font-size:11px;color:#ffffff;background:<?php echo $blue; ?>;border-radius:8px;padding:2px 7px;margin-left:6px;">Visitor<?php echo ! empty( $pl['detail'] ) ? ', ' . esc_html( $pl['detail'] ) : ''; ?></span>
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
						</td></tr>
						<?php if ( ! empty( $vars['back9_time'] ) ) : ?>
						<tr><td style="padding:12px 22px 20px 22px;font-family:Arial,Helvetica,sans-serif;">
							<div style="font-size:14px;color:#14532d;background:#e8f6ea;border:1px solid #c4e6c8;border-radius:12px;padding:10px 14px;">Back 9 starts at <strong><?php echo esc_html( $vars['back9_time'] ); ?></strong></div>
						</td></tr>
						<?php else : ?>
						<tr><td style="height:16px;font-size:0;line-height:0;">&nbsp;</td></tr>
						<?php endif; ?>
					</table>
				</td></tr>
				<?php endif; ?>

				<?php if ( ! empty( $e['code'] ) ) : ?>
				<tr><td style="padding:18px 30px 0 30px;font-family:Arial,Helvetica,sans-serif;">
					<div style="font-size:13px;color:<?php echo $muted; ?>;padding-bottom:6px;">Or type this code on the sign in page</div>
					<div style="font-size:32px;letter-spacing:8px;font-weight:700;color:<?php echo $ink; ?>;background:#f4f9fe;border:1px solid #d7e8f7;border-radius:14px;text-align:center;padding:14px 0;"><?php echo esc_html( $e['code'] ); ?></div>
				</td></tr>
				<?php endif; ?>

				<?php if ( ! empty( $e['cta_url'] ) ) : ?>
				<tr><td style="padding:22px 30px 6px 30px;">
					<table role="presentation" cellpadding="0" cellspacing="0"><tr>
						<td style="background:<?php echo $blue; ?>;border-radius:14px;">
							<a href="<?php echo esc_url( $e['cta_url'] ); ?>" style="display:inline-block;padding:15px 28px;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:700;color:#ffffff;text-decoration:none;"><?php echo esc_html( $e['cta_label'] ); ?></a>
						</td>
					</tr></table>
				</td></tr>
				<?php endif; ?>

				<?php if ( ! empty( $e['note'] ) ) : ?>
				<tr><td style="padding:18px 30px 0 30px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:22px;color:<?php echo $muted; ?>;"><?php echo esc_html( $e['note'] ); ?></td></tr>
				<?php endif; ?>

				<tr><td style="padding:26px 30px 28px 30px;"><div style="border-top:1px solid <?php echo $line; ?>;font-size:0;line-height:0;">&nbsp;</div></td></tr>
			</table>
		</td></tr>
		<tr><td style="padding:18px 10px 0 10px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:19px;color:<?php echo $muted; ?>;text-align:center;">
			<?php echo $club; ?><?php echo $phone ? ' &middot; ' . $phone : ''; ?><br>
			You get these messages about your club account and activity in the <?php echo $club; ?> app. Switch email or SMS off any time from your profile.
		</td></tr>
	</table>
</td></tr>
</table>
</body>
</html>
