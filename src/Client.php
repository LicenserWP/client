<?php
/**
 * Isolated, backwards-compatible Licenser client.
 *
 * @package Licenser
 */

namespace Licenser\Sdk\V2_0_1;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product configuration and trusted HTTP transport shared by SDK services.
 */
class Client {
	/**
	 * SDK wire version retained for existing servers.
	 *
	 * @var string
	 */
	public $version = '2.0.1';
	/**
	 * Public product UUID.
	 *
	 * @var string
	 */
	public $hash;
	/**
	 * Product name.
	 *
	 * @var string
	 */
	public $name;
	/**
	 * Main product file.
	 *
	 * @var string
	 */
	public $file;
	/**
	 * Server origin.
	 *
	 * @var string
	 */
	public $api_url;
	/**
	 * Plugin basename or theme entry point.
	 *
	 * @var string
	 */
	public $basename;
	/**
	 * Local product slug.
	 *
	 * @var string
	 */
	public $slug;
	/**
	 * Installed product version.
	 *
	 * @var string
	 */
	public $project_version;
	/**
	 * Product type.
	 *
	 * @var string
	 */
	public $type;
	/**
	 * Host product translation domain.
	 *
	 * @var string
	 */
	public $textdomain;
	/**
	 * License service.
	 *
	 * @var License|null
	 */
	private $license;
	/**
	 * Update service.
	 *
	 * @var Updater|null
	 */
	private $updater;
	/**
	 * Optional, consent-based insights service.
	 *
	 * @var Insights|null
	 */
	private $insights;
	/**
	 * Integration settings, assigned once per client.
	 *
	 * @var array|null
	 */
	private $integration;

	/**
	 * Register services and lifecycle hooks from the main file, without HTTP calls.
	 *
	 * Call during plugin file loading or from functions.php. The SDK defers UI setup
	 * until init, so consumers need only one cached factory function.
	 *
	 * @param array $args License page settings (or false), updater and insights flags.
	 * @return self
	 */
	public function init( $args = [] ) {
		if ( null !== $this->integration ) {
			return $this;
		}
		$this->integration = wp_parse_args(
			$args,
			[
				'license'  => [],
				'updater'  => true,
				'insights' => false,
			]
		);
		if ( false !== $this->integration['license'] || $this->integration['updater'] ) {
			$this->license();
		}
		if ( $this->integration['updater'] ) {
			$this->updater();
		}
		if ( $this->integration['insights'] ) {
			$this->insights()->init();
		}
		if ( did_action( 'init' ) ) {
			$this->register_license_page();
		} else {
			add_action( 'init', [ $this, 'register_license_page' ] );
		}
		return $this;
	}

	/**
	 * Configure the UI after translation support is ready.
	 *
	 * @return void
	 */
	public function register_license_page() {
		if ( null !== $this->integration && is_array( $this->integration['license'] ) ) {
			$this->license()->add_settings_page( $this->integration['license'] );
		}
	}

	/**
	 * Configure one independently managed product.
	 *
	 * @param string $hash    Product UUID.
	 * @param string $name    Product name.
	 * @param string $file    Main plugin or theme file.
	 * @param string $api_url Trusted licensing server origin.
	 * @param array  $args    Optional slug, basename, version, type and textdomain metadata.
	 */
	public function __construct( $hash, $name, $file, $api_url = '', $args = [] ) {
		$this->hash    = (string) $hash;
		$this->name    = (string) $name;
		$this->file    = $file;
		$this->api_url = untrailingslashit( $api_url );
		$this->set_basename_and_slug( $args );
	}

	/**
	 * Return this client's optional insights service without enabling collection.
	 *
	 * @return Insights
	 */
	public function insights() {
		if ( ! $this->insights ) {
			require_once __DIR__ . '/Insights.php';
			$this->insights = new Insights( $this );
		}
		return $this->insights;
	}

	/**
	 * Return this client's license service.
	 *
	 * @return License
	 */
	public function license() {
		if ( ! $this->license ) {
			require_once __DIR__ . '/License.php';
			$this->license = new License( $this );
		}
		return $this->license;
	}

	/**
	 * Initialize the updater exactly once per client.
	 *
	 * @return Updater
	 */
	public function updater() {
		if ( ! $this->updater ) {
			require_once __DIR__ . '/Updater.php';
			$this->updater = new Updater( $this );
		}
		return $this->updater;
	}

	/**
	 * Build the existing public API endpoint; retain the legacy filter contract.
	 *
	 * @return string
	 */
	public function endpoint() {
		return trailingslashit( apply_filters( 'licenser_endpoint', $this->api_url . '/wp-json/licenser/v1/public', $this ) );
	}

	/**
	 * Resolve metadata without translating plugin headers during early bootstrap.
	 *
	 * @param array $args Explicit metadata supplied by the embedding plugin.
	 * @return void
	 */
	protected function set_basename_and_slug( $args = [] ) {
		$theme_path     = defined( 'WP_CONTENT_DIR' ) ? wp_normalize_path( WP_CONTENT_DIR . '/themes/' ) : '';
		$this->type     = isset( $args['type'] ) ? $args['type'] : ( $theme_path && 0 === strpos( wp_normalize_path( $this->file ), $theme_path ) ? 'theme' : 'plugin' );
		$this->basename = isset( $args['basename'] ) ? $args['basename'] : plugin_basename( $this->file );
		$this->slug     = isset( $args['slug'] ) ? $args['slug'] : dirname( $this->basename );
		if ( '.' === $this->slug ) {
			$this->slug = basename( $this->file, '.php' );
		}
		if ( 'theme' === $this->type && ! isset( $args['slug'] ) ) {
			$relative       = substr( wp_normalize_path( $this->file ), strlen( $theme_path ) );
			$this->slug     = strtok( $relative, '/' );
			$this->basename = $relative;
		}
		if ( isset( $args['version'] ) ) {
			$this->project_version = (string) $args['version'];
		} elseif ( 'theme' === $this->type ) {
			$this->project_version = wp_get_theme( $this->slug )->get( 'Version' );
		} else {
			$data                  = get_file_data( $this->file, [ 'Version' => 'Version' ] );
			$this->project_version = $data['Version'];
		}
		$this->textdomain = isset( $args['textdomain'] ) ? $args['textdomain'] : $this->slug;
	}

	/**
	 * Validate the administrator-configured server and its transport policy.
	 *
	 * @param string $url Target URL.
	 * @return bool
	 */
	public function is_trusted_url( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		if ( 'https' === strtolower( $parts['scheme'] ) ) {
			return true;
		}
		$host     = strtolower( trim( $parts['host'], '[]' ) );
		$loopback = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && 0 === strpos( $host, '127.' );
		$local    = 'localhost' === $host || '::1' === $host || $loopback || (bool) preg_match( '/\.(?:local|localhost|test)$/', $host );
		return 'http' === strtolower( $parts['scheme'] ) && (bool) apply_filters( 'licenser_allow_insecure_http', $local, $this, $url );
	}

	/**
	 * Send the existing SDK wire parameters without forwarding keys on redirects.
	 *
	 * @param array  $params   Form parameters.
	 * @param string $route    Relative route under the public API.
	 * @param bool   $blocking Whether to wait for the response.
	 * @return array|WP_Error
	 */
	public function send_request( $params, $route, $blocking = false ) {
		$endpoint = $this->endpoint();
		if ( ! $this->is_trusted_url( $endpoint ) || null !== wp_parse_url( $endpoint, PHP_URL_QUERY ) || ! preg_match( '#\A[a-zA-Z0-9_/-]+\z#', $route ) || false !== strpos( $route, '..' ) || '/' === substr( $route, 0, 1 ) ) {
			return new WP_Error( 'licenser_invalid_endpoint', $this->__trans( 'The licensing server URL is invalid or requires HTTPS.' ) );
		}
		return wp_remote_post(
			$endpoint . $route,
			[
				'timeout'             => 15,
				'redirection'         => 0,
				'blocking'            => $blocking,
				'sslverify'           => true,
				'limit_response_size' => 262144,
				'headers'             => [
					'Accept'     => 'application/json',
					'user-agent' => 'Licenser/' . md5( home_url() ) . ';',
				],
				'body'                => array_merge( $params, [ 'client' => $this->version ] ),
				'cookies'             => [],
			]
		);
	}

	/**
	 * Decode only successful HTTP responses containing a JSON object.
	 *
	 * @param array|WP_Error $response WordPress HTTP response.
	 * @return array|WP_Error
	 */
	public function decode_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'licenser_unavailable', $this->__trans( 'Unable to contact the licensing server. Please try again.' ) );
		}
		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) || [] === $data || 0 === strpos( ltrim( wp_remote_retrieve_body( $response ) ), '[' ) ) {
			return new WP_Error( 'licenser_invalid_response', $this->__trans( 'The licensing server returned an unexpected response. Please try again.' ) );
		}
		return $data;
	}

	/**
	 * Detect development hosts consistently for web, CLI and cron requests.
	 *
	 * @return bool
	 */
	public function is_local_server() {
		$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$local = in_array( trim( $host, '[]' ), [ 'localhost', '127.0.0.1', '::1' ], true ) || (bool) preg_match( '/\.(?:local|localhost|test)$/', $host );
		return (bool) apply_filters( 'licenser_is_local', $local, $this );
	}

	/**
	 * Resolve bundled assets relative to this SDK rather than the host's assets.
	 *
	 * @return string
	 */
	public function assets_url() {
		$anchor = dirname( __DIR__ ) . '/client.php';
		if ( 'theme' === $this->type ) {
			return trailingslashit( wp_get_theme( $this->slug )->get_stylesheet_directory_uri() ) . 'licenser/assets';
		}
		return plugins_url( 'assets', $anchor );
	}

	/**
	 * Enqueue self-contained assets only when SDK UI is rendered.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		$path = dirname( __DIR__ ) . '/assets';
		wp_enqueue_style( 'licenser-sdk-v2', $this->assets_url() . '/css/admin.css', [], $this->version . '.' . filemtime( $path . '/css/admin.css' ) );
		wp_enqueue_script( 'licenser-sdk-v2', $this->assets_url() . '/js/admin.js', [], $this->version . '.' . filemtime( $path . '/js/admin.js' ), true );
	}

	/**
	 * Translate a host-owned SDK string; the host POT extractor collects wrapper calls.
	 *
	 * @param string $text Source text.
	 * @return string
	 */
	public function __trans( $text ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodDoubleUnderscore -- Existing SDK API.
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Reusable SDK messages belong to the embedding product's catalog.
		return __( $text, $this->textdomain );
	}

	/**
	 * Echo an escaped translated plain-text string for legacy consumers.
	 *
	 * @param string $text Source text.
	 * @return void
	 */
	public function _etrans( $text ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Existing SDK API.
		echo esc_html( $this->__trans( $text ) );
	}

	/**
	 * Override the embedding product's translation domain.
	 *
	 * @param string $textdomain Host domain.
	 * @return void
	 */
	public function set_textdomain( $textdomain ) {
		$this->textdomain = $textdomain;
	}
}

// Preserve the original SDK class name without mixing incompatible copies.
if ( ! class_exists( 'Licenser\\Client', false ) ) {
	class_alias( Client::class, 'Licenser\\Client' );
}
