<?php
namespace NCA\Export;

defined( 'ABSPATH' ) || exit;

/**
 * A small PDF writer for the club exports. No outside library.
 * A4 pages, a branded header with the club logo, tables and a page footer.
 */
final class Pdf {
	const W = 595.28;
	const H = 841.89;

	private string $title;
	private string $subtitle;
	private string $club;
	private string $made;
	private ?array $logo = null;
	private array $pages   = array();
	private string $ops    = '';
	private float $y       = 0.0;
	private float $left    = 40.0;
	private float $right   = 40.0;
	private float $bottom  = 64.0;

	public function __construct( string $title, string $subtitle = '' ) {
		$this->title    = $title;
		$this->subtitle = $subtitle;
		$this->club     = (string) \NCA\Core\Settings::get( 'display.club_name', 'Nyeri Club' );
		$this->made     = gmdate( 'j F Y, H:i' ) . ' UTC';
		$logo           = dirname( __DIR__, 2 ) . '/assets/pdf/logo.jpg';
		if ( is_readable( $logo ) ) {
			$info = @getimagesize( $logo ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $info && IMAGETYPE_JPEG === $info[2] ) {
				$this->logo = array( 'w' => $info[0], 'h' => $info[1], 'data' => (string) file_get_contents( $logo ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		$this->newPage();
	}

	/* ------------------------------------------------------------- pages */

	private function newPage(): void {
		if ( '' !== $this->ops ) {
			$this->pages[] = $this->ops;
		}
		$this->ops = '';
		$this->header();
		$this->y = self::H - 118.0;
	}

	private function header(): void {
		$h = 86.0;
		$this->rect( 0, self::H - $h, self::W, $h, array( 0.059, 0.38, 0.27 ) );
		$this->rect( 0, self::H - $h, self::W, 3, array( 0.812, 0.651, 0.31 ) );
		$text_x = $this->left;
		if ( $this->logo ) {
			$w = 44.0;
			$hh = $w * ( $this->logo['h'] / max( 1, $this->logo['w'] ) );
			$this->image( 0, 0, $w, $hh, $this->left, self::H - 22 - $hh );
			$text_x = $this->left + $w + 12;
		}
		$this->text( $text_x, self::H - 36, $this->club, 15, true, array( 1, 1, 1 ) );
		$this->text( $text_x, self::H - 51, $this->title, 10, false, array( 0.85, 0.94, 0.88 ) );
		if ( '' !== $this->subtitle ) {
			$this->text( $text_x, self::H - 64, $this->trunc( $this->subtitle, 96 ), 8, false, array( 0.78, 0.89, 0.83 ) );
		}
		$this->text( self::W - $this->right - 150, self::H - 36, $this->made, 8, false, array( 1, 1, 1 ), 150, 'right' );
		$this->text( self::W - $this->right - 150, self::H - 49, 'Nyeri Club app', 8, false, array( 0.78, 0.89, 0.83 ), 150, 'right' );
	}

	/** Fit for a little room to breathe before the footer. */
	private function room( float $need ): bool {
		if ( $this->y - $need < $this->bottom ) {
			$this->newPage();
			return true;
		}
		return false;
	}

	/* ------------------------------------------------------------ public */

	/** A band of label and value pairs, two per line. */
	public function summary( array $pairs ): void {
		$col = ( self::W - $this->left - $this->right ) / 2;
		$i   = 0;
		foreach ( $pairs as $label => $value ) {
			if ( 0 === $i % 2 ) {
				$this->room( 22 );
			}
			$x = $this->left + ( $i % 2 ) * $col;
			$this->text( $x, $this->y, $this->trunc( (string) $label, 30 ), 8, false, array( 0.35, 0.45, 0.4 ) );
			$this->text( $x + 150, $this->y, $this->trunc( (string) $value, 42 ), 9.5, true, array( 0.06, 0.13, 0.1 ) );
			if ( 1 === $i % 2 ) {
				$this->y -= 20;
			}
			++$i;
		}
		if ( 1 === $i % 2 ) {
			$this->y -= 20;
		}
		$this->y -= 8;
	}

	public function heading( string $text ): void {
		$this->room( 34 );
		$this->text( $this->left, $this->y, $text, 11, true, array( 0.059, 0.38, 0.27 ) );
		$this->rect( $this->left, $this->y - 5, 28, 2, array( 0.812, 0.651, 0.31 ) );
		$this->y -= 18;
	}

	/**
	 * A table. Each column is [heading, width in points, align].
	 * Rows are cut to one line; long values get an ellipsis.
	 */
	public function table( array $cols, array $rows ): void {
		if ( ! $rows ) {
			$this->text( $this->left, $this->y, 'No records for this choice.', 9, false, array( 0.4, 0.45, 0.42 ) );
			$this->y -= 18;
			return;
		}
		$this->tableHead( $cols );
		$zebra = false;
		foreach ( $rows as $row ) {
			if ( $this->room( 18 ) ) {
				$this->tableHead( $cols );
				$zebra = false;
			}
			if ( $zebra ) {
				$this->rect( $this->left, $this->y - 4, $this->totalWidth( $cols ), 16, array( 0.965, 0.98, 0.97 ) );
			}
			$x = $this->left + 4;
			foreach ( $cols as $i => $c ) {
				$w    = $c[1];
				$val  = $this->trunc( (string) ( $row[ $i ] ?? '' ), $this->fit( $w - 8, 8 ) );
				$al   = $c[2] ?? 'left';
				$this->text( $al === 'right' ? $x + $w - 8 : $x, $this->y, $val, 8, 0 === $i, array( 0.08, 0.15, 0.12 ), $w - 8, $al );
				$x += $w;
			}
			$this->y -= 16;
			$zebra = ! $zebra;
		}
		$this->y -= 8;
	}

	private function tableHead( array $cols ): void {
		$w = $this->totalWidth( $cols );
		$this->rect( $this->left, $this->y - 4, $w, 18, array( 0.898, 0.949, 0.918 ) );
		$x = $this->left + 4;
		foreach ( $cols as $c ) {
			$al = $c[2] ?? 'left';
			$this->text( $al === 'right' ? $x + $c[1] - 8 : $x, $this->y + 1, $this->trunc( (string) $c[0], $this->fit( $c[1] - 8, 8 ) ), 8, true, array( 0.059, 0.38, 0.27 ), $c[1] - 8, $al );
			$x += $c[1];
		}
		$this->y -= 18;
	}

	private function totalWidth( array $cols ): float {
		$w = 0.0;
		foreach ( $cols as $c ) {
			$w += $c[1];
		}
		return $w;
	}

	public function output(): string {
		$this->pages[] = $this->ops;
		$this->ops     = '';
		$total         = count( $this->pages );
		$n             = 1;
		foreach ( $this->pages as $i => $ops ) {
			$foot = '';
			$foot .= $this->cmd( 0.85, 0.9, 0.87 ) . ' 1 w ' . $this->fmt( $this->left ) . ' 44 m ' . $this->fmt( self::W - $this->right ) . ' 44 l S'. "\n";
			$foot .= $this->textOp( $this->left, 32, $this->club . ' · ' . $this->title, 8, false, array( 0.42, 0.5, 0.45 ) );
			$foot .= $this->textOp( self::W - $this->right - 120, 32, 'Page ' . ( $i + 1 ) . ' of ' . $total, 8, false, array( 0.42, 0.5, 0.45 ), 120, 'right' );
			$this->pages[ $i ] = $ops . $foot;
			++$n;
		}
		return $this->build();
	}

	/* ------------------------------------------------------- primitives */

	private function cmd( float $r, float $g, float $b ): string {
		return $this->fmt( $r ) . ' ' . $this->fmt( $g ) . ' ' . $this->fmt( $b ) . ' rg';
	}

	private function rect( float $x, float $y, float $w, float $h, array $rgb ): void {
		$this->ops .= 'q ' . $this->cmd( $rgb[0], $rgb[1], $rgb[2] ) . ' ' . $this->fmt( $x ) . ' ' . $this->fmt( $y ) . ' ' . $this->fmt( $w ) . ' ' . $this->fmt( $h ) . " re f Q\n";
	}

	private function image( float $x, float $y, float $w, float $h, float $dx, float $dy ): void {
		if ( ! $this->logo ) {
			return;
		}
		$this->ops .= 'q ' . $this->fmt( $w ) . ' 0 0 ' . $this->fmt( $h ) . ' ' . $this->fmt( $dx ) . ' ' . $this->fmt( $dy ) . " cm /Im0 Do Q\n";
	}

	private function text( float $x, float $y, string $text, float $size, bool $bold, array $rgb, float $max = 0.0, string $align = 'left' ): void {
		if ( '' === $text ) {
			return;
		}
		$w = $max > 0 ? $max : $this->width( $text, $size );
		$cx = $x;
		if ( 'right' === $align ) {
			$cx = $x + $w - $this->width( $text, $size );
		} elseif ( 'center' === $align ) {
			$cx = $x + ( $w - $this->width( $text, $size ) ) / 2;
		}
		$this->ops .= $this->textOp( $cx, $y, $text, $size, $bold, $rgb );
	}

	private function textOp( float $x, float $y, string $text, float $size, bool $bold, array $rgb, float $max = 0.0, string $align = 'left' ): string {
		if ( '' === $text ) {
			return '';
		}
		$cx = $x;
		if ( $max > 0 ) {
			if ( 'right' === $align ) {
				$cx = $x + $max - $this->width( $text, $size );
			} elseif ( 'center' === $align ) {
				$cx = $x + ( $max - $this->width( $text, $size ) ) / 2;
			}
		}
		$font = $bold ? '/F2' : '/F1';
		return $this->cmd( $rgb[0], $rgb[1], $rgb[2] ) . " BT {$font} " . $this->fmt( $size ) . ' Tf ' . $this->fmt( $cx ) . ' ' . $this->fmt( $y ) . ' Td (' . $this->esc( $text ) . ") Tj ET\n";
	}

	/** Helvetica is narrow; about 0.5 of the size per character is close enough. */
	private function width( string $text, float $size ): float {
		return strlen( $text ) * $size * 0.5;
	}

	private function fit( float $w, float $size ): int {
		return max( 3, (int) floor( $w / ( $size * 0.5 ) ) );
	}

	private function trunc( string $text, int $limit ): string {
		$text = $this->ascii( $text );
		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}
		return mb_substr( $text, 0, max( 1, $limit - 1 ) ) . '…';
	}

	private function ascii( string $text ): string {
		$text = wp_strip_all_tags( $text );
		if ( function_exists( 'iconv' ) ) {
			$out = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $out ) {
				$text = $out;
			}
		}
		$text = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text );
		return trim( preg_replace( '/\s+/', ' ', (string) $text ) );
	}

	private function esc( string $text ): string {
		$text = $this->ascii( $text );
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $text );
	}

	private function fmt( float $n ): string {
		return rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' ) ?: '0';
	}

	/* -------------------------------------------------------- file build */

	private function build(): string {
		$objects = array();
		$pageIds = array();
		$obj     = 1;
		$catalog = $obj++;
		$pagesId = $obj++;
		$f1      = $obj++;
		$f2      = $obj++;
		$img     = $this->logo ? $obj++ : 0;

		foreach ( $this->pages as $ops ) {
			$cid        = $obj++;
			$pid        = $obj++;
			$pageIds[]  = $pid;
			$stream     = gzcompress( $ops );
			$objects[ $cid ] = "<< /Length " . strlen( $stream ) . " /Filter /FlateDecode >>\nstream\n" . $stream . "\nendstream";
			$objects[ $pid ] = "<< /Type /Page /Parent {$pagesId} 0 R /MediaBox [0 0 " . self::W . ' ' . self::H . "] /Resources << /Font << /F1 {$f1} 0 R /F2 {$f2} 0 R >>" . ( $img ? " /XObject << /Im0 {$img} 0 R >>" : '' ) . " >> /Contents {$cid} 0 R >>";
		}
		$objects[ $catalog ] = "<< /Type /Catalog /Pages {$pagesId} 0 R >>";
		$objects[ $pagesId ] = '<< /Type /Pages /Kids [' . implode( ' ', array_map( static fn( $i ) => $i . ' 0 R', $pageIds ) ) . '] /Count ' . count( $pageIds ) . ' >>';
		$objects[ $f1 ]      = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[ $f2 ]      = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		if ( $img ) {
			$objects[ $img ] = "<< /Type /XObject /Subtype /Image /Width " . $this->logo['w'] . ' /Height ' . $this->logo['h'] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $this->logo['data'] ) . " >>\nstream\n" . $this->logo['data'] . "\nendstream";
		}

		ksort( $objects );
		$pdf     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$max  = max( array_keys( $objects ) ) + 1;
		$pdf .= "xref\n0 {$max}\n0000000000 65535 f \n";
		for ( $i = 1; $i < $max; $i++ ) {
			$pdf .= isset( $offsets[ $i ] ) ? sprintf( "%010d 00000 n \n", $offsets[ $i ] ) : "0000000000 65535 f \n";
		}
		$pdf .= "trailer\n<< /Size {$max} /Root {$catalog} 0 R >>\nstartxref\n{$xref}\n%%EOF";
		return $pdf;
	}
}
