<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 日毎点呼記録に最初から並べる社員の一覧（いつもの車番・表示する社員の選択）
 *
 * 車番と氏名の対応は、フェリー手当の「乗車名マスタ」を読むだけで、こちらには保存しない。
 * そこに登録がない社員・車番だけ、点呼記録の「車両・運転者マスタ」で補う。
 * 一覧は画面の表示用。入力するまで wp_tenrec_daily には書き込まない
 * （勤怠管理は、点呼記録に運転者名があるだけで出勤とみなすため）。
 */
class TENREC_Roster {

    /** 毎日の初期設定で、一覧に出さない社員（wp_emp_master.id の配列） */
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

    /** フェリー手当の乗車名マスタ [ 車番 => 社員コード ]。使えなければ空 */
    private static function ferry_map() {
        $map = array();
        if ( class_exists( 'FA_Boarding_Name' ) && method_exists( 'FA_Boarding_Name', 'get_map_for_js' ) ) {
            foreach ( (array) FA_Boarding_Name::get_map_for_js() as $num => $e ) {
                if ( isset( $e['employee_code'] ) ) {
                    $map[ self::normalize_num( $num ) ] = (string) $e['employee_code'];
                }
            }
        }
        return $map;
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

    public static function excluded() {
        $ids = get_option( self::OPTION_EXCLUDED, array() );
        return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
    }

    /**
     * @return array [ people => [ id => [ cars, source, base, excluded ] ], cars => [ [ label, empId, ferry ], ... ],
     *                 ferry => 乗車名マスタが使えるか, unmatched => 車両が見つからない乗車名マスタの車番 ]
     */
    public static function get() {
        $by_code = array();
        $people  = array();
        $exclude = self::excluded();
        foreach ( TENREC_Employee::all() as $e ) {
            if ( ! $e['active'] ) {
                continue;
            }
            $by_code[ $e['code'] ] = $e['id'];
            $people[ $e['id'] ]    = array(
                'cars'     => array(),
                'source'   => '',
                'base'     => self::base_of( $e['aff'] ),
                'excluded' => in_array( $e['id'], $exclude, true ),
            );
        }

        $cars   = self::cars();
        $by_num = array();
        foreach ( $cars as $i => $c ) {
            $cars[ $i ]['empId'] = 0;
            if ( '' !== $c['num'] ) {
                $by_num[ $c['num'] ][] = $i;
            }
        }

        $unmatched = array();
        $ferry     = self::ferry_map();
        foreach ( $ferry as $num => $code ) {
            $hit = isset( $by_num[ $num ] ) ? $by_num[ $num ] : array();
            // 同じ番号の車両が2台以上あるときは、どちらか決められないので使わない
            if ( 1 !== count( $hit ) || ! isset( $by_code[ $code ] ) ) {
                $unmatched[] = (string) $num;
                continue;
            }
            $id                              = $by_code[ $code ];
            $cars[ $hit[0] ]['empId']        = $id;
            $people[ $id ]['cars'][]         = $cars[ $hit[0] ]['label'];
            $people[ $id ]['source']         = 'ferry';
        }

        foreach ( $cars as $i => $c ) {
            if ( $c['empId'] || '' === $c['driver'] || isset( $ferry[ $c['num'] ] ) ) {
                continue;
            }
            $hit = array_values( array_filter( TENREC_Employee::match_name( $c['driver'] ), function ( $e ) {
                return $e['active'];
            } ) );
            if ( 1 !== count( $hit ) ) {
                continue;
            }
            $id                  = $hit[0]['id'];
            $cars[ $i ]['empId'] = $id;
            if ( 'ferry' !== $people[ $id ]['source'] ) {
                $people[ $id ]['cars'][] = $c['label'];
                $people[ $id ]['source'] = 'tenrec';
            }
        }

        return array(
            'people'    => (object) $people,
            'cars'      => array_map( function ( $c ) use ( $ferry ) {
                return array( 'label' => $c['label'], 'empId' => $c['empId'], 'ferry' => isset( $ferry[ $c['num'] ] ) );
            }, $cars ),
            'ferry'     => class_exists( 'FA_Boarding_Name' ),
            'unmatched' => $unmatched,
        );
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
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT employee_id, shown FROM {$table} WHERE ymd = %s", $ymd ), ARRAY_A ) as $r ) {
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
                "INSERT INTO {$table} (ymd, employee_id, shown, user_id, created_at) VALUES (%s, %d, %d, %d, %s)
                 ON DUPLICATE KEY UPDATE shown = VALUES(shown), user_id = VALUES(user_id), created_at = VALUES(created_at)",
                $ymd, $id, $shown ? 1 : 0, get_current_user_id(), current_time( 'mysql' )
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

    /** その日に表示する社員を選ぶ。変わった人だけを受け取る（ほかの人の選択を戻さないため） */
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

    /** 毎日の初期設定（最初から表示しない社員）を保存する */
    public static function ajax_set_default() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ids = self::ids_param( 'hide' );
        update_option( self::OPTION_EXCLUDED, $ids, false );
        wp_send_json_success( self::excluded() );
    }
}
