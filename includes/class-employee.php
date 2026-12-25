<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 社員マスタ（wp_emp_master。社員情報管理プラグインの所有）の読み取り
 */
class TENREC_Employee {

    /** @var array|null 1リクエスト内のキャッシュ */
    private static $cache = null;
    private static $affs  = null;

    /**
     * 全社員（退職者を含む）。テーブルがなければ空配列。
     *
     * @return array [ [ id, code, crew, name, active, affId, aff, affSort ], ... ]（aff = 所属名）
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
        $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY employee_code, id", ARRAY_A );
        $affs = self::affiliations();
        foreach ( (array) $rows as $r ) {
            $aff           = $affs[ (int) ( $r['affiliation_id'] ?? 0 ) ] ?? array( '', 9999 );
            self::$cache[] = array(
                'id'      => (int) $r['id'],
                'code'    => (string) $r['employee_code'],
                'crew'    => (string) $r['crew_code'],
                'name'    => trim( (string) $r['name'] ),
                'active'  => (int) $r['is_active'] === 1,
                'affId'   => (int) ( $r['affiliation_id'] ?? 0 ),
                'aff'     => $aff[0],
                'affSort' => $aff[1],
            );
        }
        return self::$cache;
    }

    /** 社員マスタの全所属 [ id => 名前 ]（並び順） */
    public static function affiliation_names() {
        return array_map( function ( $a ) {
            return $a[0];
        }, self::affiliations() );
    }

    /** 所属 [ id => [ 名前, 並び順 ] ]。テーブルがなければ空 */
    private static function affiliations() {
        global $wpdb;
        if ( null !== self::$affs ) {
            return self::$affs;
        }
        $table = $wpdb->prefix . 'mst_affiliation';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
            return self::$affs = array();
        }
        $out = array();
        foreach ( (array) $wpdb->get_results( "SELECT id, name FROM {$table} ORDER BY sort_order, id", ARRAY_A ) as $i => $r ) {
            $out[ (int) $r['id'] ] = array( (string) $r['name'], $i );
        }
        return self::$affs = $out;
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
