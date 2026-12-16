<?php
namespace NCA\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Report PDFs, built as HTML and CSS and rendered by dompdf.
 *
 * The same small API as before: summary(), heading(), table(), output().
 * dompdf wraps long values, repeats the table header on each page and keeps
 * the logo at the top, so every export reads like a printed club document.
 */
final class Pdf {
	private string $title;
	private string $subtitle;
	private string $club;
	private string $phone;
	private string $email;
	private string $made;
	private string $by = '';
	private array $blocks = array();
	private string $logo   = '';

	public function __construct( string $title, string $subtitle = '' ) {
		$this->title    = $title;
		$this->subtitle = $subtitle;
		$this->club     = (string) \NCA\Core\Settings::get( 'display.club_name', 'Nyeri Club' );
		$this->phone    = (string) \NCA\Core\Settings::get( 'display.club_phone', '' );
		$this->email    = (string) \NCA\Core\Settings::get( 'display.club_email', '' );
		$this->made     = gmdate( 'j F Y, H:i' ) . ' UTC';
		$user           = wp_get_current_user();
		if ( $user && $user->exists() ) {
			$this->by = trim( $user->first_name . ' ' . $user->last_name ) ?: (string) $user->display_name;
		}
		// Embed the logo as a data URI so dompdf can read it even from the uploads folder.
		$logo = \NCA\Core\Branding::logo_path();
		if ( $logo && is_readable( $logo ) ) {
			$raw = @file_get_contents( $logo );
			if ( false !== $raw && '' !== $raw ) {
				$mime = '';
				if ( function_exists( 'getimagesizefromstring' ) ) {
					$info = @getimagesizefromstring( $raw );
					if ( ! empty( $info['mime'] ) ) {
						$mime = (string) $info['mime'];
					}
				}
				if ( '' === $mime ) {
					$ext  = strtolower( (string) pathinfo( $logo, PATHINFO_EXTENSION ) );
					$map  = array( 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml' );
					$mime = $map[ $ext ] ?? 'image/png';
				}
				$this->logo = 'data:' . $mime . ';base64,' . base64_encode( $raw );
			}
		}
	}

	public function summary( array $pairs ): void {
		$cells = '';
		foreach ( $pairs as $label => $value ) {
			$cells .= '<div class="stat"><span>' . $this->e( (string) $label ) . '</span><strong>' . $this->e( (string) $value ) . '</strong></div>';
		}
		$this->blocks[] = '<div class="stats">' . $cells . '</div>';
	}

	public function heading( string $text ): void {
		$this->blocks[] = '<h2 class="section">' . $this->e( $text ) . '</h2>';
	}

	/**
	 * Each column is [heading, width in points, align].
	 * Cells wrap instead of being cut, so no text is lost.
	 */
	public function table( array $cols, array $rows ): void {
		if ( ! $rows ) {
			$this->blocks[] = '<p class="empty">No records for this choice.</p>';
			return;
		}
		$total = 0;
		foreach ( $cols as $c ) {
			$total += (float) $c[1];
		}
		$total = max( 1.0, $total );
		$colg  = '';
		foreach ( $cols as $c ) {
			$colg .= '<col style="width:' . round( ( (float) $c[1] / $total ) * 100, 2 ) . '%">';
		}
		$head = '';
		foreach ( $cols as $c ) {
			$head .= '<th class="' . ( ( $c[2] ?? 'left' ) === 'right' ? 'r' : '' ) . '">' . $this->e( (string) $c[0] ) . '</th>';
		}
		$body = '';
		foreach ( $rows as $row ) {
			$body .= '<tr>';
			foreach ( $cols as $i => $c ) {
				$v   = (string) ( $row[ $i ] ?? '' );
				$cls = 0 === $i ? 'name' : '';
				if ( ( $c[2] ?? 'left' ) === 'right' ) {
					$cls .= ' r';
				}
				$body .= '<td class="' . trim( $cls ) . '">' . ( '' === $v ? '<span class="dash">—</span>' : $this->e( $v ) ) . '</td>';
			}
			$body .= '</tr>';
		}
		$this->blocks[] = '<table><colgroup>' . $colg . '</colgroup><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>';
	}

	public function output(): string {
		$opt = new \Dompdf\Options();
		$opt->set( 'isRemoteEnabled', false );
		$opt->set( 'isHtml5ParserEnabled', true );
		$opt->set( 'defaultFont', 'DejaVu Sans' );
		$opt->set( 'chroot', NCA_PATH );
		$opt->set( 'tempDir', sys_get_temp_dir() );
		$opt->set( 'dpi', 120 );

		$dompdf = new \Dompdf\Dompdf( $opt );
		$dompdf->loadHtml( $this->html(), 'UTF-8' );
		$dompdf->setPaper( 'A4', 'portrait' );
		$dompdf->render();

		$canvas = $dompdf->getCanvas();
		$w      = $canvas->get_width();
		$h      = $canvas->get_height();
		$grey   = array( 0.42, 0.49, 0.45 );
		$canvas->page_text( 48, $h - 26, $this->club . '  ·  ' . $this->title, 'DejaVu Sans', 7.5, $grey );
		$canvas->page_text( $w - 160, $h - 26, 'Page {PAGE_NUM} of {PAGE_COUNT}', 'DejaVu Sans', 7.5, $grey );

		return (string) $dompdf->output();
	}

	/* ------------------------------------------------------------ markup */

	private function html(): string {
		$contact = array_filter( array( $this->phone, $this->email ) );
		$logo    = '';
		if ( '' !== $this->logo ) {
			$logo = '<img src="' . $this->e( $this->logo ) . '" alt="">';
		}
		$sub_bits = array();
		if ( '' !== $this->subtitle ) {
			$sub_bits[] = $this->e( $this->subtitle );
		}
		$sub_bits[] = $this->e( 'Exported' . ( '' !== $this->by ? ' by ' . $this->by : '' ) . ' on ' . $this->made );
		$sub = '<p class="sub">' . implode( '  ·  ', $sub_bits ) . '</p>';
		$cco = $contact ? '<p class="contact">' . $this->e( implode( '  ·  ', $contact ) ) . '</p>' : '';

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $this->css() . '</style></head><body>'
			. '<table class="head"><tr>'
			. '<td class="logo">' . $logo . '</td>'
			. '<td class="who"><div class="club">' . $this->e( $this->club ) . '</div>'
			. '<div class="tag">Nyeri Club app</div></td>'
			. '<td class="meta"><div class="made">' . $this->e( $this->made ) . '</div>' . $cco . '</td>'
			. '</tr></table>'
			. '<div class="rule"></div>'
			. '<h1>' . $this->e( $this->title ) . '</h1>' . $sub
			. implode( '', $this->blocks )
			. '</body></html>';
	}

	private function css(): string {
		return '
		@page { margin: 40px 40px 56px 40px; }
		* { box-sizing: border-box; }
		body { font-family: "DejaVu Sans", sans-serif; color: #16241d; font-size: 9.5px; line-height: 1.45; }
		table.head { width: 100%; border-collapse: collapse; margin: 0; }
		table.head td { border: 0; padding: 0; background: none; vertical-align: middle; }
		table.head td.logo { width: 60px; }
		table.head td.logo img { width: 48px; height: 48px; }
		table.head .club { font-size: 16px; font-weight: bold; color: #0f6145; }
		table.head .tag { font-size: 8px; color: #6b8476; text-transform: uppercase; letter-spacing: 1.4px; margin-top: 1px; }
		table.head td.meta { text-align: right; color: #5d7a6b; font-size: 8px; line-height: 1.5; }
		table.head td.meta .made { color: #16241d; font-weight: bold; }
		table.head td.meta p { margin: 0; }
		.rule { height: 3px; background: #0f6145; margin: 11px 0 0; }
		h1 { font-size: 21px; margin: 18px 0 2px; color: #0f2f22; letter-spacing: -.2px; }
		.sub { margin: 0 0 14px; color: #5d7a6b; font-size: 9.5px; }
		.stats { margin: 6px 0 14px; }
		.stat { display: inline-block; width: 31%; vertical-align: top; background: #f3f8f5; border-left: 3px solid #cfa64f;
			padding: 7px 9px; margin: 0 1.5% 6px 0; }
		.stat span { display: block; font-size: 7.5px; text-transform: uppercase; letter-spacing: .8px; color: #5d7a6b; }
		.stat strong { display: block; font-size: 13px; color: #0f2f22; margin-top: 2px; }
		.section { font-size: 12px; color: #0f6145; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #dbe7df; }
		table { width: 100%; border-collapse: collapse; margin: 4px 0 12px; page-break-inside: auto; }
		thead { display: table-header-group; }
		tr { page-break-inside: avoid; }
		th { background: #0f6145; color: #ffffff; font-size: 8px; text-transform: uppercase; letter-spacing: .6px;
			text-align: left; padding: 6px 7px; font-weight: bold; }
		td { padding: 5.5px 7px; border-bottom: 1px solid #e3ece6; vertical-align: top; font-size: 8.6px; }
		tbody tr:nth-child(even) td { background: #f6faf7; }
		td.name { font-weight: bold; color: #10251b; }
		.r { text-align: right; }
		.dash { color: #a9b8b0; }
		.empty { color: #5d7a6b; font-style: italic; padding: 6px 0 12px; }
		';
	}

	private function e( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
