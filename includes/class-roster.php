<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 日毎点呼記録に最初から並べる社員の一覧（いつもの車番・表示する社員の選択）
 *
 * 車番と氏名の対応は「車両・運転者マスタ」の乗務員から取る。
 * 表は所属ごと（TENREC_Sheet）。所属の拠点（執行者と車両をまとめる単位）は、マスタ管理で設定する。
 * 表示する社員の選択は、同じ所属を開いている全員に効く。
 * 一覧は画面の表示用。入力するまで wp_tenrec_daily には書き込まない
 * （勤怠管理は、点呼記録に運転者名があるだけで出勤とみなすため）。
 */
class TENREC_Roster {

    /** 毎日の初期設定で、一覧に出さない社員（wp_emp_master.id の配列） */
    const OPTION_EXCLUDED = 'tenrec_roster_excluded';

    /** 所属の拠点 [ 所属の id => 拠点名（空 = どの拠点にも出さない） ] */
    const OPTION_AFF_BASES = 'tenrec_aff_bases';

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_DAYOFF;
    }

    /** 車番の照合用。全角・記号・先頭の0の違いを無視する */
    public static function normalize_num( $num ) {
        $s = preg_replace( '/[\s\-‐－ー・.]+/u', '', mb_convert_kana( (string) $num, 'as' ) );
        return ctype_digit( $s ) ? ltrim( $s, '0' ) : $s;
    }

    private static function label( $parts ) {
        return implode( ' ', array_filter( $parts, function ( $p ) {
            return '' !== (string) $p;
        } ) );
    }

    /**
     * 車番の選択肢。点呼記録の車両マスタに、車両管理にしかない車両を加える。
     *
     * @return array [ [ label, driver, base ], ... ]
     */
    private static function cars() {
        global $wpdb;
        $cars = array();
        $nums = array();
        foreach ( TENREC_Vehicle::get_list() as $v ) {
            $label = self::label( array( $v['bureau'], $v['classNo'], $v['usage'], $v['num'] ) );
            if ( '' === $label ) {
                continue;
            }
            $num           = self::normalize_num( $v['num'] );
            $nums[ $num ]  = true;
            $cars[ $label ] = array( 'label' => $label, 'driver' => (string) $v['driver'], 'base' => $v['base'] );
        }
        if ( defined( 'VM_TABLE' ) ) {
            $table = $wpdb->prefix . VM_TABLE;
            $rows  = $wpdb->get_results( "SELECT transport_bureau, classification_number, purpose_category, serial_number FROM {$table} WHERE serial_number <> '' ORDER BY serial_number", ARRAY_N );
            foreach ( (array) $rows as $r ) {
                $num = self::normalize_num( $r[3] );
                if ( ! isset( $nums[ $num ] ) ) {
                    $label          = self::label( $r );
                    $cars[ $label ] = array( 'label' => $label, 'driver' => '', 'base' => '' );
                }
            }
        }
        return array_values( $cars );
    }

    /** 社員の拠点。設定がない所属は、所属名に拠点名が含まれていればその拠点とみなす */
    public static function base_of( $employee ) {
        static $map = null;
        if ( null === $map ) {
            $map = (array) get_option( self::OPTION_AFF_BASES, array() );
        }
        if ( isset( $map[ $employee['affId'] ] ) ) {
            return TENREC_Base::valid( (string) $map[ $employee['affId'] ] );
        }
        return TENREC_Base::guess( $employee['aff'] );
    }

    /** 在籍者のいる所属 [ [ id, name, count, base, set ], ... ]（set = 設定が済んでいるか。設定した拠点が廃止されたら false） */
    public static function affiliations() {
        $map = (array) get_option( self::OPTION_AFF_BASES, array() );
        $out = array();
        foreach ( TENREC_Employee::all() as $e ) {
            if ( ! $e['active'] ) {
                continue;
            }
            $id = $e['affId'];
            if ( ! isset( $out[ $id ] ) ) {
                $out[ $id ] = array( 'id' => $id, 'name' => '' !== $e['aff'] ? $e['aff'] : '未所属', 'sort' => $e['affSort'], 'count' => 0, 'base' => self::base_of( $e ), 'set' => isset( $map[ $id ] ) && ( '' === $map[ $id ] || '' !== TENREC_Base::valid( $map[ $id ] ) ) );
            }
            $out[ $id ]['count']++;
        }
        usort( $out, function ( $a, $b ) {
            return $a['sort'] - $b['sort'];
        } );
        return $out;
    }

    /** 毎日の初期設定で、一覧に出さない社員の id */
    private static function excluded() {
        $ids = get_option( self::OPTION_EXCLUDED, array() );
        return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
    }

    /**
     * @return array [ people => [ id => [ cars, base ] ], cars => [ [ label, empId, base ], ... ], affs => affiliations() ]
     */
    public static function get() {
        $people = array();
        foreach ( TENREC_Employee::all() as $e ) {
            if ( $e['active'] ) {
                $people[ $e['id'] ] = array( 'cars' => array(), 'base' => self::base_of( $e ) );
            }
        }

        $cars = array();
        foreach ( self::cars() as $c ) {
            $hit = array_values( array_filter( TENREC_Employee::match_name( $c['driver'] ), function ( $e ) {
                return $e['active'];
            } ) );
            // 同姓同名などで1人に決まらないときは、推測で入れない
            $id = 1 === count( $hit ) ? $hit[0]['id'] : 0;
            if ( $id ) {
                $people[ $id ]['cars'][] = $c['label'];
            }
            $base   = TENREC_Base::valid( $c['base'] );
            $cars[] = array( 'label' => $c['label'], 'empId' => $id, 'base' => '' === $base && $id ? $people[ $id ]['base'] : $base );
        }

        $own = array_filter( array_column( TENREC_Sheet::all(), 'own', 'id' ) );
        return array( 'people' => (object) $people, 'cars' => $cars, 'affs' => array_map( function ( $a ) use ( $own ) {
            return $a + array( 'own' => $own[ $a['id'] ] ?? '' );
        }, self::affiliations() ) );
    }

    // ── 表示する社員の選択 ───────────────────────────────

    /**
     * その日の一覧に出さない社員の id。
     * その日に選んだもの（wp_tenrec_dayoff）を優先し、選んでいない社員は毎日の初期設定に従う。
     *
     * @return int[]
     */
    public static function hidden( $ymd ) {
        global $wpdb;
        $table  = self::table();
        $hidden = array_fill_keys( self::excluded(), true );
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT employee_id, shown FROM {$table} WHERE ymd = %s AND user_id = 0", $ymd ), ARRAY_A ) as $r ) {
            if ( (int) $r['shown'] ) {
                unset( $hidden[ (int) $r['employee_id'] ] );
            } else {
                $hidden[ (int) $r['employee_id'] ] = true;
            }
        }
        $ids = array_keys( $hidden );
        sort( $ids );
        return $ids;
    }

    /** @return bool */
    public static function select( $ymd, $ids, $shown ) {
        global $wpdb;
        $table = self::table();
        foreach ( $ids as $id ) {
            $ok = $wpdb->query( $wpdb->prepare(
                "INSERT INTO {$table} (ymd, user_id, employee_id, shown, created_at) VALUES (%s, 0, %d, %d, %s)
                 ON DUPLICATE KEY UPDATE shown = VALUES(shown), created_at = VALUES(created_at)",
                $ymd, $id, $shown ? 1 : 0, current_time( 'mysql' )
            ) );
            if ( false === $ok ) {
                return false;
            }
        }
        return true;
    }

    // ── AJAX ─────────────────────────────────────────────

    public static function ajax_get() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::get() );
    }

    /** POST の社員 id の配列。社員マスタにない id があればエラーを返して終了する */
    private static function ids_param( $key ) {
        $ids = array();
        foreach ( TENREC_Ajax_Helper::json_param( $key ) as $id ) {
            if ( ! is_scalar( $id ) || ! TENREC_Employee::find( (int) $id ) ) {
                wp_send_json_error( array( 'message' => '社員マスタに、選択した社員が見つかりません。' ) );
            }
            $ids[] = (int) $id;
        }
        return $ids;
    }

    /** その日に表示する社員を選ぶ。変わった人だけを受け取る（同時に選んだほかの人の選択を戻さないため） */
    public static function ajax_select() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ymd  = TENREC_Ajax_Helper::ymd_param();
        $hide = self::ids_param( 'hide' );
        $show = self::ids_param( 'show' );
        if ( ! self::select( $ymd, $hide, false ) || ! self::select( $ymd, $show, true ) ) {
            wp_send_json_error( array( 'message' => '表示する社員の選択を保存できませんでした。' ) );
        }
        wp_send_json_success( self::hidden( $ymd ) );
    }

    /** 毎日の初期設定を保存する。受け取った人だけを変える（ほかの所属の設定を消さないため） */
    public static function ajax_set_default() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $hide = self::ids_param( 'hide' );
        $show = self::ids_param( 'show' );
        update_option( self::OPTION_EXCLUDED, array_values( array_unique( array_merge( array_diff( self::excluded(), $show ), $hide ) ) ), false );
        wp_send_json_success();
    }

    /** 所属の拠点を設定する */
    public static function ajax_set_aff_base() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $map = (array) get_option( self::OPTION_AFF_BASES, array() );
        $map[ (int) TENREC_Ajax_Helper::text_param( 'aff' ) ] = TENREC_Base::valid( TENREC_Ajax_Helper::text_param( 'base' ) );
        update_option( self::OPTION_AFF_BASES, $map, false );
        wp_send_json_success();
    }
}
