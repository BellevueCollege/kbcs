<?php
/**
 * Render one public search request and record how many post objects each query loads.
 *
 * This is the request half of the unbounded-search test. It boots the installed
 * WordPress tree, acts as a logged-out visitor, and includes the theme template
 * WordPress selects for that request.
 *
 * Environment:
 * - WP_ROOT: absolute path to the WordPress install.
 * - KBCS_PROBE_RESULT: file path that receives the JSON report.
 * - KBCS_SEARCH_TERM: search keyword from the visitor.
 * - KBCS_SEARCH_PAGE: page number. 1 when omitted.
 * - KBCS_SEARCH_POST_TYPE: optional raw post_type query value, as the search form sends it.
 */

declare(strict_types=1);

$resultPath = getenv('KBCS_PROBE_RESULT');
$wpRoot = getenv('WP_ROOT');
$searchTerm = getenv('KBCS_SEARCH_TERM');
$pageNumber = getenv('KBCS_SEARCH_PAGE');
$postType = getenv('KBCS_SEARCH_POST_TYPE');

if (!is_string($resultPath) || $resultPath === '' || !is_string($wpRoot) || $wpRoot === '') {
    fwrite(STDERR, "WP_ROOT and KBCS_PROBE_RESULT are required.\n");
    exit(2);
}

if (!is_string($searchTerm) || $searchTerm === '') {
    fwrite(STDERR, "KBCS_SEARCH_TERM is required.\n");
    exit(2);
}

$pageNumber = (is_string($pageNumber) && $pageNumber !== '') ? $pageNumber : '1';
$postType = is_string($postType) ? $postType : '';

$query = array(
    's' => $searchTerm,
);
if ((int) $pageNumber > 1) {
    $query['paged'] = $pageNumber;
}
if ($postType !== '') {
    $query['post_type'] = $postType;
}

$_GET = $query;
$_POST = array();
$_REQUEST = $query;
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/?' . http_build_query($query);
$_SERVER['QUERY_STRING'] = http_build_query($query);

$report = array(
    'ok' => false,
    'error' => 'Probe stopped before it could record a result.',
);

register_shutdown_function(static function () use (&$report, $resultPath): void {
    $failure = error_get_last();
    if (is_array($failure) && in_array($failure['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        $report['ok'] = false;
        $report['error'] = $failure['message'] . ' in ' . $failure['file'] . ':' . $failure['line'];
    }
    file_put_contents($resultPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
});

define('WP_USE_THEMES', true);

require $wpRoot . '/wp-load.php';

if (get_current_user_id() !== 0) {
    wp_set_current_user(0);
}

$loadedQueries = array();
$includedTemplate = '';

add_filter(
    'template_include',
    static function ($template) use (&$includedTemplate) {
        $includedTemplate = is_string($template) ? $template : '';
        return $template;
    }
);

add_filter(
    'the_posts',
    static function ($posts, $query) use (&$loadedQueries) {
        $requestSql = is_string($query->request) ? $query->request : '';
        $loadedQueries[] = array(
            'search' => (string) $query->get('s'),
            'posts_per_page' => $query->get('posts_per_page'),
            'nopaging' => (bool) $query->get('nopaging'),
            'post_status' => $query->get('post_status'),
            'materialized_posts' => is_array($posts) ? count($posts) : 0,
            'found_posts' => (int) $query->found_posts,
            'sql_has_limit' => $requestSql !== '' && preg_match('/\bLIMIT\b/i', $requestSql) === 1,
        );
        return $posts;
    },
    10,
    2
);

ob_start();
require $wpRoot . '/wp-blog-header.php';
$html = (string) ob_get_clean();

$resultCount = null;
if (preg_match('/\((\d+) results\)/', $html, $matches) === 1) {
    $resultCount = (int) $matches[1];
}

$report = array(
    'ok' => true,
    'error' => '',
    'user_id' => get_current_user_id(),
    'request_uri' => $_SERVER['REQUEST_URI'],
    'template' => $includedTemplate,
    'result_count' => $resultCount,
    'article_count' => substr_count($html, '<article'),
    'queries' => $loadedQueries,
);
