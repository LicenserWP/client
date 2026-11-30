<?php
/**
 * Reusable key-free SDK license form.
 *
 * @package Licenser
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$licenser_sdk_form_id = wp_unique_id( 'licenser-sdk-' . sanitize_html_class( $this->client->slug ) . '-' );
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" class="licenser-sdk-form" id="<?php echo esc_attr( $licenser_sdk_form_id ); ?>"
	data-product="<?php echo esc_attr( $this->client->hash ); ?>"
	data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
	data-active-label="<?php echo esc_attr( $this->client->__trans( 'Active' ) ); ?>"
	data-inactive-label="<?php echo esc_attr( $this->client->__trans( 'Inactive' ) ); ?>"
	data-failure="<?php echo esc_attr( $this->client->__trans( 'Unable to submit license request. Reload the page and try again.' ) ); ?>">
	<input type="hidden" name="_nonce" value="<?php echo esc_attr( wp_create_nonce( $this->client->name ) ); ?>">
	<input type="hidden" name="action" value="<?php echo esc_attr( 'licenser-validate_' . $this->client->hash ); ?>">
	<div class="licenser-sdk-heading">
		<div><h2><?php echo esc_html( $this->client->name ); ?></h2><p><?php echo esc_html( $this->client->__trans( 'Manage automatic updates and support for this installation.' ) ); ?></p></div>
		<span class="licenser-sdk-status<?php echo $active ? ' is-active' : ''; ?>" data-sdk-status><?php echo esc_html( $active ? $this->client->__trans( 'Active' ) : $this->client->__trans( 'Inactive' ) ); ?></span>
	</div>
	<div class="licenser-sdk-body">
	<div data-sdk-key-field <?php echo $active ? 'hidden' : ''; ?>>
		<label for="<?php echo esc_attr( $licenser_sdk_form_id . '-key' ); ?>"><?php echo esc_html( $this->client->__trans( 'License key' ) ); ?></label>
		<input id="<?php echo esc_attr( $licenser_sdk_form_id . '-key' ); ?>" name="license_key" type="password" autocomplete="off" spellcheck="false" aria-describedby="<?php echo esc_attr( $licenser_sdk_form_id . '-help' ); ?>">
		<p class="description" id="<?php echo esc_attr( $licenser_sdk_form_id . '-help' ); ?>"><?php echo esc_html( $this->client->__trans( 'Enter the license key from your purchase to enable automatic updates.' ) ); ?></p>
	</div>
	<div class="licenser-sdk-actions">
		<button class="button button-primary" type="submit" name="_action" value="active" data-sdk-activate <?php echo $active ? 'hidden' : ''; ?>><?php echo esc_html( $this->client->__trans( 'Activate license' ) ); ?></button>
		<button class="button" type="submit" name="_action" value="refresh" data-sdk-saved <?php echo $has_key ? '' : 'hidden'; ?>><?php echo esc_html( $this->client->__trans( 'Refresh status' ) ); ?></button>
		<button class="button licenser-sdk-danger" type="submit" name="_action" value="deactive" data-sdk-saved <?php echo $has_key ? '' : 'hidden'; ?>><?php echo esc_html( $this->client->__trans( 'Deactivate license' ) ); ?></button>
		<span class="spinner" aria-hidden="true"></span>
	</div>
	<div class="licenser-sdk-response" role="status" aria-live="polite" aria-atomic="true" tabindex="-1">
		<?php echo wp_kses_post( $this->show_license_page_notices() . $this->show_active_license_info( $license ) ); ?>
	</div>
	</div>
	<div class="licenser-sdk-footer"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php echo esc_html( $this->client->__trans( 'Your saved license key is kept private.' ) ); ?></div>
	<dialog class="licenser-sdk-dialog" aria-labelledby="<?php echo esc_attr( $licenser_sdk_form_id . '-confirm' ); ?>">
		<h2 id="<?php echo esc_attr( $licenser_sdk_form_id . '-confirm' ); ?>"><?php echo esc_html( $this->client->__trans( 'Deactivate this license?' ) ); ?></h2>
		<p><?php echo esc_html( $this->client->__trans( 'This releases this installation on the server. You can activate a license again later.' ) ); ?></p>
		<div class="licenser-sdk-actions">
			<button class="button" type="button" data-sdk-cancel autofocus><?php echo esc_html( $this->client->__trans( 'Cancel' ) ); ?></button>
			<button class="button button-primary" type="button" data-sdk-confirm><?php echo esc_html( $this->client->__trans( 'Deactivate license' ) ); ?></button>
		</div>
	</dialog>
</form>
