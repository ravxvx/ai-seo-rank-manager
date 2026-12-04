<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * Image intelligence: full media audit (missing ALT, heavy files, oversized dimensions, weak file names,
 * legacy formats), ALT/file-name recommendations and lossy re-compression with backup + restore.
 */
final class AISRM_Images {

    const HEAVY_BYTES = 300 * KB_IN_BYTES;
    const MAX_WIDTH   = 2560;

    private static function fs() {
        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        return $wp_filesystem;
    }

    public static function weak_filename($file) {
        $name = strtolower(pathinfo((string) $file, PATHINFO_FILENAME));
        $name = preg_replace('/-(\d+x\d+|scaled|rotated|e\d+)$/', '', $name);
        return (bool) preg_match('/^(img|dsc|dscn|dcim|pxl|photo|image|screenshot|screen-shot|zrzut|whatsapp|unnamed|untitled|download|pexels|unsplash)[-_ ]?[\w-]*\d|^[0-9a-f-]{16,}$|^\d+$|^[a-z]?\d{6,}/', $name);
    }

    /**
     * Audit a page of images. Uses one SQL query for ALT + metadata; file sizes come from attachment
     * metadata (filesize, WP 6.0+) and only fall back to disk when missing.
     */
    public static function audit($page = 1, $per_page = 100, $filter = '') {
        global $wpdb;
        $offset = max(0, ($page - 1) * $per_page);
        $rows   = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, p.post_mime_type, p.post_parent,
                    alt.meta_value AS alt, meta.meta_value AS meta, file.meta_value AS file
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} alt ON alt.post_id = p.ID AND alt.meta_key = '_wp_attachment_image_alt'
             LEFT JOIN {$wpdb->postmeta} meta ON meta.post_id = p.ID AND meta.meta_key = '_wp_attachment_metadata'
             LEFT JOIN {$wpdb->postmeta} file ON file.post_id = p.ID AND file.meta_key = '_wp_attached_file'
             WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
             ORDER BY p.ID DESC LIMIT %d OFFSET %d",
            'image/%', $per_page, $offset
        ));
        $total  = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s", 'image/%'));
        $upload = wp_get_upload_dir();
        $items  = [];
        foreach ($rows as $r) {
            $meta  = maybe_unserialize($r->meta);
            $size  = is_array($meta) && !empty($meta['filesize']) ? (int) $meta['filesize'] : 0;
            $path  = $r->file ? trailingslashit($upload['basedir']) . $r->file : '';
            if (!$size && $path && file_exists($path)) {
                $size = (int) filesize($path);
            }
            $issues = [];
            if (trim((string) $r->alt) === '') {
                $issues[] = 'missing_alt';
            }
            if ($size > self::HEAVY_BYTES) {
                $issues[] = 'heavy';
            }
            if (is_array($meta) && !empty($meta['width']) && (int) $meta['width'] > self::MAX_WIDTH) {
                $issues[] = 'oversized';
            }
            if (self::weak_filename($r->file)) {
                $issues[] = 'weak_filename';
            }
            if (in_array($r->post_mime_type, ['image/jpeg', 'image/png'], true) && $size > 150 * KB_IN_BYTES) {
                $issues[] = 'legacy_format';
            }
            if ($filter && !in_array($filter, $issues, true)) {
                continue;
            }
            $items[] = [
                'id'       => (int) $r->ID,
                'title'    => $r->post_title,
                'file'     => basename((string) $r->file),
                'mime'     => $r->post_mime_type,
                'alt'      => (string) $r->alt,
                'bytes'    => $size,
                'width'    => is_array($meta) ? (int) ($meta['width'] ?? 0) : 0,
                'height'   => is_array($meta) ? (int) ($meta['height'] ?? 0) : 0,
                'issues'   => $issues,
                'backup'   => (bool) get_post_meta($r->ID, '_aisrm_backup', true),
            ];
        }
        return ['total' => $total, 'page' => $page, 'per_page' => $per_page, 'items' => $items];
    }

    /** Totals across the whole library (cached for 1 hour). */
    public static function summary() {
        $c = get_transient('aisrm_img_summary');
        if (is_array($c)) {
            return $c;
        }
        global $wpdb;
        $total  = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s", 'image/%'));
        $no_alt = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND (m.meta_value IS NULL OR m.meta_value = '')");
        $s = ['total' => $total, 'missing_alt' => $no_alt];
        set_transient('aisrm_img_summary', $s, HOUR_IN_SECONDS);
        return $s;
    }

    /**
     * Re-compress the original file (quality 82, max width 2560) after copying it to a backup folder.
     * Thumbnails are regenerated. Use restore() to undo.
     */
    public static function compress($id, $quality = 82) {
        if (!wp_attachment_is_image($id) || !current_user_can('edit_post', $id)) {
            return new WP_Error('aisrm_img', 'Image not found or permission denied.');
        }
        $file = get_attached_file($id);
        if (!$file || !file_exists($file)) {
            return new WP_Error('aisrm_img', 'Original file is missing on disk.');
        }
        $mime = get_post_mime_type($id);
        if (!in_array($mime, ['image/jpeg', 'image/webp', 'image/png'], true)) {
            return new WP_Error('aisrm_img', 'Only JPEG, PNG and WebP can be compressed.');
        }
        $before = (int) filesize($file);
        $upload = wp_get_upload_dir();
        $bdir   = trailingslashit($upload['basedir']) . 'aisrm-backups/' . $id;
        if (!get_post_meta($id, '_aisrm_backup', true)) {
            if (!wp_mkdir_p($bdir)) {
                return new WP_Error('aisrm_img', 'Could not create backup folder.');
            }
            if (!file_exists(dirname($bdir) . '/index.php')) {
                self::fs()->put_contents(dirname($bdir) . '/index.php', "<?php // Silence is golden.\n");
            }
            $backup = $bdir . '/' . basename($file);
            if (!self::fs()->copy($file, $backup, true)) {
                return new WP_Error('aisrm_img', 'Could not back up the original file.');
            }
            update_post_meta($id, '_aisrm_backup', $backup);
        }
        $ed = wp_get_image_editor($file);
        if (is_wp_error($ed)) {
            return $ed;
        }
        $size = $ed->get_size();
        if (!empty($size['width']) && $size['width'] > self::MAX_WIDTH) {
            $ed->resize(self::MAX_WIDTH, null);
        }
        $ed->set_quality($quality);
        $tmp   = $file . '.aisrm-tmp';
        $saved = $ed->save($tmp, $mime);
        if (is_wp_error($saved)) {
            return $saved;
        }
        clearstatcache();
        $after = (int) filesize($saved['path']);
        if ($after >= $before) {
            wp_delete_file($saved['path']);
            return ['before' => $before, 'after' => $before, 'saved' => 0, 'message' => 'Already optimised – the file was not changed.'];
        }
        if (!self::fs()->move($saved['path'], $file, true)) {
            wp_delete_file($saved['path']);
            return new WP_Error('aisrm_img', 'Could not replace the original file.');
        }
        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
        delete_transient('aisrm_img_summary');
        AISRM_Log::add('admin', 'image_compressed', sprintf('#%d %d → %d bytes', $id, $before, $after));
        return ['before' => $before, 'after' => $after, 'saved' => $before - $after, 'message' => 'Compressed. The original is kept as a backup.'];
    }

    public static function restore($id) {
        if (!current_user_can('edit_post', $id)) {
            return new WP_Error('aisrm_img', 'Permission denied.');
        }
        $backup = (string) get_post_meta($id, '_aisrm_backup', true);
        $file   = get_attached_file($id);
        if (!$backup || !file_exists($backup) || !$file) {
            return new WP_Error('aisrm_img', 'No backup found for this image.');
        }
        if (!self::fs()->copy($backup, $file, true)) {
            return new WP_Error('aisrm_img', 'Could not restore the original file.');
        }
        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
        wp_delete_file($backup);
        self::fs()->rmdir(dirname($backup));
        delete_post_meta($id, '_aisrm_backup');
        AISRM_Log::add('admin', 'image_restored', '#' . $id);
        return true;
    }
}
