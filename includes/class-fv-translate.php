<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Machine translation between the English and French fields of the admin screens.
 *
 * A "Translate" button appears between every English/French pair of fields. The text is sent from
 * the WordPress server (so the service key is never exposed to the browser) to one of:
 *  - Microsoft Translator (Azure) — Canadian French; free tier 2 million characters a month;
 *  - DeepL API — free tier 500,000 characters a month;
 *  - MyMemory — no key needed; small daily allowance.
 * The translation is placed in the other field and marked "Machine translation — please review".
 */
class FV_Translate {

	const OPT = 'fv_translate';

	public static function init() {
		add_action( 'wp_ajax_fv_translate', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_fv_save_translate', array( __CLASS__, 'do_save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPT, array() ), array(
			'provider'     => '',
			'azure_key'    => '',
			'azure_region' => 'canadacentral',
			'deepl_key'    => '',
			'mm_email'     => '',
		) );
	}

	public static function enabled() {
		$s = self::settings();
		return ( 'azure' === $s['provider'] && $s['azure_key'] ) || ( 'deepl' === $s['provider'] && $s['deepl_key'] ) || 'mymemory' === $s['provider'];
	}

	private static function can_use() {
		return is_user_logged_in() && ( FV_Perm::is_admin() || FV_Perm::editable_committees() );
	}

	/* ------------------------------------------------------------ providers */

	/** Translate $text from $from to $to ('en'|'fr'). Returns string or WP_Error. */
	public static function translate( $text, $from, $to ) {
		$s    = self::settings();
		$text = (string) $text;
		if ( '' === trim( $text ) ) {
			return '';
		}
		switch ( $s['provider'] ) {
			case 'azure':
				return self::azure( $text, $from, $to, $s );
			case 'deepl':
				return self::deepl( $text, $from, $to, $s );
			case 'mymemory':
				return self::mymemory( $text, $from, $to, $s );
		}
		return new WP_Error( 'fv_tr_off', __( 'Automatic translation is not set up. An administrator can set it up under Governance › Translation.', 'formal-voting' ) );
	}

	private static function http_error( $res, $service ) {
		if ( is_wp_error( $res ) ) {
			/* translators: 1 service 2 error */
			return new WP_Error( 'fv_tr_http', sprintf( __( 'Could not reach %1$s: %2$s', 'formal-voting' ), $service, $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$msg  = '';
		if ( is_array( $body ) ) {
			$msg = $body['error']['message'] ?? ( $body['message'] ?? ( $body['responseDetails'] ?? '' ) );
		}
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			/* translators: %s service */
			return new WP_Error( 'fv_tr_auth', sprintf( __( '%s refused the key. Check the key (and region) under Governance › Translation.', 'formal-voting' ), $service ) . ( $msg ? ' (' . $msg . ')' : '' ) );
		}
		if ( in_array( $code, array( 429, 456 ), true ) ) {
			/* translators: %s service */
			return new WP_Error( 'fv_tr_quota', sprintf( __( 'The %s free allowance has been used up for now. Try again later.', 'formal-voting' ), $service ) );
		}
		/* translators: 1 service 2 HTTP code */
		return new WP_Error( 'fv_tr_err', sprintf( __( '%1$s returned an error (%2$d).', 'formal-voting' ), $service, $code ) . ( $msg ? ' ' . $msg : '' ) );
	}

	private static function azure( $text, $from, $to, $s ) {
		$url = add_query_arg( array( 'api-version' => '3.0', 'from' => $from, 'to' => 'fr' === $to ? 'fr-CA' : 'en', 'textType' => 'plain' ), 'https://api.cognitive.microsofttranslator.com/translate' );
		$headers = array( 'Ocp-Apim-Subscription-Key' => $s['azure_key'], 'Content-Type' => 'application/json; charset=UTF-8' );
		if ( $s['azure_region'] && 'global' !== $s['azure_region'] ) {
			$headers['Ocp-Apim-Subscription-Region'] = $s['azure_region'];
		}
		$res = wp_remote_post( $url, array( 'timeout' => 20, 'headers' => $headers, 'body' => wp_json_encode( array( array( 'Text' => $text ) ) ) ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return self::http_error( $res, 'Microsoft Translator' );
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		return isset( $body[0]['translations'][0]['text'] ) ? (string) $body[0]['translations'][0]['text'] : new WP_Error( 'fv_tr_bad', __( 'Unexpected answer from Microsoft Translator.', 'formal-voting' ) );
	}

	private static function deepl( $text, $from, $to, $s ) {
		$host = ':fx' === substr( $s['deepl_key'], -3 ) ? 'https://api-free.deepl.com' : 'https://api.deepl.com';
		$res  = wp_remote_post( $host . '/v2/translate', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'DeepL-Auth-Key ' . $s['deepl_key'], 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'text' => array( $text ), 'source_lang' => strtoupper( $from ), 'target_lang' => 'fr' === $to ? 'FR' : 'EN-US', 'preserve_formatting' => true ) ),
		) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return self::http_error( $res, 'DeepL' );
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		return isset( $body['translations'][0]['text'] ) ? (string) $body['translations'][0]['text'] : new WP_Error( 'fv_tr_bad', __( 'Unexpected answer from DeepL.', 'formal-voting' ) );
	}

	/** MyMemory takes up to 500 bytes per request: translate line by line, splitting long lines. */
	private static function mymemory( $text, $from, $to, $s ) {
		$out = array();
		foreach ( preg_split( "/\r\n|\n/", $text ) as $line ) {
			if ( '' === trim( $line ) ) {
				$out[] = $line;
				continue;
			}
			$parts = array();
			$chunk = '';
			foreach ( preg_split( '/(?<=[.!?;:])\s+/u', $line ) as $sentence ) {
				if ( strlen( $chunk . ' ' . $sentence ) > 450 && '' !== $chunk ) {
					$parts[] = $chunk;
					$chunk   = '';
				}
				$chunk = trim( $chunk . ' ' . $sentence );
			}
			$parts[] = $chunk;
			$done    = array();
			foreach ( $parts as $p ) {
				$args = array( 'q' => $p, 'langpair' => $from . '|' . ( 'fr' === $to ? 'fr-CA' : 'en-CA' ) );
				if ( $s['mm_email'] ) {
					$args['de'] = $s['mm_email'];
				}
				$res = wp_remote_get( add_query_arg( array_map( 'rawurlencode', $args ), 'https://api.mymemory.translated.net/get' ), array( 'timeout' => 20 ) );
				if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
					return self::http_error( $res, 'MyMemory' );
				}
				$body = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( ! isset( $body['responseData']['translatedText'] ) || 200 !== (int) ( $body['responseStatus'] ?? 0 ) ) {
					return new WP_Error( 'fv_tr_quota', __( 'MyMemory could not translate this (its free daily allowance may be used up).', 'formal-voting' ) );
				}
				$done[] = html_entity_decode( (string) $body['responseData']['translatedText'], ENT_QUOTES, 'UTF-8' );
			}
			$out[] = implode( ' ', $done );
		}
		return implode( "\n", $out );
	}

	/* ----------------------------------------------------------------- ajax */

	public static function ajax() {
		check_ajax_referer( 'fv_translate', 'nonce' );
		if ( ! self::can_use() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'formal-voting' ) ), 403 );
		}
		$from = 'fr' === ( $_POST['from'] ?? '' ) ? 'fr' : 'en';
		$to   = 'en' === $from ? 'fr' : 'en';
		$text = (string) wp_unslash( $_POST['text'] ?? '' );
		if ( mb_strlen( $text ) > 10000 ) {
			wp_send_json_error( array( 'message' => __( 'This text is too long to translate in one go (10,000 characters at most).', 'formal-voting' ) ) );
		}
		$r = self::translate( $text, $from, $to );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'text' => $r ) );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_fv' !== $hook ) {
			return;
		}
		self::enqueue();
	}

	public static function enqueue() {
		if ( ! self::can_use() ) {
			return;
		}
		wp_enqueue_script( 'fv-translate', FV_URL . 'assets/translate.js', array(), FV_VERSION, true );
		wp_localize_script( 'fv-translate', 'FVTranslate', array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'fv_translate' ),
			'enabled' => self::enabled(),
			'setup'   => '',
			'i18n'    => array(
				'failed'    => FV_I18n::screens_in_french() ? 'La traduction a échoué.' : 'Translation failed.',
				'noAnswer'  => FV_I18n::screens_in_french() ? 'La traduction a échoué : le serveur n’a pas répondu.' : 'Translation failed: no answer from the server.',
				'toFr'      => __( 'Translate to French →', 'formal-voting' ),
				'toEn'      => __( '← Translate to English', 'formal-voting' ),
				'working'   => __( 'Translating…', 'formal-voting' ),
				'replaceFr' => __( 'Replace the French text that is already there?', 'formal-voting' ),
				'replaceEn' => __( 'Replace the English text that is already there?', 'formal-voting' ),
				'empty'     => __( 'There is nothing to translate yet.', 'formal-voting' ),
				'review'    => __( 'Machine translation — please review', 'formal-voting' ),
				'off'       => __( 'Automatic translation is not set up yet.', 'formal-voting' ),
				'setupLink' => __( 'Set it up', 'formal-voting' ),
			),
		) );
	}

	/* ------------------------------------------------------------- settings */

	private static function masked( $key ) {
		return $key ? str_repeat( '•', 8 ) . substr( $key, -4 ) : '';
	}

	public static function view_settings() {
		$s = self::settings();
		FV_Admin::back_link( esc_url( FV_Admin::url() ), esc_html__( 'All committees', 'formal-voting' ) );
		echo '<h1>' . esc_html__( 'Automatic translation', 'formal-voting' ) . '</h1>';
		echo '<p class="description" style="max-width:780px">' . esc_html__( 'Adds "Translate to French →" and "← Translate to English" buttons between the English and French fields of agenda items, motions, notes, minutes contributions, committees and meetings. Text is sent from this website to the service chosen below. Machine translations are marked for review: always have a person read official text before it is voted on or approved.', 'formal-voting' ) . '</p>';
		FV_Admin::form_open( 'save_translate', array(), 'class="fv-panel" style="max-width:780px"' );
		echo '<table class="form-table"><tr><th>' . esc_html__( 'Service', 'formal-voting' ) . '</th><td>';
		$opts = array(
			''         => __( 'Off', 'formal-voting' ),
			'azure'    => __( 'Microsoft Translator (Azure) — Canadian French, 2 million characters a month free (recommended)', 'formal-voting' ),
			'deepl'    => __( 'DeepL — 500,000 characters a month free', 'formal-voting' ),
			'mymemory' => __( 'MyMemory — no key needed; small daily allowance (for trying it out)', 'formal-voting' ),
		);
		foreach ( $opts as $k => $label ) {
			echo '<label style="display:block;margin:4px 0"><input type="radio" name="provider" value="' . esc_attr( $k ) . '" ' . checked( $s['provider'], $k, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</td></tr>';
		echo '<tr><th><label for="fv-az-key">' . esc_html__( 'Azure key', 'formal-voting' ) . '</label></th><td><input type="password" id="fv-az-key" name="azure_key" class="regular-text" autocomplete="off" placeholder="' . esc_attr( $s['azure_key'] ? self::masked( $s['azure_key'] ) : __( 'KEY 1 from the Azure portal', 'formal-voting' ) ) . '"><p class="description">' . esc_html__( 'Azure portal › your Translator resource › Keys and Endpoint › KEY 1. Leave blank to keep the saved key.', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr><th><label for="fv-az-region">' . esc_html__( 'Azure region', 'formal-voting' ) . '</label></th><td><input type="text" id="fv-az-region" name="azure_region" class="regular-text" value="' . esc_attr( $s['azure_region'] ) . '"><p class="description">' . esc_html__( 'The "Location/Region" shown next to the keys, e.g. canadacentral. Use "global" if the resource was created as Global.', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr><th><label for="fv-dl-key">' . esc_html__( 'DeepL key', 'formal-voting' ) . '</label></th><td><input type="password" id="fv-dl-key" name="deepl_key" class="regular-text" autocomplete="off" placeholder="' . esc_attr( $s['deepl_key'] ? self::masked( $s['deepl_key'] ) : '' ) . '"><p class="description">' . esc_html__( 'Only needed for DeepL. Leave blank to keep the saved key.', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr><th><label for="fv-mm">' . esc_html__( 'MyMemory contact email', 'formal-voting' ) . '</label></th><td><input type="email" id="fv-mm" name="mm_email" class="regular-text" value="' . esc_attr( $s['mm_email'] ) . '"><p class="description">' . esc_html__( 'Optional; raises MyMemory\'s daily allowance.', 'formal-voting' ) . '</p></td></tr>';
		echo '</table><p><button class="button button-primary">' . esc_html__( 'Save', 'formal-voting' ) . '</button> ';
		if ( $s['azure_key'] || $s['deepl_key'] ) {
			echo '<label style="margin-left:12px"><input type="checkbox" name="clear_keys" value="1"> ' . esc_html__( 'Remove the saved keys', 'formal-voting' ) . '</label>';
		}
		echo '</p></form>';
		echo '<div class="fv-panel" style="max-width:780px"><h2>' . esc_html__( 'Try it', 'formal-voting' ) . '</h2><div class="fv-bi"><textarea name="fv_try" rows="3">' . esc_textarea( __( 'The meeting was called to order at 7:00 p.m. The minutes of the previous meeting were approved as circulated.', 'formal-voting' ) ) . '</textarea><textarea name="fv_try_fr" lang="fr" rows="3" placeholder="Français"></textarea></div><p class="description">' . esc_html__( 'Save the settings first, then use the button between the two boxes.', 'formal-voting' ) . '</p></div>';
	}

	public static function do_save() {
		check_admin_referer( 'fv_save_translate' );
		if ( ! FV_Perm::is_admin() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'formal-voting' ), '', array( 'response' => 403 ) );
		}
		$s             = self::settings();
		$p             = sanitize_key( $_POST['provider'] ?? '' );
		$s['provider'] = in_array( $p, array( 'azure', 'deepl', 'mymemory' ), true ) ? $p : '';
		$region        = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['azure_region'] ?? '' ) ) );
		$s['azure_region'] = $region ? $region : 'global';
		$s['mm_email'] = sanitize_email( wp_unslash( $_POST['mm_email'] ?? '' ) );
		foreach ( array( 'azure_key', 'deepl_key' ) as $k ) {
			$v = trim( (string) wp_unslash( $_POST[ $k ] ?? '' ) );
			if ( '' !== $v ) {
				$s[ $k ] = preg_replace( '/[^A-Za-z0-9:\-_]/', '', $v );
			}
		}
		if ( ! empty( $_POST['clear_keys'] ) ) {
			$s['azure_key'] = '';
			$s['deepl_key'] = '';
		}
		update_option( self::OPT, $s, false );
		FV_DB::audit( 'translation_settings', $s['provider'] );
		$warn = ( 'azure' === $s['provider'] && ! $s['azure_key'] ) || ( 'deepl' === $s['provider'] && ! $s['deepl_key'] );
		FV_Admin::back( array( 'view' => 'translation' ), $warn ? __( 'Saved, but the chosen service needs a key before the buttons work.', 'formal-voting' ) : __( 'Translation settings saved.', 'formal-voting' ), $warn ? 'error' : 'success' );
	}
}
