<?php
/**
 * Directory identity fields must survive a direct profile save.
 *
 * The profile screen disables first name, last name, and email in the browser
 * only. These tests drive the same server functions the profile screen, the
 * users REST route, and XML-RPC call, and require the stored directory values
 * to stay in place for anyone who lacks setup_network.
 *
 * Not covered: the multisite wp_signups email overwrite in user-edit.php.
 * That statement runs only when a signup row already exists. Editing a
 * different user is also untested; on a normal site that capability belongs
 * to accounts that already pass setup_network, which this plugin exempts.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DirectoryFieldLockTest extends TestCase
{
    private const POSTED_FIRST_NAME = 'Changed';

    private const POSTED_LAST_NAME = 'Identity';

    private int $directoryUserId;

    private string $postedEmail = '';

    private string $directoryLogin = '';

    private string $directoryEmail = '';

    private string $directoryFirstName = '';

    private string $directoryLastName = '';

    /**
     * Starts each case from a contributor whose directory fields are known.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['bc_test_sent_mail'] = array();
        $_POST = array();
        $_GET = array();
        $_REQUEST = array();

        $suffix = strtolower(wp_generate_password(8, false, false));
        // A new address each case. An address already stored by an earlier run
        // makes WordPress skip the confirmation mail and pending-email row.
        $this->directoryEmail = 'directory.person.' . $suffix . '@example.edu';
        $this->postedEmail = 'controlled-inbox.' . $suffix . '@example.com';
        $this->directoryFirstName = 'Directory';
        $this->directoryLastName = 'Person';
        $this->directoryLogin = 'directory_' . $suffix;
        $this->directoryUserId = $this->insertUser(
            $this->directoryLogin,
            $this->directoryEmail,
            $this->directoryFirstName,
            $this->directoryLastName,
            'contributor'
        );
    }

    /**
     * A contributor posting a profile form cannot replace the directory name.
     */
    public function test_profile_post_keeps_directory_name_and_reports_an_error(): void
    {
        $this->signIn($this->directoryUserId);
        $this->assertFalse(current_user_can('setup_network'));

        $result = $this->submitOwnProfile(array(
            'first_name' => self::POSTED_FIRST_NAME,
            'last_name' => self::POSTED_LAST_NAME,
            'email' => $this->directoryEmail,
        ));

        $stored = $this->reloadUser($this->directoryUserId);
        $this->assertSame($this->directoryFirstName, $stored->first_name);
        $this->assertSame($this->directoryLastName, $stored->last_name);
        $this->assertInstanceOf(WP_Error::class, $result);
    }

    /**
     * Confirming a posted email must not change the address other people see.
     */
    public function test_profile_email_change_never_reaches_the_contact_list(): void
    {
        $viewerId = $this->insertUser(
            $this->directoryLogin . '_viewer',
            'viewer.' . $this->directoryLogin . '@example.edu',
            'Other',
            'Staff',
            'contributor'
        );

        $this->signIn($this->directoryUserId);
        $this->submitOwnProfile(array(
            'first_name' => self::POSTED_FIRST_NAME,
            'last_name' => self::POSTED_LAST_NAME,
            'email' => $this->postedEmail,
        ));

        $pending = get_user_meta($this->directoryUserId, '_new_email', true);
        $this->assertEmpty($pending);
        $this->assertSame(array(), $this->mailSentTo($this->postedEmail));

        $this->confirmProfileEmail($this->directoryUserId);

        $stored = $this->reloadUser($this->directoryUserId);
        $this->assertSame($this->directoryEmail, $stored->user_email);
        $this->assertSame($this->directoryFirstName, $stored->first_name);
        $this->assertSame($this->directoryLastName, $stored->last_name);

        $this->signIn($viewerId);
        $this->assertTrue(current_user_can('edit_posts'));
        $contactList = $this->renderContactList();
        $this->assertStringContainsString('mailto:' . $this->directoryEmail, $contactList);
        $this->assertStringNotContainsString($this->postedEmail, $contactList);
    }

    /**
     * Saving an unlocked field still works when the directory fields are unchanged.
     */
    public function test_profile_save_still_updates_nickname(): void
    {
        $this->signIn($this->directoryUserId);

        $result = $this->submitOwnProfile(array(
            'first_name' => $this->directoryFirstName,
            'last_name' => $this->directoryLastName,
            'email' => $this->directoryEmail,
            'nickname' => 'Preferred Name',
        ));

        $stored = $this->reloadUser($this->directoryUserId);
        $this->assertSame('Preferred Name', $stored->nickname);
        $this->assertSame($this->directoryEmail, $stored->user_email);
        $this->assertNotInstanceOf(WP_Error::class, $result);
    }

    /**
     * Accounts that pass setup_network are the plugin's intended exception.
     */
    public function test_setup_network_user_can_change_directory_name(): void
    {
        $adminId = $this->insertUser(
            $this->directoryLogin . '_admin',
            'admin.' . $this->directoryLogin . '@example.edu',
            'Network',
            'Admin',
            'administrator'
        );
        $this->signIn($adminId);
        $this->assertTrue(current_user_can('setup_network'));

        $result = $this->submitOwnProfile(array(
            'first_name' => self::POSTED_FIRST_NAME,
            'last_name' => self::POSTED_LAST_NAME,
            'email' => 'admin.' . $this->directoryLogin . '@example.edu',
        ));

        $stored = $this->reloadUser($adminId);
        $this->assertSame(self::POSTED_FIRST_NAME, $stored->first_name);
        $this->assertSame(self::POSTED_LAST_NAME, $stored->last_name);
        $this->assertNotInstanceOf(WP_Error::class, $result);
    }

    /**
     * The users REST route writes the same fields without opening profile.php.
     */
    public function test_rest_update_keeps_directory_fields(): void
    {
        $this->signIn($this->directoryUserId);
        $this->assertFalse(current_user_can('setup_network'));

        $request = new WP_REST_Request('POST', '/wp/v2/users/me');
        $request->set_param('first_name', self::POSTED_FIRST_NAME);
        $request->set_param('last_name', self::POSTED_LAST_NAME);
        $request->set_param('email', $this->postedEmail);

        $response = rest_do_request($request);
        $stored = $this->reloadUser($this->directoryUserId);

        $this->assertSame($this->directoryFirstName, $stored->first_name);
        $this->assertSame($this->directoryLastName, $stored->last_name);
        $this->assertSame($this->directoryEmail, $stored->user_email);
        if (!$response->is_error()) {
            $data = $response->get_data();
            $this->assertSame($this->directoryFirstName, $data['first_name']);
            $this->assertSame($this->directoryEmail, $data['email']);
        }
    }

    /**
     * XML-RPC wp.editProfile writes first and last name through wp_update_user.
     */
    public function test_xmlrpc_edit_profile_keeps_directory_name(): void
    {
        require_once ABSPATH . WPINC . '/class-IXR.php';
        require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';

        wp_set_password(BC_TEST_PLACEHOLDER_SECRET, $this->directoryUserId);
        $server = new wp_xmlrpc_server();
        $authenticated = $server->login($this->directoryLogin, BC_TEST_PLACEHOLDER_SECRET);
        $this->assertInstanceOf(WP_User::class, $authenticated);

        $server->wp_editProfile(array(
            1,
            $this->directoryLogin,
            BC_TEST_PLACEHOLDER_SECRET,
            array(
                'first_name' => self::POSTED_FIRST_NAME,
                'last_name' => self::POSTED_LAST_NAME,
            ),
        ));

        $stored = $this->reloadUser($this->directoryUserId);
        $this->assertSame($this->directoryFirstName, $stored->first_name);
        $this->assertSame($this->directoryLastName, $stored->last_name);
    }

    /**
     * Runs the profile.php update branch: nonce, capability, then the two saves.
     *
     * personal_options_update runs before edit_user. That first action stores a
     * pending email and sends the confirmation, so calling edit_user alone would
     * miss that side effect.
     *
     * @param array<string, string> $overrides Posted directory fields.
     * @return int|WP_Error
     */
    private function submitOwnProfile(array $overrides)
    {
        $user = $this->reloadUser($this->directoryUserId);
        if (get_current_user_id() !== $this->directoryUserId) {
            $user = $this->reloadUser(get_current_user_id());
        }

        $posted = array(
            'action' => 'update',
            'user_id' => (string) $user->ID,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'nickname' => $user->nickname,
            'display_name' => $user->display_name,
            'email' => $user->user_email,
            'url' => $user->user_url,
            'description' => $user->description,
        );
        $_POST = array_merge($posted, $overrides);
        $_POST['_wpnonce'] = wp_create_nonce('update-user_' . $user->ID);
        $_REQUEST = $_POST;
        $_GET = array();

        if (!defined('IS_PROFILE_PAGE')) {
            define('IS_PROFILE_PAGE', true);
        }

        $nonce = check_admin_referer('update-user_' . $user->ID);
        $this->assertNotFalse($nonce);
        $this->assertTrue(current_user_can('edit_user', $user->ID));

        do_action('personal_options_update', $user->ID);

        return edit_user($user->ID);
    }

    /**
     * Opens the confirmation link from user-edit.php when a pending email exists.
     *
     * The hash comparison and wp_update_user call are the profile screen's
     * newuseremail branch. A pending row is the link the new inbox would receive.
     */
    private function confirmProfileEmail(int $userId): void
    {
        $pending = get_user_meta($userId, '_new_email', true);
        if (!is_array($pending) || !isset($pending['hash'], $pending['newemail'])) {
            return;
        }

        $_GET['newuseremail'] = $pending['hash'];
        $storedPending = get_user_meta($userId, '_new_email', true);
        if (!$storedPending || !hash_equals($storedPending['hash'], $_GET['newuseremail'])) {
            return;
        }

        $update = new stdClass();
        $update->ID = $userId;
        $update->user_email = esc_html(trim($storedPending['newemail']));
        wp_update_user($update);
        delete_user_meta($userId, '_new_email');
    }

    /**
     * @return string[]
     */
    private function mailSentTo(string $address): array
    {
        $matches = array();
        foreach ($GLOBALS['bc_test_sent_mail'] as $message) {
            $recipients = $message['to'] ?? '';
            $recipients = is_array($recipients) ? $recipients : array($recipients);
            if (in_array($address, $recipients, true)) {
                $matches[] = (string) ($message['subject'] ?? '');
            }
        }

        return $matches;
    }

    private function renderContactList(): string
    {
        $this->assertTrue(function_exists('bc_user_list_meta_box_function'));

        ob_start();
        bc_user_list_meta_box_function();

        return (string) ob_get_clean();
    }

    private function signIn(int $userId): void
    {
        wp_set_current_user($userId);
    }

    private function insertUser(string $login, string $email, string $firstName, string $lastName, string $role): int
    {
        $userId = wp_insert_user(array(
            'user_login' => $login,
            'user_pass' => BC_TEST_PLACEHOLDER_SECRET,
            'user_email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'display_name' => $firstName . ' ' . $lastName,
            'nickname' => $firstName . ' ' . $lastName,
            'role' => $role,
        ));

        if (is_wp_error($userId)) {
            $this->fail($userId->get_error_message());
        }

        return (int) $userId;
    }

    private function reloadUser(int $userId): WP_User
    {
        clean_user_cache($userId);
        $user = get_userdata($userId);
        $this->assertInstanceOf(WP_User::class, $user);

        return $user;
    }
}
