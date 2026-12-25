<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 点呼記録の表（v2.13.0 から、社員マスタの所属1つにつき1枚）
 *
 * 運行記録の行は、どの所属の表に書いたかを affId（wp_mst_affiliation の id）で持つ。社員の今の所属とは限らない
 * （事務の人が応援で乗務したときは、乗務した所属の表に書く。異動しても、過去の表は変わらない）。
 * 点呼執行者は拠点の所属で共通。マスタ管理で「この所属だけ別」にした所属は、その日から所属ごとに持つ。
 */
class TENREC_Sheet {

    /** 点呼執行者を拠点と分けた所属 [ 所属の id => 分け始めた日 YYYYMMDD ] */
    const OPTION_OWN_STAFF = 'tenrec_aff_own_staff';

    /** staff・done の JSON で、所属を表すキー */
    public static function key( $id ) {
        return 'a' . (int) $id;
    }

    public static function is_key( $key ) {
        return (bool) preg_match( '/^a\d+$/', (string) $key );
    }

    private static function own_staff() {
        return (array) get_option( self::OPTION_OWN_STAFF, array() );
    }

    /**
     * 入力できる表。拠点を決めた（点呼の対象にした）、在籍者のいる所属。
     *
     * @return array [ 所属の id => [ id, name, label, base, own, count ] ]　own = 執行者を分け始めた日（空 = 拠点で共通）
     */
    public static function all() {
        $own = self::own_staff();
        $out = array();
        foreach ( TENREC_Roster::affiliations() as $a ) {
            if ( $a['id'] <= 0 || '' === $a['base'] ) {
                continue;
            }
            $out[ $a['id'] ] = array(
                'id'    => $a['id'],
                'name'  => $a['name'],
                // 表題には、どの拠点の記録かも出す
                'label' => false === mb_strpos( $a['name'], $a['base'] ) ? $a['base'] . '　' . $a['name'] : $a['name'],
                'base'  => $a['base'],
                'own'   => (string) ( $own[ $a['id'] ] ?? '' ),
                'count' => $a['count'],
            );
        }
        return $out;
    }

    /** 入力できない所属（点呼の対象にしていない・在籍者がいない） [ 所属の id => 名前 ]。過去の記録を見るため */
    public static function closed() {
        return array_diff_key( TENREC_Employee::affiliation_names(), self::all() );
    }

    public static function name( $id ) {
        return TENREC_Employee::affiliation_names()[ (int) $id ] ?? "所属ID {$id}";
    }

    /**
     * その行の表（所属の id）。決まらなければ 0。
     * 所属の記録がない行は、運転者の所属の表とみなす。その所属が点呼の対象でなければ、推測で決めない。
     *
     * @param array $sheets all()
     */
    public static function of( $entry, $sheets ) {
        if ( '' !== (string) ( $entry['affId'] ?? '' ) ) {
            return (int) $entry['affId'];
        }
        $emp = null;
        if ( ! empty( $entry['empId'] ) ) {
            $emp = TENREC_Employee::find( $entry['empId'] );
        } else {
            $hit = TENREC_Employee::match_name( $entry['driver'] ?? '' );
            $emp = 1 === count( $hit ) ? $hit[0] : null;
        }
        return $emp && isset( $sheets[ $emp['affId'] ] ) ? $emp['affId'] : 0;
    }

    /** 点呼執行者を保存するキー。分けた日より前の日と、共通に戻した後の日は、拠点のもの */
    public static function staff_key( $day, $ymd, $sheet ) {
        $key = self::key( $sheet['id'] );
        return isset( $day['staff'][ $key ] ) || ( '' !== $sheet['own'] && $ymd >= $sheet['own'] ) ? $key : $sheet['base'];
    }

    /** POST で指定された表。入力できる表でなければエラーを返して終了する（所属の指定がない古い画面を含む） */
    public static function param() {
        $id     = (int) TENREC_Ajax_Helper::text_param( 'aff' );
        $sheets = self::all();
        if ( ! isset( $sheets[ $id ] ) ) {
            wp_send_json_error( array( 'code' => 'aff', 'message' => '所属を選んでから操作してください。画面が古い場合は、再読み込みしてください。' ) );
        }
        return $sheets[ $id ];
    }

    /** 点呼執行者を、拠点で共通にするか、所属で分けるか */
    public static function ajax_set_own_staff() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $sheet = self::param();
        $own   = self::own_staff();
        if ( '1' !== TENREC_Ajax_Helper::text_param( 'own' ) ) {
            unset( $own[ $sheet['id'] ] );
        } elseif ( ! isset( $own[ $sheet['id'] ] ) ) {
            $own[ $sheet['id'] ] = current_time( 'Ymd' );
        }
        update_option( self::OPTION_OWN_STAFF, $own, false );
        wp_send_json_success();
    }

    // ── v2.12.0 以前（拠点ごとの表）の記録の割り当て ──────────

    /**
     * 所属の記録がない行に、所属を付ける。Excel から取り込んだ行は、ブックが所属ごとに分かれているため、
     * そのファイルの社員の過半数の所属とする。ほかは運転者の所属。どちらでも決まらない行は空のまま残す。
     * 点呼の内容・更新日時は変えない。何度実行しても同じ結果になる。
     *
     * @return bool すべて保存できたか
     */
    public static function assign_all() {
        global $wpdb;
        $sheets = self::all();
        if ( ! $sheets ) {
            return true;
        }
        $table  = $wpdb->prefix . TENREC_TABLE_HISTORY;
        $people = array(); // [ ファイル => [ 社員id => 所属の id ] ]
        $files  = array(); // [ 日付 => [ 行の識別子 => ファイル ] ]
        foreach ( (array) $wpdb->get_results( "SELECT ymd, reason, after_json FROM {$table} WHERE action = 'day_import' ORDER BY id", ARRAY_A ) as $h ) {
            $after = json_decode( $h['after_json'], true );
            foreach ( (array) ( $after['entries'] ?? array() ) as $e ) {
                if ( '' !== (string) ( $e['affId'] ?? '' ) ) {
                    continue;
                }
                $files[ $h['ymd'] ][ $e['rid'] ] = $h['reason'];
                $emp                             = empty( $e['empId'] ) ? null : TENREC_Employee::find( $e['empId'] );
                if ( $emp ) {
                    $people[ $h['reason'] ][ $emp['id'] ] = $emp['affId'];
                }
            }
        }
        $sheet_of_file = array();
        foreach ( $people as $file => $affs ) {
            $sheet_of_file[ $file ] = self::majority( $affs, $sheets );
        }

        $ok = true;
        foreach ( (array) $wpdb->get_col( "SELECT ymd FROM {$wpdb->prefix}" . TENREC_TABLE_DAILY . ' ORDER BY ymd' ) as $ymd ) {
            $ok = TENREC_Daily::rewrite_quietly( (string) $ymd, function ( $day ) use ( $ymd, $sheets, $files, $sheet_of_file ) {
                foreach ( $day['entries'] as $i => $e ) {
                    if ( '' !== (string) ( $e['affId'] ?? '' ) ) {
                        continue;
                    }
                    $file = $files[ $ymd ][ $e['rid'] ] ?? '';
                    $id   = ( $sheet_of_file[ $file ] ?? 0 ) ?: self::of( $e, $sheets );
                    if ( $id ) {
                        $day['entries'][ $i ]['affId'] = (string) $id;
                    }
                }
                $day['done'] = self::split_done( $day['done'], $sheets );
                return $day;
            } ) && $ok;
        }
        return $ok;
    }

    /** 過半数の社員がいる表。なければ 0 @param array $affs [ 社員id => 所属の id ] */
    public static function majority( $affs, $sheets ) {
        $count = array_count_values( $affs );
        arsort( $count );
        $id = (int) key( $count );
        return isset( $sheets[ $id ] ) && $count[ $id ] * 2 > count( $affs ) ? $id : 0;
    }

    /** 拠点ごとの「入力完了」を、所属ごとに分ける。確認した社員は1人も落とさない */
    private static function split_done( $done, $sheets ) {
        foreach ( $done as $base => $x ) {
            $ids = array_keys( array_filter( $sheets, function ( $s ) use ( $base ) {
                return $s['base'] === (string) $base;
            } ) );
            if ( self::is_key( $base ) || ! $ids ) {
                continue;
            }
            $absent = array_fill_keys( $ids, array() );
            foreach ( (array) $x['absent'] as $emp_id ) {
                $emp = TENREC_Employee::find( $emp_id );
                $absent[ $emp && isset( $absent[ $emp['affId'] ] ) ? $emp['affId'] : $ids[0] ][] = (int) $emp_id;
            }
            foreach ( $absent as $id => $list ) {
                $done += array( self::key( $id ) => array( 'at' => $x['at'], 'by' => $x['by'], 'absent' => $list ) );
            }
            unset( $done[ $base ] );
        }
        return $done;
    }
}
