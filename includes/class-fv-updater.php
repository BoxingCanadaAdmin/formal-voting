<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates Formal Voting from GitHub releases.
 *
 * - Checks the latest published release of the repository (cached for 6 hours).
 * - A release tagged "v1.2.0" (or "1.2.0") newer than the installed version is offered
 *   as a normal WordPress plugin update.
 * - Installs the release asset "formal-voting.zip" (built by the GitHub Action), falling
 *   back to GitHub's source zip, renamed to the correct plugin folder.
 * - Turns on WordPress automatic updates for this plugin, but never installs an update
 *   automatically while a ballot is open.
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
		if ( ! $release ) {
			return $transient;
		}
		$item = (object) array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::slug(),
			'plugin'       => self::basename(),
			'new_version'  => $release['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release['package'],
			'requires'     => '6.0',
			'requires_php' => '7.4',
			'icons'        => array(),
			'banners'      => array(),
		);
		if ( version_compare( $release['version'], FV_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
			unset( $transient->no_update[ self::basename() ] );
		} else {
			// Listing it under no_update is what makes the "Enable auto-updates" toggle appear.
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
			'name'          => 'Formal Voting',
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
		return new WP_Error( 'fv_rename', __( 'Could not rename the downloaded Formal Voting update folder.', 'formal-voting' ) );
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

	/** Auto-update on by default, but never swap code out from under a live ballot. */
	public static function auto_update( $update, $item ) {
		if ( empty( $item->plugin ) || self::basename() !== $item->plugin ) {
			return $update;
		}
		if ( defined( 'FV_DISABLE_AUTO_UPDATE' ) && FV_DISABLE_AUTO_UPDATE ) {
			return false;
		}
		global $wpdb;
		$open = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'ballots' ) . " WHERE status = 'open'" ); // phpcs:ignore
		return 0 === $open;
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
