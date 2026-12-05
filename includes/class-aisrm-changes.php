<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.

/**
 * Change queue: every SEO change goes through propose → (approve) → apply, keeps the before/after
 * values and can be rolled back. Nothing is overwritten if the field was edited by someone else
 * after the proposal was made (unless the user explicitly forces it).
 */
final class AISRM_Changes {

    /** field => [object_type, storage, label] */
    public static function fields() {
        return [
            'rank_math_title'         => ['post', 'meta', 'SEO title'],
            'rank_math_description'   => ['post', 'meta', 'Meta description'],
            'rank_math_focus_keyword' => ['post', 'meta', 'Focus keyword'],
            'rank_math_canonical_url' => ['post', 'meta', 'Canonical URL'],
            'rank_math_robots'        => ['post', 'meta', 'Robots meta'],
            '_aisrm_schema'           => ['post', 'meta', 'AI schema JSON-LD'],
            '_wp_attachment_image_alt' => ['post', 'meta', 'Image ALT'],
            'post_content'            => ['post', 'column', 'Content'],
            'post_excerpt'            => ['post', 'column', 'Excerpt / short description'],
            'term:rank_math_title'    => ['term', 'meta', 'Term SEO title'],
            'term:rank_math_description' => ['term', 'meta', 'Term meta description'],
            'term:description'        => ['term', 'column', 'Term description'],
        ];
    }

    public static function read($object_type, $object_id, $field) {
        $def = self::fields()[$field] ?? null;
        if (!$def || $def[0] !== $object_type) {
            return new WP_Error('aisrm_field', 'Unsupported field.');
        }
        $name = strpos($field, 'term:') === 0 ? substr($field, 5) : $field;
        if ($object_type === 'term') {
            if ($def[1] === 'column') {
                $t = get_term($object_id);
                return ($t && !is_wp_error($t)) ? (string) $t->description : '';
            }
            return self::normalise(get_term_meta($object_id, $name, true));
        }
        if ($def[1] === 'column') {
            return (string) get_post_field($name, $object_id, 'raw');
        }
        return self::normalise(get_post_meta($object_id, $name, true));
    }

    private static function normalise($v) {
        return is_array($v) ? wp_json_encode(array_values($v)) : (string) $v;
    }

    private static function write($object_type, $object_id, $field, $value) {
        $def  = self::fields()[$field];
        $name = strpos($field, 'term:') === 0 ? substr($field, 5) : $field;
        if ($object_type === 'term') {
            if ($def[1] === 'column') {
                $t = get_term($object_id);
                $r = $t && !is_wp_error($t) ? wp_update_term($object_id, $t->taxonomy, ['description' => $value]) : new WP_Error('aisrm_term', 'Term not found.');
                return is_wp_error($r) ? $r : true;
            }
            return $value === '' ? delete_term_meta($object_id, $name) || true : (update_term_meta($object_id, $name, wp_slash($value)) !== false);
        }
        if ($def[1] === 'column') {
            $r = wp_update_post(['ID' => $object_id, $name => $value], true);
            return is_wp_error($r) ? $r : true;
        }
        if ($name === 'rank_math_robots') {
            $arr = json_decode($value, true);
            $value = is_array($arr) ? array_values(array_map('sanitize_key', $arr)) : [];
        }
        if ($value === '' || $value === []) {
            delete_post_meta($object_id, $name);
            return true;
        }
        update_post_meta($object_id, $name, wp_slash($value));
        return true;
    }

    public static function sanitize_value($field, $value) {
        $value = (string) $value;
        switch ($field) {
            case 'post_content':
            case 'term:description':
                return current_user_can('unfiltered_html') ? $value : wp_kses_post($value);
            case 'post_excerpt':
                return wp_kses_post($value);
            case 'rank_math_canonical_url':
                return esc_url_raw($value);
            case '_aisrm_schema':
                $d = json_decode($value, true);
                return is_array($d) ? (string) wp_json_encode(AISRM_Schema::sanitize($d)) : '';
            case 'rank_math_robots':
                $d = json_decode($value, true);
                return is_array($d) ? wp_json_encode(array_values(array_intersect($d, ['index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex']))) : '[]';
            case 'rank_math_title':
            case 'term:rank_math_title':
                return mb_substr(sanitize_text_field($value), 0, 90);
            case 'rank_math_description':
            case 'term:rank_math_description':
                return mb_substr(sanitize_textarea_field($value), 0, 200);
            default:
                return sanitize_text_field($value);
        }
    }

    /** Whether the current user may see and act on this change record (needs edit rights on the object). */
    public static function user_can($c) {
        return is_object($c) && self::can_edit($c->object_type, (int) $c->object_id);
    }

    /** Filter change records down to the ones the current user may see. */
    public static function visible($rows) {
        return array_values(array_filter((array) $rows, [__CLASS__, 'user_can']));
    }

    private static function can_edit($object_type, $object_id) {
        if ($object_type === 'term') {
            return current_user_can('edit_term', $object_id) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
        }
        return current_user_can('edit_post', $object_id) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
    }

    public static function propose($object_type, $object_id, $field, $after, $source = 'manual', $note = '') {
        global $wpdb;
        $object_id = (int) $object_id;
        if (!isset(self::fields()[$field])) {
            return new WP_Error('aisrm_field', 'Unsupported field.');
        }
        if (!self::can_edit($object_type, $object_id)) {
            return new WP_Error('aisrm_perm', 'You are not allowed to edit this item.');
        }
        $before = self::read($object_type, $object_id, $field);
        if (is_wp_error($before)) {
            return $before;
        }
        $after = self::sanitize_value($field, $after);
        if ($after === $before) {
            return new WP_Error('aisrm_same', 'The proposed value is identical to the current value.');
        }
        // Replace an older pending proposal for the same field instead of piling up duplicates.
        $wpdb->query($wpdb->prepare(
            'UPDATE %i' . " SET status = 'superseded' WHERE status = 'pending' AND object_type = %s AND object_id = %d AND field = %s", AISRM_Install::table('changes'),
            $object_type, $object_id, $field
        ));
        $wpdb->insert(AISRM_Install::table('changes'), [
            'created_at'   => current_time('mysql', true),
            'created_by'   => get_current_user_id(),
            'object_type'  => $object_type,
            'object_id'    => $object_id,
            'field'        => $field,
            'before_value' => $before,
            'after_value'  => $after,
            'before_hash'  => md5($before),
            'status'       => 'pending',
            'source'       => sanitize_key($source),
            'note'         => sanitize_textarea_field($note),
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function get($id) {
        global $wpdb;
        if (!is_numeric($id)) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', AISRM_Install::table('changes'), $id));
    }

    public static function apply($id, $force = false) {
        global $wpdb;
        $c = self::get($id);
        if (!$c || $c->status !== 'pending') {
            return new WP_Error('aisrm_change', 'Change not found or not pending.');
        }
        if (!self::can_edit($c->object_type, $c->object_id)) {
            return new WP_Error('aisrm_perm', 'You are not allowed to edit this item.');
        }
        $current = self::read($c->object_type, (int) $c->object_id, $c->field);
        if (!$force && md5((string) $current) !== $c->before_hash) {
            return new WP_Error('aisrm_conflict', 'This field was changed after the proposal was created. Review the current value and apply again with "force", or reject it.');
        }
        // Store the real "before" at apply time so rollback restores exactly what was replaced.
        $r = self::write($c->object_type, (int) $c->object_id, $c->field, $c->after_value);
        if (is_wp_error($r)) {
            return $r;
        }
        $wpdb->update(AISRM_Install::table('changes'), [
            'status'       => 'applied',
            'before_value' => $current,
            'applied_at'   => current_time('mysql', true),
            'applied_by'   => get_current_user_id(),
        ], ['id' => $c->id]);
        AISRM_Log::add('admin', 'change_applied', sprintf('#%d %s on %s %d', $c->id, $c->field, $c->object_type, $c->object_id));
        do_action('aisrm_change_applied', $c);
        return true;
    }

    public static function reject($id) {
        global $wpdb;
        $c = self::get($id);
        if (!$c || $c->status !== 'pending') {
            return new WP_Error('aisrm_change', 'Change not found or not pending.');
        }
        if (!self::can_edit($c->object_type, (int) $c->object_id)) {
            return new WP_Error('aisrm_perm', 'You are not allowed to edit this item.');
        }
        $wpdb->update(AISRM_Install::table('changes'), ['status' => 'rejected'], ['id' => $c->id]);
        AISRM_Log::add('admin', 'change_rejected', sprintf('#%d %s', $c->id, $c->field));
        return true;
    }

    public static function rollback($id, $force = false) {
        global $wpdb;
        $c = self::get($id);
        if (!$c || $c->status !== 'applied') {
            return new WP_Error('aisrm_change', 'Only applied changes can be rolled back.');
        }
        if (!self::can_edit($c->object_type, $c->object_id)) {
            return new WP_Error('aisrm_perm', 'You are not allowed to edit this item.');
        }
        $current = self::read($c->object_type, (int) $c->object_id, $c->field);
        if (!$force && (string) $current !== (string) $c->after_value) {
            return new WP_Error('aisrm_conflict', 'The field has been edited since this change was applied. Rolling back would discard those edits; use "force" to do it anyway.');
        }
        $r = self::write($c->object_type, (int) $c->object_id, $c->field, (string) $c->before_value);
        if (is_wp_error($r)) {
            return $r;
        }
        $wpdb->update(AISRM_Install::table('changes'), [
            'status'         => 'rolled_back',
            'rolled_back_at' => current_time('mysql', true),
            'rolled_back_by' => get_current_user_id(),
        ], ['id' => $c->id]);
        AISRM_Log::add('admin', 'change_rolled_back', sprintf('#%d %s on %s %d', $c->id, $c->field, $c->object_type, $c->object_id));
        return true;
    }

    /** Propose + apply in one step (used when the user edits and approves in the UI directly). */
    public static function apply_now($object_type, $object_id, $field, $value, $source = 'manual', $note = '') {
        $id = self::propose($object_type, $object_id, $field, $value, $source, $note);
        if (is_wp_error($id)) {
            return $id->get_error_code() === 'aisrm_same' ? true : $id;
        }
        return self::apply($id);
    }

    public static function query($status = 'pending', $limit = 50, $offset = 0) {
        global $wpdb;
        $t = AISRM_Install::table('changes');
        if ($status === 'all') {
            return $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d", $t, $limit, $offset));
        }
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", $t, $status, $limit, $offset));
    }

    public static function counts() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) n FROM %i GROUP BY status', AISRM_Install::table('changes')), OBJECT_K);
        $out  = [];
        foreach ($rows as $k => $r) {
            $out[$k] = (int) $r->n;
        }
        return $out;
    }

    public static function object_label($c) {
        if ($c->object_type === 'term') {
            $t = get_term((int) $c->object_id);
            return $t && !is_wp_error($t) ? $t->name . ' (' . $t->taxonomy . ')' : '#' . $c->object_id;
        }
        $title = get_the_title((int) $c->object_id);
        return $title !== '' ? $title : '#' . $c->object_id;
    }
}
