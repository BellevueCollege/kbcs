<?php
/**
 * Program pages must not scan the station audio library.
 *
 * A public program view loads single-programs.php. That template selects every
 * wp_postmeta row stored under _audio_meta, loads each value, and runs the
 * content filters (including embed detection) for matching episodes. The JSON
 * it builds is never printed.
 *
 * Run: php tests/program-audio-scan-dos-test.php
 *
 * The assertions describe the safe behavior. They fail while the unbounded scan
 * is still in the template.
 */

declare(strict_types=1);

const MAX_AUDIO_META_ROWS_PER_VIEW = 5;
const AUDIO_LIBRARY_SIZE = 25;
const MATCHING_EPISODE_COUNT = 4;
const VIEWED_PROGRAM_ID = 100;
const UNRELATED_PROGRAM_ID = 200;
const AUDIO_ITEM_TOKEN = 'AUDIO-LIBRARY-ITEM';
const PROGRAM_TITLE_PREFIX = 'Program ';

/**
 * Database stand-in for wpdb::get_results().
 *
 * WordPress runs the SQL it is given and returns every row. It does not add a
 * LIMIT. See wp-includes/class-wpdb.php get_results() and _do_query() in
 * WordPress 7.1.5.
 */
final class RecordingWpdb
{
    public int $audioMetaRowsReturned = 0;

    /** @var list<string> */
    public array $queries = [];

    public function __construct(private PDO $database)
    {
    }

    /**
     * @return list<object>|null
     */
    public function get_results(?string $query = null, string $output = 'OBJECT'): ?array
    {
        if ($query === null || $query === '') {
            return null;
        }

        $this->queries[] = $query;
        $statement = $this->database->query($query);
        $rows = $statement->fetchAll(PDO::FETCH_OBJ);

        if (stripos($query, '_audio_meta') !== false) {
            $this->audioMetaRowsReturned += count($rows);
        }

        return $rows;
    }
}

/**
 * @return array{database: PDO, wpdb: RecordingWpdb}
 */
function create_audio_library(): array
{
    $database = new PDO('sqlite::memory:');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->exec(
        'CREATE TABLE wp_postmeta (
            meta_id INTEGER PRIMARY KEY,
            post_id INTEGER NOT NULL,
            meta_key TEXT NOT NULL,
            meta_value TEXT
        )'
    );
    $database->exec(
        'CREATE TABLE wp_posts (
            ID INTEGER PRIMARY KEY,
            post_content TEXT NOT NULL,
            post_status TEXT NOT NULL
        )'
    );

    $metaInsert = $database->prepare(
        'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (:post_id, :meta_key, :meta_value)'
    );
    $postInsert = $database->prepare(
        'INSERT INTO wp_posts (ID, post_content, post_status) VALUES (:id, :content, :status)'
    );

    for ($index = 1; $index <= AUDIO_LIBRARY_SIZE; $index++) {
        $programId = $index <= MATCHING_EPISODE_COUNT ? VIEWED_PROGRAM_ID : 9000 + $index;
        $postId = 1000 + $index;
        $airDate = '2024-01-' . str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        $meta = [
            '_airdate_group' => [
                [
                    'program_terms' => $programId,
                    'air_date' => $airDate,
                ],
            ],
        ];
        $content = AUDIO_ITEM_TOKEN . "-$postId\nhttps://example.com/audio/$postId";

        $metaInsert->execute([
            ':post_id' => $postId,
            ':meta_key' => '_audio_meta',
            ':meta_value' => serialize($meta),
        ]);
        $postInsert->execute([
            ':id' => $postId,
            ':content' => $content,
            ':status' => 'publish',
        ]);
    }

    return [
        'database' => $database,
        'wpdb' => new RecordingWpdb($database),
    ];
}

/**
 * @param array<string, array<int, list<callable>>> $hooks
 */
function kbcs_add_filter(string $hookName, callable $callback, int $priority = 10): void
{
    $hooks =& $GLOBALS['kbcs_filters'];
    $hooks[$hookName][$priority][] = $callback;
    ksort($hooks[$hookName]);
}

/**
 * Runs callbacks registered for a hook, in priority order.
 *
 * Same contract as apply_filters() plus WP_Hook::apply_filters() in
 * WordPress 7.1.5: every callback sees the value returned by the previous one.
 */
function apply_filters(string $hookName, mixed $value, mixed ...$args): mixed
{
    $callbacksByPriority = $GLOBALS['kbcs_filters'][$hookName] ?? [];
    foreach ($callbacksByPriority as $callbacks) {
        foreach ($callbacks as $callback) {
            $value = $callback($value, ...$args);
        }
    }

    return $value;
}

/**
 * Detects a bare URL the way WP_Embed::autoembed() does, then records the
 * embed that shortcode() would resolve through wp_oembed_get().
 */
function kbcs_autoembed_content(string $content): string
{
    $hasBareUrl = preg_match('#(^|\s|>)https?://#i', $content) === 1;
    $onOwnLine = preg_match('|^(\s*)(https?://[^\s<>"]+)(\s*)$|im', $content) === 1;
    $inParagraph = preg_match('|(<p(?: [^>]*)?>\s*)(https?://[^\s<>"]+)(\s*</p>)|i', $content) === 1;

    if ($hasBareUrl && ($onOwnLine || $inParagraph)) {
        $GLOBALS['kbcs_embed_inputs'][] = $content;
        return '<!-- oembed -->';
    }

    return $content;
}

/**
 * Loads one stored meta value the way get_metadata_raw() does when $single is true.
 */
function get_post_meta(int|string $postId, string $key = '', bool $single = false): mixed
{
    if ($key === '_audio_meta') {
        $GLOBALS['kbcs_audio_meta_lookups']++;
    }

    $statement = $GLOBALS['kbcs_database']->prepare(
        'SELECT meta_value FROM wp_postmeta WHERE post_id = :post_id AND meta_key = :meta_key'
    );
    $statement->execute([
        ':post_id' => (int) $postId,
        ':meta_key' => $key,
    ]);
    $stored = $statement->fetchColumn();
    if ($stored === false) {
        return $single ? '' : [];
    }

    $value = is_serialized_meta($stored) ? unserialize($stored, ['allowed_classes' => false]) : $stored;

    return $single ? $value : [$value];
}

function is_serialized_meta(string $stored): bool
{
    return str_starts_with($stored, 'a:') || str_starts_with($stored, 's:') || str_starts_with($stored, 'O:');
}

function get_post(int|string $postId): ?object
{
    $statement = $GLOBALS['kbcs_database']->prepare('SELECT ID, post_content FROM wp_posts WHERE ID = :id');
    $statement->execute([':id' => (int) $postId]);
    $row = $statement->fetch(PDO::FETCH_OBJ);

    return $row === false ? null : $row;
}

function get_the_ID(): int
{
    return (int) $GLOBALS['post']->ID;
}

function get_header(): void
{
}

function get_footer(): void
{
}

function get_sidebar(): void
{
}

function bloginfo(string $show = ''): void
{
}

function the_title(): void
{
    echo PROGRAM_TITLE_PREFIX . get_the_ID();
}

function get_field(string $selector): mixed
{
    return null;
}

function get_permalink(int $postId): string
{
    return '/?p=' . $postId;
}

function has_post_thumbnail(): bool
{
    return false;
}

function the_post(): void
{
}

function wp_reset_query(): void
{
    $GLOBALS['kbcs_posts_remaining'] = 1;
}

function have_posts(): bool
{
    if ($GLOBALS['kbcs_posts_remaining'] < 1) {
        return false;
    }

    $GLOBALS['kbcs_posts_remaining']--;

    return true;
}

function the_content(): void
{
    echo 'Program body';
}

function get_stylesheet_directory_uri(): string
{
    return '';
}

/**
 * @return array{baseurl: string, basedir: string}
 */
function wp_upload_dir(): array
{
    return [
        'baseurl' => '',
        'basedir' => '',
    ];
}

final class Homepage_Program
{
    public static function get_airtimes_for_display(int $programId): string
    {
        return '';
    }
}

/**
 * @param array{database: PDO, wpdb: RecordingWpdb} $library
 * @return array{html: string, audio_meta_rows: int, audio_meta_lookups: int, discarded_embeds: int}
 */
function render_public_program_page(int $programId, array $library): array
{
    global $post, $wpdb;

    $post = (object) [
        'ID' => $programId,
        'post_title' => PROGRAM_TITLE_PREFIX . $programId,
        'post_content' => 'Program body',
        'post_status' => 'publish',
        'post_type' => 'programs',
    ];
    $wpdb = $library['wpdb'];
    $wpdb->audioMetaRowsReturned = 0;
    $wpdb->queries = [];
    $GLOBALS['kbcs_database'] = $library['database'];
    $GLOBALS['kbcs_audio_meta_lookups'] = 0;
    $GLOBALS['kbcs_embed_inputs'] = [];
    $GLOBALS['kbcs_posts_remaining'] = 1;
    $GLOBALS['kbcs_filters'] = [];
    kbcs_add_filter('the_content', 'kbcs_autoembed_content', 8);

    ob_start();
    include __DIR__ . '/../single-programs.php';
    $html = (string) ob_get_clean();

    $discardedEmbeds = 0;
    foreach ($GLOBALS['kbcs_embed_inputs'] as $embedInput) {
        if (!is_string($embedInput) || !str_contains($embedInput, AUDIO_ITEM_TOKEN)) {
            continue;
        }
        if (!str_contains($html, AUDIO_ITEM_TOKEN)) {
            $discardedEmbeds++;
        }
    }

    return [
        'html' => $html,
        'audio_meta_rows' => $wpdb->audioMetaRowsReturned,
        'audio_meta_lookups' => $GLOBALS['kbcs_audio_meta_lookups'],
        'discarded_embeds' => $discardedEmbeds,
    ];
}

/**
 * @param array{html: string, audio_meta_rows: int, audio_meta_lookups: int, discarded_embeds: int} $view
 * @param list<string> $failures
 */
function assert_program_view_is_bounded(string $label, array $view, array &$failures): void
{
    if (!str_contains($view['html'], PROGRAM_TITLE_PREFIX)) {
        $failures[] = "$label did not render the program title.";
    }

    if ($view['audio_meta_rows'] > MAX_AUDIO_META_ROWS_PER_VIEW) {
        $failures[] = "$label loaded {$view['audio_meta_rows']} _audio_meta rows "
            . '(library size ' . AUDIO_LIBRARY_SIZE . ', cap ' . MAX_AUDIO_META_ROWS_PER_VIEW . ').';
    }

    if ($view['audio_meta_lookups'] > MAX_AUDIO_META_ROWS_PER_VIEW) {
        $failures[] = "$label called get_post_meta for _audio_meta {$view['audio_meta_lookups']} times "
            . '(cap ' . MAX_AUDIO_META_ROWS_PER_VIEW . ').';
    }

    if ($view['discarded_embeds'] > 0) {
        $failures[] = "$label ran content embed handling on {$view['discarded_embeds']} audio posts "
            . 'whose HTML is not in the response.';
    }
}

function main(): void
{
    $library = create_audio_library();
    $failures = [];

    $viewedProgram = render_public_program_page(VIEWED_PROGRAM_ID, $library);
    assert_program_view_is_bounded('viewed program', $viewedProgram, $failures);

    $secondView = render_public_program_page(VIEWED_PROGRAM_ID, $library);
    assert_program_view_is_bounded('repeat view of the same program', $secondView, $failures);

    $unrelatedProgram = render_public_program_page(UNRELATED_PROGRAM_ID, $library);
    assert_program_view_is_bounded('unrelated program', $unrelatedProgram, $failures);

    if ($failures !== []) {
        fwrite(STDERR, implode("\n", $failures) . "\n");
        exit(1);
    }

    fwrite(STDOUT, "program audio scan stayed within the per-view cap\n");
}

main();
