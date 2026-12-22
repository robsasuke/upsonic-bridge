<?php
/** Date normalization for the native WordPress publication scheduler. */
if (!defined('ABSPATH')) exit;

function upsonic_bridge_date_error($message) {
    return new WP_Error('upsonic_invalid_date', $message, array('status' => 422));
}

/**
 * Accept MySQL dates and ISO 8601, with optional offset and fractional seconds.
 * A timezone-free input is interpreted in the timezone of its field.
 */
function upsonic_bridge_parse_date($value, DateTimeZone $timezone) {
    if (!is_string($value) || !preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})?$/D', trim($value), $m)) {
        return upsonic_bridge_date_error('Fecha no válida. Utiliza YYYY-MM-DD HH:MM:SS o ISO 8601.');
    }
    $wall = $m[1] . ' ' . $m[2] . ':' . (!empty($m[3]) ? $m[3] : '00');
    $offset = $m[4] ?? '';
    if ($offset !== '') {
        if ($offset !== 'Z' && !preg_match('/^[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00)$/D', $offset)) {
            return upsonic_bridge_date_error('Desplazamiento de zona horaria no válido.');
        }
        $timezone = new DateTimeZone($offset === 'Z' ? 'UTC' : $offset);
    }
    if ((int) substr($wall, 0, 4) < 1000) return upsonic_bridge_date_error('Año fuera del rango válido.');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $timezone);
    if (!$date || $date->format('Y-m-d H:i:s') !== $wall) {
        return upsonic_bridge_date_error('La fecha u hora indicada no existe.');
    }
    return $date;
}

function upsonic_bridge_assert_future($gmt) {
    $date = upsonic_bridge_parse_date($gmt, new DateTimeZone('UTC'));
    if (is_wp_error($date)) return $date;
    // WordPress publishes instead of scheduling when less than a minute remains.
    // Allow a small safety margin for processing and database writes.
    if ($date->getTimestamp() < time() + 65) {
        return new WP_Error('upsonic_future_date_required', 'La fecha de programación debe estar al menos 65 segundos en el futuro.', array('status' => 422));
    }
    return true;
}

/** Resolve status and both WordPress date fields without writing anything. */
function upsonic_bridge_prepare_dates(array $data, $status, $post = null) {
    $site = wp_timezone();
    $utc = new DateTimeZone('UTC');
    $has_local = array_key_exists('post_date', $data);
    $has_gmt = array_key_exists('post_date_gmt', $data);
    $date = null;

    if ($has_local) {
        $date = upsonic_bridge_parse_date($data['post_date'], $site);
        if (is_wp_error($date)) return $date;
    }
    if ($has_gmt) {
        $gmt = upsonic_bridge_parse_date($data['post_date_gmt'], $utc);
        if (is_wp_error($gmt)) return $gmt;
        if ($date && $date->getTimestamp() !== $gmt->getTimestamp()) {
            return upsonic_bridge_date_error('post_date y post_date_gmt no representan el mismo instante.');
        }
        $date = $gmt;
    }

    if (!$date && $status === 'future') {
        if (!$post) return upsonic_bridge_date_error('Para programar se requiere post_date o post_date_gmt.');
        $value = !empty($post->post_date_gmt) && $post->post_date_gmt !== '0000-00-00 00:00:00'
            ? $post->post_date_gmt : $post->post_date;
        $timezone = $value === $post->post_date_gmt ? $utc : $site;
        $date = upsonic_bridge_parse_date($value, $timezone);
        if (is_wp_error($date)) return $date;
    }
    // Publishing a previously scheduled entry without a replacement date means now.
    if (!$date && $status === 'publish' && $post && array_key_exists('post_status', $data)) {
        $stored = $post->post_date_gmt;
        if ($post->post_status === 'future' || ($stored !== '0000-00-00 00:00:00' && strtotime($stored . ' UTC') > time())) {
            $date = new DateTimeImmutable('now', $utc);
        }
    }

    $fields = array();
    if ($date) {
        $fields = array('post_date' => $date->setTimezone($site)->format('Y-m-d H:i:s'),
            'post_date_gmt' => $date->setTimezone($utc)->format('Y-m-d H:i:s'), 'edit_date' => true);
        // Mirror the native WordPress transition if publish is requested with a future date.
        if ($status === 'publish' && $date->getTimestamp() >= time() + MINUTE_IN_SECONDS) $status = 'future';
        if ($status === 'future') {
            $valid = upsonic_bridge_assert_future($fields['post_date_gmt']);
            if (is_wp_error($valid)) return $valid;
            // WP schedules using the local date; reject ambiguous wall times if WP
            // would derive a different instant (e.g. a DST fall-back transition).
            if (get_gmt_from_date($fields['post_date']) !== $fields['post_date_gmt']) {
                return upsonic_bridge_date_error('La hora local es ambigua en la zona horaria de WordPress. Elige otra hora.');
            }
        }
    }
    return array('status' => $status, 'fields' => $fields);
}
