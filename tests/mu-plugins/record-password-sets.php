<?php
/**
 * Plugin Name: Record Password Sets
 * Description: Test observer. Records the user id when core starts saving a password. The plaintext is discarded.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_set_password', 'bc_branding_tests_record_password_set', 0, 2 );

/**
 * Append the user id that reached the password-set action.
 *
 * The plaintext argument is discarded so the log never contains a password.
 *
 * @param string $plaintext_password Password core is about to store. Not written.
 * @param int    $user_id            User the password belongs to.
 */
function bc_branding_tests_record_password_set( $plaintext_password, $user_id ) {
	unset( $plaintext_password );

	$log_path = WP_CONTENT_DIR . '/password-set-events.log';
	$line     = 'user_id=' . (int) $user_id . "\n";
	file_put_contents( $log_path, $line, FILE_APPEND );
}
