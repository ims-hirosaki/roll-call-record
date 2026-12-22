<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 日毎点呼記録（wp_tenrec_daily）
 *
 * 1日1行。運行記録（車番・運転者・7回分の点呼・指示事項）は entries 列に JSON 配列で保存する。
 * entries の形式は attendance-manager も読み取っているため変更しないこと。
 */
class TENREC_Daily {

    /** 点呼執行者の列 */
    const STAFF_FIELDS = array( 'supervisor', 'manager', 'manager2', 'helper', 'helper2' );

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_DAILY;
    }

    private static function is_ymd( $ymd ) {
        return (bool) preg_match( '/^\d{8}$/', (string) $ymd );
    }

    private static function format_row( $row ) {
        $day = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            $day[ $f ] = (string) $row[ $f ];
        }
        $entries        = json_decode( $row['entries'], true );
        $day['entries'] = is_array( $entries ) ? $entries : array();
        return $day;
    }

    /**
     * 期間内の日次記録を取得する。
     *
     * @return array [ 'YYYYMMDD' => [ supervisor, manager, manager2, helper, helper2, entries ] ]
     */
    public static function get_range( $from, $to ) {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT ymd, supervisor, manager, manager2, helper, helper2, entries FROM {$table} WHERE ymd BETWEEN %s AND %s ORDER BY ymd",
            $from, $to
        ), ARRAY_A );

        $result = array();
        foreach ( (array) $rows as $row ) {
            $result[ $row['ymd'] ] = self::format_row( $row );
        }
        return $result;
    }

    /**
     * 1日分を取得する。なければ null。
     */
    public static function get_one( $ymd ) {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT supervisor, manager, manager2, helper, helper2, entries FROM {$table} WHERE ymd = %s",
            $ymd
        ), ARRAY_A );
        return $row ? self::format_row( $row ) : null;
    }

    /**
     * 1日分を保存する（あれば丸ごと上書き）。
     */
    public static function save( $ymd, $staff, $entries ) {
        global $wpdb;
        $table = self::table();
        $json  = wp_json_encode( $entries );

        $values = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            $values[ $f ] = isset( $staff[ $f ] ) ? $staff[ $f ] : '';
        }

        return $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (ymd, supervisor, manager, manager2, helper, helper2, entries)
             VALUES (%s, %s, %s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE supervisor=%s, manager=%s, manager2=%s, helper=%s, helper2=%s, entries=%s",
            $ymd, $values['supervisor'], $values['manager'], $values['manager2'], $values['helper'], $values['helper2'], $json,
            $values['supervisor'], $values['manager'], $values['manager2'], $values['helper'], $values['helper2'], $json
        ) );
    }

    public static function delete( $ymd ) {
        global $wpdb;
        return $wpdb->delete( self::table(), array( 'ymd' => $ymd ) );
    }

    /**
     * 運行記録（entries）を無害化する。
     * キー名はそのまま（英数字と _ のみ許可）、値は文字列として sanitize_text_field を通す。
     */
    public static function sanitize_entries( $entries ) {
        $clean = array();
        foreach ( (array) $entries as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $row = array();
            foreach ( $entry as $key => $value ) {
                if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $key ) ) {
                    continue;
                }
                $row[ $key ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
            }
            $clean[] = $row;
        }
        return $clean;
    }

    // ── AJAX ─────────────────────────────────────────────

    /** 期間の日次記録を取得 */
    public static function ajax_get_range() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        $from = TENREC_Ajax_Helper::text_param( 'from', '00000000' );
        $to   = TENREC_Ajax_Helper::text_param( 'to', '99999999' );
        if ( ! self::is_ymd( $from ) || ! self::is_ymd( $to ) ) {
            wp_send_json_error( array( 'message' => '日付形式が不正です(YYYYMMDD)' ) );
        }
        wp_send_json_success( (object) self::get_range( $from, $to ) );
    }

    /** 1日分を取得（前日コピー用） */
    public static function ajax_get_one() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        $ymd = TENREC_Ajax_Helper::text_param( 'ymd' );
        if ( ! self::is_ymd( $ymd ) ) {
            wp_send_json_error( array( 'message' => '日付形式が不正です(YYYYMMDD)' ) );
        }
        wp_send_json_success( self::get_one( $ymd ) );
    }

    /** 1日分を保存 */
    public static function ajax_save() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ymd = TENREC_Ajax_Helper::text_param( 'ymd' );
        if ( ! self::is_ymd( $ymd ) ) {
            wp_send_json_error( array( 'message' => '日付形式が不正です(YYYYMMDD)' ) );
        }

        $staff = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            $staff[ $f ] = TENREC_Ajax_Helper::text_param( $f );
        }
        $entries = self::sanitize_entries( TENREC_Ajax_Helper::json_param( 'entries' ) );

        if ( false === self::save( $ymd, $staff, $entries ) ) {
            wp_send_json_error( array( 'message' => '保存に失敗しました。' ) );
        }
        wp_send_json_success();
    }

    /** 1日分を削除（クリア） */
    public static function ajax_delete() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ymd = TENREC_Ajax_Helper::text_param( 'ymd' );
        if ( ! self::is_ymd( $ymd ) ) {
            wp_send_json_error( array( 'message' => '日付形式が不正です(YYYYMMDD)' ) );
        }
        self::delete( $ymd );
        wp_send_json_success();
    }
}
