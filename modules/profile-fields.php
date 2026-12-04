<?php

defined( 'ABSPATH' ) || exit;

// Prevent users from changing passwords
add_action( 'init','bc_custom_disable_profile_fields' );

function bc_custom_disable_profile_fields() {
	if ( ! current_user_can( 'setup_network' ) ) {
		add_filter( 'show_password_fields', '__return_false' );
		add_filter( 'allow_password_reset', '__return_false' );
	}
}

// Enqueue script to disable profile fields
add_action( 'admin_enqueue_scripts', 'bc_custom_disable_profile_fields_js' );

function bc_custom_disable_profile_fields_js( $hook ) {
	if ( 'profile.php' == $hook && ! current_user_can( 'setup_network' ) ) {
		wp_enqueue_script( 'disable_profile_fields', plugin_dir_url( dirname( __FILE__ ) ) . 'js/disable-profile-fields.js', array(), '1.0' );
	}
}

/*
 * Name and email come from Bellevue College records. The script above only
 * disables those inputs in the browser, so the server keeps the stored values
 * on every save made by a signed-in user who lacks setup_network.
 *
 * Maps each profile form field to the matching user property.
 */
const BC_CUSTOM_DIRECTORY_FIELDS = array(
	'first_name' => 'first_name',
	'last_name'  => 'last_name',
	'email'      => 'user_email',
);

/**
 * Report whether the current request may change directory-managed fields.
 *
 * Requests without a signed-in user, such as cron or WP-CLI, are allowed so
 * that directory sync jobs keep working.
 *
 * @return bool
 */
function bc_custom_can_change_directory_fields(): bool {
	return ! is_user_logged_in() || current_user_can( 'setup_network' );
}

// Runs before WordPress acts on the posted email: core sends the change
// confirmation at priority 10, and user-edit.php updates multisite signups
// right after these actions.
add_action( 'personal_options_update', 'bc_custom_lock_posted_directory_fields', 1 );
add_action( 'edit_user_profile_update', 'bc_custom_lock_posted_directory_fields', 1 );

/**
 * Replace posted directory fields with the stored values before the profile is saved.
 *
 * @param int $user_id ID of the user being saved.
 * @return void
 */
function bc_custom_lock_posted_directory_fields( $user_id ): void {
	if ( bc_custom_can_change_directory_fields() ) {
		return;
	}

	$stored_user = get_userdata( $user_id );
	if ( ! $stored_user ) {
		return;
	}

	$has_changed_directory_field = false;
	foreach ( BC_CUSTOM_DIRECTORY_FIELDS as $form_field => $user_property ) {
		$stored_value = $stored_user->$user_property;
		if ( isset( $_POST[ $form_field ] ) && wp_unslash( $_POST[ $form_field ] ) !== $stored_value ) {
			$has_changed_directory_field = true;
		}
		$_POST[ $form_field ] = wp_slash( $stored_value );
	}

	if ( $has_changed_directory_field ) {
		add_action( 'user_profile_update_errors', 'bc_custom_report_directory_field_change' );
	}
}

/**
 * Reject a profile save that tried to change directory-managed fields.
 *
 * Removes itself so that only the save that triggered it is rejected.
 *
 * @param WP_Error $errors Profile update errors.
 * @return void
 */
function bc_custom_report_directory_field_change( $errors ): void {
	remove_action( 'user_profile_update_errors', 'bc_custom_report_directory_field_change' );
	$errors->add(
		'bc_directory_fields',
		'<strong>Error:</strong> Name and email are managed by Bellevue College and can not be changed within WordPress.'
	);
}

// A pending email change would be applied by the confirmation link on profile.php.
add_action( 'load-profile.php', 'bc_custom_discard_pending_email_change' );

/**
 * Remove any pending email change for users who may not change their email.
 *
 * @return void
 */
function bc_custom_discard_pending_email_change(): void {
	if ( bc_custom_can_change_directory_fields() ) {
		return;
	}

	delete_user_meta( get_current_user_id(), '_new_email' );
}

// Covers every save that reaches wp_insert_user(), including REST and XML-RPC.
add_filter( 'wp_pre_insert_user_data', 'bc_custom_keep_directory_email', 10, 3 );
add_filter( 'insert_user_meta', 'bc_custom_keep_directory_names', 10, 3 );
add_filter( 'send_email_change_email', 'bc_custom_skip_directory_email_notice' );

/**
 * Keep the stored email when an existing user is saved.
 *
 * @param array    $data    User table values about to be saved, unslashed.
 * @param bool     $update  Whether an existing user is being updated.
 * @param int|null $user_id ID of the user being updated.
 * @return array
 */
function bc_custom_keep_directory_email( $data, $update, $user_id ) {
	if ( ! $update || bc_custom_can_change_directory_fields() ) {
		return $data;
	}

	$stored_user = get_userdata( $user_id );
	if ( $stored_user ) {
		$data['user_email'] = $stored_user->user_email;
	}

	return $data;
}

/**
 * Keep the stored first and last name when an existing user is saved.
 *
 * @param array   $meta   User meta about to be saved, slashed.
 * @param WP_User $user   User being saved.
 * @param bool    $update Whether an existing user is being updated.
 * @return array
 */
function bc_custom_keep_directory_names( $meta, $user, $update ) {
	if ( ! $update || bc_custom_can_change_directory_fields() ) {
		return $meta;
	}

	$meta['first_name'] = wp_slash( get_user_meta( $user->ID, 'first_name', true ) );
	$meta['last_name']  = wp_slash( get_user_meta( $user->ID, 'last_name', true ) );

	return $meta;
}

/**
 * Skip the "email changed" notice, since the stored email is kept.
 *
 * @param bool $should_send Whether to send the notice.
 * @return bool
 */
function bc_custom_skip_directory_email_notice( $should_send ) {
	return bc_custom_can_change_directory_fields() ? $should_send : false;
}