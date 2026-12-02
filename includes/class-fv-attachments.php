<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Links and documents attached to agenda items.
 *
 * Documents are stored privately (not in the public media library) under
 * uploads/formal-voting-records/documents/ with random names, and are served only to voters
 * signed in to that meeting and to administrators.
 */
class FV_Attachments {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
	}

	/** File types that can be uploaded. */
	public static function mimes() {
		return apply_filters( 'fv_attachment_mimes', array(
			'pdf'  => 'application/pdf',
			'doc'  => 'application/msword',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'  => 'application/vnd.ms-excel',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'ppt'  => 'application/vnd.ms-powerpoint',
			'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'odt'  => 'application/vnd.oasis.opendocument.text',
			'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
			'txt'  => 'text/plain',
			'csv'  => 'text/csv',
			'jpg|jpeg' => 'image/jpeg',
			'png'  => 'image/png',
		) );
	}

	public static function dir() {
		return FV_Install::records_dir() . '/documents';
	}

	/** An item's attachments; $scope 'item' (with the item text) or 'motion' (with its motion), or null for both. */
	public static function for_item( $ballot_id, $scope = null ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'attachments' ) . ' WHERE ballot_id = %d ORDER BY sort_order ASC, id ASC', $ballot_id ) );
		return null === $scope ? $rows : self::scoped( $rows, $scope );
	}

	public static function scoped( $list, $scope ) {
		return array_values( array_filter( (array) $list, function ( $a ) use ( $scope ) {
			return ( $a->scope ? $a->scope : 'item' ) === $scope;
		} ) );
	}

	/** All attachments of a meeting's items, keyed by ballot id. */
	public static function for_meeting( $meeting_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT a.* FROM ' . FV_DB::t( 'attachments' ) . ' a JOIN ' . FV_DB::t( 'ballots' ) . ' b ON b.id = a.ballot_id WHERE b.meeting_id = %d ORDER BY a.sort_order ASC, a.id ASC',
			$meeting_id
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->ballot_id ][] = $r;
		}
		return $out;
	}

	public static function for_committee( $cid ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'attachments' ) . ' WHERE committee_id = %d AND ballot_id = 0 ORDER BY sort_order ASC, id ASC', $cid ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'attachments' ) . ' WHERE id = %d', $id ) );
	}

	public static function title( $a, $lang = null ) {
		$t = FV_I18n::pick( (string) $a->title, (string) $a->title_fr, $lang );
		if ( '' !== trim( $t ) ) {
			return $t;
		}
		return 'file' === $a->kind ? $a->original_name : preg_replace( '#^https?://#', '', $a->url );
	}

	/** Where the attachment opens: the link itself, or the protected document URL. */
	public static function href( $a ) {
		return 'file' === $a->kind ? add_query_arg( 'fv_doc', (int) $a->id, home_url( '/' ) ) : $a->url;
	}

	private static function next_order( $owner, $is_committee, $scope = 'item' ) {
		global $wpdb;
		return 10 + (int) ( $is_committee
			? $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sort_order) FROM ' . FV_DB::t( 'attachments' ) . ' WHERE committee_id = %d AND ballot_id = 0', $owner->id ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sort_order) FROM ' . FV_DB::t( 'attachments' ) . ' WHERE ballot_id = %d AND scope = %s', $owner->id, $scope ) ) );
	}

	private static function owner_cols( $owner, $is_committee, $scope = 'item' ) {
		return $is_committee ? array( 'ballot_id' => 0, 'committee_id' => $owner->id, 'scope' => 'item' ) : array( 'ballot_id' => $owner->id, 'committee_id' => 0, 'scope' => 'motion' === $scope ? 'motion' : 'item' );
	}

	private static function clean_meta( $title, $title_fr, $lang ) {
		return array(
			'title'    => sanitize_text_field( $title ),
			'title_fr' => sanitize_text_field( $title_fr ),
			'lang'     => in_array( $lang, array( 'en', 'fr' ), true ) ? $lang : '',
		);
	}

	public static function add_link( $b, $url, $title, $title_fr, $lang, $is_committee = false, $scope = 'item' ) {
		global $wpdb;
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		if ( '' === $url || ! preg_match( '#^https?://[^\s/]+\.[^\s]+#i', $url ) ) {
			return new WP_Error( 'fv_url', __( 'Enter a full web address starting with https://', 'formal-voting' ) );
		}
		$wpdb->insert( FV_DB::t( 'attachments' ), array_merge( self::clean_meta( $title, $title_fr, $lang ), self::owner_cols( $b, $is_committee, $scope ), array(
			'kind'       => 'url',
			'url'        => $url,
			'sort_order' => self::next_order( $b, $is_committee, $scope ),
			'created_at' => FV_DB::now(),
		) ) );
		FV_DB::audit( 'attachment_added', $url, $is_committee ? null : $b->meeting_id, $is_committee ? null : $b->id );
		return (int) $wpdb->insert_id;
	}

	public static function add_file( $b, $file, $title, $title_fr, $lang, $is_committee = false, $scope = 'item' ) {
		global $wpdb;
		$stored = self::store_upload( $file );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$name = $stored['original_name'];
		$wpdb->insert( FV_DB::t( 'attachments' ), array_merge( self::clean_meta( $title, $title_fr, $lang ), self::owner_cols( $b, $is_committee, $scope ), array(
			'kind'          => 'file',
			'sort_order'    => self::next_order( $b, $is_committee, $scope ),
			'created_at'    => FV_DB::now(),
		), $stored ) );
		FV_DB::audit( 'attachment_added', $name, $is_committee ? null : $b->meeting_id, $is_committee ? null : $b->id );
		return (int) $wpdb->insert_id;
	}

	/** Check and store an uploaded document. Returns the file columns, or WP_Error. */
	private static function store_upload( $file ) {
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			$err = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
			return new WP_Error( 'fv_upload', in_array( $err, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true )
				/* translators: %s size */
				? sprintf( __( 'The file is too large. The maximum upload size on this site is %s.', 'formal-voting' ), size_format( wp_max_upload_size() ) )
				: __( 'Choose a file to upload.', 'formal-voting' ) );
		}
		if ( (int) $file['size'] > wp_max_upload_size() ) {
			/* translators: %s size */
			return new WP_Error( 'fv_upload', sprintf( __( 'The file is too large. The maximum upload size on this site is %s.', 'formal-voting' ), size_format( wp_max_upload_size() ) ) );
		}
		$name  = sanitize_file_name( wp_basename( (string) $file['name'] ) );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name, self::mimes() );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return new WP_Error( 'fv_type', __( 'That type of file is not allowed. Upload a PDF, Word, Excel, PowerPoint, OpenDocument, text, CSV, JPG or PNG file.', 'formal-voting' ) );
		}
		FV_Install::create_records_dir();
		if ( ! is_dir( self::dir() ) ) {
			wp_mkdir_p( self::dir() );
		}
		$stored = wp_generate_password( 24, false ) . '.' . $check['ext'];
		if ( ! @move_uploaded_file( $file['tmp_name'], self::dir() . '/' . $stored ) ) { // phpcs:ignore
			return new WP_Error( 'fv_store', __( 'The file could not be saved on the server.', 'formal-voting' ) );
		}
		@chmod( self::dir() . '/' . $stored, 0640 ); // phpcs:ignore
		return array(
			'file'          => $stored,
			'original_name' => $name,
			'mime'          => $check['type'],
			'size'          => (int) $file['size'],
		);
	}

	/**
	 * Edit a saved attachment: titles, language, where it shows (item or motion), the web address of a link,
	 * or a new version of a document (the old file is replaced).
	 */
	public static function update( $a, $title, $title_fr, $lang, $url = '', $file = array(), $scope = null ) {
		global $wpdb;
		$data = self::clean_meta( $title, $title_fr, $lang );
		if ( null !== $scope && ! $a->committee_id ) {
			$data['scope'] = 'motion' === $scope ? 'motion' : 'item';
		}
		if ( 'url' === $a->kind ) {
			$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
			if ( '' === $url || ! preg_match( '#^https?://[^\s/]+\.[^\s]+#i', $url ) ) {
				return new WP_Error( 'fv_url', __( 'Enter a full web address starting with https://', 'formal-voting' ) );
			}
			$data['url'] = $url;
		} elseif ( ! empty( $file['name'] ) ) {
			$stored = self::store_upload( $file );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			// In test mode the old document stays on disk so a reset can bring it back.
			if ( $a->file && ! FV_Test_Mode::item_in_test( (int) $a->ballot_id ) ) {
				$old = self::dir() . '/' . basename( $a->file );
				if ( file_exists( $old ) ) {
					wp_delete_file( $old );
				}
			}
			$data = array_merge( $data, $stored );
		}
		$wpdb->update( FV_DB::t( 'attachments' ), $data, array( 'id' => $a->id ) );
		$b = $a->ballot_id ? FV_DB::ballot( $a->ballot_id ) : null;
		FV_DB::audit( 'attachment_edited', ( $data['title'] ? $data['title'] : ( $data['original_name'] ?? ( $data['url'] ?? $a->original_name ) ) ), $b ? $b->meeting_id : null, $a->ballot_id ? $a->ballot_id : null );
		return true;
	}

	/** Copy an attachment to another item (documents are copied on disk under a new name). */
	public static function copy_to_item( $a, $ballot_id ) {
		global $wpdb;
		$row = (array) $a;
		unset( $row['id'] );
		$row['ballot_id']    = $ballot_id;
		$row['committee_id'] = 0;
		$row['created_at']   = FV_DB::now();
		if ( 'file' === $a->kind && $a->file ) {
			$src = self::dir() . '/' . basename( $a->file );
			if ( ! is_readable( $src ) ) {
				return false;
			}
			$ext         = pathinfo( $a->file, PATHINFO_EXTENSION );
			$row['file'] = wp_generate_password( 24, false ) . ( $ext ? '.' . $ext : '' );
			if ( ! @copy( $src, self::dir() . '/' . $row['file'] ) ) { // phpcs:ignore
				return false;
			}
		}
		return (bool) $wpdb->insert( FV_DB::t( 'attachments' ), $row );
	}

	public static function delete( $a ) {
		global $wpdb;
		// In test mode the document stays on disk so a reset can bring it back.
		if ( 'file' === $a->kind && $a->file && ! FV_Test_Mode::item_in_test( (int) $a->ballot_id ) ) {
			$path = self::dir() . '/' . basename( $a->file );
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
		$wpdb->delete( FV_DB::t( 'attachments' ), array( 'id' => $a->id ) );
	}

	public static function delete_for_item( $ballot_id ) {
		foreach ( self::for_item( $ballot_id ) as $a ) {
			self::delete( $a );
		}
	}

	public static function move( $a, $dir ) {
		global $wpdb;
		$list = $a->committee_id ? self::for_committee( $a->committee_id ) : self::for_item( $a->ballot_id, $a->scope ? $a->scope : 'item' );
		$ids  = array_map( 'intval', wp_list_pluck( $list, 'id' ) );
		$pos  = array_search( (int) $a->id, $ids, true );
		$to   = 'up' === $dir ? $pos - 1 : $pos + 1;
		if ( false === $pos || $to < 0 || $to >= count( $ids ) ) {
			return;
		}
		$ids[ $pos ] = $ids[ $to ];
		$ids[ $to ]  = (int) $a->id;
		foreach ( $ids as $i => $id ) {
			$wpdb->update( FV_DB::t( 'attachments' ), array( 'sort_order' => ( $i + 1 ) * 10 ), array( 'id' => $id ) );
		}
	}

	/** Protected document download: signed-in voters of that meeting, or administrators. */
	public static function serve() {
		if ( empty( $_GET['fv_doc'] ) ) {
			return;
		}
		$a = self::get( absint( $_GET['fv_doc'] ) );
		$b = $a && $a->ballot_id ? FV_DB::ballot( $a->ballot_id ) : null;
		if ( ! $a || 'file' !== $a->kind || ( ! $b && ! $a->committee_id ) ) {
			status_header( 404 );
			wp_die( esc_html( FV_I18n::t( 'doc_missing' ) ), '', array( 'response' => 404 ) );
		}
		$m       = $b ? FV_DB::meeting( $b->meeting_id ) : null;
		$c       = $a->committee_id ? FV_Committees::get( $a->committee_id ) : FV_Committees::for_meeting( $m );
		// Terms of reference are public; item documents follow the agenda's visibility.
		$allowed = ! $b || ( $m && FV_Perm::can_view_agenda( $m ) );
		if ( ! $allowed ) {
			status_header( 403 );
			$page = $c && $c->page_id ? get_permalink( $c->page_id ) : ( $m && $m->vote_page_id ? get_permalink( $m->vote_page_id ) : '' );
			$link = $page ? '<p><a href="' . esc_url( $page ) . '">' . esc_html( FV_I18n::t( 'doc_signin_link' ) ) . '</a></p>' : '';
			wp_die( '<p>' . esc_html( FV_I18n::t( 'doc_signin' ) ) . '</p>' . $link, '', array( 'response' => 403 ) ); // phpcs:ignore -- escaped above.
		}
		$path = self::dir() . '/' . basename( (string) $a->file );
		if ( ! is_readable( $path ) ) {
			status_header( 404 );
			wp_die( esc_html( FV_I18n::t( 'doc_missing' ) ), '', array( 'response' => 404 ) );
		}
		$inline = in_array( $a->mime, array( 'application/pdf', 'image/jpeg', 'image/png', 'text/plain' ), true );
		nocache_headers();
		header( 'Content-Type: ' . $a->mime );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . str_replace( '"', '', $a->original_name ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore
		exit;
	}

	/** Voter-facing list of an item's attachments. */
	public static function render_list( $list ) {
		if ( ! $list ) {
			return '';
		}
		$cur = FV_I18n::lang();
		$h   = '<ul class="fv-attach" aria-label="' . esc_attr( FV_I18n::t( 'attachments' ) ) . '">';
		foreach ( $list as $a ) {
			$tag = '';
			if ( $a->lang ) {
				$tag = ' <span class="fv-attach-lang" lang="' . esc_attr( $a->lang ) . '">' . esc_html( 'fr' === $a->lang ? 'Français' : 'English' ) . '</span>';
			}
			$meta = 'file' === $a->kind ? strtoupper( pathinfo( $a->original_name, PATHINFO_EXTENSION ) ) . ( $a->size ? ', ' . size_format( (int) $a->size ) : '' ) : wp_parse_url( $a->url, PHP_URL_HOST );
			$h   .= sprintf(
				'<li class="fv-attach-%1$s"><a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a> <span class="fv-attach-meta">%4$s</span>%5$s</li>',
				esc_attr( $a->kind ),
				esc_url( self::href( $a ) ),
				esc_html( self::title( $a, $cur ) ),
				esc_html( $meta ),
				$tag
			);
		}
		return $h . '</ul>';
	}
}
