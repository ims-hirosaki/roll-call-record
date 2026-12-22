<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 日毎点呼記録に最初から並べる社員の一覧（いつもの車番・表示する社員の選択）
 *
 * 車番と氏名の対応は「車両・運転者マスタ」の乗務員から取る。
 * 表示する社員の選択は、日ごとの選択も毎日の初期設定も、選んだ本人の画面にだけ効く
 * （ほかの拠点の人の操作で、担当している社員が画面から消えないようにするため）。
 * 一覧は画面の表示用。入力するまで wp_tenrec_daily には書き込まない
 * （勤怠管理は、点呼記録に運転者名があるだけで出勤とみなすため）。
 */
class TENREC_Roster {

    /** ユーザーごとの初期設定（user_meta）。[ affs => 出さない所属の id, ids => 出さない社員の id ] */
    const META_DEFAULT = 'tenrec_roster_default';

    /** v2.4.0 の全員共通の初期設定（出さない社員の id）。自分の初期設定がない人に使う */
    const OPTION_EXCLUDED = 'tenrec_roster_excluded';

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
     * @return array [ [ label, num, driver ], ... ]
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
            $cars[ $label ] = array( 'label' => $label, 'num' => $num, 'driver' => (string) $v['driver'] );
        }
        if ( defined( 'VM_TABLE' ) ) {
            $table = $wpdb->prefix . VM_TABLE;
            $rows  = $wpdb->get_results( "SELECT transport_bureau, classification_number, purpose_category, serial_number FROM {$table} WHERE serial_number <> '' ORDER BY serial_number", ARRAY_N );
            foreach ( (array) $rows as $r ) {
                $num = self::normalize_num( $r[3] );
                if ( ! isset( $nums[ $num ] ) ) {
                    $label          = self::label( $r );
                    $cars[ $label ] = array( 'label' => $label, 'num' => $num, 'driver' => '' );
                }
            }
        }
        return array_values( $cars );
    }

    /** 所属名に拠点名が含まれていれば、その拠点 */
    private static function base_of( $affiliation ) {
        foreach ( TENREC_Daily::bases() as $base ) {
            if ( false !== mb_strpos( $affiliation, $base ) ) {
                return $base;
            }
        }
        return '';
    }

    private static function to_ids( $list ) {
        return is_array( $list ) ? array_values( array_unique( array_map( 'intval', $list ) ) ) : array();
    }

    /** 操作している人の初期設定で、一覧に出さない社員の id */
    private static function default_hidden() {
        $own = get_user_meta( get_current_user_id(), self::META_DEFAULT, true );
        if ( ! is_array( $own ) ) {
            return self::to_ids( get_option( self::OPTION_EXCLUDED, array() ) );
        }
        $affs = self::to_ids( $own['affs'] ?? array() );
        $ids  = self::to_ids( $own['ids'] ?? array() );
        foreach ( TENREC_Employee::all() as $e ) {
            if ( in_array( $e['affId'], $affs, true ) ) {
                $ids[] = $e['id'];
            }
        }
        return $ids;
    }

    /** 全員を外した所属は所属として覚える。あとから入社・異動した人にも効くようにするため */
    private static function save_default( $hide ) {
        $shown = array();
        foreach ( TENREC_Employee::all() as $e ) {
            if ( $e['active'] ) {
                $shown[ $e['affId'] ] = ! empty( $shown[ $e['affId'] ] ) || ! in_array( $e['id'], $hide, true );
            }
        }
        $affs = array_keys( array_filter( $shown, function ( $any ) {
            return ! $any;
        } ) );
        $ids  = array_values( array_filter( $hide, function ( $id ) use ( $affs ) {
            return ! in_array( TENREC_Employee::find( $id )['affId'], $affs, true );
        } ) );
        update_user_meta( get_current_user_id(), self::META_DEFAULT, array( 'affs' => $affs, 'ids' => $ids ) );
    }

    /**
     * @return array [ people => [ id => [ cars, base ] ], cars => [ [ label, empId ], ... ] ]
     */
    public static function get() {
        $people = array();
        foreach ( TENREC_Employee::all() as $e ) {
            if ( $e['active'] ) {
                $people[ $e['id'] ] = array( 'cars' => array(), 'base' => self::base_of( $e['aff'] ) );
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
            $cars[] = array( 'label' => $c['label'], 'empId' => $id );
        }

        return array( 'people' => (object) $people, 'cars' => $cars );
    }

    // ── 表示する社員の選択 ───────────────────────────────

    /**
     * 操作している人の画面で、その日の一覧に出さない社員の id。
     * その日に選んだもの（wp_tenrec_dayoff）を優先し、選んでいない社員は自分の初期設定に従う。
     *
     * @return int[]
     */
    public static function hidden( $ymd ) {
        global $wpdb;
        $table  = self::table();
        $hidden = array_fill_keys( self::default_hidden(), true );
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT employee_id, shown FROM {$table} WHERE ymd = %s AND user_id = %d", $ymd, get_current_user_id() ), ARRAY_A ) as $r ) {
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

    /** 記録の行のうち、一覧に出していない社員の行 */
    public static function hidden_rows( $ymd, $entries ) {
        $hidden = self::hidden( $ymd );
        return array_filter( $entries, function ( $e ) use ( $hidden ) {
            $id = (int) ( $e['empId'] ?? 0 );
            if ( ! $id ) {
                $hit = TENREC_Employee::match_name( $e['driver'] ?? '' );
                $id  = 1 === count( $hit ) ? $hit[0]['id'] : 0;
            }
            return $id && in_array( $id, $hidden, true );
        } );
    }

    /** @return bool */
    public static function select( $ymd, $ids, $shown ) {
        global $wpdb;
        $table = self::table();
        foreach ( $ids as $id ) {
            $ok = $wpdb->query( $wpdb->prepare(
                "INSERT INTO {$table} (ymd, user_id, employee_id, shown, created_at) VALUES (%s, %d, %d, %d, %s)
                 ON DUPLICATE KEY UPDATE shown = VALUES(shown), created_at = VALUES(created_at)",
                $ymd, get_current_user_id(), $id, $shown ? 1 : 0, current_time( 'mysql' )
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

    /** その日に表示する社員を選ぶ。変わった人だけを受け取る（ほかの人は初期設定に従わせるため） */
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

    /** 自分の初期設定（最初から表示しない社員）を保存する */
    public static function ajax_set_default() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        self::save_default( self::ids_param( 'hide' ) );
        wp_send_json_success();
    }
}
