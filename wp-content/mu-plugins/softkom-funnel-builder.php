<?php
/**
 * Plugin Name: Softkom Funnel Builder
 * Description: Draft campaign landing pages and sales follow-ups for the Softkom assessment funnel.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', 'softkom_builder_menu', 20 );
add_action( 'admin_post_softkom_build_funnel', 'softkom_builder_create_page' );
add_action( 'add_meta_boxes_page', 'softkom_builder_add_followups' );
add_action( 'save_post_page', 'softkom_builder_save_followups' );

function softkom_builder_menu() {
	if ( post_type_exists( 'softkom_campaign' ) ) {
		add_submenu_page( 'edit.php?post_type=softkom_campaign', 'Funnel Builder', 'Funnel Builder', 'edit_pages', 'softkom-funnel-builder', 'softkom_builder_render' );
	}
}

function softkom_builder_brief_fields() {
	return array(
		'offer'    => array( 'Offer', 'Business process automation' ),
		'audience' => array( 'Target audience', 'Operations teams at growing service businesses' ),
		'problem' => array( 'Customer problem', 'Manual handovers delay quotes and client follow-up.' ),
		'outcome' => array( 'Customer outcome', 'Respond to enquiries faster and see who owns each next step.' ),
	);
}

function softkom_builder_render() {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return;
	}

	$campaigns = get_posts( array(
		'post_type'      => 'softkom_campaign',
		'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
		'posts_per_page' => -1,
		'orderby'        => 'title',
		'order'          => 'ASC',
		'meta_query'     => array( array(
			'key'     => '_softkom_campaign_utm_campaign',
			'value'   => '',
			'compare' => '!=',
		) ),
	) );
	?>
	<div class="wrap">
		<h1>Funnel Builder</h1>
		<p>Turn an offer into an editable landing page and three follow-up drafts. The landing page sends visitors to the existing Softkom assessment with your campaign tracking.</p>
		<p><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=softkom_campaign' ) ); ?>">Manage campaigns and tracking</a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="softkom_build_funnel">
			<?php wp_nonce_field( 'softkom_build_funnel' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="softkom-builder-campaign">Campaign</label></th>
					<td><select name="campaign_id" id="softkom-builder-campaign" required>
						<option value="">Select a campaign</option>
						<?php foreach ( $campaigns as $campaign ) : ?>
							<?php if ( current_user_can( 'edit_post', $campaign->ID ) ) : ?>
								<option value="<?php echo esc_attr( $campaign->ID ); ?>"><?php echo esc_html( $campaign->post_title ); ?></option>
							<?php endif; ?>
						<?php endforeach; ?>
					</select><p class="description">Set a UTM campaign value in Campaign Configuration to make a campaign available here.</p></td>
				</tr>
				<?php foreach ( softkom_builder_brief_fields() as $key => $field ) : ?>
					<tr><th scope="row"><label for="softkom-builder-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field[0] ); ?></label></th>
						<td><input class="regular-text" type="text" name="<?php echo esc_attr( $key ); ?>" id="softkom-builder-<?php echo esc_attr( $key ); ?>" maxlength="240" placeholder="<?php echo esc_attr( $field[1] ); ?>" required></td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button( 'Create funnel draft' ); ?>
		</form>
	</div>
	<?php
}

function softkom_builder_tracking( $campaign_id ) {
	$tracking = array();
	foreach ( array( 'source', 'medium', 'campaign', 'content', 'term' ) as $field ) {
		$key = 'utm_' . $field;
		$value = trim( (string) get_post_meta( $campaign_id, '_softkom_campaign_' . $key, true ) );
		if ( '' !== $value ) {
			$tracking[ $key ] = $value;
		}
	}
	return $tracking;
}

function softkom_builder_drafts( $brief, $campaign_id, $tracking ) {
	$assessment = add_query_arg( array_map( 'rawurlencode', $tracking ), home_url( '/assessment/' ) );
	$offer = $brief['offer'];
	$audience = $brief['audience'];
	$problem = $brief['problem'];
	$outcome = $brief['outcome'];

	// Escape both shortcode brackets and HTML so a brief cannot introduce executable content.
	$public_copy = array_map(
		static function ( $value ) {
			return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_html( $value ) );
		},
		$brief
	);

	$paragraph = static function ( $copy ) {
		return "<!-- wp:paragraph -->\n<p>" . $copy . "</p>\n<!-- /wp:paragraph -->";
	};
	$content = implode( "\n\n", array(
		$paragraph( 'For ' . $public_copy['audience'] ),
		$paragraph( $public_copy['problem'] ),
		"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">What you want to improve</h2>\n<!-- /wp:heading -->",
		$paragraph( $public_copy['outcome'] ),
		$paragraph( 'Start with a short assessment of your current process. Softkom can use your answers to identify which handovers, tools or tasks to address first.' ),
		$paragraph( '<a href="' . esc_url( $assessment ) . '">Start the business systems assessment</a>' ),
		$paragraph( '<a href="' . esc_url( home_url( '/privacy-policy/' ) ) . '">Privacy policy</a>' ),
	) );

	$email_url = add_query_arg(
		array_map( 'rawurlencode', array_merge( $tracking, array( 'utm_source' => 'softkom', 'utm_medium' => 'email' ) ) ),
		home_url( '/assessment/' )
	);
	$followups = implode( "\n\n", array(
		"After the enquiry\nSubject: Your enquiry about {$offer}\n\nThanks for getting in touch. What would you most like to improve? If you have not already completed the assessment, you can tell us about your current process here:\n{$email_url}",
		"First follow-up\nSubject: Where does the process slow down?\n\nYou mentioned an interest in {$offer}. One issue we often start by checking is: {$problem} Where does it show up in your process?",
		"Final follow-up\nSubject: Is this still a priority?\n\nIs this outcome still on your list? {$outcome} If so, reply with a good time to talk through it. If the timing has changed, feel free to let me know.",
	) );

	return array(
		'post_type'      => 'page',
		'post_status'    => 'draft',
		'post_title'     => $offer,
		'post_content'   => $content,
		'comment_status' => 'closed',
		'ping_status'    => 'closed',
		'meta_input'     => array(
			'_softkom_builder_campaign'  => $campaign_id,
			'_softkom_builder_followups' => $followups,
		),
	);
}

function softkom_builder_create_page() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'edit_pages' ) ) {
		wp_die( 'You do not have permission to create landing pages.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'softkom_build_funnel' );
	$campaign_id = isset( $_POST['campaign_id'] ) && is_string( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0;
	if ( 'softkom_campaign' !== get_post_type( $campaign_id ) || ! current_user_can( 'edit_post', $campaign_id ) ) {
		wp_die( 'Select a campaign you can edit.', '', array( 'response' => 400, 'back_link' => true ) );
	}
	$tracking = softkom_builder_tracking( $campaign_id );
	if ( 'trash' === get_post_status( $campaign_id ) || ! isset( $tracking['utm_campaign'] ) ) {
		wp_die( 'Select a campaign with a UTM campaign value.', '', array( 'response' => 400, 'back_link' => true ) );
	}

	$brief = array();
	foreach ( softkom_builder_brief_fields() as $key => $field ) {
		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		if ( '' === $value || strlen( $value ) > 960 || preg_match( '/^.{1,240}$/us', $value ) !== 1 ) {
			wp_die( esc_html( $field[0] . ' must be between 1 and 240 characters.' ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		$brief[ $key ] = $value;
	}

	$page_id = wp_insert_post( wp_slash( softkom_builder_drafts( $brief, $campaign_id, $tracking ) ), true );
	if ( is_wp_error( $page_id ) || ! $page_id ) {
		wp_die( 'Could not save the landing page. Please try again.', '', array( 'response' => 500, 'back_link' => true ) );
	}
	wp_safe_redirect( get_edit_post_link( $page_id, 'raw' ), 303 );
	exit;
}

function softkom_builder_add_followups( $post ) {
	if ( get_post_meta( $post->ID, '_softkom_builder_campaign', true ) ) {
		add_meta_box( 'softkom-builder-followups', 'Campaign follow-up drafts', 'softkom_builder_render_followups', 'page' );
	}
}

function softkom_builder_render_followups( $post ) {
	wp_nonce_field( 'softkom_builder_save_followups_' . $post->ID, 'softkom_builder_followup_nonce' );
	$campaign_id = (int) get_post_meta( $post->ID, '_softkom_builder_campaign', true );
	$campaign_link = get_edit_post_link( $campaign_id );
	if ( $campaign_link ) {
		echo '<p><a href="' . esc_url( $campaign_link ) . '">' . esc_html( get_the_title( $campaign_id ) ) . '</a></p>';
	}
	?>
	<p><label for="softkom-builder-email-drafts">Review and personalise the copy before using it in a sales follow-up.</label></p>
	<textarea class="large-text" id="softkom-builder-email-drafts" name="softkom_builder_email_drafts" rows="14"><?php
		echo esc_textarea( get_post_meta( $post->ID, '_softkom_builder_followups', true ) );
	?></textarea>
	<?php
}

function softkom_builder_save_followups( $post_id ) {
	if (
		! isset( $_POST['softkom_builder_followup_nonce'], $_POST['softkom_builder_email_drafts'] ) ||
		! is_string( $_POST['softkom_builder_followup_nonce'] ) ||
		! is_string( $_POST['softkom_builder_email_drafts'] ) ||
		wp_is_post_autosave( $post_id ) ||
		wp_is_post_revision( $post_id ) ||
		! current_user_can( 'edit_post', $post_id ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['softkom_builder_followup_nonce'] ) ), 'softkom_builder_save_followups_' . $post_id ) ||
		! get_post_meta( $post_id, '_softkom_builder_campaign', true )
	) {
		return;
	}

	$draft = wp_strip_all_tags( wp_check_invalid_utf8( wp_unslash( $_POST['softkom_builder_email_drafts'] ) ) );
	update_post_meta( $post_id, '_softkom_builder_followups', wp_slash( $draft ) );
}
