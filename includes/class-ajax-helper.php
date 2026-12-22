<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * AJAX 共通処理（nonce・権限の検証、受け取った JSON の復元）
 */
class TENREC_Ajax_Helper {

    const NONCE_ACTION = 'tenrec_nonce';

    /**
     * nonce と権限を検証する。失敗時は JSON エラーを返して終了する。
     *
     * @param string $capability TENREC_Caps::cap( TENREC_Caps::VIEW ) など
     */
    public static function verify( $capability ) {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! current_user_can( $capability ) ) {
            wp_send_json_error( array( 'message' => '権限がありません。' ), 403 );
        }
    }

    /**
     * POST で受け取った JSON 文字列を配列に戻す。
     *
     * @param string $key POST のキー
     * @return array
     */
    public static function json_param( $key ) {
        if ( ! isset( $_POST[ $key ] ) ) {
            return array();
        }
        $decoded = json_decode( wp_unslash( $_POST[ $key ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        return is_array( $decoded ) ? $decoded : array();
    }

    /**
     * POST の文字列パラメータを取得する。
     */
    public static function text_param( $key, $default = '' ) {
        if ( ! isset( $_POST[ $key ] ) ) {
            return $default;
        }
        return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
    }

    /**
     * POST の ymd（YYYYMMDD）を取得する。存在しない日付ならエラーを返して終了する。
     */
    public static function ymd_param( $key = 'ymd' ) {
        $ymd = self::text_param( $key );
        if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $ymd, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            wp_send_json_error( array( 'message' => '日付形式が不正です(YYYYMMDD)' ) );
        }
        return $ymd;
    }
}
