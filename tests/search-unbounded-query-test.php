<?php
/**
 * Public site search must not load the whole matching catalog to count it.
 *
 * search.php asks WordPress for every matching published post (posts_per_page -1)
 * and then runs a second query for one page of 10. These tests render that public
 * search as a logged-out visitor. They fail while any search query materializes
 * more post objects than one page, and they pass once the count comes from the
 * paginated query without loading the rest of the catalog.
 *
 * Other posts_per_page -1 queries in this theme list a fixed set of pages, staff,
 * or program airtimes. They are not visitor search counts and are not covered here:
 * template-nav-listen.php, template-nav-page.php, template-programs.php,
 * template-staff-directory.php, inc/homepage-program.php, inc/staff/staff.php.
 *
 * Run:
 *   KBCS_TEST_DB_PASSWORD='<local test database password>' php tests/search-unbounded-query-test.php
 *
 * Optional environment: KBCS_TEST_DB_NAME, KBCS_TEST_DB_USER, KBCS_TEST_DB_HOST, WP_CORE_DIR.
 */

declare(strict_types=1);

const SEARCH_PAGE_SIZE = 10;
const MATCHING_PUBLISHED_POSTS = 25;
const UNMATCHED_PUBLISHED_POSTS = 4;
const MATCHING_DRAFT_POSTS = 3;
const SEARCH_KEYWORD = 'livejazz';
const WORDPRESS_VERSION = '7.1.5';
const WORDPRESS_TARBALL_SHA256 = '053857d980eaee8702c617c685948becb9be2523ba0dcbc98e4dbb2300367c79';

$failures = runSearchUnboundedQueryTest();
if ($failures !== array()) {
    fwrite(STDERR, "Search resource-limit checks failed:\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, '- ' . $failure . "\n");
    }
    exit(1);
}

fwrite(STDOUT, "Search resource-limit checks passed.\n");
exit(0);

/**
 * Install WordPress, seed a catalog, and render the public search requests.
 *
 * @return string[] Failure messages. Empty when every check passed.
 */
function runSearchUnboundedQueryTest(): array
{
    $databasePassword = getenv('KBCS_TEST_DB_PASSWORD');
    if (!is_string($databasePassword) || $databasePassword === '') {
        return array('Set KBCS_TEST_DB_PASSWORD to the password of the local test database user.');
    }

    $wpRoot = installWordPressForSearchTest($databasePassword);
    seedSearchCatalog($wpRoot);

    $failures = array();
    $firstPage = renderPublicSearch($wpRoot, array('page' => 1, 'post_type' => ''));
    $repeatedPage = renderPublicSearch($wpRoot, array('page' => 1, 'post_type' => ''));
    $secondPage = renderPublicSearch($wpRoot, array('page' => 2, 'post_type' => ''));
    $formSearch = renderPublicSearch($wpRoot, array(
        'page' => 1,
        'post_type' => 'programs,segments,staff,events,ads',
    ));

    $failures = array_merge(
        $failures,
        assertBoundedSearch('first page', $firstPage),
        assertBoundedSearch('repeated first page', $repeatedPage),
        assertBoundedSearch('second page', $secondPage),
        assertBoundedSearch('search form post_type', $formSearch)
    );

    return $failures;
}

/**
 * @param array<string, mixed> $report
 * @return string[]
 */
function assertBoundedSearch(string $label, array $report): array
{
    $failures = array();
    if (($report['ok'] ?? false) !== true) {
        return array($label . ' did not render: ' . (string) ($report['error'] ?? 'unknown error'));
    }

    if ((int) ($report['user_id'] ?? -1) !== 0) {
        $failures[] = $label . ' ran as user ' . (string) $report['user_id'] . ' instead of a logged-out visitor.';
    }

    $template = (string) ($report['template'] ?? '');
    if (!str_ends_with($template, '/search.php') || !str_contains($template, '/themes/kbcs/')) {
        $failures[] = $label . ' used template "' . $template . '" instead of the theme search.php.';
    }

    if ((int) ($report['result_count'] ?? -1) !== MATCHING_PUBLISHED_POSTS) {
        $failures[] = $label . ' reported ' . var_export($report['result_count'] ?? null, true)
            . ' results. The full published match count is ' . MATCHING_PUBLISHED_POSTS . '.';
    }

    if ((int) ($report['article_count'] ?? 0) > SEARCH_PAGE_SIZE) {
        $failures[] = $label . ' rendered ' . (int) $report['article_count'] . ' articles. The page size is ' . SEARCH_PAGE_SIZE . '.';
    }

    return array_merge($failures, failuresForSearchQueries($label, $report['queries'] ?? array()));
}

/**
 * A visitor search may load at most one page of post objects.
 *
 * @param array<int, mixed> $queries
 * @return string[]
 */
function failuresForSearchQueries(string $label, array $queries): array
{
    $failures = array();
    $sawKeywordQuery = false;

    foreach ($queries as $query) {
        if (!is_array($query) || (string) ($query['search'] ?? '') !== SEARCH_KEYWORD) {
            continue;
        }
        $sawKeywordQuery = true;
        $materializedPosts = (int) ($query['materialized_posts'] ?? 0);
        if ($materializedPosts <= SEARCH_PAGE_SIZE) {
            continue;
        }
        $failures[] = $label . ' loaded ' . $materializedPosts
            . ' post objects for "' . SEARCH_KEYWORD . '" in one query'
            . ' (posts_per_page=' . var_export($query['posts_per_page'] ?? null, true)
            . ', nopaging=' . var_export($query['nopaging'] ?? null, true)
            . ', sql_has_limit=' . var_export($query['sql_has_limit'] ?? null, true)
            . '). One page is ' . SEARCH_PAGE_SIZE . ' posts.';
    }

    if (!$sawKeywordQuery) {
        $failures[] = $label . ' did not run a search query for the visitor keyword.';
    }

    return $failures;
}

/**
 * Copy WordPress, point it at the local test database, and activate this theme.
 *
 * @return string Absolute path to the WordPress root.
 */
function installWordPressForSearchTest(string $databasePassword): string
{
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['SERVER_PORT'] = '80';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';

    $wpRoot = wordpressRoot();
    $themeLink = $wpRoot . '/wp-content/themes/kbcs';
    if (!is_link($themeLink) && !is_dir($themeLink)) {
        symlink(dirname(__DIR__), $themeLink);
    }

    writeWordPressConfig($wpRoot, $databasePassword);
    loadWordPressForInstall($wpRoot);
    installBlogIfNeeded($wpRoot);

    update_option('siteurl', 'http://localhost');
    update_option('home', 'http://localhost');
    switch_theme('kbcs');
    update_option('posts_per_page', SEARCH_PAGE_SIZE);

    return $wpRoot;
}

/**
 * Load WordPress, marking the process as an install when this tree has not been installed yet.
 */
function loadWordPressForInstall(string $wpRoot): void
{
    if (!is_file($wpRoot . '/wp-content/install.lock') && !defined('WP_INSTALLING')) {
        define('WP_INSTALLING', true);
    }

    require $wpRoot . '/wp-load.php';
}

/**
 * Create the blog tables and administrator on a fresh database.
 */
function installBlogIfNeeded(string $wpRoot): void
{
    if (is_blog_installed()) {
        return;
    }

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    wp_install(
        'KBCS Search Test',
        'kbcs_search_tester',
        'kbcs-search-test@example.invalid',
        false,
        '',
        wp_generate_password(24, true)
    );
    file_put_contents($wpRoot . '/wp-content/install.lock', WORDPRESS_VERSION);
}

/**
 * Replace the catalog with a known number of matching, unmatched, and draft posts.
 */
function seedSearchCatalog(string $wpRoot): void
{
    if (!function_exists('wp_insert_post')) {
        require $wpRoot . '/wp-load.php';
    }

    $existingIds = get_posts(array(
        'post_type' => 'any',
        'post_status' => 'any',
        'posts_per_page' => -1,
        'fields' => 'ids',
        'suppress_filters' => true,
    ));
    foreach ($existingIds as $postId) {
        wp_delete_post((int) $postId, true);
    }

    $authorId = ensureCatalogAuthor();
    insertCatalogPosts($authorId, MATCHING_PUBLISHED_POSTS, 'publish', true);
    insertCatalogPosts($authorId, UNMATCHED_PUBLISHED_POSTS, 'publish', false);
    insertCatalogPosts($authorId, MATCHING_DRAFT_POSTS, 'draft', true);
}

/**
 * Create the posts that make up one slice of the catalog.
 */
function insertCatalogPosts(int $authorId, int $count, string $status, bool $includeKeyword): void
{
    for ($index = 1; $index <= $count; $index++) {
        $token = $includeKeyword ? SEARCH_KEYWORD : 'unrelated';
        $postId = wp_insert_post(array(
            'post_title' => 'Catalog ' . $status . ' ' . $token . ' ' . $index,
            'post_content' => 'Station catalog entry ' . $token . ' number ' . $index . '.',
            'post_status' => $status,
            'post_type' => 'post',
            'post_author' => $authorId,
        ), true);

        if (is_wp_error($postId)) {
            throw new RuntimeException('Could not seed catalog: ' . $postId->get_error_message());
        }
    }
}

/**
 * Use an author id for seeded posts without logging that user into the request probe.
 */
function ensureCatalogAuthor(): int
{
    $user = get_user_by('login', 'kbcs_search_tester');
    if ($user instanceof WP_User) {
        return (int) $user->ID;
    }

    $userId = wp_insert_user(array(
        'user_login' => 'kbcs_search_tester',
        'user_pass' => wp_generate_password(24, true),
        'user_email' => 'kbcs-search-test@example.invalid',
        'role' => 'author',
    ));
    if (is_wp_error($userId)) {
        throw new RuntimeException('Could not create the catalog author: ' . $userId->get_error_message());
    }

    return (int) $userId;
}

/**
 * Render one search in a fresh PHP process, the way a new HTTP request would.
 *
 * @param array{page: int, post_type: string} $request Page number and optional form post_type.
 * @return array<string, mixed>
 */
function renderPublicSearch(string $wpRoot, array $request): array
{
    $resultPath = tempnam(sys_get_temp_dir(), 'kbcs-search-');
    if ($resultPath === false) {
        return array('ok' => false, 'error' => 'Could not create a probe result file.');
    }

    $command = array(PHP_BINARY, __DIR__ . '/search-request-probe.php');
    $environment = probeEnvironment($wpRoot, $resultPath, $request);

    $process = proc_open(
        $command,
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        null,
        $environment
    );
    if (!is_resource($process)) {
        return array('ok' => false, 'error' => 'Could not start the search request probe.');
    }

    $standardOutput = stream_get_contents($pipes[1]);
    $standardError = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $decoded = json_decode((string) file_get_contents($resultPath), true);
    unlink($resultPath);

    if (!is_array($decoded)) {
        return array(
            'ok' => false,
            'error' => 'Probe exit ' . $exitCode . ' did not write JSON. ' . trim((string) $standardError . "\n" . (string) $standardOutput),
        );
    }

    return $decoded;
}

/**
 * Environment for one fresh search-request process.
 *
 * @param array{page: int, post_type: string} $request
 * @return array<string, string>
 */
function probeEnvironment(string $wpRoot, string $resultPath, array $request): array
{
    return array(
        'WP_ROOT' => $wpRoot,
        'KBCS_PROBE_RESULT' => $resultPath,
        'KBCS_SEARCH_TERM' => SEARCH_KEYWORD,
        'KBCS_SEARCH_PAGE' => (string) $request['page'],
        'KBCS_SEARCH_POST_TYPE' => $request['post_type'],
        'KBCS_TEST_DB_NAME' => databaseSetting('KBCS_TEST_DB_NAME', 'kbcs_search_dos'),
        'KBCS_TEST_DB_USER' => databaseSetting('KBCS_TEST_DB_USER', 'kbcs_search_test'),
        'KBCS_TEST_DB_PASSWORD' => (string) getenv('KBCS_TEST_DB_PASSWORD'),
        'KBCS_TEST_DB_HOST' => databaseSetting('KBCS_TEST_DB_HOST', 'localhost'),
        'PATH' => getenv('PATH') ?: '/usr/bin',
    );
}

/**
 * Download and extract the WordPress release this test executes, unless it is already present.
 *
 * @return string Absolute path to the WordPress root.
 */
function wordpressRoot(): string
{
    $configured = getenv('WP_CORE_DIR');
    if (is_string($configured) && $configured !== '') {
        return $configured;
    }

    $root = sys_get_temp_dir() . '/kbcs-wp-' . WORDPRESS_VERSION;
    if (is_file($root . '/wp-load.php')) {
        return $root;
    }

    $tarball = wordpressTarball();
    $extracted = sys_get_temp_dir() . '/kbcs-wp-extract-' . WORDPRESS_VERSION;
    if (is_dir($extracted)) {
        deleteTree($extracted);
    }
    mkdir($extracted);
    $phar = new PharData($tarball);
    $phar->extractTo($extracted, null, true);
    rename($extracted . '/wordpress', $root);

    return $root;
}

/**
 * Download the pinned WordPress archive and reject any other hash.
 *
 * @return string Absolute path to the tarball.
 */
function wordpressTarball(): string
{
    $tarball = sys_get_temp_dir() . '/wordpress-' . WORDPRESS_VERSION . '.tar.gz';
    if (!is_file($tarball)) {
        $archive = file_get_contents('https://wordpress.org/wordpress-' . WORDPRESS_VERSION . '.tar.gz');
        if ($archive === false) {
            throw new RuntimeException('Could not download WordPress ' . WORDPRESS_VERSION . '.');
        }
        file_put_contents($tarball, $archive);
    }

    $hash = hash_file('sha256', $tarball);
    if ($hash !== WORDPRESS_TARBALL_SHA256) {
        throw new RuntimeException('WordPress tarball hash did not match the pinned ' . WORDPRESS_VERSION . ' archive.');
    }

    return $tarball;
}

/**
 * Write wp-config.php from the local test database environment.
 */
function writeWordPressConfig(string $wpRoot, string $databasePassword): void
{
    $configPath = $wpRoot . '/wp-config.php';
    $saltNames = array(
        'AUTH_KEY',
        'SECURE_AUTH_KEY',
        'LOGGED_IN_KEY',
        'NONCE_KEY',
        'AUTH_SALT',
        'SECURE_AUTH_SALT',
        'LOGGED_IN_SALT',
        'NONCE_SALT',
    );
    $saltLines = array();
    foreach ($saltNames as $saltName) {
        $saltLines[] = "define('" . $saltName . "', " . var_export(bin2hex(random_bytes(32)), true) . ");";
    }
    $saltBlock = implode("\n", $saltLines);

    $config = "<?php\n"
        . "define('DB_NAME', " . var_export(databaseSetting('KBCS_TEST_DB_NAME', 'kbcs_search_dos'), true) . ");\n"
        . "define('DB_USER', " . var_export(databaseSetting('KBCS_TEST_DB_USER', 'kbcs_search_test'), true) . ");\n"
        . "define('DB_PASSWORD', " . var_export($databasePassword, true) . ");\n"
        . "define('DB_HOST', " . var_export(databaseSetting('KBCS_TEST_DB_HOST', 'localhost'), true) . ");\n"
        . "define('DB_CHARSET', 'utf8mb4');\n"
        . "define('DB_COLLATE', '');\n"
        . $saltBlock . "\n"
        . "define('WP_DEBUG', false);\n"
        . "\$table_prefix = 'kbcs_';\n"
        . "if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }\n"
        . "require_once ABSPATH . 'wp-settings.php';\n";

    file_put_contents($configPath, $config);
}

/**
 * Read one database setting from the environment.
 */
function databaseSetting(string $name, string $default): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        return $default;
    }

    return $value;
}

/**
 * Remove a directory tree created while extracting WordPress.
 */
function deleteTree(string $directory): void
{
    $entries = scandir($directory);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            deleteTree($path);
            continue;
        }
        unlink($path);
    }
    rmdir($directory);
}
