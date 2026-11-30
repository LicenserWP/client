<?php
/**
 * Optional feedback UI; rendered only after explicit insights consent.
 *
 * @package Licenser
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$licenser_sdk_feedback_id = 'licenser-feedback-' . sanitize_html_class( $this->client->slug );
?>
<dialog class="licenser-sdk-dialog" data-sdk-feedback-dialog="<?php echo esc_attr( $this->client->hash ); ?>" aria-labelledby="<?php echo esc_attr( $licenser_sdk_feedback_id ); ?>">
	<h2 id="<?php echo esc_attr( $licenser_sdk_feedback_id ); ?>"><?php echo esc_html( $this->client->__trans( 'Share optional feedback' ) ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-sdk-feedback-form data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-failure="<?php echo esc_attr( $this->client->__trans( 'Feedback could not be sent. You can skip it and deactivate.' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( $this->client->slug . '_submit-uninstall-reason' ); ?>">
		<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'licenser_feedback_' . $this->client->hash ) ); ?>">
		<label><?php echo esc_html( $this->client->__trans( 'Reason' ) ); ?>
			<select name="reason_id" required>
				<option value=""><?php echo esc_html( $this->client->__trans( 'Choose a reason' ) ); ?></option>
				<?php foreach ( $this->get_uninstall_reasons() as $licenser_reason_id => $licenser_reason_text ) : ?>
					<option value="<?php echo esc_attr( $licenser_reason_id ); ?>"><?php echo esc_html( $licenser_reason_text ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label><?php echo esc_html( $this->client->__trans( 'Details (optional)' ) ); ?><textarea name="reason_info" maxlength="1000" rows="3"></textarea></label>
		<p><?php echo esc_html( $this->client->__trans( 'Do not include personal or confidential information. This sends feedback and the disclosed environment data to the configured licensing server.' ) ); ?></p>
		<div role="status" aria-live="polite" data-sdk-feedback-response></div>
		<div class="licenser-sdk-actions">
			<button type="button" class="button" data-sdk-feedback-cancel autofocus><?php echo esc_html( $this->client->__trans( 'Cancel' ) ); ?></button>
			<a class="button" data-sdk-feedback-skip><?php echo esc_html( $this->client->__trans( 'Skip and deactivate' ) ); ?></a>
			<button class="button button-primary" type="submit"><?php echo esc_html( $this->client->__trans( 'Send and deactivate' ) ); ?></button>
		</div>
	</form>
</dialog>
