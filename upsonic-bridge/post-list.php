<?php
/** List every persistent post of the PowerPress-associated post types. */
if (!defined('ABSPATH')) exit;

function upsonic_bridge_post_list_statuses() {
    // Include custom non-internal statuses, plus the recoverable trash.
    return array_values(array_unique(array_merge(upsonic_bridge_statuses(), array_values(get_post_stati(array('internal' => false))))));
}

function upsonic_bridge_posts(WP_REST_Request $request) {
    if (!upsonic_bridge_powerpress_active()) return new WP_Error('upsonic_no_powerpress', 'PowerPress no está activo.', array('status' => 409));

    $types = array();
    foreach (upsonic_bridge_catalog() as $item) {
        $types[$item['post_type']][] = $item['feed_slug'];
    }
    $type = sanitize_key((string) $request->get_param('post_type'));
    if ($type !== '' && !isset($types[$type])) {
        return new WP_Error('upsonic_unknown_post_type', 'El CPT no está asociado a una configuración reconocida de PowerPress.', array('status' => 400));
    }
    $limit = min(100, max(1, absint($request->get_param('per_page') ?: 20)));
    $page = max(1, absint($request->get_param('page') ?: 1));
    $status = sanitize_key((string) $request->get_param('status'));
    if ($status === '') $status = 'all';
    $statuses = upsonic_bridge_post_list_statuses();
    if ($status !== 'all' && !in_array($status, $statuses, true)) return new WP_Error('upsonic_bad_status', 'Filtro de estado no permitido.', array('status' => 400));

    // Never query an empty post_type array (WP_Query could default to standard posts).
    $selected = $type !== '' ? array($type) : array_keys($types);
    $posts = array();
    $total = 0;
    $pages = 0;
    if ($selected) {
        $args = array('post_type' => $selected, 'post_status' => $status === 'all' ? $statuses : array($status),
            'posts_per_page' => $limit, 'paged' => $page, 'orderby' => array('date' => 'DESC', 'ID' => 'DESC'),
            'ignore_sticky_posts' => true, 'no_found_rows' => false);
        $search = sanitize_text_field((string) $request->get_param('search'));
        if ($search !== '') $args['s'] = $search;
        // Deliberately no enclosure/meta filter: this is the complete post inventory.
        $query = new WP_Query($args);
        $total = (int) $query->found_posts;
        $pages = (int) $query->max_num_pages;
        foreach ($query->posts as $post) {
            $configured = array_values(array_unique($types[$post->post_type]));
            $feeds = array();
            foreach ($configured as $feed) {
                $key = $feed === 'podcast' ? 'enclosure' : '_' . $feed . ':enclosure';
                if (metadata_exists('post', $post->ID, $key)) $feeds[] = $feed;
            }
            $primary = in_array('podcast', $feeds, true) ? 'podcast' : ($feeds[0] ?? null);
            $row = upsonic_bridge_episode_data($post, $primary ?: $configured[0]);
            $row['feed_slug'] = $primary;
            $row['feed_slugs'] = $feeds;
            $row['available_feeds'] = $configured;
            $row['is_episode'] = !empty($feeds);
            // A plain post is visible but cannot be written through the episode endpoints.
            $row['can_manage_episode'] = !empty($feeds);
            $row['can_restore'] = $row['can_restore'] && $row['can_manage_episode'];
            $posts[] = $row;
        }
    }
    return rest_ensure_response(array('ok' => true, 'version' => BOOSTSN_BRIDGE_VERSION, 'posts' => $posts,
        'total' => $total, 'pages' => $pages, 'page' => $page, 'per_page' => $limit,
        'has_more' => $page < $pages, 'next_page' => $page < $pages ? $page + 1 : null,
        'status' => $status, 'statuses' => $statuses, 'post_types' => $selected, 'timezone' => wp_timezone_string()));
}
