<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database schema, activation and upgrades.
 */
final class AISRM_Install {

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'aisrm_' . $name;
    }

    public static function activate() {
        self::install_tables();
        self::migrate_v1_settings();
        AISRM_Roles::install();
        AISRM_Cron::schedule_all();
        add_option('aisrm_installed_at', time(), '', false);
    }

    public static function deactivate() {
        AISRM_Cron::unschedule_all();
    }

    public static function maybe_upgrade() {
        if (get_option('aisrm_db_version') !== AISRM_DB_VERSION) {
            self::install_tables();
            self::migrate_v1_settings();
            AISRM_Cron::schedule_all();
        }
    }

    /**
     * v1.0.0 kept the OpenAI key in plain text inside aisrm_settings. Move it to the encrypted store.
     */
    private static function migrate_v1_settings() {
        $old = get_option('aisrm_settings', []);
        if (is_array($old) && !empty($old['api_key'])) {
            AISRM_Settings::set_secret('openai_key', $old['api_key']);
            unset($old['api_key']);
            update_option('aisrm_settings', $old, false);
        }
    }

    public static function install_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();

        $sql = [];
        $sql[] = 'CREATE TABLE ' . self::table('changes') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            object_type varchar(20) NOT NULL DEFAULT 'post',
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            field varchar(64) NOT NULL,
            before_value longtext NULL,
            after_value longtext NULL,
            before_hash char(32) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            source varchar(30) NOT NULL DEFAULT 'manual',
            note text NULL,
            applied_at datetime NULL,
            applied_by bigint(20) unsigned NULL,
            rolled_back_at datetime NULL,
            rolled_back_by bigint(20) unsigned NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY object (object_type,object_id)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('log') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            channel varchar(20) NOT NULL DEFAULT 'admin',
            action varchar(80) NOT NULL,
            status varchar(10) NOT NULL DEFAULT 'ok',
            message text NULL,
            cost decimal(12,6) NOT NULL DEFAULT 0,
            tokens_in int(10) unsigned NOT NULL DEFAULT 0,
            tokens_out int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY channel_date (channel,created_at)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('keywords') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            keyword varchar(190) NOT NULL,
            target_url varchar(255) NOT NULL DEFAULT '',
            location_code int(10) unsigned NOT NULL DEFAULT 0,
            language_code varchar(10) NOT NULL DEFAULT '',
            search_volume int(10) unsigned NULL,
            difficulty tinyint(3) unsigned NULL,
            cpc decimal(10,2) NULL,
            intent varchar(20) NULL,
            metrics_at datetime NULL,
            tracked tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            last_checked datetime NULL,
            last_position smallint(5) unsigned NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY kw (keyword,location_code,language_code)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('rank_history') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            keyword_id bigint(20) unsigned NOT NULL,
            checked_at datetime NOT NULL,
            position smallint(5) unsigned NULL,
            url varchar(255) NOT NULL DEFAULT '',
            source varchar(20) NOT NULL DEFAULT 'dataforseo',
            PRIMARY KEY  (id),
            KEY kw_date (keyword_id,checked_at)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('crawl') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            run_id varchar(20) NOT NULL,
            url varchar(255) NOT NULL,
            url_hash char(32) NOT NULL,
            state varchar(10) NOT NULL DEFAULT 'queued',
            depth tinyint(3) unsigned NOT NULL DEFAULT 0,
            status_code smallint(5) unsigned NULL,
            final_url varchar(255) NULL,
            redirect_chain text NULL,
            canonical varchar(255) NULL,
            robots varchar(100) NULL,
            title varchar(255) NULL,
            meta_description text NULL,
            h1_count tinyint(3) unsigned NULL,
            word_count int(10) unsigned NULL,
            load_ms int(10) unsigned NULL,
            internal_links text NULL,
            issues text NULL,
            crawled_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY run_url (run_id,url_hash),
            KEY run_state (run_id,state)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('snapshots') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source varchar(20) NOT NULL,
            snap_date date NOT NULL,
            data longtext NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY source_date (source,snap_date)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('ai_history') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            task varchar(40) NOT NULL,
            model varchar(60) NOT NULL,
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            response longtext NULL,
            cost decimal(12,6) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY task (task,created_at)
        ) $c;";

        foreach ($sql as $q) {
            dbDelta($q);
        }
        update_option('aisrm_db_version', AISRM_DB_VERSION, true);
    }
}
