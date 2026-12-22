<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 車両の形状の選択肢（option: tenrec_vehicle_types に JSON で保存）
 */
class TENREC_Vehicle_Type {

    const OPTION_KEY = 'tenrec_vehicle_types';

    public static function defaults() {
        return array( '低床冷蔵ウイング', '高床冷蔵ウイング', '平ボディ', 'その他' );
    }

    /**
     * 現在の形状一覧。初回は既定値を保存してから返す。
     */
    public static function get_list() {
        $saved = get_option( self::OPTION_KEY, null );
        if ( null === $saved ) {
            $defaults = self::defaults();
            update_option( self::OPTION_KEY, wp_json_encode( $defaults, JSON_UNESCAPED_UNICODE ) );
            return $defaults;
        }
        $types = json_decode( $saved, true );
        return $types ? $types : self::defaults();
    }

    /**
     * 形状を追加する（重複は追加しない）。
     *
     * @return array [ 'added' => bool, 'types' => array ]
     */
    public static function add( $type ) {
        $types = self::get_list();
        if ( in_array( $type, $types, true ) ) {
            return array( 'added' => false, 'types' => $types );
        }
        $types[] = $type;
        update_option( self::OPTION_KEY, wp_json_encode( $types, JSON_UNESCAPED_UNICODE ) );
        return array( 'added' => true, 'types' => $types );
    }

    /**
     * 形状を削除する。
     *
     * @return array 削除後の一覧
     */
    public static function remove( $type ) {
        $types = array_values( array_filter( self::get_list(), function ( $t ) use ( $type ) {
            return $t !== $type;
        } ) );
        update_option( self::OPTION_KEY, wp_json_encode( $types, JSON_UNESCAPED_UNICODE ) );
        return $types;
    }

    // ── AJAX ─────────────────────────────────────────────

    public static function ajax_get_list() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::get_list() );
    }

    public static function ajax_add() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $type = TENREC_Ajax_Helper::text_param( 'type' );
        if ( '' === $type ) {
            wp_send_json_error( array( 'message' => '形状名を入力してください。' ) );
        }
        wp_send_json_success( self::add( $type ) );
    }

    public static function ajax_delete() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $type = TENREC_Ajax_Helper::text_param( 'type' );
        if ( '' === $type ) {
            wp_send_json_error( array( 'message' => '形状名を指定してください。' ) );
        }
        wp_send_json_success( array( 'types' => self::remove( $type ) ) );
    }
}
