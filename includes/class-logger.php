<?php
defined('ABSPATH') || exit;

/**
 * Logging system — stores sync/export operations in a custom DB table.
 */
class MSC_Logger {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** Create the log table on activation. */
    public static function create_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'msc_logs';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            level VARCHAR(10) NOT NULL DEFAULT 'info',
            context VARCHAR(50) NOT NULL DEFAULT 'general',
            message TEXT NOT NULL,
            details LONGTEXT,
            PRIMARY KEY (id),
            KEY idx_context (context),
            KEY idx_created (created_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Write a log entry.
     *
     * @param string $level   info|warning|error|debug
     * @param string $context import|export|api|brands|stock|order|general
     * @param string $message Human-readable message
     * @param mixed  $details Extra data (will be json_encoded)
     */
    public static function log($level, $context, $message, $details = null) {
        global $wpdb;

        $debug_mode = get_option('msc_debug_mode', 'no');
        if ($level === 'debug' && $debug_mode !== 'yes') {
            return;
        }

        $wpdb->insert(
            $wpdb->prefix . 'msc_logs',
            [
                'level'      => sanitize_key($level),
                'context'    => sanitize_key($context),
                'message'    => sanitize_text_field($message),
                'details'    => $details ? wp_json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                'created_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s']
        );

        // Trim old rows — keep last 2000
        self::trim();
    }

    public static function info($context, $message, $details = null) {
        self::log('info', $context, $message, $details);
    }

    public static function error($context, $message, $details = null) {
        self::log('error', $context, $message, $details);
    }

    public static function warning($context, $message, $details = null) {
        self::log('warning', $context, $message, $details);
    }

    public static function debug($context, $message, $details = null) {
        self::log('debug', $context, $message, $details);
    }

    /**
     * Retrieve logs.
     *
     * @param string $context Filter by context (empty = all).
     * @param int    $limit   Number of rows.
     * @param int    $offset  Offset.
     * @return array
     */
    public static function get_logs($context = '', $limit = 50, $offset = 0) {
        global $wpdb;
        $table = $wpdb->prefix . 'msc_logs';

        $where = '';
        $params = [];
        if ($context) {
            $where = 'WHERE context = %s';
            $params[] = $context;
        }
        $params[] = (int) $limit;
        $params[] = (int) $offset;

        return $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", ...$params),
            ARRAY_A
        );
    }

    /** Keep table within 2000 rows. */
    private static function trim() {
        global $wpdb;
        $table = $wpdb->prefix . 'msc_logs';
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        if ($count > 2000) {
            $delete = $count - 2000;
            $wpdb->query("DELETE FROM {$table} ORDER BY id ASC LIMIT {$delete}");
        }
    }

    /** Clear all logs. */
    public static function clear($context = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'msc_logs';
        if ($context) {
            $wpdb->delete($table, ['context' => $context], ['%s']);
        } else {
            $wpdb->query("TRUNCATE TABLE {$table}");
        }
    }
}
