<?php
/**
 * Failing tests for the Programs admin list Program ID column.
 *
 * A Contributor can store HTML in the programid_mb meta field while saving a
 * program draft. The Programs list prints that value with printf and no
 * escaping, so the stored markup is returned as HTML.
 *
 * These assertions describe the escaped output. They fail until the column
 * escapes the meta value before printing it.
 *
 * Run:
 *   KBCS_WP_ROOT=/tmp/wp php tests/program-id-stored-xss.php
 *
 * KBCS_WP_ROOT must be a WordPress 6.8 install using this theme, with
 * Advanced Custom Fields 6.5.0 active. That is the ACF release current when
 * this theme commit was made. ACF 6.5.0 kseses the Program ID field widget,
 * and it does not block WordPress from saving programid_mb through edit_post().
 */

declare(strict_types=1);

const PROGRAM_ID_META_KEY = 'programid_mb';
const PROGRAM_ID_COLUMN = 'programid';
const EXPECTED_ACF_VERSION = '6.5.0';

$failures = array();

/**
 * Record a failed assertion.
 *
 * @param string $message What was expected.
 */
function recordFailure(string $message): void
{
    global $failures;
    $failures[] = $message;
    fwrite(STDERR, "FAIL: {$message}\n");
}

/**
 * Stop when a precondition for the rest of the test is missing.
 *
 * @param string $message Why the run cannot continue.
 */
function stopTest(string $message): void
{
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(2);
}

/**
 * Load WordPress admin APIs used by the program editor and the programs list.
 */
function loadWordPressAdmin(): void
{
    $root = getenv('KBCS_WP_ROOT');
    if (!is_string($root) || $root === '') {
        $root = '/tmp/wp';
    }

    $load = rtrim($root, '/') . '/wp-load.php';
    if (!is_file($load)) {
        stopTest('WordPress not found at ' . $load . '. Set KBCS_WP_ROOT.');
    }

    require $load;
    require_once ABSPATH . 'wp-admin/includes/post.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
    require_once ABSPATH . 'wp-admin/includes/template.php';
    require_once ABSPATH . 'wp-admin/includes/screen.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-posts-list-table.php';
}

/**
 * Require the post type, the Program ID field, and ACF 6.5.0.
 */
function assertThemeIsReady(): void
{
    if (get_stylesheet() !== 'kbcs') {
        stopTest('The active theme is ' . get_stylesheet() . ', not kbcs.');
    }
    if (!post_type_exists('programs')) {
        stopTest('The programs post type is not registered.');
    }
    if (!defined('ACF_VERSION') || ACF_VERSION !== EXPECTED_ACF_VERSION) {
        $version = defined('ACF_VERSION') ? ACF_VERSION : 'missing';
        stopTest('Need Advanced Custom Fields ' . EXPECTED_ACF_VERSION . ', found ' . $version . '.');
    }

    $field = acf_get_field('field_635b04bb4a2d3');
    if (!is_array($field) || ($field['name'] ?? '') !== PROGRAM_ID_META_KEY || ($field['type'] ?? '') !== 'text') {
        stopTest('Program ID is not registered as the programid_mb text field.');
    }
}

/**
 * Return a Contributor user, creating one when the test database does not have it.
 */
function contributorUser(): WP_User
{
    return userWithRole('program_id_contributor', 'contributor');
}

/**
 * Create a program draft as the contributor and save Program ID the way post.php does.
 *
 * edit_post() is the handler for action=editpost. It calls add_meta(), which
 * stores metakeyinput and metavalue without HTML escaping. The ACF field
 * widget is a different input and is kses'd for this role; this is the save
 * path that keeps the markup.
 *
 * @param WP_User $contributor Contributor who owns the draft.
 * @param string  $programId   Value submitted as the Program ID meta value.
 */
function contributorSavesProgramId(WP_User $contributor, string $programId): int
{
    wp_set_current_user($contributor->ID);
    $postId = wp_insert_post(
        array(
            'post_type' => 'programs',
            'post_status' => 'draft',
            'post_title' => 'Program ID column test',
            'post_author' => $contributor->ID,
        ),
        true
    );
    if (is_wp_error($postId)) {
        stopTest($postId->get_error_message());
    }

    if (!current_user_can('edit_post', $postId)) {
        stopTest('Contributor cannot edit the program draft they created.');
    }
    if (!current_user_can('add_post_meta', $postId, PROGRAM_ID_META_KEY)) {
        stopTest('Contributor cannot add programid_mb on their program draft.');
    }

    $_POST = array(
        'metakeyselect' => '#NONE#',
        'metakeyinput' => PROGRAM_ID_META_KEY,
        'metavalue' => $programId,
    );
    edit_post(
        array(
            'post_ID' => $postId,
            'post_title' => 'Program ID column test',
            'post_status' => 'draft',
            'content' => '',
        )
    );

    $stored = get_post_meta($postId, PROGRAM_ID_META_KEY, true);
    if ($stored !== $programId) {
        stopTest('programid_mb was not stored as submitted. Stored: ' . var_export($stored, true));
    }

    return (int) $postId;
}

/**
 * Whether the default Programs list query includes this post.
 *
 * @param int $postId Program post ID.
 */
function programsListIncludes(int $postId): bool
{
    wp_set_current_user(1);
    $_GET['post_type'] = 'programs';
    $_REQUEST['post_type'] = 'programs';
    unset($_GET['post_status'], $_REQUEST['post_status']);
    set_current_screen('edit-programs');

    $table = new WP_Posts_List_Table(array('screen' => get_current_screen()));
    $table->prepare_items();

    foreach ($GLOBALS['wp_query']->posts as $post) {
        $id = is_object($post) ? (int) $post->ID : (int) $post;
        if ($id === $postId) {
            return true;
        }
    }

    return false;
}

/**
 * HTML inside the Program ID cell for one row of the programs list.
 *
 * @param int $postId Program post ID.
 */
function programIdCell(int $postId): string
{
    wp_set_current_user(1);
    set_current_screen('edit-programs');
    $table = new WP_Posts_List_Table(array('screen' => get_current_screen()));

    ob_start();
    $table->single_row($postId);
    $row = (string) ob_get_clean();

    $pattern = '/id="post-' . $postId . '".*?class=\'programid column-programid\'[^>]*>(.*?)<\/td>/s';
    if (!preg_match($pattern, $row, $matches)) {
        recordFailure('Program ID cell missing for post ' . $postId);
        return '';
    }

    return $matches[1];
}

/**
 * The column must show the contributor's value as text, not as HTML.
 *
 * @param string $payload Markup the contributor saved.
 */
function assertProgramIdIsEscaped(string $payload): void
{
    $contributor = contributorUser();
    $postId = contributorSavesProgramId($contributor, $payload);

    if (!programsListIncludes($postId)) {
        recordFailure('Contributor draft ' . $postId . ' is not in the default Programs list.');
        return;
    }

    $cell = programIdCell($postId);
    $escaped = esc_html($payload);
    if ($cell !== $escaped) {
        recordFailure(
            'Program ID cell for payload ' . var_export($payload, true)
            . ' was ' . var_export($cell, true)
            . ', expected ' . var_export($escaped, true)
        );
    }
}

/**
 * An ordinary program id is still shown.
 */
function assertPlainProgramIdIsPrinted(): void
{
    $programId = 'KBCS-42';
    $postId = contributorSavesProgramId(contributorUser(), $programId);
    $cell = programIdCell($postId);
    if ($cell !== $programId) {
        recordFailure('Plain Program ID cell was ' . var_export($cell, true));
    }
}

/**
 * A blank Program ID stays the Unknown placeholder.
 */
function assertEmptyProgramIdPrintsUnknown(): void
{
    wp_set_current_user(contributorUser()->ID);
    $postId = wp_insert_post(
        array(
            'post_type' => 'programs',
            'post_status' => 'draft',
            'post_title' => 'Program without an id',
            'post_author' => get_current_user_id(),
        ),
        true
    );
    if (is_wp_error($postId)) {
        stopTest($postId->get_error_message());
    }

    $cell = programIdCell((int) $postId);
    if ($cell !== 'Unknown') {
        recordFailure('Empty Program ID cell was ' . var_export($cell, true));
    }
}

/**
 * Each row shows the Program ID stored on that program.
 */
function assertCellUsesTheListedProgram(): void
{
    $contributor = contributorUser();
    $firstId = contributorSavesProgramId($contributor, 'first-program-id');
    $secondId = contributorSavesProgramId($contributor, 'second-program-id');

    $firstCell = programIdCell($firstId);
    $secondCell = programIdCell($secondId);
    if ($firstCell !== 'first-program-id' || $secondCell !== 'second-program-id') {
        recordFailure(
            'Program ID cells were swapped or mixed: '
            . var_export($firstCell, true) . ' and ' . var_export($secondCell, true)
        );
    }
}

/**
 * Return the user for a role, creating them when this database does not have one.
 *
 * @param string $login Role login. Also used as the mailbox name.
 * @param string $role  WordPress role slug.
 */
function userWithRole(string $login, string $role): WP_User
{
    $user = get_user_by('login', $login);
    if ($user instanceof WP_User) {
        return $user;
    }

    $userId = wp_create_user($login, 'placeholder-password', $login . '@example.com');
    if (is_wp_error($userId)) {
        stopTest($userId->get_error_message());
    }
    $user = new WP_User($userId);
    $user->set_role($role);

    return $user;
}

/**
 * A subscriber is not allowed to create or edit a program.
 *
 * post-new.php and the programs REST route both check create_posts, which
 * maps to edit_posts. wp_insert_post() itself does not, so this calls those checks.
 */
function assertSubscriberCannotCreateProgram(): void
{
    $subscriber = userWithRole('program_id_subscriber', 'subscriber');
    $contributor = contributorUser();
    wp_set_current_user($contributor->ID);
    $canCreate = current_user_can(get_post_type_object('programs')->cap->create_posts);
    if (!$canCreate) {
        recordFailure('Contributor cannot create programs.');
    }

    wp_set_current_user($subscriber->ID);
    if (current_user_can(get_post_type_object('programs')->cap->create_posts)) {
        recordFailure('Subscriber can create programs.');
    }

    $request = new WP_REST_Request('POST', '/wp/v2/programs');
    $controller = new WP_REST_Posts_Controller('programs');
    $decision = $controller->create_item_permissions_check($request);
    if (!$decision instanceof WP_Error) {
        recordFailure('Subscriber passed the programs REST create check.');
    }
}

loadWordPressAdmin();
assertThemeIsReady();

assertProgramIdIsEscaped('<img src=x onerror=alert(1)>');
assertProgramIdIsEscaped('<script>alert(1)</script>');
assertPlainProgramIdIsPrinted();
assertEmptyProgramIdPrintsUnknown();
assertCellUsesTheListedProgram();
assertSubscriberCannotCreateProgram();

if ($failures !== array()) {
    fwrite(STDERR, count($failures) . " assertion(s) failed.\n");
    exit(1);
}

echo "All Program ID column assertions passed.\n";
exit(0);
