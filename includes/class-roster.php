<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 日毎点呼記録に最初から並べる社員の一覧（所属・いつもの車番・休み）
 *
 * 車番と氏名の対応は、フェリー手当の「乗車名マスタ」を読むだけで、こちらには保存しない。
 * そこに登録がない社員・車番だけ、点呼記録の「車両・運転者マスタ」で補う。
 * 一覧は画面の表示用。入力するまで wp_tenrec_daily には書き込まない
 * （勤怠管理は、点呼記録に運転者名があるだけで出勤とみなすため）。
 */
class TENREC_Roster {

    /** 点呼の一覧に出さない社員（wp_emp_master.id の配列） */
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
     * @return array [ people => [ id => [ cars, source, base, excluded ] ], cars => [ [ label, empId ], ... ],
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
            'cars'      => array_map( function ( $c ) {
                return array( 'label' => $c['label'], 'empId' => $c['empId'] );
            }, $cars ),
            'ferry'     => class_exists( 'FA_Boarding_Name' ),
            'unmatched' => $unmatched,
        );
    }

    // ── 休み（日ごと） ───────────────────────────────────

    /** @return int[] その日に休みにした社員の id */
    public static function days_off( $ymd ) {
        global $wpdb;
        $table = self::table();
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT employee_id FROM {$table} WHERE ymd = %s ORDER BY employee_id", $ymd ) ) );
    }

    /** @return bool */
    public static function set_day_off( $ymd, $ids, $off ) {
        global $wpdb;
        $table = self::table();
        foreach ( $ids as $id ) {
            if ( $off ) {
                $ok = $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$table} (ymd, employee_id, user_id, created_at) VALUES (%s, %d, %d, %s)",
                    $ymd, $id, get_current_user_id(), current_time( 'mysql' )
                ) );
            } else {
                $ok = $wpdb->delete( $table, array( 'ymd' => $ymd, 'employee_id' => $id ), array( '%s', '%d' ) );
            }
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

    public static function ajax_set_day_off() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ymd = TENREC_Ajax_Helper::ymd_param();
        $ids = array();
        foreach ( TENREC_Ajax_Helper::json_param( 'ids' ) as $id ) {
            if ( ! is_scalar( $id ) || ! TENREC_Employee::find( (int) $id ) ) {
                wp_send_json_error( array( 'message' => '社員マスタに、選択した社員が見つかりません。' ) );
            }
            $ids[] = (int) $id;
        }
        if ( ! self::set_day_off( $ymd, $ids, '1' === TENREC_Ajax_Helper::text_param( 'off' ) ) ) {
            wp_send_json_error( array( 'message' => '休みを保存できませんでした。' ) );
        }
        wp_send_json_success( self::days_off( $ymd ) );
    }

    /** 点呼の一覧に出すかどうか（全日共通） */
    public static function ajax_set_excluded() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $id = (int) TENREC_Ajax_Helper::text_param( 'id' );
        if ( ! TENREC_Employee::find( $id ) ) {
            wp_send_json_error( array( 'message' => '社員マスタに、選択した社員が見つかりません。' ) );
        }
        $ids = array_diff( self::excluded(), array( $id ) );
        if ( '1' === TENREC_Ajax_Helper::text_param( 'excluded' ) ) {
            $ids[] = $id;
        }
        update_option( self::OPTION_EXCLUDED, array_values( $ids ), false );
        wp_send_json_success();
    }
}
