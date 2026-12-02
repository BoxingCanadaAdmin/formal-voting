<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Light formatting for agenda item text, motions, notes and suggestions.
 *
 * Text is stored as typed. These simple marks are understood when it is shown:
 *   [link text](https://example.org)   a link (also mailto:)
 *   https://example.org                a bare web address becomes a link
 *   **bold**                           bold
 *   - item  /  * item                  bulleted list (one item per line)
 *   1. item                            numbered list
 * A blank line starts a new paragraph. On web pages this becomes HTML (passed through
 * wp_kses_post); in PDFs it becomes plain text with "•" bullets and "text (address)" links.
 */
class FV_Text {

	const LINK = '/\[([^\]\n]+)\]\(((?:https?:\/\/|mailto:)[^\s)]+)\)/i';
	const BARE = '~(?<![="\'(>\]])\b(https?://[^\s<>"\')\]]+[^\s<>"\')\].,;:!?])~i';

	/** Inline marks → HTML for one line. */
	private static function inline( $s ) {
		$links = array();
		// Protect [text](url) first so the address inside is not linked twice.
		$s = preg_replace_callback( self::LINK, function ( $m ) use ( &$links ) {
			$links[] = '<a href="' . esc_url( $m[2] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $m[1] ) . '</a>';
			return "\x01" . ( count( $links ) - 1 ) . "\x02";
		}, $s );
		// Bare addresses, outside existing HTML tags.
		$parts = preg_split( '/(<[^>]+>)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE );
		$in_a  = false;
		foreach ( $parts as $i => $p ) {
			if ( '' === $p ) {
				continue;
			}
			if ( '<' === $p[0] ) {
				if ( preg_match( '/^<a\b/i', $p ) ) {
					$in_a = true;
				} elseif ( preg_match( '/^<\/a>/i', $p ) ) {
					$in_a = false;
				}
				continue;
			}
			if ( ! $in_a ) {
				$parts[ $i ] = preg_replace_callback( self::BARE, function ( $m ) {
					return '<a href="' . esc_url( $m[1] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $m[1] ) . '</a>';
				}, $p );
			}
		}
		$s = implode( '', $parts );
		$s = preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $s );
		return preg_replace_callback( "/\x01(\d+)\x02/", function ( $m ) use ( $links ) {
			return $links[ (int) $m[1] ];
		}, $s );
	}

	/**
	 * One line of plain text (a meeting location, say) as HTML: escaped, with web addresses made into links that open
	 * in a new tab. Also catches addresses typed without https:// (www.…, zoom.us/…, meet.google.com/…, teams.…).
	 */
	public static function links( $text ) {
		$text = (string) $text;
		$re   = '~(?<![@\w.])((?:https?://|www\.|(?:[a-z0-9-]+\.)*(?:zoom\.us|zoomgov\.com|meet\.google\.com|teams\.microsoft\.com|teams\.live\.com|webex\.com|gotomeeting\.com|whereby\.com|meet\.jit\.si)(?=[/\s]|$))[^\s<>"]*[^\s<>".,;:!?)\]])~i';
		$out  = '';
		$pos  = 0;
		if ( preg_match_all( $re, $text, $mm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $mm[1] as $m ) {
				$out .= esc_html( substr( $text, $pos, $m[1] - $pos ) );
				$url  = preg_match( '~^https?://~i', $m[0] ) ? $m[0] : 'https://' . $m[0];
				$out .= '<a class="fv-loc-link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $m[0] ) . '</a>';
				$pos  = $m[1] + strlen( $m[0] );
			}
		}
		return $out . esc_html( substr( $text, $pos ) );
	}

	/** Formatted HTML for a web page. */
	public static function html( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", trim( (string) $text ) );
		if ( '' === $text ) {
			return '';
		}
		$out   = '';
		$para  = array();
		$list  = null; // 'ul' | 'ol'
		$items = array();
		$flush_para = function () use ( &$para, &$out ) {
			if ( $para ) {
				$out .= '<p>' . implode( "<br>\n", $para ) . "</p>\n";
				$para = array();
			}
		};
		$flush_list = function () use ( &$list, &$items, &$out ) {
			if ( $list ) {
				$out  .= '<' . $list . '><li>' . implode( '</li><li>', $items ) . '</li></' . $list . ">\n";
				$list  = null;
				$items = array();
			}
		};
		foreach ( explode( "\n", $text ) as $line ) {
			$t = trim( $line );
			if ( '' === $t ) {
				$flush_para();
				$flush_list();
				continue;
			}
			if ( preg_match( '/^(?:[-*•])\s+(.+)$/u', $t, $m ) ) {
				$flush_para();
				if ( 'ul' !== $list ) {
					$flush_list();
					$list = 'ul';
				}
				$items[] = self::inline( $m[1] );
				continue;
			}
			if ( preg_match( '/^\d{1,3}[.)]\s+(.+)$/', $t, $m ) ) {
				$flush_para();
				if ( 'ol' !== $list ) {
					$flush_list();
					$list = 'ol';
				}
				$items[] = self::inline( $m[1] );
				continue;
			}
			$flush_list();
			$para[] = self::inline( $t );
		}
		$flush_para();
		$flush_list();
		$allowed = wp_kses_allowed_html( 'post' );
		$allowed['a']['target'] = true;
		$allowed['a']['rel']    = true;
		return wp_kses( $out, $allowed );
	}

	/** Plain text for PDFs: bullets as "•", links as "text (address)", marks removed. */
	public static function plain( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		// Existing HTML links (older text): keep the address.
		$text = preg_replace( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', '$2 ($1)', $text );
		$text = preg_replace( '/<\/(p|li|div)>|<br\s*\/?>/i', "\n", $text );
		$text = preg_replace( '/<li[^>]*>/i', '- ', $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace_callback( self::LINK, function ( $m ) {
			return 0 === stripos( $m[2], 'mailto:' ) ? $m[1] . ' (' . substr( $m[2], 7 ) . ')' : ( $m[1] === $m[2] ? $m[2] : $m[1] . ' (' . $m[2] . ')' );
		}, $text );
		$text = preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '$1', $text );
		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$t = trim( $line );
			if ( preg_match( '/^(?:[-*•])\s+(.+)$/u', $t, $m ) ) {
				$lines[] = '•  ' . $m[1];
			} else {
				$lines[] = $t;
			}
		}
		return trim( preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}
}
