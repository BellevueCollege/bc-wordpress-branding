<?php
/**
 * Boots WordPress 7.1.5 and this plugin for the directory-field tests.
 *
 * The plugin does not pin a WordPress release. These tests run the profile,
 * REST, and XML-RPC save paths in WordPress 7.1.5, the release whose
 * user-edit and wp_update_user code was read while the tests were written.
 */

declare(strict_types=1);

const BC_TEST_WP_VERSION = '7.1.5';
const BC_TEST_DB_NAME = 'bc_branding_test';
const BC_TEST_DB_USER = 'bc_branding_test';
const BC_TEST_DB_HOST = '127.0.0.1';

/**
 * Placeholder password for the throwaway test database and test accounts.
 * This is not a credential from the product.
 */
const BC_TEST_PLACEHOLDER_SECRET = 'placeholder';

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SERVER['SERVER_PORT'] = $_SERVER['SERVER_PORT'] ?? '80';

$wordpressRoot = getenv('WORDPRESS_ROOT') ?: sys_get_temp_dir() . '/wordpress';
$pluginRoot = dirname(__DIR__);

bc_test_ensure_wordpress($wordpressRoot);
bc_test_ensure_database();
bc_test_write_config($wordpressRoot);

if (!bc_test_tables_exist() && getenv('BC_TEST_INSTALLING') !== '1') {
    $installCommand = 'BC_TEST_INSTALLING=1 php ' . escapeshellarg(__FILE__);
    passthru($installCommand, $installExitCode);
    if ($installExitCode !== 0 || !bc_test_tables_exist()) {
        throw new RuntimeException('WordPress test site installation failed.');
    }
}

if (getenv('BC_TEST_INSTALLING') === '1') {
    define('WP_INSTALLING', true);
}

require_once $wordpressRoot . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if (getenv('BC_TEST_INSTALLING') === '1') {
    wp_install(
        'BC Branding Test',
        'bc_test_admin',
        'bc-test-admin@example.com',
        true,
        '',
        BC_TEST_PLACEHOLDER_SECRET
    );
    exit(0);
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

bc_test_activate_plugin($pluginRoot);

require ABSPATH . 'wp-admin/includes/admin.php';

add_filter('pre_wp_mail', 'bc_test_capture_mail', 10, 2);

/**
 * Records mail WordPress tried to send and skips the real delivery.
 *
 * @param null|bool $shortCircuit Previous short-circuit value.
 * @param array     $message      wp_mail() arguments.
 */
function bc_test_capture_mail($shortCircuit, array $message)
{
    if (!isset($GLOBALS['bc_test_sent_mail']) || !is_array($GLOBALS['bc_test_sent_mail'])) {
        $GLOBALS['bc_test_sent_mail'] = array();
    }

    $GLOBALS['bc_test_sent_mail'][] = $message;

    return true;
}

/**
 * Downloads the pinned WordPress release when it is not already on disk.
 */
function bc_test_ensure_wordpress(string $wordpressRoot): void
{
    if (is_file($wordpressRoot . '/wp-load.php')) {
        return;
    }

    $archive = sys_get_temp_dir() . '/wordpress-' . BC_TEST_WP_VERSION . '.zip';
    $url = 'https://downloads.wordpress.org/release/wordpress-' . BC_TEST_WP_VERSION . '.zip';
    $downloaded = file_put_contents($archive, fopen($url, 'r'));
    if ($downloaded === false) {
        throw new RuntimeException('Could not download WordPress ' . BC_TEST_WP_VERSION);
    }

    $zip = new ZipArchive();
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('Could not open the WordPress archive.');
    }
    $zip->extractTo(dirname($wordpressRoot));
    $zip->close();

    if (!is_file($wordpressRoot . '/wp-load.php')) {
        throw new RuntimeException('WordPress did not extract to ' . $wordpressRoot);
    }
}

/**
 * Reports whether the WordPress options table is already present.
 */
function bc_test_tables_exist(): bool
{
    $connection = new mysqli(BC_TEST_DB_HOST, BC_TEST_DB_USER, BC_TEST_PLACEHOLDER_SECRET, BC_TEST_DB_NAME);
    if ($connection->connect_error) {
        return false;
    }

    $tables = $connection->query("SHOW TABLES LIKE 'wp_options'");
    $exists = $tables instanceof mysqli_result && $tables->num_rows > 0;
    $connection->close();

    return $exists;
}

/**
 * Creates the throwaway database the test site writes to.
 */
function bc_test_ensure_database(): void
{
    $sql = sprintf(
        "CREATE DATABASE IF NOT EXISTS %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
        . "CREATE USER IF NOT EXISTS '%s'@'127.0.0.1' IDENTIFIED BY '%s'; "
        . "GRANT ALL PRIVILEGES ON %s.* TO '%s'@'127.0.0.1'; FLUSH PRIVILEGES;",
        BC_TEST_DB_NAME,
        BC_TEST_DB_USER,
        BC_TEST_PLACEHOLDER_SECRET,
        BC_TEST_DB_NAME,
        BC_TEST_DB_USER
    );

    $command = 'sudo mysql -e ' . escapeshellarg($sql);
    exec($command, $output, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException('Could not create the test database.');
    }
}

/**
 * Writes a wp-config.php for the local test site.
 */
function bc_test_write_config(string $wordpressRoot): void
{
    $configPath = $wordpressRoot . '/wp-config.php';
    if (is_file($configPath)) {
        return;
    }

    $contents = <<<'PHP'
<?php
define( 'DB_NAME', 'bc_branding_test' );
define( 'DB_USER', 'bc_branding_test' );
define( 'DB_PASSWORD', 'placeholder' );
define( 'DB_HOST', '127.0.0.1' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_HOME', 'http://localhost' );
define( 'WP_SITEURL', 'http://localhost' );

define( 'AUTH_KEY', 'placeholder' );
define( 'SECURE_AUTH_KEY', 'placeholder' );
define( 'LOGGED_IN_KEY', 'placeholder' );
define( 'NONCE_KEY', 'placeholder' );
define( 'AUTH_SALT', 'placeholder' );
define( 'SECURE_AUTH_SALT', 'placeholder' );
define( 'LOGGED_IN_SALT', 'placeholder' );
define( 'NONCE_SALT', 'placeholder' );

$table_prefix = 'wp_';

define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', false );

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

require_once ABSPATH . 'wp-settings.php';
PHP;

    if (file_put_contents($configPath, $contents) === false) {
        throw new RuntimeException('Could not write wp-config.php');
    }
}

/**
 * Symlinks this repository into the test site and activates the plugin.
 */
function bc_test_activate_plugin(string $pluginRoot): void
{
    $pluginDirectory = WP_PLUGIN_DIR . '/bc-wordpress-branding';
    if (!file_exists($pluginDirectory)) {
        symlink($pluginRoot, $pluginDirectory);
    }

    $pluginFile = 'bc-wordpress-branding/bc-wordpress-branding.php';
    if (!is_plugin_active($pluginFile)) {
        $activated = activate_plugin($pluginFile);
        if (is_wp_error($activated)) {
            throw new RuntimeException($activated->get_error_message());
        }
    }
}
