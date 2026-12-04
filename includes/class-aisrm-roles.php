<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Capabilities and roles:
 *  - aisrm_view_reports : dashboard + reports (read-only; given to the "SEO Client" role)
 *  - aisrm_manage_seo   : all SEO tools and the approval queue ("SEO Editor" role)
 *  - manage_options     : settings, API keys, Google connection (administrators only)
 */
final class AISRM_Roles {

    const VIEW   = 'aisrm_view_reports';
    const MANAGE = 'aisrm_manage_seo';

    public static function install() {
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap(self::VIEW);
            $admin->add_cap(self::MANAGE);
        }
        $editor = get_role('editor');
        $base   = $editor ? $editor->capabilities : ['read' => true, 'edit_posts' => true];
        if (!get_role('aisrm_seo_editor')) {
            add_role('aisrm_seo_editor', 'SEO Editor', array_merge($base, [self::VIEW => true, self::MANAGE => true]));
        }
        if (!get_role('aisrm_client')) {
            add_role('aisrm_client', 'SEO Client (read-only reports)', ['read' => true, self::VIEW => true]);
        }
        update_option('aisrm_roles_version', AISRM_VERSION, true);
    }

    public static function remove() {
        remove_role('aisrm_seo_editor');
        remove_role('aisrm_client');
        foreach (['administrator', 'editor'] as $r) {
            $role = get_role($r);
            if ($role) {
                $role->remove_cap(self::VIEW);
                $role->remove_cap(self::MANAGE);
            }
        }
    }

    public static function can_view() {
        return current_user_can(self::VIEW) || current_user_can(AISRM_CAP);
    }

    public static function can_manage() {
        return current_user_can(self::MANAGE) || current_user_can(AISRM_CAP);
    }
}
