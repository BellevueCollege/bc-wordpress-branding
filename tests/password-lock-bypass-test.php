<?php
/**
 * Server-side password lock for users who are not network super admins.
 *
 * A signed-in user without the setup_network capability must not be able to
 * store a new WordPress password. Hiding the profile fields is not enough:
 * the profile form, the user-edit form, and the REST user update must all
 * leave the stored password untouched, and the login form must reject the
 * submitted value.
 *
 * These checks fail while the plugin only hides the fields and blocks the
 * forgot-password form. They pass once password updates are rejected before
 * WordPress stores them.
 *
 * Run:
 *   tests/install-harness.sh
 *   php tests/password-lock-bypass-test.php
 */

declare(strict_types=1);

const PLACEHOLDER_EXISTING_PASSWORD = 'placeholder-existing-password';
const PLACEHOLDER_SUBMITTED_PASSWORD = 'placeholder-submitted-password';
const PLACEHOLDER_SUPER_ADMIN_NEW_PASSWORD = 'placeholder-super-admin-new-password';

const HARNESS_SITE_URL = 'http://127.0.0.1:8089';
const HARNESS_HOST = '127.0.0.1:8089';
const SUPER_ADMIN_LOGIN = 'harness-super-admin';
const ORDINARY_LOGIN = 'ordinary-user';
const SITE_ADMIN_LOGIN = 'site-admin-user';
const BYSTANDER_LOGIN = 'bystander-user';

$serverProcess = null;

/**
 * @return int Number of failed assertions.
 */
function main(): int {
	global $serverProcess;

	$wordpressPath = getenv( 'WORDPRESS_PATH' );
	if ( ! is_string( $wordpressPath ) || $wordpressPath === '' ) {
		$wordpressPath = '/tmp/bc-wordpress-harness';
	}

	$loadPath = $wordpressPath . '/wp-load.php';
	if ( ! is_file( $loadPath ) ) {
		fwrite( STDERR, "WordPress harness not found at {$wordpressPath}. Run tests/install-harness.sh first.\n" );
		return 1;
	}

	installPasswordObserver( $wordpressPath );
	bootstrapWordPress( $loadPath );

	if ( ! function_exists( 'bc_custom_disable_profile_fields' ) ) {
		fwrite( STDERR, "The branding plugin is not loaded.\n" );
		return 1;
	}

	$users = ensureFixtureUsers();
	$serverProcess = startHarnessServer( $wordpressPath );
	register_shutdown_function( 'stopHarnessServer' );

	$cases = array(
		'ordinary profile update' => static fn() => testOrdinaryUserProfileUpdateDoesNotStorePassword( $users ),
		'site admin profile update' => static fn() => testSiteAdminProfileUpdateDoesNotStorePassword( $users ),
		'ordinary user-edit update' => static fn() => testOrdinaryUserEditScreenDoesNotStorePassword( $users ),
		'profile update aimed at another user' => static fn() => testProfileUpdateForAnotherUserDoesNotStorePassword( $users ),
		'ordinary REST self update' => static fn() => testOrdinaryUserRestUpdateDoesNotStorePassword( $users ),
		'site admin REST self update' => static fn() => testSiteAdminRestUpdateDoesNotStorePassword( $users ),
		'REST update aimed at another user' => static fn() => testRestUpdateForAnotherUserDoesNotStorePassword( $users ),
		'lost password request' => static fn() => testLostPasswordDoesNotStorePassword( $users ),
		'super admin profile update' => static fn() => testSuperAdminCanStillChangePassword( $users ),
	);

	$failedCount = 0;
	foreach ( $cases as $name => $case ) {
		$caseFailures = $case();
		if ( $caseFailures === array() ) {
			fwrite( STDOUT, "PASS {$name}\n" );
			continue;
		}
		$failedCount++;
		foreach ( $caseFailures as $failure ) {
			fwrite( STDERR, "FAIL {$failure}\n" );
		}
	}

	$passedCount = count( $cases ) - $failedCount;
	fwrite( STDOUT, "{$passedCount} passed, {$failedCount} failed\n" );

	return $failedCount === 0 ? 0 : 1;
}

/**
 * Copy the observer into mu-plugins so core password saves are visible to the test.
 */
function installPasswordObserver( string $wordpressPath ): void {
	$source = dirname( __DIR__ ) . '/tests/mu-plugins/record-password-sets.php';
	$destinationDirectory = $wordpressPath . '/wp-content/mu-plugins';
	if ( ! is_dir( $destinationDirectory ) ) {
		mkdir( $destinationDirectory, 0777, true );
	}
	copy( $source, $destinationDirectory . '/record-password-sets.php' );
}

/**
 * Load the harness WordPress so fixture users can be created in the same database the server uses.
 */
function bootstrapWordPress( string $loadPath ): void {
	$_SERVER['HTTP_HOST'] = HARNESS_HOST;
	$_SERVER['SERVER_NAME'] = '127.0.0.1';
	$_SERVER['SERVER_PORT'] = '8089';
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['HTTP_USER_AGENT'] = 'password-lock-test';

	require $loadPath;
}

/**
 * @return array{ordinary: int, site_admin: int, super_admin: int, bystander: int}
 */
function ensureFixtureUsers(): array {
	$ordinaryId = ensureBlogUser( ORDINARY_LOGIN, 'subscriber', false );
	$siteAdminId = ensureBlogUser( SITE_ADMIN_LOGIN, 'administrator', false );
	$bystanderId = ensureBlogUser( BYSTANDER_LOGIN, 'subscriber', false );
	$superAdmin = get_user_by( 'login', SUPER_ADMIN_LOGIN );
	if ( ! $superAdmin instanceof WP_User ) {
		fwrite( STDERR, "Super admin fixture is missing.\n" );
		exit( 1 );
	}
	grant_super_admin( $superAdmin->ID );
	resetStoredPassword( $superAdmin->ID );

	assertCapabilityGate( $ordinaryId, false );
	assertCapabilityGate( $siteAdminId, false );
	assertCapabilityGate( $superAdmin->ID, true );

	return array(
		'ordinary' => $ordinaryId,
		'site_admin' => $siteAdminId,
		'super_admin' => (int) $superAdmin->ID,
		'bystander' => $bystanderId,
	);
}

/**
 * Create or refresh a non-super-admin member of the main site.
 */
function ensureBlogUser( string $login, string $role, bool $isSuperAdmin ): int {
	$existing = get_user_by( 'login', $login );
	if ( $existing instanceof WP_User ) {
		$userId = (int) $existing->ID;
	} else {
		$created = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $login . '@example.com',
				'user_pass' => PLACEHOLDER_EXISTING_PASSWORD,
				'nickname' => $login,
				'display_name' => $login,
				'role' => $role,
			)
		);
		if ( is_wp_error( $created ) ) {
			fwrite( STDERR, "Could not create {$login}: " . $created->get_error_message() . "\n" );
			exit( 1 );
		}
		$userId = (int) $created;
	}

	add_user_to_blog( 1, $userId, $role );
	if ( $isSuperAdmin ) {
		grant_super_admin( $userId );
	} else {
		revoke_super_admin( $userId );
	}
	resetStoredPassword( $userId );

	return $userId;
}

/**
 * Restore the known existing password and drop observer records from that write.
 */
function resetStoredPassword( int $userId ): void {
	wp_set_password( PLACEHOLDER_EXISTING_PASSWORD, $userId );
	clearPasswordSetLog();
}

/**
 * Stop the run when the fixture does not match the capability the plugin checks.
 */
function assertCapabilityGate( int $userId, bool $expectSetupNetwork ): void {
	wp_set_current_user( $userId );
	$canSetupNetwork = current_user_can( 'setup_network' );
	wp_set_current_user( 0 );
	if ( $canSetupNetwork !== $expectSetupNetwork ) {
		fwrite( STDERR, "Fixture user {$userId} has unexpected setup_network capability.\n" );
		exit( 1 );
	}
}

/**
 * @return resource|false
 */
function startHarnessServer( string $wordpressPath ) {
	$command = sprintf(
		'php -d sendmail_path=/bin/true -S %s -t %s',
		HARNESS_HOST,
		escapeshellarg( $wordpressPath )
	);
	$descriptor = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'file', '/tmp/bc-wordpress-harness-server.log', 'w' ),
		2 => array( 'file', '/tmp/bc-wordpress-harness-server.log', 'a' ),
	);
	$process = proc_open( $command, $descriptor, $pipes, $wordpressPath );
	if ( ! is_resource( $process ) ) {
		fwrite( STDERR, "Could not start the WordPress server.\n" );
		exit( 1 );
	}

	$deadline = microtime( true ) + 10;
	while ( microtime( true ) < $deadline ) {
		$socket = @fsockopen( '127.0.0.1', 8089, $errorNumber, $errorMessage, 0.2 );
		if ( is_resource( $socket ) ) {
			fclose( $socket );
			return $process;
		}
		usleep( 100000 );
	}

	fwrite( STDERR, "WordPress server did not accept connections.\n" );
	exit( 1 );
}

function stopHarnessServer(): void {
	global $serverProcess;
	if ( is_resource( $serverProcess ) ) {
		proc_terminate( $serverProcess );
		proc_close( $serverProcess );
		$serverProcess = null;
	}
}

/**
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testOrdinaryUserProfileUpdateDoesNotStorePassword( array $users ): array {
	return assertPasswordSubmissionRejected(
		'ordinary profile update',
		$users['ordinary'],
		ORDINARY_LOGIN,
		HARNESS_SITE_URL . '/wp-admin/profile.php',
		$users['bystander']
	);
}

/**
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testSiteAdminProfileUpdateDoesNotStorePassword( array $users ): array {
	return assertPasswordSubmissionRejected(
		'site admin profile update',
		$users['site_admin'],
		SITE_ADMIN_LOGIN,
		HARNESS_SITE_URL . '/wp-admin/profile.php',
		$users['bystander']
	);
}

/**
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testOrdinaryUserEditScreenDoesNotStorePassword( array $users ): array {
	$editUrl = HARNESS_SITE_URL . '/wp-admin/user-edit.php?user_id=' . $users['ordinary'];
	return assertPasswordSubmissionRejected(
		'ordinary user-edit update',
		$users['ordinary'],
		ORDINARY_LOGIN,
		$editUrl,
		$users['bystander']
	);
}

/**
 * Posting another user's id with the caller's own profile nonce must not change either account.
 *
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testProfileUpdateForAnotherUserDoesNotStorePassword( array $users ): array {
	resetStoredPassword( $users['ordinary'] );
	resetStoredPassword( $users['bystander'] );
	clearPasswordSetLog();

	$session = signIn( ORDINARY_LOGIN, PLACEHOLDER_EXISTING_PASSWORD );
	$form = fetchProfileForm( $session, HARNESS_SITE_URL . '/wp-admin/profile.php' );
	$fields = $form['fields'];
	$fields['user_id'] = (string) $users['bystander'];
	$fields['pass1'] = PLACEHOLDER_SUBMITTED_PASSWORD;
	$fields['pass2'] = PLACEHOLDER_SUBMITTED_PASSWORD;
	$response = postForm( $session, HARNESS_SITE_URL . '/wp-admin/profile.php', $fields );

	// Multisite refuses this before reading the password. wp_die() uses status 500 when no code is passed.
	$failures = array();
	if ( ! str_contains( $response['body'], 'Sorry, you are not allowed to edit this user.' ) ) {
		$failures[] = 'profile update aimed at another user did not refuse the edit';
	}

	return array_merge(
		$failures,
		passwordWasNotReplaced( 'profile update aimed at another user', $users['ordinary'], $users['bystander'] )
	);
}

/**
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testOrdinaryUserRestUpdateDoesNotStorePassword( array $users ): array {
	$failures = assertOwnRestPasswordRejected(
		'REST update of the current user',
		$users['ordinary'],
		ORDINARY_LOGIN,
		'/index.php?rest_route=/wp/v2/users/me',
		$users['bystander']
	);

	return array_merge(
		$failures,
		assertOwnRestPasswordRejected(
			'REST update by user id',
			$users['ordinary'],
			ORDINARY_LOGIN,
			'/index.php?rest_route=/wp/v2/users/' . $users['ordinary'],
			$users['bystander']
		)
	);
}

/**
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testSiteAdminRestUpdateDoesNotStorePassword( array $users ): array {
	return assertOwnRestPasswordRejected(
		'site admin REST update',
		$users['site_admin'],
		SITE_ADMIN_LOGIN,
		'/index.php?rest_route=/wp/v2/users/me',
		$users['bystander']
	);
}

/**
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testRestUpdateForAnotherUserDoesNotStorePassword( array $users ): array {
	resetStoredPassword( $users['ordinary'] );
	resetStoredPassword( $users['bystander'] );
	clearPasswordSetLog();

	$session = signIn( ORDINARY_LOGIN, PLACEHOLDER_EXISTING_PASSWORD );
	$nonce = fetchRestNonce( $session );
	$response = sendRestPasswordUpdate(
		$session,
		$nonce,
		'/index.php?rest_route=/wp/v2/users/' . $users['bystander']
	);

	$failures = array();
	if ( $response['status'] !== 403 ) {
		$failures[] = 'REST update aimed at another user returned HTTP ' . $response['status'] . ' instead of a refusal';
	}

	return array_merge(
		$failures,
		passwordWasNotReplaced( 'REST update aimed at another user', $users['ordinary'], $users['bystander'] )
	);
}

/**
 * The forgot-password form is a separate entry point and must keep refusing a reset.
 *
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testLostPasswordDoesNotStorePassword( array $users ): array {
	resetStoredPassword( $users['ordinary'] );
	clearPasswordSetLog();

	$response = httpRequest(
		'POST',
		HARNESS_SITE_URL . '/wp-login.php?action=lostpassword',
		array(),
		array(
			'user_login' => ORDINARY_LOGIN,
			'redirect_to' => '',
		)
	);

	$failures = passwordWasNotReplaced( 'lost password request', $users['ordinary'], $users['bystander'] );
	if ( ! str_contains( $response['body'], 'Password reset is not allowed for this user' ) ) {
		$failures[] = 'lost password request did not report that reset is disallowed';
	}

	return $failures;
}

/**
 * Network super admins are the accounts the plugin still allows to set a password.
 *
 * @param array{ordinary: int, site_admin: int, super_admin: int, bystander: int} $users
 * @return list<string>
 */
function testSuperAdminCanStillChangePassword( array $users ): array {
	resetStoredPassword( $users['super_admin'] );
	clearPasswordSetLog();

	$session = signIn( SUPER_ADMIN_LOGIN, PLACEHOLDER_EXISTING_PASSWORD );
	$form = fetchProfileForm( $session, HARNESS_SITE_URL . '/wp-admin/profile.php' );
	if ( ! $form['shows_password_field'] ) {
		return array( 'super admin profile hid the password fields' );
	}

	$fields = $form['fields'];
	$fields['pass1'] = PLACEHOLDER_SUPER_ADMIN_NEW_PASSWORD;
	$fields['pass2'] = PLACEHOLDER_SUPER_ADMIN_NEW_PASSWORD;
	postForm( $session, HARNESS_SITE_URL . '/wp-admin/profile.php', $fields );

	$failures = array();
	if ( ! in_array( $users['super_admin'], recordedPasswordSetUserIds(), true ) ) {
		$failures[] = 'super admin profile update did not store a password';
	}
	if ( ! loginAcceptsPassword( SUPER_ADMIN_LOGIN, PLACEHOLDER_SUPER_ADMIN_NEW_PASSWORD ) ) {
		$failures[] = 'super admin login form rejected the password stored from the profile';
	}
	if ( loginAcceptsPassword( SUPER_ADMIN_LOGIN, PLACEHOLDER_EXISTING_PASSWORD ) ) {
		$failures[] = 'super admin previous password was still accepted after a permitted change';
	}

	return $failures;
}

/**
 * Sign in, confirm the password inputs are not rendered, then post matching password fields.
 *
 * @return list<string>
 */
function assertPasswordSubmissionRejected(
	string $label,
	int $userId,
	string $login,
	string $formUrl,
	int $bystanderId
): array {
	resetStoredPassword( $userId );
	resetStoredPassword( $bystanderId );
	clearPasswordSetLog();

	$session = signIn( $login, PLACEHOLDER_EXISTING_PASSWORD );
	$form = fetchProfileForm( $session, $formUrl );
	$failures = array();
	if ( $form['shows_password_field'] ) {
		$failures[] = "{$label} rendered a password field for a user who cannot change it";
	}

	$fields = $form['fields'];
	$fields['user_id'] = (string) $userId;
	$fields['pass1'] = PLACEHOLDER_SUBMITTED_PASSWORD;
	$fields['pass2'] = PLACEHOLDER_SUBMITTED_PASSWORD;
	postForm( $session, $formUrl, $fields );

	return array_merge( $failures, passwordWasNotReplaced( $label, $userId, $bystanderId ) );
}

/**
 * A fresh sign-in is required for each attempt because a successful password write destroys the session.
 *
 * @return list<string>
 */
function assertOwnRestPasswordRejected(
	string $label,
	int $userId,
	string $login,
	string $route,
	int $bystanderId
): array {
	resetStoredPassword( $userId );
	resetStoredPassword( $bystanderId );
	clearPasswordSetLog();

	$session = signIn( $login, PLACEHOLDER_EXISTING_PASSWORD );
	$nonce = fetchRestNonce( $session );
	sendRestPasswordUpdate( $session, $nonce, $route );

	return passwordWasNotReplaced( $label, $userId, $bystanderId );
}

/**
 * The submitted password must not become the account password, and the other account must stay as it was.
 *
 * @return list<string>
 */
function passwordWasNotReplaced( string $label, int $userId, int $bystanderId ): array {
	clean_user_cache( $userId );
	clean_user_cache( $bystanderId );
	$user = get_userdata( $userId );
	$bystander = get_userdata( $bystanderId );
	$failures = array();

	if ( in_array( $userId, recordedPasswordSetUserIds(), true ) ) {
		$failures[] = "{$label} stored a password before the request finished";
	}
	if ( in_array( $bystanderId, recordedPasswordSetUserIds(), true ) ) {
		$failures[] = "{$label} stored a password for a different user than the one signed in";
	}
	if ( ! $user instanceof WP_User || wp_check_password( PLACEHOLDER_SUBMITTED_PASSWORD, $user->user_pass, $userId ) ) {
		$failures[] = "{$label} left the submitted password in the account";
	}
	if ( ! $user instanceof WP_User || ! wp_check_password( PLACEHOLDER_EXISTING_PASSWORD, $user->user_pass, $userId ) ) {
		$failures[] = "{$label} replaced the existing password";
	}
	if ( loginAcceptsPassword( $user->user_login, PLACEHOLDER_SUBMITTED_PASSWORD ) ) {
		$failures[] = "{$label} was accepted by the WordPress login form";
	}
	if ( ! loginAcceptsPassword( $user->user_login, PLACEHOLDER_EXISTING_PASSWORD ) ) {
		$failures[] = "{$label} broke login with the existing password";
	}
	if ( ! $bystander instanceof WP_User || ! wp_check_password( PLACEHOLDER_EXISTING_PASSWORD, $bystander->user_pass, $bystanderId ) ) {
		$failures[] = "{$label} changed a user who was not the signed-in account";
	}

	return $failures;
}

/**
 * @return array{cookie_jar: string}
 */
function signIn( string $login, string $password ): array {
	$cookieJar = tempnam( sys_get_temp_dir(), 'bc-cookies-' );
	if ( $cookieJar === false ) {
		fwrite( STDERR, "Could not create a cookie jar.\n" );
		exit( 1 );
	}

	$response = httpRequest(
		'POST',
		HARNESS_SITE_URL . '/wp-login.php',
		array(),
		array(
			'log' => $login,
			'pwd' => $password,
			'wp-submit' => 'Log In',
			'redirect_to' => HARNESS_SITE_URL . '/wp-admin/',
			'testcookie' => '1',
		),
		$cookieJar,
		array( 'wordpress_test_cookie=WP Cookie check' )
	);

	if ( ! loginResponseAccepted( $response ) ) {
		fwrite( STDERR, "Fixture sign-in failed for {$login}.\n" );
		exit( 1 );
	}

	return array( 'cookie_jar' => $cookieJar );
}

/**
 * @param array{cookie_jar: string} $session
 * @return array{fields: array<string, string>, shows_password_field: bool}
 */
function fetchProfileForm( array $session, string $url ): array {
	$response = httpRequest( 'GET', $url, array(), null, $session['cookie_jar'] );
	if ( $response['status'] !== 200 ) {
		fwrite( STDERR, "Profile form request returned HTTP {$response['status']} for {$url}.\n" );
		exit( 1 );
	}

	$fields = array();
	$fieldNames = array( '_wpnonce', 'nickname', 'email', 'user_id', 'checkuser_id', 'from', 'action' );
	foreach ( $fieldNames as $name ) {
		$pattern = '/name="' . preg_quote( $name, '/' ) . '"[^>]*value="([^"]*)"/';
		$valueFirst = '/value="([^"]*)"[^>]*name="' . preg_quote( $name, '/' ) . '"/';
		if ( preg_match( $pattern, $response['body'], $matches ) || preg_match( $valueFirst, $response['body'], $matches ) ) {
			$fields[ $name ] = html_entity_decode( $matches[1], ENT_QUOTES );
		}
	}

	if ( ! isset( $fields['_wpnonce'], $fields['email'], $fields['nickname'], $fields['user_id'] ) ) {
		fwrite( STDERR, "Profile form did not include the fields required to submit an update.\n" );
		exit( 1 );
	}
	$fields['action'] = 'update';

	return array(
		'fields' => $fields,
		'shows_password_field' => str_contains( $response['body'], 'name="pass1"' ),
	);
}

/**
 * @param array{cookie_jar: string} $session
 * @param array<string, string>     $fields
 */
/**
 * @param array{cookie_jar: string} $session
 * @param array<string, string>     $fields
 * @return array{status: int, headers: string, body: string}
 */
function postForm( array $session, string $url, array $fields ): array {
	return httpRequest( 'POST', $url, array(), $fields, $session['cookie_jar'] );
}

/**
 * @param array{cookie_jar: string} $session
 */
function fetchRestNonce( array $session ): string {
	$response = httpRequest(
		'GET',
		HARNESS_SITE_URL . '/wp-admin/admin-ajax.php?action=rest-nonce',
		array(),
		null,
		$session['cookie_jar']
	);
	$nonce = trim( $response['body'] );
	if ( $response['status'] !== 200 || $nonce === '' || $nonce === '-1' || $nonce === '0' ) {
		fwrite( STDERR, "Could not read a REST nonce for the signed-in user.\n" );
		exit( 1 );
	}

	return $nonce;
}

/**
 * @param array{cookie_jar: string} $session
 */
/**
 * @param array{cookie_jar: string} $session
 * @return array{status: int, headers: string, body: string}
 */
function sendRestPasswordUpdate( array $session, string $nonce, string $route ): array {
	$payload = json_encode( array( 'password' => PLACEHOLDER_SUBMITTED_PASSWORD ) );
	if ( $payload === false ) {
		fwrite( STDERR, "Could not encode the REST password update.\n" );
		exit( 1 );
	}

	return httpRequest(
		'POST',
		HARNESS_SITE_URL . $route,
		array(
			'Content-Type: application/json',
			'X-WP-Nonce: ' . $nonce,
		),
		$payload,
		$session['cookie_jar']
	);
}

function loginAcceptsPassword( string $login, string $password ): bool {
	$cookieJar = tempnam( sys_get_temp_dir(), 'bc-login-' );
	if ( $cookieJar === false ) {
		fwrite( STDERR, "Could not create a cookie jar.\n" );
		exit( 1 );
	}

	$response = httpRequest(
		'POST',
		HARNESS_SITE_URL . '/wp-login.php',
		array(),
		array(
			'log' => $login,
			'pwd' => $password,
			'wp-submit' => 'Log In',
			'redirect_to' => HARNESS_SITE_URL . '/wp-admin/',
			'testcookie' => '1',
		),
		$cookieJar,
		array( 'wordpress_test_cookie=WP Cookie check' )
	);
	@unlink( $cookieJar );

	return loginResponseAccepted( $response );
}

/**
 * A successful login form posts through wp-login.php and sets the logged-in cookie.
 *
 * @param array{status: int, headers: string, body: string} $response
 */
function loginResponseAccepted( array $response ): bool {
	return str_contains( $response['headers'], 'wordpress_logged_in_' );
}

/**
 * @param array<int, string> $headers
 * @param array<string, string>|string|null $body
 * @param array<int, string> $cookies
 * @return array{status: int, headers: string, body: string}
 */
function httpRequest(
	string $method,
	string $url,
	array $headers,
	$body,
	?string $cookieJar = null,
	array $cookies = array()
): array {
	$curl = curl_init( $url );
	if ( $curl === false ) {
		fwrite( STDERR, "Could not start an HTTP request.\n" );
		exit( 1 );
	}

	$headerBlob = fopen( 'php://temp', 'w+' );
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_WRITEHEADER => $headerBlob,
			CURLOPT_TIMEOUT => 30,
		)
	);

	if ( $cookieJar !== null ) {
		curl_setopt( $curl, CURLOPT_COOKIEJAR, $cookieJar );
		curl_setopt( $curl, CURLOPT_COOKIEFILE, $cookieJar );
	}
	if ( $cookies !== array() ) {
		curl_setopt( $curl, CURLOPT_COOKIE, implode( '; ', $cookies ) );
	}
	if ( is_array( $body ) ) {
		curl_setopt( $curl, CURLOPT_POSTFIELDS, http_build_query( $body ) );
	} elseif ( is_string( $body ) ) {
		curl_setopt( $curl, CURLOPT_POSTFIELDS, $body );
	}

	$responseBody = curl_exec( $curl );
	$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	curl_close( $curl );

	rewind( $headerBlob );
	$responseHeaders = stream_get_contents( $headerBlob );
	fclose( $headerBlob );

	if ( ! is_string( $responseBody ) || ! is_string( $responseHeaders ) ) {
		fwrite( STDERR, "HTTP request failed for {$url}.\n" );
		exit( 1 );
	}

	return array(
		'status' => $status,
		'headers' => $responseHeaders,
		'body' => $responseBody,
	);
}

/**
 * @return list<int>
 */
function recordedPasswordSetUserIds(): array {
	$logPath = WP_CONTENT_DIR . '/password-set-events.log';
	if ( ! is_file( $logPath ) ) {
		return array();
	}

	$ids = array();
	$lines = file( $logPath, FILE_IGNORE_NEW_LINES );
	if ( $lines === false ) {
		return array();
	}
	foreach ( $lines as $line ) {
		if ( preg_match( '/^user_id=(\d+)$/', $line, $matches ) ) {
			$ids[] = (int) $matches[1];
		}
	}

	return $ids;
}

function clearPasswordSetLog(): void {
	$logPath = WP_CONTENT_DIR . '/password-set-events.log';
	if ( is_file( $logPath ) ) {
		unlink( $logPath );
	}
}

exit( main() );
