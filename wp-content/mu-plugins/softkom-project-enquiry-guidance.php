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
		<p><strong>Looking to hire Softkom for a project?</strong> Tell us which process or system you want to improve and what a good outcome would look like.</p>
		<p>Please keep supplier pitches and unsolicited sales offers out of this form.</p>
	</div>
	<?php
} );
