<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 社員マスタ（wp_emp_master。社員情報管理プラグインの所有）の読み取り
 */
class TENREC_Employee {

    /** @var array|null 1リクエスト内のキャッシュ */
    private static $cache = null;

    /**
     * 全社員（退職者を含む）。テーブルがなければ空配列。
     *
     * @return array [ [ id, code, crew, name, active ], ... ]
     */
    public static function all() {
        global $wpdb;
        if ( null !== self::$cache ) {
            return self::$cache;
        }
        self::$cache = array();
        $table       = $wpdb->prefix . 'emp_master';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
            return self::$cache;
        }
        $rows = $wpdb->get_results( "SELECT id, employee_code, crew_code, name, is_active FROM {$table} ORDER BY employee_code, id", ARRAY_A );
        foreach ( (array) $rows as $r ) {
            self::$cache[] = array(
                'id'     => (int) $r['id'],
                'code'   => (string) $r['employee_code'],
                'crew'   => (string) $r['crew_code'],
                'name'   => trim( (string) $r['name'] ),
                'active' => (int) $r['is_active'] === 1,
            );
        }
        return self::$cache;
    }

    /** @return array|null */
    public static function find( $id ) {
        foreach ( self::all() as $e ) {
            if ( $e['id'] === (int) $id ) {
                return $e;
            }
        }
        return null;
    }

    /** 半角・全角の空白やタブをすべて除いた氏名 */
    public static function normalize_name( $name ) {
        return (string) preg_replace( '/[\s\x{3000}\x{00A0}]+/u', '', (string) $name );
    }

    /**
     * 空白を除いた氏名の完全一致で探す。同姓同名があれば複数返す（推測で1人に決めない）。
     */
    public static function match_name( $name ) {
        $key = self::normalize_name( $name );
        if ( '' === $key ) {
            return array();
        }
        return array_values( array_filter( self::all(), function ( $e ) use ( $key ) {
            return TENREC_Employee::normalize_name( $e['name'] ) === $key;
        } ) );
    }

    // ── AJAX ─────────────────────────────────────────────

    public static function ajax_get_list() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::all() );
    }
}
