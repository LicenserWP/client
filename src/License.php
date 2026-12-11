<?php
/**
 * License lifecycle and administrator UI for one embedded product.
 *
 * @package Licenser
 */

namespace Licenser\Sdk\V2_0_1;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Preserve existing option names, actions and public server routes.
 */
class License {
	/**
	 * Product client.
	 *
	 * @var Client
	 */
	protected $client;
	/**
	 * Administrator menu configuration.
	 *
	 * @var array
	 */
	protected $menu_args = [];
	/**
	 * Existing saved-license option.
	 *
	 * @var string
	 */
	protected $option_key;
	/**
	 * Existing daily check event.
	 *
	 * @var string
	 */
	protected $schedule_hook;
	/**
	 * Whether admin hooks are already attached.
	 *
	 * @var bool
	 */
	private $admin_registered = false;
	/**
	 * Plain-text operation error.
	 *
	 * @var string
	 */
	public $error = '';
	/**
	 * Plain-text operation confirmation.
	 *
	 * @var string
	 */
	public $success = '';
	/**
	 * Optional validated renewal URL returned during the current request (e.g. expired activation attempt).
	 *
	 * @var string
	 */
	private $pending_renewal_url = '';
	/**
	 * Optional escaped update check markup for the current request.
	 *
	 * @var string
	 */
	private $update_notice_html = '';

	/**
	 * Register one product's handlers without sending requests.
	 *
	 * @param Client $client Product client.
	 */
	public function __construct( Client $client ) {
		$this->client        = $client;
		$this->option_key    = 'licenser_' . md5( $client->slug ) . '_manage_license';
		$this->schedule_hook = $client->slug . '_license_check_event';
		add_action( 'wp_ajax_licenser-validate_' . $client->hash, [ $this, 'license_form_submit' ] );
		add_action( 'wp_ajax_licenser_refresh_license_' . $client->hash, [ $this, 'refresh_license_api' ] );
		add_action( 'licenser_activation_fields-' . $client->hash, [ $this, 'license_fields' ] );
		add_action( $this->schedule_hook, [ $this, 'check_license_status' ] );
		add_action( $client->slug . '-upgrade_complete', [ $this, 'upgrade_complete' ] );
		$this->run_schedule();
	}

	/**
	 * Preserve the existing custom option-key API.
	 *
	 * @param string $key Saved option name.
	 * @return self
	 */
	public function set_option_key( $key ) {
		$this->option_key = $key;
		return $this;
	}

	/**
	 * Read a saved license without trusting malformed option values.
	 *
	 * @return array|null
	 */
	public function get_license() {
		$license = $this->client->get_option( $this->option_key, null );
		return is_array( $license ) ? $license : null;
	}

	/**
	 * Check an existing key through the unchanged server route.
	 *
	 * @param string $license_key License key.
	 * @return array
	 */
	public function check( $license_key ) {
		return $this->send_request( $license_key, 'license/' . $this->client->hash . '/check' );
	}

	/**
	 * Activate a key through the unchanged server route.
	 *
	 * @param string $license_key License key.
	 * @return array
	 */
	public function activate( $license_key ) {
		return $this->send_request( $license_key, 'license/' . $this->client->hash . '/activate' );
	}

	/**
	 * Deactivate a key through the unchanged server route.
	 *
	 * @param string $license_key License key.
	 * @return array
	 */
	public function deactivate( $license_key ) {
		return $this->send_request( $license_key, 'license/' . $this->client->hash . '/deactivate' );
	}

	/**
	 * Separate authoritative license rejection from HTTP and schema failures.
	 *
	 * @param string $license_key License key.
	 * @param string $route       Relative route.
	 * @return array
	 */
	protected function send_request( $license_key, $route ) {
		$response = $this->client->send_request(
			[
				'license_key' => $license_key,
				'url'         => $this->client->site_url(),
				'is_local'    => $this->client->is_local_server(),
				'version'     => $this->client->project_version,
			],
			$route,
			true
		);
		$data     = $this->client->decode_response( $response );
		if ( is_wp_error( $data ) ) {
			return [
				'success'   => false,
				'error'     => $data->get_error_message(),
				'retryable' => true,
			];
		}
		$invalid = [
			'success'   => false,
			'error'     => $this->client->__trans( 'The licensing server returned an unexpected response. Please try again.' ),
			'retryable' => true,
		];
		if ( ! isset( $data['success'] ) || ! is_bool( $data['success'] ) ) {
			return $invalid;
		}
		if ( false === $data['success'] ) {
			if ( ! isset( $data['error'] ) || ! is_string( $data['error'] ) || '' === trim( $data['error'] ) ) {
				return $invalid;
			}
			$err_payload = [
				'success'   => false,
				'error'     => sanitize_text_field( $data['error'] ),
				'retryable' => false,
			];
			if ( ! empty( $data['error_code'] ) && is_string( $data['error_code'] ) ) {
				$err_payload['error_code'] = sanitize_key( $data['error_code'] );
			}
			if ( ! empty( $data['renewal_url'] ) && is_string( $data['renewal_url'] ) && $this->client->is_trusted_url( $data['renewal_url'] ) ) {
				$err_payload['renewal_url'] = esc_url_raw( $data['renewal_url'], [ 'http', 'https' ] );
			}
			return $err_payload;
		}
		if ( '/deactivate' === substr( $route, -11 ) ) {
			return [ 'success' => true ];
		}
		if ( ! isset( $data['status'] ) || ! in_array( $data['status'], [ 1, '1' ], true ) ) {
			return $invalid;
		}
		foreach ( [ 'remaining', 'activation_count', 'activation_limit' ] as $field ) {
			if ( ! isset( $data[ $field ] ) || ( ! is_int( $data[ $field ] ) && ! is_string( $data[ $field ] ) ) || false === filter_var( $data[ $field ], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] ) ) {
				return $invalid;
			}
			$data[ $field ] = (int) $data[ $field ];
		}
		if ( ! array_key_exists( 'expiry_days', $data ) || ! array_key_exists( 'expiry_date', $data ) || ! isset( $data['title'] ) || ! is_string( $data['title'] ) ) {
			return $invalid;
		}
		if ( false !== $data['expiry_days'] ) {
			if ( ( ! is_int( $data['expiry_days'] ) && ! is_string( $data['expiry_days'] ) ) || false === filter_var( $data['expiry_days'], FILTER_VALIDATE_INT ) || ! is_string( $data['expiry_date'] ) || false === strtotime( $data['expiry_date'] ) ) {
				return $invalid;
			}
			$data['expiry_days'] = (int) $data['expiry_days'];
		} elseif ( false !== $data['expiry_date'] ) {
			return $invalid;
		}
		$data['title'] = sanitize_text_field( $data['title'] );
		if ( isset( $data['renewal_url'] ) ) {
			if ( is_string( $data['renewal_url'] ) && '' !== trim( $data['renewal_url'] ) && $this->client->is_trusted_url( $data['renewal_url'] ) ) {
				$data['renewal_url'] = esc_url_raw( $data['renewal_url'], [ 'http', 'https' ] );
			} else {
				unset( $data['renewal_url'] );
			}
		}
		return $data;
	}

	/**
	 * Reject unauthorized requests before any saved-license reads.
	 *
	 * @param array $request Raw submitted fields.
	 * @return void
	 */
	private function authorize_request( $request ) {
		if ( ! current_user_can( $this->client->manage_capability() ) ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'You don\'t have permission to manage license.' ) ], 403 );
		}
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'License actions require a POST request.' ) ], 405 );
		}
		$nonce = isset( $request['_nonce'] ) && is_string( $request['_nonce'] ) ? sanitize_key( wp_unslash( $request['_nonce'] ) ) : '';
		if ( ! $nonce || ! wp_verify_nonce( $nonce, $this->client->name ) ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'Nonce verification failed. Reload the page and try again.' ) ], 403 );
		}
	}

	/**
	 * Handle the existing activation AJAX action without returning a saved key.
	 *
	 * @return void
	 */
	public function license_form_submit() {
		$request = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_request before any reads or mutations.
		$this->authorize_request( $request );
		$this->handle_submit( $request );
		$this->send_form_response();
	}

	/**
	 * Handle the legacy administrator refresh action with the same security boundary.
	 *
	 * @return void
	 */
	public function refresh_license_api() {
		$request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by authorize_request before any reads or mutations.
		$this->authorize_request( $request );
		$this->check_license_status();
		$this->send_form_response();
	}

	/**
	 * Return only messages and key-free state actually used by the form.
	 *
	 * @return void
	 */
	private function send_form_response() {
		$license = $this->get_license();
		$cta     = $this->get_renewal_cta( $license );
		$state   = [
			'active'        => $this->is_valid(),
			'has_key'       => ! empty( $license['key'] ),
			'beta_enabled'  => $this->client->updater()->is_beta_enabled(),
			'renewal_url'   => $cta ? $cta['url'] : '',
			'renewal_state' => $cta ? $cta['state'] : '',
			'renewal_text'  => $cta ? $cta['text'] : '',
		];
		if ( $this->error ) {
			wp_send_json_error(
				[
					'message' => $this->error,
					'state'   => $state,
				],
				400
			);
		}
		wp_send_json_success(
			[
				'message' => $this->show_license_page_notices() . $this->update_notice_html . $this->show_active_license_info( $license ),
				'state'   => $state,
			]
		);
	}

	/**
	 * Preserve direct form integrations, with their own capability and nonce checks.
	 *
	 * @param array $form_data Raw submitted fields.
	 * @return bool
	 */
	public function handle_submit( $form_data = [] ) {
		$this->error               = '';
		$this->success             = '';
		$this->pending_renewal_url = '';
		$this->update_notice_html  = '';
		$nonce                     = isset( $form_data['_nonce'] ) && is_string( $form_data['_nonce'] ) ? sanitize_key( wp_unslash( $form_data['_nonce'] ) ) : '';
		if ( ! current_user_can( $this->client->manage_capability() ) || ! $nonce || ! wp_verify_nonce( $nonce, $this->client->name ) ) {
			$this->error = $this->client->__trans( 'You do not have permission or your request has expired. Reload the page and try again.' );
			return false;
		}
		$action = isset( $form_data['_action'] ) && is_string( $form_data['_action'] ) ? sanitize_key( wp_unslash( $form_data['_action'] ) ) : '';
		$key    = isset( $form_data['license_key'] ) && is_string( $form_data['license_key'] ) ? sanitize_text_field( wp_unslash( $form_data['license_key'] ) ) : '';
		switch ( $action ) {
			case 'active':
				return $this->active_client_license( $key );
			case 'deactive':
				return $this->deactive_client_license();
			case 'refresh':
				return $this->check_license_status();
			case 'check_updates':
				return $this->check_for_updates();
			case 'toggle_beta':
				return $this->toggle_beta_updates( $form_data );
			default:
				$this->error = $this->client->__trans( 'Choose a valid license action.' );
				return false;
		}
	}

	/**
	 * Persist a changed state, verify writes, and invalidate credential-bearing caches.
	 *
	 * @param array $data Saved state.
	 * @return bool
	 */
	private function save_license( $data ) {
		if ( $this->get_license() === $data ) {
			return true;
		}
		if ( ! $this->client->update_option( $this->option_key, $data, false ) && $this->client->get_option( $this->option_key ) !== $data ) {
			$this->error = $this->client->__trans( 'The license could not be saved. Please try again.' );
			return false;
		}
		$this->client->updater()->clear_cache();
		return true;
	}

	/**
	 * Normalize successful server state into the existing option structure.
	 *
	 * @param string $key      Existing or newly activated key.
	 * @param array  $response Validated server state.
	 * @return array
	 */
	private function license_state( $key, $response ) {
		$state = array_merge(
			array_intersect_key( $response, array_flip( [ 'remaining', 'activation_count', 'activation_limit', 'expiry_days', 'expiry_date', 'title' ] ) ),
			[
				'key'    => $key,
				'status' => 'activate',
			]
		);
		if ( ! empty( $response['renewal_url'] ) && is_string( $response['renewal_url'] ) ) {
			$state['renewal_url'] = $response['renewal_url'];
		}
		return $state;
	}

	/**
	 * Activate and save only a confirmed, validated response.
	 *
	 * @param string $key License key.
	 * @return bool
	 */
	private function active_client_license( $key ) {
		if ( '' === $key ) {
			$this->error = $this->client->__trans( 'The license key field is required.' );
			return false;
		}
		$response = $this->activate( $key );
		if ( ! $response['success'] ) {
			if ( ! empty( $response['renewal_url'] ) && 'expired_license' === ( $response['error_code'] ?? '' ) ) {
				$this->pending_renewal_url = $response['renewal_url'];
			}
			$this->error = $response['error'];
			return false;
		}
		if ( ! $this->save_license( $this->license_state( $key, $response ) ) ) {
			return false;
		}
		$this->success = $this->client->__trans( 'License activated successfully.' );
		return true;
	}

	/**
	 * Keep the key available for retry unless the server confirms deactivation.
	 *
	 * @return bool
	 */
	private function deactive_client_license() {
		$license = $this->get_license();
		if ( empty( $license['key'] ) ) {
			$this->error = $this->client->__trans( 'License key not found.' );
			return false;
		}
		$response = $this->deactivate( $license['key'] );
		if ( ! $response['success'] ) {
			$this->error = $response['error'];
			return false;
		}
		if ( ! $this->save_license(
			[
				'key'    => '',
				'status' => 'deactivate',
			]
		) ) {
			return false;
		}
		$this->success = $this->client->__trans( 'License deactivated successfully.' );
		return true;
	}

	/**
	 * Refresh the last confirmed state, preserving it during transport/schema failures.
	 *
	 * @return bool
	 */
	public function check_license_status() {
		$this->error   = '';
		$this->success = '';
		$license       = $this->get_license();
		if ( empty( $license['key'] ) || ! is_string( $license['key'] ) ) {
			$this->error = $this->client->__trans( 'License key not found.' );
			return false;
		}
		$response = $this->check( $license['key'] );
		if ( ! $response['success'] ) {
			if ( empty( $response['retryable'] ) ) {
				$license['status'] = 'deactivate';
				if ( 'expired_license' === ( $response['error_code'] ?? '' ) ) {
					$license['expired'] = true;
				}
				if ( ! empty( $response['renewal_url'] ) ) {
					$license['renewal_url'] = $response['renewal_url'];
				}
				$this->save_license( $license );
			}
			$this->error = $response['error'];
			return false;
		}
		if ( ! $this->save_license( $this->license_state( $license['key'], $response ) ) ) {
			return false;
		}
		$this->success = $this->client->__trans( 'License refreshed successfully.' );
		return true;
	}

	/**
	 * Flush the 3-hour update cache and immediately query the licensing server for a newer release.
	 *
	 * @return bool
	 */
	private function check_for_updates() {
		$result = $this->client->updater()->check_now();
		if ( empty( $result['success'] ) ) {
			$this->error = ! empty( $result['error'] )
				? (string) $result['error']
				: $this->client->__trans( 'Unable to check for updates right now. Please try again.' );
			return false;
		}

		$current = (string) $result['current_version'];
		$latest  = (string) $result['new_version'];
		$channel = (string) $result['channel'];

		if ( ! empty( $result['update_available'] ) ) {
			$channel_tag = '';
			if ( 'beta' === $channel ) {
				$channel_tag = ' (' . $this->client->__trans( 'Beta' ) . ')';
			} elseif ( 'rc' === $channel ) {
				$channel_tag = ' (' . $this->client->__trans( 'RC' ) . ')';
			}
			$this->success = sprintf(
				$this->client->__trans( 'Update available: version %1$s%2$s (installed: %3$s).' ),
				$latest,
				$channel_tag,
				$current
			);
			if ( $this->client->is_network_mode() && function_exists( 'network_admin_url' ) ) {
				$updates_url = network_admin_url( 'update-core.php' );
			} else {
				$updates_url = function_exists( 'self_admin_url' ) ? self_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' );
			}
			$this->update_notice_html = '<p class="licenser-sdk-update-cta"><a class="button button-primary" href="' . esc_url( $updates_url ) . '">' . esc_html( $this->client->__trans( 'Open WordPress Updates' ) ) . '</a></p>';
			return true;
		}

		$this->success = sprintf(
			$this->client->__trans( 'You are running the latest version (%s).' ),
			$current
		);
		return true;
	}

	/**
	 * Toggle the per-product beta / pre-release update channel preference and clear cached update data.
	 *
	 * @param array $form_data Submitted fields.
	 * @return bool
	 */
	private function toggle_beta_updates( $form_data ) {
		$raw     = isset( $form_data['beta_updates'] ) && is_scalar( $form_data['beta_updates'] ) ? strtolower( trim( (string) wp_unslash( $form_data['beta_updates'] ) ) ) : '';
		$enabled = in_array( $raw, [ '1', 'on', 'true', 'yes' ], true );
		$this->client->updater()->set_beta_enabled( $enabled );

		$this->success = $enabled
			? $this->client->__trans( 'Beta and pre-release updates enabled. Update cache cleared.' )
			: $this->client->__trans( 'Switched to stable releases only. Update cache cleared.' );

		return true;
	}

	/**
	 * Build Renewal CTA metadata when the license is expired or expiring within 30 days.
	 *
	 * @param array|null $license Saved license state.
	 * @return array{url: string, state: string, text: string}|null
	 */
	public function get_renewal_cta( $license ) {
		$url = '';
		if ( '' !== $this->pending_renewal_url ) {
			$url = $this->pending_renewal_url;
		} elseif ( is_array( $license ) && ! empty( $license['renewal_url'] ) && is_string( $license['renewal_url'] ) ) {
			$url = $license['renewal_url'];
		}

		if ( '' === $url || ! $this->client->is_trusted_url( $url ) ) {
			return null;
		}

		$url        = esc_url_raw( $url, [ 'http', 'https' ] );
		$is_expired = '' !== $this->pending_renewal_url
			|| ( is_array( $license ) && ! empty( $license['expired'] ) )
			|| ( is_array( $license ) && isset( $license['expiry_days'] ) && false !== $license['expiry_days'] && (int) $license['expiry_days'] <= 0 );

		if ( $is_expired ) {
			return [
				'url'   => $url,
				'state' => 'expired',
				'text'  => $this->client->__trans( 'Your license has expired. Renew now to restore automatic updates and support.' ),
			];
		}

		if ( is_array( $license ) && isset( $license['expiry_days'] ) && false !== $license['expiry_days'] ) {
			$days = (int) $license['expiry_days'];
			if ( $days > 0 && $days <= 30 ) {
				return [
					'url'   => $url,
					'state' => 'expiring_soon',
					'text'  => sprintf(
						$this->client->__trans( 'Your license expires in %d day(s). Renew now to keep automatic updates uninterrupted.' ),
						$days
					),
				];
			}
		}

		return null;
	}

	/**
	 * Read current state rather than memoizing a value across mutations.
	 *
	 * @return bool
	 */
	public function is_valid() {
		$license = $this->get_license();
		return ! empty( $license['key'] ) && isset( $license['status'] ) && 'activate' === $license['status'];
	}

	/**
	 * Retain exact-value matching for existing host integrations.
	 *
	 * @param string $option Stored field.
	 * @param mixed  $value  Expected value.
	 * @return bool
	 */
	public function is_valid_by( $option, $value ) {
		$license = $this->get_license();
		return $this->is_valid() && isset( $license[ $option ] ) && $license[ $option ] === $value;
	}

	/**
	 * Register a standalone page or allow hosts to render the existing section hook.
	 *
	 * @param array $args Menu settings.
	 * @return void
	 */
	public function add_settings_page( $args = [] ) {
		$is_network      = $this->client->is_network_mode();
		$this->menu_args = wp_parse_args(
			$args,
			[
				'type'        => 'options',
				'page_title'  => $this->client->name,
				'menu_title'  => $this->client->name,
				'capability'  => $this->client->manage_capability(),
				'menu_slug'   => $this->client->slug . '-manage-license',
				'icon_url'    => '',
				'position'    => null,
				'parent_slug' => $is_network ? 'settings.php' : 'options-general.php',
				'screens'     => [],
				'beta_opt_in' => true,
			]
		);
		if ( ! $this->admin_registered ) {
			$this->admin_registered = true;
			add_action( $is_network ? 'network_admin_menu' : 'admin_menu', [ $this, 'admin_menu' ], 99 );
			add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		}
	}

	/**
	 * Keep the page and all SDK mutations restricted to administrators (or super admins in network mode).
	 *
	 * @return void
	 */
	public function admin_menu() {
		$args = $this->menu_args;
		$cap  = $this->client->manage_capability();
		if ( 'section' === $args['type'] ) {
			return;
		} elseif ( 'menu' === $args['type'] ) {
			add_menu_page( $args['page_title'], $args['menu_title'], $cap, $args['menu_slug'], [ $this, 'menu_output' ], $args['icon_url'], $args['position'] );
		} else {
			$parent_slug = $args['parent_slug'];
			if ( $this->client->is_network_mode() && ( 'options' === $args['type'] || 'options-general.php' === $parent_slug ) ) {
				$parent_slug = 'settings.php';
			}
			add_submenu_page( $parent_slug, $args['page_title'], $args['menu_title'], $cap, $args['menu_slug'], [ $this, 'menu_output' ] );
		}
	}

	/**
	 * Load assets before the page head, strictly on this product's license screen.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		$screen = get_current_screen();
		if ( ! $screen || ! $this->menu_args || ! current_user_can( $this->client->manage_capability() ) ) {
			return;
		}
		$screens    = is_array( $this->menu_args['screens'] ) ? $this->menu_args['screens'] : [];
		$screen_id  = preg_replace( '/-network$/', '', (string) $screen->id );
		$suffix     = '_page_' . $this->menu_args['menu_slug'];
		$standalone = 'section' !== $this->menu_args['type'] && substr( $screen_id, -strlen( $suffix ) ) === $suffix;
		if ( $standalone || in_array( $screen->id, $screens, true ) || in_array( $screen_id, $screens, true ) ) {
			$this->client->enqueue_assets();
		}
		if ( $standalone ) {
			add_filter( 'admin_body_class', [ $this, 'body_class' ] );
		}
	}

	/**
	 * Apply the standalone canvas without affecting embedded host screens.
	 *
	 * @param string $classes Existing admin body classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		return $classes . ' licenser-sdk-screen';
	}

	/**
	 * Render a self-contained license screen, including when Free is inactive.
	 *
	 * @return void
	 */
	public function menu_output() {
		if ( ! current_user_can( $this->client->manage_capability() ) ) {
			wp_die( esc_html( $this->client->__trans( 'You don\'t have permission to manage license.' ) ), '', [ 'response' => 403 ] );
		}
		?>
		<div class="wrap licenser-sdk-root">
			<header class="licenser-sdk-topbar">
				<span class="licenser-sdk-brand" aria-hidden="true"><span class="dashicons dashicons-admin-network"></span></span>
				<h1><?php echo esc_html( $this->menu_args['page_title'] ); ?></h1>
			</header>
			<div class="licenser-sdk-main">
				<hr class="wp-header-end">
				<?php do_action( 'before_licenser_license_section' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing SDK hook. ?>
				<?php $this->license_fields(); ?>
				<?php do_action( 'after_licenser_license_section' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing SDK hook. ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render reusable, accessible fields without putting the saved secret in HTML.
	 *
	 * @return void
	 */
	public function license_fields() {
		if ( ! current_user_can( $this->client->manage_capability() ) ) {
			return;
		}
		$this->client->enqueue_assets();
		$license      = $this->get_license();
		$active       = $this->is_valid();
		$has_key      = ! empty( $license['key'] );
		$is_network   = $this->client->is_network_mode();
		$beta_opt_in  = ! array_key_exists( 'beta_opt_in', $this->menu_args ) || false !== $this->menu_args['beta_opt_in'];
		$beta_enabled = $this->client->updater()->is_beta_enabled();
		$renewal_cta  = $this->get_renewal_cta( $license );
		require __DIR__ . '/views/license.php';
	}

	/**
	 * Build escaped, non-secret entitlement details.
	 *
	 * @param array|null $license Last confirmed state.
	 * @return string
	 */
	private function show_active_license_info( $license ) {
		if ( ! is_array( $license ) || empty( $license['key'] ) || ! isset( $license['activation_limit'] ) || ! array_key_exists( 'expiry_days', $license ) ) {
			return '';
		}
		$limit     = max( 0, (int) $license['activation_limit'] );
		$remaining = isset( $license['remaining'] ) ? max( 0, (int) $license['remaining'] ) : 0;
		$expires   = $this->client->__trans( 'Never' );
		if ( false !== $license['expiry_days'] ) {
			$timestamp = ! empty( $license['expiry_date'] ) && is_string( $license['expiry_date'] ) ? strtotime( $license['expiry_date'] ) : false;
			$expires   = $timestamp ? wp_date( get_option( 'date_format' ), $timestamp ) : $this->client->__trans( 'Unavailable' );
		}
		ob_start();
		?>
		<dl class="licenser-sdk-stats">
			<div><dt><?php echo esc_html( $this->client->__trans( 'Activations remaining' ) ); ?></dt><dd><?php echo esc_html( $limit ? sprintf( '%1$d / %2$d', $remaining, $limit ) : $this->client->__trans( 'Unlimited' ) ); ?></dd></div>
			<div><dt><?php echo esc_html( $this->client->__trans( 'Expiry date' ) ); ?></dt><dd><?php echo esc_html( $expires ); ?></dd></div>
		</dl>
		<?php
		return ob_get_clean();
	}

	/**
	 * Build safe messages for existing HTML-consuming forms.
	 *
	 * @return string
	 */
	private function show_license_page_notices() {
		$message = $this->error ? $this->error : $this->success;
		return $message ? '<p>' . esc_html( $message ) . '</p>' : '';
	}

	/**
	 * Register activation cleanup early when possible, and repair missing schedules.
	 *
	 * @return void
	 */
	private function run_schedule() {
		if ( 'theme' === $this->client->type ) {
			add_action( 'after_switch_theme', [ $this, 'schedule_cron_event' ] );
			add_action( 'switch_theme', [ $this, 'clear_scheduler' ] );
		} else {
			register_activation_hook( $this->client->file, [ $this, 'schedule_cron_event' ] );
			register_deactivation_hook( $this->client->file, [ $this, 'clear_scheduler' ] );
		}
		add_action( 'init', [ $this, 'upgrade_complete' ] );
		add_action( 'init', [ $this, 'schedule_cron_event' ] );
		if ( did_action( 'init' ) ) {
			$this->upgrade_complete();
			$this->schedule_cron_event();
		}
	}

	/**
	 * Ensure one daily job per site, without scheduling duplicate immediate checks.
	 *
	 * @return void
	 */
	public function schedule_cron_event() {
		if ( ! wp_next_scheduled( $this->schedule_hook ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', $this->schedule_hook );
		}
	}

	/**
	 * Remove the daily and legacy migration jobs on deactivation.
	 *
	 * @return void
	 */
	public function clear_scheduler() {
		wp_clear_scheduled_hook( $this->schedule_hook );
		wp_clear_scheduled_hook( $this->client->slug . '-upgrade_complete' );
	}

	/**
	 * Migrate legacy keys without overwriting newer state or trusting cron arguments.
	 *
	 * @param array $args Legacy arguments retained for existing scheduled events.
	 * @return void
	 */
	public function upgrade_complete( $args = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Retain old scheduled callback arguments without trusting them.
		$legacy = $this->client->get_option( $this->client->slug . '_key' );
		if ( ! is_string( $legacy ) || '' === $legacy || $this->get_license() ) {
			return;
		}
		$status = $this->client->get_option( $this->client->slug . '_key_status' );
		$data   = [
			'key'    => $legacy,
			'status' => in_array( $status, [ 'activate', 'active', 'valid' ], true ) ? 'activate' : 'deactivate',
		];
		if ( $this->save_license( $data ) ) {
			$this->client->delete_option( $this->client->slug . '_key' );
			$this->client->delete_option( $this->client->slug . '_key_status' );
		}
	}
}

// Preserve the original SDK class name without mixing incompatible copies.
if ( ! class_exists( 'Licenser\\License', false ) && ( ! class_exists( 'Licenser\\Client', false ) || is_a( 'Licenser\\Client', Client::class, true ) ) ) {
	class_alias( License::class, 'Licenser\\License' );
}
