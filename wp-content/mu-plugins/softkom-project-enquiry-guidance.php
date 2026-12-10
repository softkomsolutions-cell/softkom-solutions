<?php
/**
 * Plugin Name: Softkom Project Enquiry Guidance
 * Description: Clarifies who the public client enquiry form is for.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wpforms_frontend_output', static function ( $form_data ) {
	if ( 2501 !== (int) ( $form_data['id'] ?? 0 ) ) {
		return;
	}
	?>
	<div class="softkom-project-enquiry-guidance">
		<p><strong>Tell us about a project you want to hire Softkom for.</strong> In the message, include your company, what you need to build or improve, and the outcome you want.</p>
		<p>Have a specific client referral or delivery opportunity? Use the <a href="<?php echo esc_url( admin_url( 'admin-post.php?action=softkom_partner_form' ) ); ?>">partner application</a> and describe your role. Please keep general supplier pitches out of this form.</p>
	</div>
	<?php
} );
