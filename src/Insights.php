<?php
/**
 * Optional, self-hosted SDK insights with explicit consent and data minimization.
 *
 * @package Licenser
 */

namespace Licenser\Sdk\V2_0_1;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never initialize this service implicitly through licensing or updates.
 */
class Insights {
	/**
	 * Product client.
	 *
	 * @var Client
	 */
	private $client;
	/**
	 * Whether hooks are registered.
	 *
	 * @var bool
	 */
	private $initialized = false;
	/**
	 * Whether to show the consent notice.
	 *
	 * @var bool
	 */
	private $show_notice = true;
	/**
	 * Optional plain-text consent heading.
	 *
	 * @var string
	 */
	public $notice = '';

	/**
	 * Configure insights without enabling collection.
	 *
	 * @param Client|string $client Product client or legacy UUID.
	 * @param string|null   $name   Legacy product name.
	 * @param string|null   $file   Legacy entry point.
	 */
	public function __construct( $client, $name = null, $file = null ) {
		$this->client = $client instanceof Client ? $client : new Client( $client, $name, $file );
	}

	/**
	 * Hide the consent prompt without opting users in.
	 *
	 * @return self
	 */
	public function hide_notice() {
		$this->show_notice = false;
		return $this;
	}

	/**
	 * Preserve the old fluent API; installed plugin names are no longer collected.
	 *
	 * @return self
	 */
	public function add_plugin_data() {
		return $this;
	}

	/**
	 * Preserve the fluent API without transmitting unreviewed arbitrary data.
	 *
	 * @param array $data Legacy extra data, intentionally excluded from transmission.
	 * @return self
	 */
	public function add_extra( $data = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Legacy API retained; arbitrary extra data is no longer transmitted.
		return $this;
	}

	/**
	 * Customize the plain-text consent heading.
	 *
	 * @param string $text Heading text.
	 * @return self
	 */
	public function notice( $text = '' ) {
		$this->notice = sanitize_text_field( $text );
		return $this;
	}

	/**
	 * Opt in to registering the optional service; registration does not grant consent.
	 *
	 * @return self
	 */
	public function init() {
		if ( $this->initialized ) {
			return $this;
		}
		$this->initialized = true;
		add_action( 'admin_notices', [ $this, 'admin_notice' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_post_licenser_sdk_tracking_' . $this->client->hash, [ $this, 'handle_optin_optout' ] );
		add_action( 'wp_ajax_' . $this->client->slug . '_submit-uninstall-reason', [ $this, 'uninstall_reason_submission' ] );
		add_action( $this->client->slug . '_tracker_send_event', [ $this, 'send_tracking_data' ] );
		add_filter( 'cron_schedules', [ $this, 'add_weekly_schedule' ] );
		add_filter( 'plugin_action_links_' . $this->client->basename, [ $this, 'plugin_action_links' ] );
		add_action( 'admin_footer', [ $this, 'deactivate_scripts' ] );
		register_deactivation_hook( $this->client->file, [ $this, 'deactivation_cleanup' ] );
		add_action( 'switch_theme', [ $this, 'deactivation_cleanup' ] );
		add_action( 'init', [ $this, 'activate_plugin' ] );
		if ( did_action( 'init' ) ) {
			$this->activate_plugin();
		}
		return $this;
	}

	/**
	 * Retain legacy plugin initialization.
	 *
	 * @return self
	 */
	public function init_plugin() {
		return $this->init();
	}

	/**
	 * Retain legacy theme initialization.
	 *
	 * @return self
	 */
	public function init_theme() {
		return $this->init();
	}

	/**
	 * Require stored explicit consent even when a caller requests a forced send.
	 *
	 * @return bool
	 */
	public function tracking_allowed() {
		return 'yes' === get_option( $this->client->slug . '_allow_tracking' );
	}

	/**
	 * Determine whether the user has dismissed the consent prompt.
	 *
	 * @return bool
	 */
	public function notice_dismissed() {
		return 'hide' === get_option( $this->client->slug . '_tracking_notice' );
	}

	/**
	 * Collect only the dataset disclosed by the consent prompt.
	 *
	 * @return array
	 */
	protected function get_tracking_data() {
		global $wp_version;
		$data     = [
			'url'             => home_url(),
			'hash'            => $this->client->hash,
			'project_version' => $this->client->project_version,
			'server'          => [ 'php_version' => PHP_VERSION ],
			'wp'              => [
				'version'   => $wp_version,
				'multisite' => is_multisite(),
			],
			'active_plugins'  => count( (array) get_option( 'active_plugins', [] ) ),
			'is_local'        => $this->client->is_local_server(),
		];
		$filtered = apply_filters( $this->client->slug . '_tracker_data', $data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Existing product-scoped filter.
		$filtered = is_array( $filtered ) ? array_intersect_key( $filtered, $data ) : $data;
		foreach ( [
			'server' => [ 'php_version' ],
			'wp'     => [ 'version', 'multisite' ],
		] as $field => $keys ) {
			if ( isset( $filtered[ $field ] ) ) {
				$filtered[ $field ] = is_array( $filtered[ $field ] ) ? array_intersect_key( $filtered[ $field ], array_flip( $keys ) ) : [];
			}
		}
		return $filtered;
	}

	/**
	 * Retain the subclass API without sending arbitrary data outside the consent scope.
	 *
	 * @return array
	 */
	protected function get_extra_data() {
		return [];
	}

	/**
	 * Preserve the consent-description API with the minimized dataset.
	 *
	 * @return array
	 */
	protected function data_we_collect() {
		return [ $this->client->__trans( 'Site URL and product version' ), $this->client->__trans( 'WordPress and PHP versions, multisite status, active plugin count and local-site status' ) ];
	}

	/**
	 * Send at most weekly; record success only after an acknowledged response.
	 *
	 * @param bool $override Bypass the weekly budget, never the consent requirement.
	 * @return bool
	 */
	public function send_tracking_data( $override = false ) {
		if ( ! $this->tracking_allowed() || ( ! $override && (int) get_option( $this->client->slug . '_tracking_last_send' ) > time() - WEEK_IN_SECONDS ) ) {
			return false;
		}
		$data = $this->client->decode_response( $this->client->send_request( $this->get_tracking_data(), 'track', true ) );
		if ( is_wp_error( $data ) || empty( $data['success'] ) ) {
			return false;
		}
		update_option( $this->client->slug . '_tracking_last_send', time(), false );
		return true;
	}

	/**
	 * Load UI assets only on the plugins screen when this service was enabled.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		$screen = get_current_screen();
		if ( $screen && 'plugins' === $screen->id && current_user_can( 'manage_options' ) ) {
			$this->client->enqueue_assets();
		}
	}

	/**
	 * Render explicit, product-bound consent without external privacy-policy links.
	 *
	 * @return void
	 */
	public function admin_notice() {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request to display consent controls; saving uses POST and a nonce.
		$settings = isset( $_GET['licenser_insights'] ) && is_string( $_GET['licenser_insights'] ) && sanitize_text_field( wp_unslash( $_GET['licenser_insights'] ) ) === $this->client->hash;
		if ( ( ! $settings && ( ! $this->show_notice || $this->notice_dismissed() ) ) || ! current_user_can( 'manage_options' ) || ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		?>
		<div class="notice notice-info licenser-sdk-consent">
			<p><strong><?php echo esc_html( $this->notice ? $this->notice : $this->client->name ); ?></strong></p>
			<p><code><?php echo esc_html( wp_parse_url( $this->client->api_url, PHP_URL_HOST ) ); ?></code></p>
			<p><?php echo esc_html( $this->client->__trans( 'Optional insights sends your site URL, product version, WordPress and PHP versions, multisite status, and active plugin count to this product\'s configured licensing server. It does not collect names, email addresses, IP addresses, site titles, or installed plugin names. You can skip collection.' ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( 'licenser_sdk_tracking_' . $this->client->hash ); ?>">
				<?php wp_nonce_field( 'licenser_tracking_' . $this->client->hash ); ?>
				<p><button class="button button-primary" name="tracking" value="yes"><?php echo esc_html( $this->client->__trans( 'Allow optional insights' ) ); ?></button> <button class="button" name="tracking" value="no"><?php echo esc_html( $this->tracking_allowed() ? $this->client->__trans( 'Stop collection' ) : $this->client->__trans( 'Skip' ) ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Save consent only after independent capability and product-specific nonce checks.
	 *
	 * @return void
	 */
	public function handle_optin_optout() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( $this->client->__trans( 'You do not have permission to change insights consent.' ) ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'licenser_tracking_' . $this->client->hash );
		$choice = isset( $_POST['tracking'] ) && is_string( $_POST['tracking'] ) ? sanitize_key( wp_unslash( $_POST['tracking'] ) ) : '';
		if ( 'yes' === $choice ) {
			$this->optin();
		} elseif ( 'no' === $choice ) {
			$this->optout();
		}
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Enable consent without sending anything during the settings request.
	 *
	 * @return void
	 */
	public function optin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		update_option( $this->client->slug . '_allow_tracking', 'yes', false );
		update_option( $this->client->slug . '_tracking_notice', 'hide', false );
		$this->activate_plugin();
		do_action( $this->client->slug . '_tracker_optin', $this->get_tracking_data() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Existing product-scoped hook and payload argument.
	}

	/**
	 * Opt out locally; no opt-out telemetry is transmitted.
	 *
	 * @return void
	 */
	public function optout() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		update_option( $this->client->slug . '_allow_tracking', 'no', false );
		update_option( $this->client->slug . '_tracking_notice', 'hide', false );
		$this->deactivation_cleanup();
		do_action( $this->client->slug . '_tracker_optout' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Existing product-scoped hook.
	}

	/**
	 * Preserve the legacy aggregate API without querying customer/user records.
	 *
	 * @return array
	 */
	public function get_user_counts() {
		return [];
	}

	/**
	 * Preserve the legacy post-count API without collecting site content statistics.
	 *
	 * @param string $post_type Legacy argument.
	 * @return int
	 */
	public function get_post_count( $post_type ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Legacy API retained without collecting content statistics.
		return 0;
	}

	/**
	 * Add a product-independent weekly interval without replacing existing intervals.
	 *
	 * @param array $schedules Existing intervals.
	 * @return array
	 */
	public function add_weekly_schedule( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = [
				'interval' => WEEK_IN_SECONDS,
				'display'  => $this->client->__trans( 'Weekly' ),
			];
		}
		return $schedules;
	}

	/**
	 * Repair the optional schedule only for sites with consent.
	 *
	 * @return void
	 */
	public function activate_plugin() {
		$hook = $this->client->slug . '_tracker_send_event';
		if ( $this->tracking_allowed() && ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', $hook );
		}
	}

	/**
	 * Deactivation never sends telemetry as a side effect.
	 *
	 * @return void
	 */
	public function deactivation_cleanup() {
		wp_clear_scheduled_hook( $this->client->slug . '_tracker_send_event' );
	}

	/**
	 * Keep the old theme callback without automatic deactivation collection.
	 *
	 * @param string $new_name  New theme name.
	 * @param object $new_theme New theme.
	 * @param object $old_theme Previous theme.
	 * @return void
	 */
	public function theme_deactivated( $new_name, $new_theme, $old_theme ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Existing callback signature.
		$this->deactivation_cleanup();
	}

	/**
	 * Offer feedback only when the administrator already opted into this service.
	 *
	 * @param array $links Plugin action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		if ( current_user_can( 'manage_options' ) ) {
			$links['licenser_insights'] = '<a href="' . esc_url( add_query_arg( 'licenser_insights', $this->client->hash, admin_url( 'plugins.php' ) ) ) . '">' . esc_html( $this->client->__trans( 'Insights privacy' ) ) . '</a>';
		}
		if ( $this->tracking_allowed() && current_user_can( 'manage_options' ) && isset( $links['deactivate'] ) ) {
			$links['deactivate'] = preg_replace( '/<a\s/', '<a data-sdk-feedback="' . esc_attr( $this->client->hash ) . '" ', $links['deactivate'], 1 );
		}
		return $links;
	}

	/**
	 * Render a keyboard-accessible, skippable feedback dialog without inline assets.
	 *
	 * @return void
	 */
	public function deactivate_scripts() {
		$screen = get_current_screen();
		if ( ! $this->tracking_allowed() || ! current_user_can( 'manage_options' ) || ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		require __DIR__ . '/views/feedback.php';
	}

	/**
	 * Preserve legacy reason IDs and the custom-reason filter without trusting HTML.
	 *
	 * @return array
	 */
	private function get_uninstall_reasons() {
		$reasons = [
			'could-not-understand'     => $this->client->__trans( 'Difficult to use' ),
			'found-better-plugin'      => $this->client->__trans( 'Found an alternative' ),
			'not-have-that-feature'    => $this->client->__trans( 'Missing functionality' ),
			'is-not-working'           => $this->client->__trans( 'Technical issue' ),
			'looking-for-other'        => $this->client->__trans( 'No longer needed' ),
			'did-not-work-as-expected' => $this->client->__trans( 'Did not work as expected' ),
			'other'                    => $this->client->__trans( 'Other' ),
		];
		$custom  = apply_filters( 'licenser_custom_deactivation_reasons', [], $this->client );
		foreach ( is_array( $custom ) ? array_slice( $custom, 0, 20 ) : [] as $reason ) {
			if ( is_array( $reason ) && isset( $reason['id'], $reason['text'] ) && is_string( $reason['id'] ) && is_string( $reason['text'] ) ) {
				$id = substr( sanitize_key( $reason['id'] ), 0, 64 );
				if ( '' !== $id ) {
					$reasons[ $id ] = sanitize_text_field( $reason['text'] );
				}
			}
		}
		return $reasons;
	}

	/**
	 * Send explicit feedback only with consent, capability and a product-bound nonce.
	 *
	 * @return void
	 */
	public function uninstall_reason_submission() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'You do not have permission to send feedback.' ) ], 403 );
		}
		check_ajax_referer( 'licenser_feedback_' . $this->client->hash, 'nonce' );
		if ( ! $this->tracking_allowed() ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'Insights consent is required to send feedback.' ) ], 403 );
		}
		$reason = isset( $_POST['reason_id'] ) && is_string( $_POST['reason_id'] ) ? sanitize_key( wp_unslash( $_POST['reason_id'] ) ) : '';
		$info   = isset( $_POST['reason_info'] ) && is_string( $_POST['reason_info'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason_info'] ) ) : '';
		if ( ! array_key_exists( $reason, $this->get_uninstall_reasons() ) ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'Choose a feedback reason.' ) ], 400 );
		}
		$data     = array_merge(
			$this->get_tracking_data(),
			[
				'reason_id'   => $reason,
				'reason_info' => substr( $info, 0, 1000 ),
			]
		);
		$response = $this->client->decode_response( $this->client->send_request( $data, 'deactivate', true ) );
		if ( is_wp_error( $response ) || empty( $response['success'] ) ) {
			wp_send_json_error( [ 'message' => $this->client->__trans( 'Feedback could not be sent. You can skip it and deactivate.' ) ], 502 );
		}
		do_action( $this->client->slug . '_uninstall_reason_submitted', $data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Existing product-scoped hook.
		wp_send_json_success();
	}
}

// Preserve the original SDK class name without mixing incompatible copies.
if ( ! class_exists( 'Licenser\\Insights', false ) && ( ! class_exists( 'Licenser\\Client', false ) || is_a( 'Licenser\\Client', Client::class, true ) ) ) {
	class_alias( Insights::class, 'Licenser\\Insights' );
}
