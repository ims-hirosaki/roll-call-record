<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 点呼記録の訂正履歴（wp_tenrec_history）
 * 追記だけを行い、更新・削除の処理は持たない。
 */
class TENREC_History {

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_HISTORY;
    }

    /**
     * @param array $before 変更前（項目名 => 値、または [ staff, entries ]）
     * @return bool
     */
    public static function add( $ymd, $rid, $action, $before, $after, $reason ) {
        global $wpdb;
        $user = wp_get_current_user();
        return (bool) $wpdb->insert( self::table(), array(
            'ymd'         => $ymd,
            'rid'         => $rid,
            'action'      => $action,
            'before_json' => wp_json_encode( $before ),
            'after_json'  => wp_json_encode( $after ),
            'reason'      => $reason,
            'user_id'     => (int) $user->ID,
            'user_name'   => (string) $user->display_name,
            'created_at'  => current_time( 'mysql' ),
        ) );
    }

    private static function format( $r ) {
        return array(
            'id'     => (int) $r['id'],
            'ymd'    => $r['ymd'],
            'rid'    => $r['rid'],
            'action' => $r['action'],
            'before' => json_decode( $r['before_json'], true ),
            'after'  => json_decode( $r['after_json'], true ),
            'reason' => $r['reason'],
            'user'   => $r['user_name'],
            'at'     => $r['created_at'],
        );
    }

    /** 1日分の履歴（新しい順） */
    public static function get_day( $ymd ) {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ymd = %s ORDER BY id DESC LIMIT 500", $ymd ), ARRAY_A );
        return array_map( array( __CLASS__, 'format' ), (array) $rows );
    }

    /** @return array|null */
    public static function get( $id ) {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
        return $row ? self::format( $row ) : null;
    }

    // ── AJAX ─────────────────────────────────────────────

    public static function ajax_get_day() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::get_day( TENREC_Ajax_Helper::ymd_param() ) );
    }
}
