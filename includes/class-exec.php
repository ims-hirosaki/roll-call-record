<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 執行者（点呼執行者）マスタ（wp_tenrec_execs）
 */
class TENREC_Exec {

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_EXECS;
    }

    /**
     * 一覧を取得する。
     *
     * @return array [ [ id, name, day, start, end, base ], ... ]
     */
    public static function get_list() {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results(
            "SELECT id, name, day_type, start_time, end_time, base FROM {$table} ORDER BY sort_order, id",
            ARRAY_A
        );
        return array_map( function ( $r ) {
            return array(
                'id'    => (int) $r['id'],
                'name'  => $r['name'],
                'day'   => $r['day_type'],
                'start' => $r['start_time'],
                'end'   => $r['end_time'],
                'base'  => $r['base'],
            );
        }, (array) $rows );
    }

    /**
     * 追加する。
     *
     * @return int|false 追加した ID
     */
    public static function insert( $data ) {
        global $wpdb;
        $ok = $wpdb->insert( self::table(), array(
            'name'       => $data['name'],
            'day_type'   => $data['day'],
            'start_time' => $data['start'],
            'end_time'   => $data['end'],
            'base'       => $data['base'],
        ) );
        return $ok ? (int) $wpdb->insert_id : false;
    }

    public static function delete( $id ) {
        global $wpdb;
        return $wpdb->delete( self::table(), array( 'id' => (int) $id ) );
    }

    // ── AJAX ─────────────────────────────────────────────

    public static function ajax_get_list() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::get_list() );
    }

    public static function ajax_save() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $data = array(
            'name'  => TENREC_Ajax_Helper::text_param( 'name' ),
            'day'   => TENREC_Ajax_Helper::text_param( 'day', '全日' ),
            'start' => TENREC_Ajax_Helper::text_param( 'start' ),
            'end'   => TENREC_Ajax_Helper::text_param( 'end' ),
            'base'  => TENREC_Base::valid( TENREC_Ajax_Helper::text_param( 'base' ) ),
        );
        if ( '' === $data['name'] ) {
            wp_send_json_error( array( 'message' => '名前を入力してください。' ) );
        }
        $id = self::insert( $data );
        if ( ! $id ) {
            wp_send_json_error( array( 'message' => '追加に失敗しました。' ) );
        }
        wp_send_json_success( array( 'id' => $id ) );
    }

    /** 担当する拠点を変える（空 = 全拠点） */
    public static function ajax_set_base() {
        global $wpdb;
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $base = TENREC_Base::valid( TENREC_Ajax_Helper::text_param( 'base' ) );
        if ( false === $wpdb->update( self::table(), array( 'base' => $base ), array( 'id' => (int) TENREC_Ajax_Helper::text_param( 'id' ) ) ) ) {
            wp_send_json_error( array( 'message' => '保存に失敗しました。' ) );
        }
        wp_send_json_success();
    }

    public static function ajax_delete() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        if ( $id <= 0 ) {
            wp_send_json_error( array( 'message' => '無効な ID です。' ) );
        }
        self::delete( $id );
        wp_send_json_success();
    }
}
