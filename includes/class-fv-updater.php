<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates Boxing Canada Committees from GitHub releases.
 *
 * - Checks the latest published release of the repository (cached for 6 hours).
 * - A release tagged "v1.2.0" (or "1.2.0") newer than the installed version is offered
 *   as a normal WordPress plugin update.
 * - Installs the release asset "formal-voting.zip" (built by the GitHub Action), falling
 *   back to GitHub's source zip, renamed to the correct plugin folder.
 * - Uses WordPress's normal "Enable/Disable auto-updates" toggle on the Plugins screen. It is
 *   switched on once by default; after that the toggle is the administrator's choice.
 * - Never installs an update automatically while a ballot is open; it waits for the next check.
 *
 * wp-config.php options:
 *   define( 'FV_GITHUB_TOKEN', 'ghp_…' );       // only needed if the repo becomes private
 *   define( 'FV_DISABLE_AUTO_UPDATE', true );   // offer updates but install them manually
 */
class FV_Updater {

	const REPO      = 'BoxingCanadaAdmin/formal-voting';
	const CACHE_KEY = 'fv_github_release';
	const ASSET     = 'formal-voting.zip';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth_header' ), 10, 2 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ), 10, 0 );
		add_action( 'load-update-core.php', array( __CLASS__, 'maybe_force_check' ) );
		add_filter( 'plugin_auto_update_setting_html', array( __CLASS__, 'setting_html' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'default_on' ) );
		add_filter( 'plugin_action_links_' . self::basename(), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_fv_check_updates', array( __CLASS__, 'do_check_updates' ) );
		add_action( 'admin_notices', array( __CLASS__, 'check_notice' ) );
	}

	/** "Check for updates now" link on the Plugins screen. */
	public static function action_links( $links ) {
		if ( current_user_can( 'update_plugins' ) ) {
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_check_updates' ), 'fv_check_updates' ) ) . '">' . esc_html__( 'Check for updates now', 'formal-voting' ) . '</a>';
		}
		return $links;
	}

	/** Same "Check for updates | Auto-update: on" line as the other Boxing Canada plugins, under the description. */
	public static function row_meta( $meta, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $meta;
		}
		$meta[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_check_updates' ), 'fv_check_updates' ) ) . '">' . esc_html__( 'Check for updates', 'formal-voting' ) . '</a>';
		if ( defined( 'FV_DISABLE_AUTO_UPDATE' ) && FV_DISABLE_AUTO_UPDATE ) {
			$meta[] = esc_html__( 'Auto-update: off', 'formal-voting' );
		} elseif ( self::open_ballots() > 0 ) {
			$meta[] = esc_html__( 'Auto-update: on (paused while a ballot is open)', 'formal-voting' );
		} else {
			$meta[] = esc_html__( 'Auto-update: on', 'formal-voting' );
		}
		return $meta;
	}

	public static function do_check_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( 'fv_check_updates' );
		self::clear_cache();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$release = self::release();
		if ( ! $release ) {
			$code = 'unreachable';
		} elseif ( version_compare( $release['version'], FV_VERSION, '>' ) ) {
			$code = self::open_ballots() > 0 ? 'available_paused' : 'available';
		} else {
			$code = 'current';
		}
		wp_safe_redirect( add_query_arg( array( 'fv_update_check' => $code, 'fv_v' => $release ? rawurlencode( $release['version'] ) : '' ), admin_url( 'plugins.php' ) ) );
		exit;
	}

	public static function check_notice() {
		if ( empty( $_GET['fv_update_check'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$v    = sanitize_text_field( wp_unslash( $_GET['fv_v'] ?? '' ) );
		$msgs = array(
			/* translators: %s version */
			'current'          => array( 'success', sprintf( __( 'Boxing Canada Committees is up to date (version %s).', 'formal-voting' ), FV_VERSION ) ),
			/* translators: %s version */
			'available'        => array( 'warning', sprintf( __( 'Boxing Canada Committees %s is available. It will install automatically at WordPress\'s next update run (within about 12 hours), or click "Update now" below to install it immediately.', 'formal-voting' ), $v ) ),
			/* translators: %s version */
			'available_paused' => array( 'warning', sprintf( __( 'Boxing Canada Committees %s is available. Automatic installation is paused while a ballot is open; it will install after voting closes. You can still click "Update now" below.', 'formal-voting' ), $v ) ),
			'unreachable'      => array( 'error', __( 'Could not reach GitHub to check for Boxing Canada Committees updates. Please try again later.', 'formal-voting' ) ),
		);
		$code = sanitize_key( $_GET['fv_update_check'] );
		if ( isset( $msgs[ $code ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $msgs[ $code ][0] ), esc_html( $msgs[ $code ][1] ) );
		}
	}

	/** Switch WordPress auto-updates on for this plugin once; afterwards respect the admin's toggle. */
	public static function default_on() {
		if ( get_site_option( 'fv_auto_update_defaulted' ) || ( defined( 'FV_DISABLE_AUTO_UPDATE' ) && FV_DISABLE_AUTO_UPDATE ) ) {
			return;
		}
		$list = (array) get_site_option( 'auto_update_plugins', array() );
		if ( ! in_array( self::basename(), $list, true ) ) {
			$list[] = self::basename();
			update_site_option( 'auto_update_plugins', array_values( array_unique( $list ) ) );
		}
		update_site_option( 'fv_auto_update_defaulted', 1 );
	}

	private static function open_ballots() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'ballots' ) . " WHERE status = 'open'" ); // phpcs:ignore
	}

	/** Note under the toggle when an automatic update is being held back. */
	public static function setting_html( $html, $plugin_file, $plugin_data ) {
		if ( self::basename() === $plugin_file && self::open_ballots() > 0 ) {
			$html .= '<p class="description">' . esc_html__( 'Paused while a ballot is open. Updates resume once voting closes.', 'formal-voting' ) . '</p>';
		}
		return $html;
	}

	private static function basename() {
		return plugin_basename( FV_FILE );
	}

	private static function slug() {
		return dirname( self::basename() );
	}

	/** Latest release from GitHub, or null. */
	public static function release() {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( false !== $cached ) {
			return $cached ? $cached : null;
		}
		$res = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', array(
			'timeout' => 10,
			'headers' => array( 'Accept' => 'application/vnd.github+json' ),
		) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			// Remember the failure briefly so a GitHub outage doesn't slow every admin page.
			set_site_transient( self::CACHE_KEY, 0, HOUR_IN_SECONDS );
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $data['tag_name'] ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			set_site_transient( self::CACHE_KEY, 0, HOUR_IN_SECONDS );
			return null;
		}
		$package = $data['zipball_url'];
		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( self::ASSET === $asset['name'] ) {
				$package = defined( 'FV_GITHUB_TOKEN' ) && FV_GITHUB_TOKEN ? $asset['url'] : $asset['browser_download_url'];
				break;
			}
		}
		$release = array(
			'version'   => ltrim( $data['tag_name'], 'vV' ),
			'package'   => $package,
			'url'       => $data['html_url'],
			'notes'     => (string) ( $data['body'] ?? '' ),
			'published' => (string) ( $data['published_at'] ?? '' ),
		);
		set_site_transient( self::CACHE_KEY, $release, 6 * HOUR_IN_SECONDS );
		return $release;
	}

	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$release = self::release();
		$item    = (object) array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::slug(),
			'plugin'       => self::basename(),
			'new_version'  => $release ? $release['version'] : FV_VERSION,
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release ? $release['package'] : '',
			'requires'     => '6.0',
			'requires_php' => '7.4',
			'icons'        => array(),
			'banners'      => array(),
		);
		if ( $release && version_compare( $release['version'], FV_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
			unset( $transient->no_update[ self::basename() ] );
		} else {
			// Listing it under no_update (even if GitHub couldn't be reached) keeps the
			// "Enable auto-updates" toggle on the Plugins screen.
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	/** "View details" popup on the Plugins screen. */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::slug() !== $args->slug ) {
			return $result;
		}
		$release = self::release();
		$notes   = $release && $release['notes'] ? wpautop( esc_html( $release['notes'] ) ) : esc_html__( 'See the GitHub repository for release notes.', 'formal-voting' );
		return (object) array(
			'name'          => 'Boxing Canada Committees',
			'slug'          => self::slug(),
			'version'       => $release ? $release['version'] : FV_VERSION,
			'author'        => 'Boxing Canada',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'last_updated'  => $release ? $release['published'] : '',
			'download_link' => $release ? $release['package'] : '',
			'sections'      => array(
				'description' => esc_html__( 'Secure online voting for annual general meetings, board and committee meetings.', 'formal-voting' ),
				'changelog'   => $notes,
			),
		);
	}

	/** GitHub source zips unpack to "Owner-repo-sha/"; rename to the installed plugin folder. */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . self::slug() . '/';
		if ( trailingslashit( $source ) === $wanted ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $wanted ), true ) ) {
			return $wanted;
		}
		return new WP_Error( 'fv_rename', __( 'Could not rename the downloaded Boxing Canada Committees update folder.', 'formal-voting' ) );
	}

	/** Optional token for a private repo (or higher API rate limits). */
	public static function auth_header( $args, $url ) {
		if ( ! defined( 'FV_GITHUB_TOKEN' ) || ! FV_GITHUB_TOKEN ) {
			return $args;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( 'api.github.com' === $host && false !== strpos( $url, '/repos/' . self::REPO . '/' ) ) {
			$args['headers']['Authorization'] = 'Bearer ' . FV_GITHUB_TOKEN;
			if ( false !== strpos( $url, '/releases/assets/' ) ) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}
		}
		return $args;
	}

	/**
	 * Automatic updates are always on for this plugin (the Plugins screen shows
	 * "Auto-updates enabled"). The only exception: never swap code out from under a live vote —
	 * a background run while a ballot is open is skipped and the update happens at the next
	 * check after voting closes. Define FV_DISABLE_AUTO_UPDATE to turn automatic updates off.
	 *
	 * WordPress calls this with $update = null when drawing the Plugins screen and with
	 * true/false during a real background update run.
	 */
	public static function auto_update( $update, $item ) {
		if ( empty( $item->plugin ) || self::basename() !== $item->plugin ) {
			return $update;
		}
		if ( defined( 'FV_DISABLE_AUTO_UPDATE' ) && FV_DISABLE_AUTO_UPDATE ) {
			return false;
		}
		if ( null === $update ) {
			return true;
		}
		return self::open_ballots() > 0 ? false : true;
	}

	public static function clear_cache() {
		delete_site_transient( self::CACHE_KEY );
	}

	/** Dashboard > Updates > "Check again" also refreshes the GitHub check. */
	public static function maybe_force_check() {
		if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) {
			self::clear_cache();
		}
	}
}
