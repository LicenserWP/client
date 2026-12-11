<?php
/**
 * Per-product WordPress updater.
 *
 * @package Licenser
 */

namespace Licenser\Sdk\V2_0_1;

use stdClass;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache, validate and adapt update metadata without sharing product instances.
 */
class Updater {
	/**
	 * Product client.
	 *
	 * @var Client
	 */
	protected $client;
	/**
	 * Existing version transient name.
	 *
	 * @var string
	 */
	protected $cache_key;
	/**
	 * Per-product beta opt-in option key.
	 *
	 * @var string
	 */
	protected $beta_option_key;
	/**
	 * Whether plugin hooks are registered.
	 *
	 * @var bool
	 */
	private $plugin_hooks = false;
	/**
	 * Whether theme hooks are registered.
	 *
	 * @var bool
	 */
	private $theme_hooks = false;
	/**
	 * Whether this request already attempted a remote check.
	 *
	 * @var bool
	 */
	private $fetched = false;
	/**
	 * Request-local response.
	 *
	 * @var object|false
	 */
	private $version_info = false;

	/**
	 * Fingerprint associated with the request-local value.
	 *
	 * @var string
	 */
	private $request_context = '';

	/**
	 * Register the appropriate hooks once.
	 *
	 * @param Client $client Product client.
	 */
	public function __construct( Client $client ) {
		$this->client          = $client;
		$this->cache_key       = 'licenser_' . md5( $client->slug ) . '_version_info';
		$this->beta_option_key = 'licenser_' . md5( $client->slug ) . '_beta_updates';
		if ( 'theme' === $client->type ) {
			$this->run_theme_hooks();
		} else {
			$this->run_plugin_hooks();
		}
	}

	/**
	 * Whether this installation has opted into beta / pre-release updates for this product.
	 *
	 * @return bool
	 */
	public function is_beta_enabled() {
		return 'yes' === $this->client->get_option( $this->beta_option_key, 'no' );
	}

	/**
	 * Enable or disable beta / pre-release updates and immediately flush cached update metadata.
	 *
	 * @param bool $enabled Whether beta updates should be received.
	 * @return bool
	 */
	public function set_beta_enabled( $enabled ) {
		$value = $enabled ? 'yes' : 'no';
		$this->client->update_option( $this->beta_option_key, $value, false );
		$this->clear_cache();

		return true;
	}

	/**
	 * Return the active update channel (`beta` or `stable`).
	 *
	 * @return string
	 */
	public function get_channel() {
		return $this->is_beta_enabled() ? 'beta' : 'stable';
	}

	/**
	 * Retain old `$client->updater()->init( $client )` integrations without duplication.
	 *
	 * @param Client $client Product client.
	 * @return self
	 */
	public static function init( $client ) {
		return $client->updater();
	}

	/**
	 * Register plugin hooks idempotently.
	 *
	 * @return void
	 */
	public function run_plugin_hooks() {
		if ( $this->plugin_hooks ) {
			return;
		}
		$this->plugin_hooks = true;
		add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_plugin_update' ] );
		add_filter( 'plugins_api', [ $this, 'plugins_api_filter' ], 10, 3 );
	}

	/**
	 * Register theme hooks idempotently.
	 *
	 * @return void
	 */
	public function run_theme_hooks() {
		if ( $this->theme_hooks ) {
			return;
		}
		$this->theme_hooks = true;
		add_filter( 'pre_set_site_transient_update_themes', [ $this, 'check_theme_update' ] );
	}

	/**
	 * Clear only this product's cached metadata and credentials.
	 *
	 * @return void
	 */
	public function clear_cache() {
		$this->client->delete_transient( $this->cache_key );
		$this->fetched      = false;
		$this->version_info = false;
		$transient          = 'theme' === $this->client->type ? 'update_themes' : 'update_plugins';
		$key                = 'theme' === $this->client->type ? $this->client->slug : $this->client->basename;
		$updates            = get_site_transient( $transient );
		if ( is_object( $updates ) ) {
			unset( $updates->response[ $key ], $updates->no_update[ $key ] );
			// Retain other products and the expiry without invoking unrelated updater filters.
			if ( wp_using_ext_object_cache() ) {
				wp_cache_set( $transient, $updates, 'site-transient' );
			} else {
				update_site_option( '_site_transient_' . $transient, $updates );
			}
		}
	}

	/**
	 * Fingerprint the server, product and credential without storing a second key.
	 *
	 * @return string
	 */
	private function context() {
		$license = $this->client->license()->get_license();
		return hash( 'sha256', wp_json_encode( [ $this->client->endpoint(), $this->client->hash, $this->client->basename, $this->client->project_version, $this->get_channel(), $license ] ) );
	}

	/**
	 * Validate metadata identity and normalize WordPress field types.
	 *
	 * @param array $data Decoded response.
	 * @return object|false
	 */
	private function normalize( $data ) {
		if ( ! is_array( $data ) || empty( $data['slug'] ) || ! is_string( $data['slug'] ) || empty( $data['new_version'] ) || ! is_string( $data['new_version'] ) ) {
			return false;
		}
		// A configured UUID is authoritative; local and catalog slugs may legitimately differ.
		if ( isset( $data['id'] ) ? $this->client->hash !== $data['id'] : $this->client->slug !== $data['slug'] ) {
			return false;
		}
		foreach ( [ 'package', 'download_link' ] as $field ) {
			if ( isset( $data[ $field ] ) && ( ! is_string( $data[ $field ] ) || ( '' !== $data[ $field ] && ! $this->client->is_trusted_url( $data[ $field ] ) ) ) ) {
				return false;
			}
		}
		foreach ( [ 'icons', 'banners', 'sections' ] as $field ) {
			$data[ $field ] = isset( $data[ $field ] ) && is_array( $data[ $field ] ) ? $data[ $field ] : [];
		}
		$data['sections'] = array_map( 'wp_kses_post', array_filter( $data['sections'], 'is_string' ) );
		$raw_channel      = isset( $data['channel'] ) && is_string( $data['channel'] ) ? sanitize_key( $data['channel'] ) : 'stable';
		$data['channel']  = in_array( $raw_channel, [ 'stable', 'beta', 'rc' ], true ) ? $raw_channel : 'stable';
		$data['slug']     = $this->client->slug;
		$data['plugin']   = $this->client->basename;
		$data['version']  = $data['new_version'];
		return (object) $data;
	}

	/**
	 * Get metadata, coalescing requests and briefly backing off after an outage.
	 *
	 * @return object|false
	 */
	private function get_version_info() {
		$context = $this->context();
		if ( $this->fetched && $this->request_context === $context ) {
			return $this->version_info ? clone $this->version_info : false;
		}
		$this->fetched         = true;
		$this->request_context = $context;
		$cached                = $this->client->get_transient( $this->cache_key );
		if ( is_array( $cached ) && isset( $cached['context'] ) && hash_equals( $context, $cached['context'] ) ) {
			$this->version_info = isset( $cached['data'] ) ? $this->normalize( $cached['data'] ) : false;
			return $this->version_info ? clone $this->version_info : false;
		}
		$license            = $this->client->license()->get_license();
		$beta_enabled       = $this->is_beta_enabled();
		$response           = $this->client->send_request(
			[
				'version'     => $this->client->project_version,
				'name'        => $this->client->name,
				'slug'        => $this->client->slug,
				'basename'    => $this->client->basename,
				'license_key' => isset( $license['key'] ) ? $license['key'] : '',
				'url'         => $this->client->site_url(),
				'channel'     => $beta_enabled ? 'beta' : 'stable',
				'beta'        => $beta_enabled ? '1' : '0',
			],
			'products/' . $this->client->hash,
			true
		);
		$data               = $this->client->decode_response( $response );
		$this->version_info = is_wp_error( $data ) ? false : $this->normalize( $data );
		$this->client->set_transient(
			$this->cache_key,
			[
				'context' => $context,
				'data'    => $this->version_info ? (array) $this->version_info : false,
			],
			$this->version_info ? 3 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS
		);
		return $this->version_info ? clone $this->version_info : false;
	}

	/**
	 * Populate the plugin update transient without mutating shared metadata.
	 *
	 * @param mixed $transient WordPress update data.
	 * @return object
	 */
	public function check_plugin_update( $transient ) {
		$transient = is_object( $transient ) ? $transient : new stdClass();
		$info      = $this->get_version_info();
		if ( ! $info ) {
			return $transient;
		}
		unset( $info->sections );
		$key    = $this->client->basename;
		$target = version_compare( $this->client->project_version, $info->new_version, '<' ) ? 'response' : 'no_update';
		unset( $transient->response[ $key ], $transient->no_update[ $key ] );
		$transient->{$target}[ $key ] = $info;
		return $transient;
	}

	/**
	 * Populate theme updates using the same independently cached metadata.
	 *
	 * @param mixed $transient WordPress update data.
	 * @return object
	 */
	public function check_theme_update( $transient ) {
		$transient = is_object( $transient ) ? $transient : new stdClass();
		$info      = $this->get_version_info();
		if ( ! $info ) {
			return $transient;
		}
		$key    = $this->client->slug;
		$target = version_compare( $this->client->project_version, $info->new_version, '<' ) ? 'response' : 'no_update';
		unset( $transient->response[ $key ], $transient->no_update[ $key ] );
		$transient->{$target}[ $key ] = (array) $info;
		return $transient;
	}

	/**
	 * Immediately flush this product's update cache, query the licensing server, and update
	 * this product's WordPress update transient entry without touching other products.
	 *
	 * @return array{success: bool, current_version: string, new_version: string, channel: string, update_available: bool, error: string}
	 */
	public function check_now() {
		$this->clear_cache();
		$info = $this->get_version_info();

		if ( ! $info ) {
			return [
				'success'          => false,
				'current_version'  => (string) $this->client->project_version,
				'new_version'      => '',
				'channel'          => $this->get_channel(),
				'update_available' => false,
				'error'            => $this->client->__trans( 'Unable to check for updates right now. Please try again.' ),
			];
		}

		$transient_name = 'theme' === $this->client->type ? 'update_themes' : 'update_plugins';
		$updates        = get_site_transient( $transient_name );
		if ( ! is_object( $updates ) ) {
			$updates = new stdClass();
		}
		$updates = 'theme' === $this->client->type
			? $this->check_theme_update( $updates )
			: $this->check_plugin_update( $updates );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $transient_name, $updates, 'site-transient' );
		} else {
			update_site_option( '_site_transient_' . $transient_name, $updates );
		}

		return [
			'success'          => true,
			'current_version'  => (string) $this->client->project_version,
			'new_version'      => (string) $info->new_version,
			'channel'          => isset( $info->channel ) ? (string) $info->channel : 'stable',
			'update_available' => version_compare( (string) $this->client->project_version, (string) $info->new_version, '<' ),
			'error'            => '',
		];
	}

	/**
	 * Supply plugin details while preserving other plugins' information filters.
	 *
	 * @param mixed  $data   Existing result.
	 * @param string $action WordPress action.
	 * @param object $args   Requested product.
	 * @return mixed
	 */
	public function plugins_api_filter( $data, $action = '', $args = null ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || $this->client->slug !== $args->slug ) {
			return $data;
		}
		$info = $this->get_version_info();
		return $info ? $info : $data;
	}
}

// Preserve the original SDK class name without mixing incompatible copies.
if ( ! class_exists( 'Licenser\\Updater', false ) && ( ! class_exists( 'Licenser\\Client', false ) || is_a( 'Licenser\\Client', Client::class, true ) ) ) {
	class_alias( Updater::class, 'Licenser\\Updater' );
}
