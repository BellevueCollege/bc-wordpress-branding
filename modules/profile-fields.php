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

// Hiding the password fields does not stop a crafted request, so refuse passwords on save as well.
add_action( 'user_profile_update_errors', 'bc_custom_block_profile_password_update', 10, 3 );
add_filter( 'rest_request_before_callbacks', 'bc_custom_block_rest_password_update', 10, 3 );

/**
 * Refuse a password submitted through the profile or user edit forms.
 *
 * Works on the user object that edit_user() saves next, so the password is
 * dropped from the data that would be written.
 *
 * @param WP_Error $errors Errors that stop the profile save.
 * @param bool     $update Whether an existing user is being updated.
 * @param stdClass $user   User data that edit_user() will save.
 * @return void
 */
function bc_custom_block_profile_password_update( $errors, $update, $user ) {
	if ( current_user_can( 'setup_network' ) || ! isset( $user->user_pass ) ) {
		return;
	}

	unset( $user->user_pass );
	$errors->add(
		'pass',
		__( '<strong>Error:</strong> Your password can not be changed within WordPress.' ),
		array( 'form-field' => 'pass1' )
	);
}

/**
 * Refuse REST user requests that carry a password.
 *
 * Runs before the users controller reads the request, so no part of the
 * create or update happens.
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send instead of calling the handler.
 * @param array                                            $handler  Route handler used for the request.
 * @param WP_REST_Request                                  $request  Request used to generate the response.
 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
 */
function bc_custom_block_rest_password_update( $response, $handler, $request ) {
	if ( is_wp_error( $response ) || current_user_can( 'setup_network' ) ) {
		return $response;
	}

	$callback = isset( $handler['callback'] ) ? $handler['callback'] : null;
	$is_users_controller = is_array( $callback ) && $callback[0] instanceof WP_REST_Users_Controller;
	if ( ! $is_users_controller || ! isset( $request['password'] ) ) {
		return $response;
	}

	return new WP_Error(
		'rest_cannot_edit_password',
		__( 'Sorry, you are not allowed to change passwords.' ),
		array( 'status' => rest_authorization_required_code() )
	);
}

// Enqueue script to disable profile fields
add_action( 'admin_enqueue_scripts', 'bc_custom_disable_profile_fields_js' );

function bc_custom_disable_profile_fields_js( $hook ) {
	if ( 'profile.php' == $hook && ! current_user_can( 'setup_network' ) ) {
		wp_enqueue_script( 'disable_profile_fields', plugin_dir_url( dirname( __FILE__ ) ) . 'js/disable-profile-fields.js', array(), '1.0' );
	}
}