<?php
// Real WordPress REST and cron smoke test. Never run against a production database.
if (getenv('UPSONIC_TEST_DB') !== 'upsonic_ci') throw new RuntimeException('Test database required.');
$root = rtrim($argv[1] ?? '', '/');
if (!$root || !is_file($root . '/wp-load.php')) throw new RuntimeException('WordPress test directory required.');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
if (($argv[2] ?? '') === 'install') {
    define('WP_INSTALLING', true);
    require $root . '/wp-load.php';
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    if (DB_NAME !== 'upsonic_ci') throw new RuntimeException('Wrong database.');
    wp_install('Upsonic Integration Tests', 'ciadmin', 'ci@example.test', false, '', 'ci-test-only-password');
    exit(0);
}
require $root . '/wp-load.php';
if (DB_NAME !== 'upsonic_ci') throw new RuntimeException('Wrong database.');
update_option('timezone_string', 'America/Santo_Domingo');
define('POWERPRESS_VERSION', 'test');
register_post_type('upsonic_test', array('public' => true, 'label' => 'Test podcast', 'supports' => array('title','editor','excerpt')));
register_post_type('unrelated_test', array('public' => true));
update_option('powerpress_posttype_upsonic_test', array('channel' => 'Test podcast'));
require dirname(__DIR__) . '/upsonic-bridge/upsonic-bridge.php';
$token = boostsn_bridge_make_token();
// Simulate the audio server; no network or live feed is needed.
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://93.184.216.34/') === 0) {
        return array('headers' => array('content-length' => '12345', 'content-type' => 'audio/mpeg'), 'body' => '',
            'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
    }
    return $pre;
}, 10, 3);
wp_set_current_user(0);

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function api($method, $route, $params = array(), $authenticated = true, $expected = 200) {
    global $token;
    $request = new WP_REST_Request($method, $route);
    if ($authenticated) $request->set_header('X-BoostSN-Token', $token);
    if ($method === 'GET') $request->set_query_params($params);
    else {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($params));
    }
    $response = rest_get_server()->dispatch($request);
    $body = $response->get_data();
    check($response->get_status() === $expected, $method . ' ' . $route . ': expected ' . $expected . ', got ' . $response->get_status() . ' ' . wp_json_encode($body));
    return $body;
}
$ns = '/upsonic/v1';
$gmt1 = gmdate('Y-m-d H:i:s', time() + 7200);
$gmt2 = gmdate('Y-m-d H:i:s', time() + 10800);
$local1 = get_date_from_gmt($gmt1);
$local2 = get_date_from_gmt($gmt2);
$payload = array('post_type' => 'upsonic_test', 'feed_slug' => 'channel', 'post_title' => 'Schedule test',
    'media_url' => 'https://93.184.216.34/test.mp3', 'post_status' => 'future', 'episode_number' => '12');

api('POST', $ns . '/episodes', $payload, true, 422);
api('POST', $ns . '/episodes', array_merge($payload, array('post_date_gmt' => '2000-01-01 12:00:00')), true, 422);
api('POST', $ns . '/episodes', array_merge($payload, array('post_date' => $local1, 'post_date_gmt' => $gmt2)), true, 422);
api('POST', $ns . '/episodes', array_merge($payload, array('post_date' => '2030-02-30 12:00:00')), true, 422);
api('POST', $ns . '/episodes', array_merge($payload, array('post_date' => $local1, 'media_url' => '')), true, 422);
$created = api('POST', $ns . '/episodes', array_merge($payload, array('post_date_gmt' => str_replace(' ', 'T', $gmt1) . '.000Z')));
$id = $created['post_id'];
check($created['post_status'] === 'future' && $created['post_date'] === $local1 && $created['post_date_gmt'] === $gmt1, 'Create must store normalized dates and future status.');
check(wp_next_scheduled('publish_future_post', array($id)) === strtotime($gmt1 . ' UTC'), 'WordPress must register the publication cron event.');
check(metadata_exists('post', $id, '_channel:enclosure'), 'PowerPress enclosure must exist.');
$episode = api('GET', $ns . '/episodes/' . $id, array('feed_slug' => 'channel'))['episode'];
check((int)$episode['episode_number'] === 12 && $episode['post_date_gmt'] === $gmt1, 'Episode readback.');
$route = $ns . '/episodes/' . $id;
$rescheduled = api('PATCH', $route, array('feed_slug' => 'channel', 'post_date' => $local2))['episode'];
check($rescheduled['post_status'] === 'future' && $rescheduled['post_date_gmt'] === $gmt2, 'Date-only patch must reschedule.');
check(wp_next_scheduled('publish_future_post', array($id)) === strtotime($gmt2 . ' UTC'), 'Cron must move to the new date.');
api('PATCH', $route, array('feed_slug' => 'channel', 'post_date_gmt' => '2000-01-01 00:00:00'), true, 422);
check(get_post($id)->post_date_gmt === $gmt2, 'Invalid patch must not change date.');
$draft = api('PATCH', $route, array('feed_slug' => 'channel', 'post_status' => 'draft'))['episode'];
check($draft['post_status'] === 'draft' && !wp_next_scheduled('publish_future_post', array($id)), 'Draft must cancel the cron event.');
$date_draft = api('PATCH', $route, array('feed_slug' => 'channel', 'post_date' => $local1))['episode'];
check($date_draft['post_date_gmt'] === $gmt1 && $date_draft['post_status'] === 'draft', 'Draft dates must be editable without publishing.');
api('PUT', $route, array('feed_slug' => 'channel', 'post_status' => 'future', 'post_date' => $local2, 'post_date_gmt' => $gmt2));
$published = api('PATCH', $route, array('feed_slug' => 'channel', 'post_status' => 'publish'))['episode'];
check($published['post_status'] === 'publish' && !wp_next_scheduled('publish_future_post', array($id)), 'Publishing now must cancel scheduling.');
// Exercise legacy creation, including scheduling and ordinary drafts.
$legacy = api('POST', '/boostsn/v1/draft', array_merge($payload, array('media_url' => 'https://93.184.216.34/legacy.mp3', 'post_date' => $local2)));
check($legacy['post_status'] === 'future' && $legacy['post_date_gmt'] === $gmt2, 'Legacy creation schedule.');
$ordinary = api('POST', $ns . '/episodes', array_merge($payload, array('media_url' => 'https://93.184.216.34/draft.mp3', 'post_status' => 'draft')));
check($ordinary['post_status'] === 'draft', 'Old draft creation still works.');

$plain = array();
foreach (array('publish', 'draft', 'private', 'pending', 'future', 'trash') as $state) {
    $postargs = array('post_type' => 'upsonic_test', 'post_title' => 'Plain ' . $state, 'post_status' => $state);
    if ($state === 'future') $postargs = array_merge($postargs, array('post_date' => $local2, 'post_date_gmt' => $gmt2));
    $plain[$state] = wp_insert_post($postargs, true);
    check(!is_wp_error($plain[$state]), 'Create inventory fixture.');
}
$unrelated = wp_insert_post(array('post_type' => 'unrelated_test', 'post_title' => 'Outside scope', 'post_status' => 'publish'), true);
$all = api('GET', $ns . '/posts', array('post_type' => 'upsonic_test', 'status' => 'all', 'per_page' => 100));
check($all['total'] === 9 && count($all['posts']) === 9, 'Inventory contains all six states and three episodes, without an enclosure filter.');
$by_id = array_column($all['posts'], null, 'post_id');
foreach ($plain as $state => $plain_id) {
    check(isset($by_id[$plain_id]) && $by_id[$plain_id]['post_status'] === $state, 'Missing ordinary ' . $state . ' post.');
    check(!$by_id[$plain_id]['is_episode'] && $by_id[$plain_id]['feed_slug'] === null && !$by_id[$plain_id]['can_manage_episode'], 'Ordinary post must not advertise episode writes.');
}
check($by_id[$id]['feed_slugs'] === array('channel') && $by_id[$id]['can_manage_episode'], 'Existing episode feed detection.');
$first = api('GET', $ns . '/posts', array('post_type' => 'upsonic_test', 'per_page' => 2, 'page' => 1));
$second = api('GET', $ns . '/posts', array('post_type' => 'upsonic_test', 'per_page' => 2, 'page' => 2));
check($first['total'] === 9 && $first['pages'] === 5 && $first['next_page'] === 2 && $first['has_more'], 'Pagination metadata.');
check(!array_intersect(array_column($first['posts'], 'post_id'), array_column($second['posts'], 'post_id')), 'Pages must not repeat rows.');
$filtered = api('GET', '/boostsn/v1/posts', array('post_type' => 'upsonic_test', 'status' => 'private'));
check($filtered['total'] === 1 && $filtered['posts'][0]['post_id'] === $plain['private'], 'Status filter and namespace compatibility.');
$full = api('GET', $ns . '/posts', array('per_page' => 100));
check(!in_array($unrelated, array_column($full['posts'], 'post_id'), true), 'Unrelated CPT must not be exposed.');
api('GET', $ns . '/posts', array('post_type' => 'unrelated_test'), true, 400);
api('GET', $ns . '/posts', array(), false, 401);
$episodes = api('GET', $ns . '/episodes', array('post_type' => 'upsonic_test', 'feed_slug' => 'channel', 'per_page' => 100));
check($episodes['total'] === 3 && count($episodes['episodes']) === 3, 'Existing per-feed endpoint must remain filtered.');
echo "Upsonic Bridge scheduling and inventory smoke tests passed.\n";
