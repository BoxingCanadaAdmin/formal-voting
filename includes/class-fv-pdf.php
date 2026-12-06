<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal dependency-free PDF writer (US Letter, Helvetica, WinAnsi encoding).
 * Supports headings, wrapped paragraphs, simple tables with repeating headers,
 * automatic page breaks and "Page X of Y" footers. Enough for formal vote records.
 */
class FV_PDF {

	const W  = 612;  // Letter width in pt.
	const H  = 792;  // Letter height in pt.
	const M  = 54;   // Margin (0.75in).

	private $pages   = array();
	private $cur     = -1;
	private $y       = 0;
	private $bold    = false;
	private $italic  = false;
	private $force_i = false; // While on, all text is set in italics (outcome lines in the minutes).
	private $lead    = 1.35;  // Default line height (× font size).
	private $gap     = 0;     // Extra space after each paragraph.
	private $size    = 10;
	private $title   = '';
	private $footer  = '';
	private $table_header = null;
	private $padx    = 0;     // Inner padding while a box is open.
	private $box     = null;  // Open box: y where its part on the current page starts.

	/** Left edge and width of the text column (narrower inside a box). */
	private function cl() {
		return self::M + $this->padx;
	}

	private function cw() {
		return self::W - 2 * self::M - 2 * $this->padx;
	}

	/* -------- boxes: a bordered block (an agenda item) that may run over a page break -------- */

	/** Start a box. $keep: room needed so the box doesn't start at the very bottom of a page. */
	public function begin_box( $keep = 80 ) {
		$this->ensure( $keep );
		$this->box  = array( 'y' => $this->y );
		$this->padx = 12;
		$this->y   += 10;
	}

	/** A shaded title band across the top of the open box. */
	public function box_title( $text, $sub = '' ) {
		$this->font( true, 12 );
		$lines = $this->wrap( $text, $this->cw() );
		$h     = count( $lines ) * 12 * 1.3 + ( '' !== $sub ? 12 : 0 ) + 10;
		$top   = $this->y - 10;
		$this->out( '0.93 g' );
		$this->rect( self::M, $top, self::W - 2 * self::M, $h + 2, true );
		$this->out( '0 g' );
		$this->y = $top + 6;
		foreach ( $lines as $l ) {
			$this->raw_text( $this->cl(), $this->y + 12, $l );
			$this->y += 12 * 1.3;
		}
		if ( '' !== $sub ) {
			$this->font( false, 8 );
			$this->out( '0.35 g' );
			$this->raw_text( $this->cl(), $this->y + 9, $this->enc( $sub ) );
			$this->out( '0 g' );
			$this->y += 12;
		}
		$this->font( false, 10 );
		$this->y = $top + $h + 2 + 8;
	}

	private function box_segment( $y_end ) {
		$this->out( '0.8 w 0.55 G' );
		$this->rect( self::M, $this->box['y'], self::W - 2 * self::M, $y_end - $this->box['y'] );
		$this->out( '0.6 w 0.75 G' );
	}

	public function end_box() {
		if ( ! $this->box ) {
			return;
		}
		$this->y += 6;
		$this->box_segment( $this->y );
		$this->box  = null;
		$this->padx = 0;
	}

	private static $w_reg = array( 278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584 );
	private static $w_bold = array( 278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584 );

	public function __construct( $title = '', $footer = '' ) {
		$this->title  = $title;
		$this->footer = $footer;
	}

	/* -------- text helpers -------- */

	private function enc( $s ) {
		$s = str_replace( array( "\u{202F}", "\u{00A0}", "\u{2019}" ), array( ' ', ' ', "'" ), (string) $s );
		$out = function_exists( 'mb_convert_encoding' ) ? @mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' ) : false;
		if ( false === $out && function_exists( 'iconv' ) ) {
			$out = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $s );
		}
		if ( false === $out || null === $out ) {
			$out = preg_replace( '/[^\x20-\x7E]/', '?', $s );
		}
		return $out;
	}

	private function esc( $s ) {
		return str_replace( array( '\\', '(', ')', "\r" ), array( '\\\\', '\\(', '\\)', '' ), $s );
	}

	/** Width of an already-encoded (cp1252) string in points. */
	private function width( $enc ) {
		$tbl = $this->bold ? self::$w_bold : self::$w_reg;
		$w   = 0;
		$len = strlen( $enc );
		for ( $i = 0; $i < $len; $i++ ) {
			$o  = ord( $enc[ $i ] );
			if ( $o >= 32 && $o <= 126 ) {
				$w += $tbl[ $o - 32 ];
			} else {
				// A few common WinAnsi glyphs that are not 556 wide: bullet, en dash, em dash, quotes.
				$extra = array( 0x95 => 350, 0x96 => 556, 0x97 => 1000, 0x91 => 222, 0x92 => 222, 0x93 => 333, 0x94 => 333, 0xA0 => 278 );
				$w    += isset( $extra[ $o ] ) ? $extra[ $o ] : 556;
			}
		}
		return $w * $this->size / 1000;
	}

	/** Wrap UTF-8 text to a width; returns array of encoded lines. */
	private function wrap( $text, $max ) {
		$lines = array();
		foreach ( preg_split( "/\r\n|\n|\r/", (string) $text ) as $para ) {
			$words = preg_split( '/ +/', $this->enc( $para ) );
			$line  = '';
			foreach ( $words as $word ) {
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->width( $try ) <= $max ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
				}
				// Hard-break words longer than the column.
				while ( $this->width( $word ) > $max && strlen( $word ) > 1 ) {
					$cut = strlen( $word );
					while ( $cut > 1 && $this->width( substr( $word, 0, $cut ) ) > $max ) {
						$cut--;
					}
					$lines[] = substr( $word, 0, $cut );
					$word    = substr( $word, $cut );
				}
				$line = $word;
			}
			$lines[] = $line;
		}
		return $lines;
	}

	/* -------- drawing -------- */

	private function out( $s ) {
		$this->pages[ $this->cur ] .= $s . "\n";
	}

	/** F1 Helvetica, F2 Bold, F3 Oblique, F4 Bold Oblique. */
	private function fname() {
		return 'F' . ( 1 + ( $this->bold ? 1 : 0 ) + ( $this->italic ? 2 : 0 ) );
	}

	private function font_cmd() {
		return sprintf( 'BT /%s %.2F Tf ET', $this->fname(), $this->size );
	}

	private function raw_text( $x, $y_top, $enc ) {
		$y = self::H - $y_top;
		$this->out( sprintf( 'BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET', $this->fname(), $this->size, $x, $y, $this->esc( $enc ) ) );
	}

	private function rect( $x, $y_top, $w, $h, $fill = false ) {
		$this->out( sprintf( '%.2F %.2F %.2F %.2F re %s', $x, self::H - $y_top - $h, $w, $h, $fill ? 'f' : 'S' ) );
	}

	public function add_page() {
		$this->pages[] = '';
		$this->cur     = count( $this->pages ) - 1;
		$this->out( '0.6 w 0.75 G' );
		// Footer
		$b = $this->bold;
		$s = $this->size;
		$this->bold = false;
		$this->size = 8;
		$this->out( '0.35 g' );
		$this->raw_text( self::M, self::H - 30, $this->enc( $this->footer ) );
		$pn = $this->enc( 'Page ' . ( $this->cur + 1 ) . ' of {nb}' );
		$this->raw_text( self::W - self::M - $this->width( $pn ) - 6, self::H - 30, $pn );
		$this->out( '0 g' );
		$this->bold = $b;
		$this->size = $s;
		$this->y    = self::M;
	}

	private function ensure( $h ) {
		if ( $this->cur < 0 || $this->y + $h > self::H - self::M - 10 ) {
			if ( $this->box && $this->cur >= 0 ) {
				// Close this page's part of the box; it continues on the next page.
				$this->box_segment( $this->y + 4 );
			}
			$this->add_page();
			if ( $this->box ) {
				$this->box['y'] = $this->y - 6;
			}
			if ( $this->table_header ) {
				call_user_func( $this->table_header );
			}
			return true;
		}
		return false;
	}

	public function font( $bold, $size, $italic = false ) {
		$this->bold   = (bool) $bold;
		$this->size   = (float) $size;
		$this->italic = (bool) $italic || $this->force_i;
	}

	/** Turn italics on for everything until turned off again. */
	public function italics( $on ) {
		$this->force_i = (bool) $on;
		$this->italic  = $this->force_i;
	}

	/** Default line height and the space added after every paragraph. */
	public function spacing( $lead, $gap = 0 ) {
		$this->lead = (float) $lead;
		$this->gap  = (float) $gap;
	}

	/** Motion wording: bold italic, slightly larger, with a bar down the left. */
	public function motion( $text, $indent = 0 ) {
		$this->font( true, 10.5, true );
		$top = $this->y;
		$pg  = $this->cur;
		$this->paragraph( $text, $indent + 10, 1.45 );
		if ( $pg === $this->cur ) {
			$this->out( sprintf( 'q 2 w 0.35 G %.2F %.2F m %.2F %.2F l S Q', $this->cl() + $indent + 2, self::H - $top - 1, $this->cl() + $indent + 2, self::H - ( $this->y - $this->gap ) + 2 ) );
		}
		$this->font( false, 10 );
	}

	public function space( $h ) {
		$this->y += $h;
	}

	public function heading( $text, $size = 14 ) {
		$this->font( true, $size );
		$this->paragraph( $text, 0, 1.25 );
		$this->font( false, 10 );
	}

	public function paragraph( $text, $indent = 0, $lead = null ) {
		$lh    = $this->size * ( null === $lead ? $this->lead : $lead );
		$lines = $this->wrap( $text, $this->cw() - $indent );
		foreach ( $lines as $l ) {
			$this->ensure( $lh );
			$this->raw_text( $this->cl() + $indent, $this->y + $this->size, $l );
			$this->y += $lh;
		}
		$this->y += $this->gap;
	}

	/** A list of short entries (names) laid out in columns, row by row. */
	public function columns( $items, $cols = 3, $indent = 0, $lead = 1.4 ) {
		$cols = max( 1, (int) $cols );
		$w    = ( $this->cw() - $indent ) / $cols;
		$lh   = $this->size * $lead;
		foreach ( array_chunk( array_values( $items ), $cols ) as $row ) {
			$wrapped = array();
			$n       = 1;
			foreach ( $row as $item ) {
				$lines     = $this->wrap( $item, $w - 8 );
				$wrapped[] = $lines;
				$n         = max( $n, count( $lines ) );
			}
			$this->ensure( $lh * $n );
			foreach ( $wrapped as $i => $lines ) {
				foreach ( $lines as $j => $l ) {
					$this->raw_text( $this->cl() + $indent + $i * $w, $this->y + $this->size + $j * $lh, $l );
				}
			}
			$this->y += $lh * $n;
		}
	}

	/** Label/value rows. */
	public function definition_list( $pairs, $label_w = 150 ) {
		foreach ( $pairs as $label => $value ) {
			$this->font( false, 10 );
			$lines = $this->wrap( $value, $this->cw() - $label_w );
			$lh    = 14.5;
			$this->ensure( $lh * count( $lines ) );
			$this->font( true, 10 );
			$this->raw_text( $this->cl(), $this->y + 10, $this->enc( $label ) );
			$this->font( false, 10 );
			foreach ( $lines as $i => $l ) {
				$this->raw_text( $this->cl() + $label_w, $this->y + 10, $l );
				$this->y += $lh;
			}
		}
	}

	public function rule() {
		$this->ensure( 10 );
		$this->out( sprintf( '%.2F %.2F m %.2F %.2F l S', $this->cl(), self::H - $this->y - 4, $this->cl() + $this->cw(), self::H - $this->y - 4 ) );
		$this->y += 10;
	}

	/**
	 * Table. $widths are fractions of the content width. $align: 'L' or 'R' per column.
	 */
	public function table( $headers, $rows, $widths, $align = array(), $size = 9 ) {
		$total = self::W - 2 * self::M;
		$cols  = array();
		foreach ( $widths as $f ) {
			$cols[] = $f * $total;
		}
		$pad = 4;
		$lh  = $size * 1.3;

		$draw_row = function ( $cells, $is_header ) use ( $cols, $pad, $lh, $size, $align ) {
			$this->font( $is_header, $size );
			$wrapped = array();
			$n       = 1;
			foreach ( $cells as $i => $c ) {
				$wrapped[ $i ] = $this->wrap( $c, $cols[ $i ] - 2 * $pad );
				$n             = max( $n, count( $wrapped[ $i ] ) );
			}
			$h = $n * $lh + 2 * $pad - 2;
			return array( $wrapped, $h );
		};

		$render = function ( $wrapped, $h, $is_header ) use ( $cols, $pad, $lh, $size, $align ) {
			$x = self::M;
			if ( $is_header ) {
				$this->out( '0.92 g' );
				$this->rect( self::M, $this->y, array_sum( $cols ), $h, true );
				$this->out( '0 g' );
			}
			$this->font( $is_header, $size );
			foreach ( $cols as $i => $w ) {
				$this->rect( $x, $this->y, $w, $h );
				$yy = $this->y + $pad + $size - 1;
				foreach ( $wrapped[ $i ] as $line ) {
					$tx = ( isset( $align[ $i ] ) && 'R' === $align[ $i ] ) ? $x + $w - $pad - $this->width( $line ) : $x + $pad;
					$this->raw_text( $tx, $yy, $line );
					$yy += $lh;
				}
				$x += $w;
			}
			$this->y += $h;
		};

		$header_fn = function () use ( $headers, $draw_row, $render ) {
			list( $w, $h ) = $draw_row( $headers, true );
			$render( $w, $h, true );
		};

		list( $hw, $hh ) = $draw_row( $headers, true );
		$this->ensure( $hh + 20 );
		$header_fn();
		$this->table_header = $header_fn;
		foreach ( $rows as $r ) {
			list( $w, $h ) = $draw_row( $r, false );
			$this->ensure( $h );
			$render( $w, $h, false );
		}
		$this->table_header = null;
		$this->font( false, 10 );
		$this->y += 8;
	}

	/* -------- output -------- */

	public function output() {
		if ( $this->cur < 0 ) {
			$this->add_page();
		}
		$nb      = count( $this->pages );
		$objs    = array();
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$objs[6] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';
		$objs[7] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-BoldOblique /Encoding /WinAnsiEncoding >>';
		$objs[5] = sprintf( '<< /Title (%s) /Producer (Boxing Canada Committees) /CreationDate (D:%s) >>', $this->esc( $this->enc( $this->title ) ), gmdate( 'YmdHis' ) . 'Z' );

		$kids = array();
		$next = 8;
		foreach ( $this->pages as $content ) {
			$content  = str_replace( '{nb}', (string) $nb, $content );
			$page_id  = $next++;
			$cont_id  = $next++;
			$kids[]   = $page_id . ' 0 R';
			$objs[ $page_id ] = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 6 0 R /F4 7 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $cont_id );
			$objs[ $cont_id ] = '<< /Length ' . strlen( $content ) . " >>\nstream\n" . $content . "endstream";
		}
		$objs[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $nb . ' >>';
		ksort( $objs );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objs as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$max  = max( array_keys( $objs ) );
		$pdf .= "xref\n0 " . ( $max + 1 ) . "\n0000000000 65535 f \n";
		for ( $i = 1; $i <= $max; $i++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", isset( $offsets[ $i ] ) ? $offsets[ $i ] : 0 );
		}
		$pdf .= "trailer\n<< /Size " . ( $max + 1 ) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $pdf;
	}
}
