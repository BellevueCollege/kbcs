<?php
/**
 * Staff field output must not turn contributor-supplied meta into HTML script.
 *
 * Advanced Custom Fields stores Role, Phone, and Email with wp_kses_post_deep()
 * when the current user lacks unfiltered_html. Contributors lack that capability,
 * and draft or pending staff entries skip email format validation. This file
 * renders the three staff surfaces with those stored values.
 *
 * Run from the theme root:
 *   php tests/staff-stored-xss.php
 */

declare(strict_types=1);

const STAFF_POST_ID = 42;
const WORDPRESS_VERSION = '6.7.1';

const CONTRIBUTOR_EMAIL = 'staff@example.test" onfocus="document.documentElement.dataset.xss=1" autofocus="';
const CONTRIBUTOR_ROLE = '<img src=x onerror=alert(1)>';
const CONTRIBUTOR_PHONE = '<img src=x onerror=alert(1)>';

$failures = array();

/**
 * @param string $message Failure detail.
 */
function record_failure(string $message): void
{
    global $failures;
    $failures[] = $message;
    fwrite(STDERR, "FAIL: {$message}\n");
}

/**
 * WordPress map_deep(), used by wp_kses_post_deep() for each saved field.
 *
 * Same walk as wp-includes/formatting.php in WordPress 6.7.1: arrays and
 * objects are walked, and every other value is passed to the callback.
 *
 * @param mixed    $value    Field value from the staff editor.
 * @param callable $callback Sanitizer, wp_kses_post for this path.
 * @return mixed
 */
function map_deep($value, callable $callback)
{
    if (is_array($value)) {
        foreach ($value as $index => $item) {
            $value[$index] = map_deep($item, $callback);
        }
    } elseif (is_object($value)) {
        foreach (get_object_vars($value) as $propertyName => $propertyValue) {
            $value->$propertyName = map_deep($propertyValue, $callback);
        }
    } else {
        $value = call_user_func($callback, $value);
    }

    return $value;
}

/**
 * apply_filters() with no callbacks registered.
 *
 * Matches wp-includes/plugin.php when $wp_filter has no entry for the hook:
 * the first value is returned unchanged. wp_kses_post() uses the "post"
 * context, and ACF's allowed-HTML filter only replaces the "acf" context.
 *
 * @param string $hookName Filter name.
 * @param mixed  $value    Value being filtered.
 * @return mixed
 */
function apply_filters(string $hookName, $value)
{
    return $value;
}

/**
 * Protocols accepted by wp_kses() in WordPress 6.7.1.
 *
 * @return string[]
 */
function wp_allowed_protocols(): array
{
    return array(
        'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs',
        'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel',
        'fax', 'xmpp', 'webcal', 'urn',
    );
}

/**
 * Load WordPress 6.7.1 kses so the save filter is the real one.
 */
function load_wordpress_kses(): void
{
    $ksesPath = wordpress_kses_path();
    require_once $ksesPath;
}

/**
 * @return string Absolute path to wp-includes/kses.php.
 */
function wordpress_kses_path(): string
{
    $environmentPath = getenv('WORDPRESS_SRC');
    $candidates = array(
        $environmentPath ? rtrim($environmentPath, '/') . '/wp-includes/kses.php' : '',
        '/tmp/src/wordpress/wp-includes/kses.php',
        sys_get_temp_dir() . '/wordpress-' . WORDPRESS_VERSION . '/wordpress/wp-includes/kses.php',
    );

    foreach ($candidates as $candidate) {
        if ($candidate !== '' && is_file($candidate)) {
            return $candidate;
        }
    }

    $archive = sys_get_temp_dir() . '/wordpress-' . WORDPRESS_VERSION . '.tar.gz';
    $extractRoot = sys_get_temp_dir() . '/wordpress-' . WORDPRESS_VERSION;
    $source = 'https://wordpress.org/wordpress-' . WORDPRESS_VERSION . '.tar.gz';
    $archiveBytes = file_get_contents($source);
    if ($archiveBytes === false) {
        fwrite(STDERR, "Could not download WordPress " . WORDPRESS_VERSION . " from wordpress.org.\n");
        exit(2);
    }
    file_put_contents($archive, $archiveBytes);
    if (!is_dir($extractRoot)) {
        mkdir($extractRoot, 0700, true);
    }
    $extracted = shell_exec('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($extractRoot));
    unset($extracted);
    $ksesPath = $extractRoot . '/wordpress/wp-includes/kses.php';
    if (!is_file($ksesPath)) {
        fwrite(STDERR, "WordPress kses.php was not found after extracting {$source}.\n");
        exit(2);
    }

    return $ksesPath;
}

/**
 * Value stored for a contributor, who does not have unfiltered_html.
 *
 * acf_save_post() assigns wp_kses_post_deep() over the submitted field.
 *
 * @param string $submitted Value from the staff editor.
 * @return string
 */
function contributor_stored_meta(string $submitted): string
{
    $stored = wp_kses_post_deep($submitted);
    if (!is_string($stored)) {
        record_failure('wp_kses_post_deep() did not return a string for a staff field.');
        return '';
    }

    return $stored;
}

/**
 * Stubs used while including the theme templates. None of them escape meta.
 */
function bootstrap_theme_stubs(): void
{
    if (!function_exists('add_action')) {
        /**
         * @param string   $hookName Hook name.
         * @param callable $callback Callback.
         */
        function add_action(string $hookName, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            unset($priority, $acceptedArgs);
            $GLOBALS['theme_actions'][$hookName][] = $callback;
        }
    }

    if (!function_exists('add_filter')) {
        /**
         * @param string   $hookName Hook name.
         * @param callable $callback Callback.
         */
        function add_filter(string $hookName, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            unset($hookName, $callback, $priority, $acceptedArgs);
        }
    }

    if (!function_exists('__')) {
        function __(string $text): string
        {
            return $text;
        }
    }

    if (!function_exists('_x')) {
        function _x(string $text): string
        {
            return $text;
        }
    }

    if (!class_exists('WP_List_Table')) {
        class WP_List_Table
        {
        }
    }

    if (!class_exists('WP_Query')) {
        class WP_Query
        {
            public function have_posts(): bool
            {
                return false;
            }

            public function the_post(): void
            {
            }
        }
    }

    $GLOBALS['staff_meta'] = array();
    $GLOBALS['post'] = (object) array('ID' => STAFF_POST_ID);

    if (!function_exists('get_post_meta')) {
        /**
         * Stored meta for one staff entry. Returns the value unchanged.
         *
         * @param int    $postId  Post ID.
         * @param string $key     Meta key.
         * @param bool   $single  Single-value flag.
         * @return string
         */
        function get_post_meta(int $postId, string $key, bool $single = false): string
        {
            if ($postId !== STAFF_POST_ID) {
                return '';
            }

            return $GLOBALS['staff_meta'][$key] ?? '';
        }
    }

    if (!function_exists('get_header')) {
        function get_header(): void
        {
        }
    }
    if (!function_exists('get_footer')) {
        function get_footer(): void
        {
        }
    }
    if (!function_exists('get_sidebar')) {
        function get_sidebar(): void
        {
        }
    }
    if (!function_exists('get_bloginfo')) {
        function get_bloginfo(): string
        {
            return '';
        }
    }
    if (!function_exists('get_the_title')) {
        function get_the_title(): string
        {
            return 'Staff Name';
        }
    }
    if (!function_exists('the_title')) {
        function the_title(): void
        {
            echo 'Staff Name';
        }
    }
    if (!function_exists('get_permalink')) {
        function get_permalink(): string
        {
            return 'https://example.test/staff/name';
        }
    }
    if (!function_exists('has_post_thumbnail')) {
        function has_post_thumbnail(): bool
        {
            return false;
        }
    }
    if (!function_exists('get_related_programs')) {
        function get_related_programs(): string
        {
            return '';
        }
    }
    if (!function_exists('get_the_excerpt')) {
        function get_the_excerpt(): string
        {
            return '';
        }
    }
    if (!function_exists('the_content')) {
        function the_content(): void
        {
        }
    }
    if (!function_exists('the_post')) {
        function the_post(): void
        {
        }
    }
    if (!function_exists('have_posts')) {
        function have_posts(): bool
        {
            if (($GLOBALS['staff_loop_remaining'] ?? 0) < 1) {
                return false;
            }
            $GLOBALS['staff_loop_remaining']--;

            return true;
        }
    }
    if (!function_exists('wp_reset_postdata')) {
        function wp_reset_postdata(): void
        {
        }
    }
    if (!function_exists('get_post')) {
        function get_post(): object
        {
            return (object) array(
                'ID' => STAFF_POST_ID,
                'post_excerpt' => '',
            );
        }
    }
}

/**
 * @param array<string, string> $meta Stored staff fields.
 */
function remember_staff_meta(array $meta): void
{
    $GLOBALS['staff_meta'] = $meta;
    $GLOBALS['post'] = (object) array('ID' => STAFF_POST_ID);
}

/**
 * @return string
 */
function render_directory_member(): string
{
    ob_start();
    display_staff_member(STAFF_POST_ID);
    return (string) ob_get_clean();
}

/**
 * @return string
 */
function render_single_staff(): string
{
    global $post;

    $GLOBALS['staff_loop_remaining'] = 1;
    $post = (object) array('ID' => STAFF_POST_ID);
    ob_start();
    include dirname(__DIR__) . '/single-staff.php';
    return (string) ob_get_clean();
}

/**
 * Admin column HTML, wrapped the way WP_Posts_List_Table prints the cell.
 *
 * @param string $column Column key.
 * @return string
 */
function render_admin_column(string $column): string
{
    ob_start();
    echo '<td class="' . $column . ' column-' . $column . '">';
    my_manage_staff_columns($column, STAFF_POST_ID);
    echo '</td>';

    return (string) ob_get_clean();
}

/**
 * @param string $html    Fragment from one staff surface.
 * @param string $surface Surface name for the failure message.
 */
function assert_no_script_execution(string $html, string $surface): void
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML(
        '<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>',
        LIBXML_NOERROR | LIBXML_NOWARNING
    );
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if ($loaded !== true) {
        record_failure("{$surface} did not parse as HTML.");
        return;
    }

    foreach ($document->getElementsByTagName('*') as $element) {
        if (strtolower($element->tagName) === 'script') {
            record_failure("{$surface} contains a script element.");
        }
        if ($element->attributes === null) {
            continue;
        }
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);
            if (strncmp($name, 'on', 2) === 0) {
                record_failure("{$surface} has an executable {$name} attribute on {$element->tagName}.");
            }
        }
    }
}

load_wordpress_kses();
bootstrap_theme_stubs();

ob_start();
require dirname(__DIR__) . '/template-staff-directory.php';
ob_end_clean();

require dirname(__DIR__) . '/inc/staff/staff.php';

$storedEmail = contributor_stored_meta(CONTRIBUTOR_EMAIL);
$storedRole = contributor_stored_meta(CONTRIBUTOR_ROLE);
$storedPhone = contributor_stored_meta(CONTRIBUTOR_PHONE);
remember_staff_meta(array(
    'staff_email' => $storedEmail,
    'staff_role' => $storedRole,
    'staff_phone' => $storedPhone,
));

$directoryHtml = render_directory_member();
assert_no_script_execution($directoryHtml, 'staff directory');

$singleHtml = render_single_staff();
assert_no_script_execution($singleHtml, 'staff profile');

foreach (array('staff_email', 'staff_role', 'staff_phone') as $column) {
    assert_no_script_execution(render_admin_column($column), "staff admin column {$column}");
}

if ($failures !== array()) {
    fwrite(STDERR, count($failures) . " staff XSS assertion(s) failed.\n");
    exit(1);
}

fwrite(STDOUT, "Staff field output did not create executable markup.\n");
exit(0);
