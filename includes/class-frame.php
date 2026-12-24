<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 点呼記録から勤務枠を作る（V7 要件 RC-05・RC-09）
 *
 * 勤務枠 = 同じ社員・同じ稼働日（始業点呼の日）の、最も早い乗務前点呼 ～ 最も遅い乗務後点呼。
 * 途中点呼（2回目）は枠に使わない。推測での補完はせず、足りないものは例外として返す。
 */
class TENREC_Frame {

    /** 乗務前 => 対になる乗務後 */
    const PAIRS = array( 'g1' => 'g3', 'g4' => 'g5', 'g6' => 'g7' );

    /** 翌日の表す最大日数。稼働日をまたぐ重なりを調べるため、前後にこの日数だけ余分に読む */
    const MAX_DAY = 7;

    /** 稼働日の0時からの分数。時刻がない・形式が不正なら null */
    public static function minutes( $entry, $prefix ) {
        $time = isset( $entry[ $prefix . 'Time' ] ) ? (string) $entry[ $prefix . 'Time' ] : '';
        if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)/', $time, $m ) ) {
            return null;
        }
        $day = isset( $entry[ $prefix . 'Day' ] ) ? (int) $entry[ $prefix . 'Day' ] : 0;
        return $day * 1440 + (int) $m[1] * 60 + (int) $m[2];
    }

    private static function shift_ymd( $ymd, $days ) {
        return gmdate( 'Ymd', gmmktime( 0, 0, 0, (int) substr( $ymd, 4, 2 ), (int) substr( $ymd, 6, 2 ) + $days, (int) substr( $ymd, 0, 4 ) ) );
    }

    private static function day_number( $ymd ) {
        return intdiv( gmmktime( 0, 0, 0, (int) substr( $ymd, 4, 2 ), (int) substr( $ymd, 6, 2 ), (int) substr( $ymd, 0, 4 ) ), 86400 );
    }

    private static function to_datetime( $ymd, $minutes ) {
        if ( null === $minutes ) {
            return null;
        }
        $d = self::shift_ymd( $ymd, intdiv( $minutes, 1440 ) );
        return sprintf( '%s-%s-%s %02d:%02d:00', substr( $d, 0, 4 ), substr( $d, 4, 2 ), substr( $d, 6, 2 ), intdiv( $minutes % 1440, 60 ), $minutes % 60 );
    }

    private static function issue( $code, $level, $message, $rows ) {
        return array( 'code' => $code, 'level' => $level, 'message' => $message, 'rows' => array_values( array_unique( $rows ) ) );
    }

    /**
     * 1日分の行から、社員ごとの勤務枠を作る（DB に触れない）。
     *
     * @param string $ymd     稼働日 YYYYMMDD
     * @param array  $entries 運行記録
     * @return array 枠の一覧
     */
    public static function build_day( $ymd, $entries, $updated_at = '' ) {
        $groups = array();
        foreach ( array_values( (array) $entries ) as $i => $e ) {
            $driver = trim( isset( $e['driver'] ) ? (string) $e['driver'] : '' );
            $emp_id = isset( $e['empId'] ) ? (int) $e['empId'] : 0;
            $times  = array();
            foreach ( TENREC_Daily::PREFIXES as $p ) {
                if ( ! empty( $e[ $p . 'Time' ] ) ) {
                    $times[] = $p;
                }
            }
            if ( ! $times ) {
                continue; // 車番や運転者だけの行（前日コピー直後など）は勤務とみなさない
            }

            $issues = array();
            $emp    = null;
            if ( $emp_id ) {
                $emp = TENREC_Employee::find( $emp_id );
                if ( ! $emp ) {
                    $issues[] = self::issue( 'EMP001', 'critical', '社員マスタにない社員が登録されています。', array( $i + 1 ) );
                }
            } else {
                $match = TENREC_Employee::match_name( $driver );
                if ( 1 === count( $match ) ) {
                    $emp = $match[0];
                } elseif ( $match ) {
                    $issues[] = self::issue( 'EMP002', 'critical', '同姓同名の社員がいます。運転者を選び直してください。', array( $i + 1 ) );
                } else {
                    $issues[] = self::issue( 'EMP001', 'critical', '' === $driver ? '運転者が入力されていません。' : '社員マスタの氏名と一致しません。運転者を選び直してください。', array( $i + 1 ) );
                }
            }

            // 特定できない行は、ほかの行とまとめない（氏名が空の行どうしを1人の勤務にしないため）
            $key = $emp ? 'e' . $emp['id'] : 'r' . $i;
            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = array( 'emp' => $emp, 'driver' => $emp ? $emp['name'] : $driver, 'rows' => array(), 'issues' => array() );
            }
            $groups[ $key ]['rows'][]  = array( 'no' => $i + 1, 'e' => $e );
            $groups[ $key ]['issues'] = array_merge( $groups[ $key ]['issues'], $issues );
        }

        $frames = array();
        foreach ( $groups as $g ) {
            $frames[] = self::build_frame( $ymd, $g, $updated_at );
        }
        return $frames;
    }

    private static function build_frame( $ymd, $g, $updated_at ) {
        $issues = $g['issues'];
        $starts = array();
        $ends   = array();
        $spans  = array(); // 業務ごとの [ 行, 開始, 終了 ]
        $seen   = array();
        $nos    = array();
        $rids   = array();

        foreach ( $g['rows'] as $row ) {
            $no    = $row['no'];
            $e     = $row['e'];
            $nos[] = $no;
            $rids[] = isset( $e['rid'] ) ? $e['rid'] : '';

            // ROL004 完全一致の重複（行の識別子・更新情報以外がすべて同じ）
            $cmp = array_diff_key( $e, array_flip( array( 'rid', 'updAt', 'updBy' ) ) );
            ksort( $cmp );
            $hash = md5( wp_json_encode( $cmp ) );
            if ( isset( $seen[ $hash ] ) ) {
                $issues[] = self::issue( 'ROL004', 'notice', '同じ内容の行が重複しています。1件として扱います。', array( $seen[ $hash ], $no ) );
                continue;
            }
            $seen[ $hash ] = $no;

            $prev      = null;
            $day_unset = false;
            foreach ( TENREC_Daily::PREFIXES as $p ) {
                if ( empty( $e[ $p . 'Time' ] ) ) {
                    continue;
                }
                $m = self::minutes( $e, $p );
                if ( null === $m ) {
                    $issues[] = self::issue( 'ROL003', 'critical', '点呼時刻の形式が正しくありません。', array( $no ) );
                    continue;
                }
                if ( 'g1' !== $p && ( ! isset( $e[ $p . 'Day' ] ) || '' === (string) $e[ $p . 'Day' ] ) ) {
                    $day_unset = true;
                } elseif ( null !== $prev && $m < $prev ) {
                    $issues[] = self::issue( 'ROL003', 'critical', '点呼の時刻が、前の点呼より早くなっています。', array( $no ) );
                }
                $prev = null === $prev ? $m : max( $prev, $m );
            }
            if ( $day_unset ) {
                $issues[] = self::issue( 'ROL003', 'critical', '当日か翌日かが確認されていない点呼があります。', array( $no ) );
            }

            foreach ( self::PAIRS as $pre => $post ) {
                $s = self::minutes( $e, $pre );
                $t = self::minutes( $e, $post );
                if ( null !== $s ) {
                    $starts[] = $s;
                }
                if ( null !== $t ) {
                    $ends[] = $t;
                }
                if ( null === $s && null !== $t ) {
                    $issues[] = self::issue( 'ROL001', 'critical', '乗務前点呼の時刻がありません。', array( $no ) );
                } elseif ( null !== $s && null === $t ) {
                    $issues[] = self::issue( 'ROL002', 'critical', '乗務後点呼の時刻がありません。', array( $no ) );
                } elseif ( null !== $s && null !== $t ) {
                    $spans[] = array( $no, $s, $t );
                }
            }
            if ( null === self::minutes( $e, 'g1' ) && null !== self::minutes( $e, 'g2' ) && null === self::minutes( $e, 'g3' ) ) {
                $issues[] = self::issue( 'ROL001', 'critical', '乗務前点呼の時刻がありません。', array( $no ) );
            }
        }

        // ROL005 同じ日の業務どうしの重なり ／ ROL006 開始が同じで終了が違う
        $n = count( $spans );
        for ( $a = 0; $a < $n; $a++ ) {
            for ( $b = $a + 1; $b < $n; $b++ ) {
                list( $na, $sa, $ta ) = $spans[ $a ];
                list( $nb, $sb, $tb ) = $spans[ $b ];
                if ( $sa === $sb && $ta !== $tb ) {
                    $issues[] = self::issue( 'ROL006', 'warning', '乗務前の時刻が同じで、乗務後の時刻が違う記録があります。', array( $na, $nb ) );
                } elseif ( $sa < $tb && $sb < $ta ) {
                    $issues[] = self::issue( 'ROL005', 'warning', '同じ日の業務の時間が重なっています。', array( $na, $nb ) );
                }
            }
        }

        $start = $starts ? min( $starts ) : null;
        $end   = $ends ? max( $ends ) : null;
        $len   = ( null !== $start && null !== $end && $end > $start ) ? $end - $start : null;
        if ( null !== $start && $start >= 1440 ) {
            // 「翌日」の乗務前点呼は、同じ人の1台目の行があるときだけ正しい（途中で車両を替えた日）
            $issues[] = self::issue( 'ROL003', 'critical', '当日の乗務前点呼がありません。乗務前点呼の「翌日」が正しいか、稼働日が正しいかを確認してください。', $nos );
        }
        if ( null !== $start && $end === $start ) {
            $issues[] = self::issue( 'ROL003', 'critical', '乗務前と乗務後の時刻が同じです。', $nos );
        }
        if ( null !== $len && $len >= 2880 ) {
            $issues[] = self::issue( 'ROL048', 'critical', '勤務枠が48時間以上です。', $nos );
        }

        return array(
            'ymd'           => $ymd,
            'employee_id'   => $g['emp'] ? $g['emp']['id'] : null,
            'employee_code' => $g['emp'] ? $g['emp']['code'] : '',
            'driver'        => $g['driver'],
            'start_min'     => $start,
            'end_min'       => $end,
            'start_at'      => self::to_datetime( $ymd, $start ),
            'end_at'        => self::to_datetime( $ymd, $end ),
            'length_min'    => $len,
            'rows'          => $nos,
            'rids'          => $rids,
            'updated_at'    => $updated_at,
            'issues'        => $issues,
        );
    }

    /**
     * 期間内の勤務枠を返す。
     *
     * @param string   $from        稼働日 YYYYMMDD
     * @param string   $to          稼働日 YYYYMMDD
     * @param int|null $employee_id 指定した社員だけ返す
     */
    public static function get( $from, $to, $employee_id = null ) {
        $frames = array();
        $days   = TENREC_Daily::get_range( self::shift_ymd( $from, -self::MAX_DAY ), self::shift_ymd( $to, self::MAX_DAY ) );
        foreach ( $days as $ymd => $day ) {
            $frames = array_merge( $frames, self::build_day( (string) $ymd, $day['entries'], $day['updatedAt'] ) );
        }

        // ROL007 稼働日が違う勤務枠の重なり
        $by_emp = array();
        foreach ( $frames as $k => $f ) {
            if ( $f['employee_id'] && null !== $f['length_min'] ) {
                $base                            = self::day_number( $f['ymd'] ) * 1440;
                $by_emp[ $f['employee_id'] ][] = array( $k, $base + $f['start_min'], $base + $f['end_min'] );
            }
        }
        foreach ( $by_emp as $list ) {
            $n = count( $list );
            for ( $a = 0; $a < $n; $a++ ) {
                for ( $b = $a + 1; $b < $n; $b++ ) {
                    if ( $list[ $a ][1] < $list[ $b ][2] && $list[ $b ][1] < $list[ $a ][2] ) {
                        foreach ( array( array( $a, $b ), array( $b, $a ) ) as $x ) {
                            $other  = $frames[ $list[ $x[1] ][0] ]['ymd'];
                            $target = $list[ $x[0] ][0];
                            $frames[ $target ]['issues'][] = self::issue(
                                'ROL007',
                                'critical',
                                sprintf( '%d/%d の勤務と時間が重なっています。', (int) substr( $other, 4, 2 ), (int) substr( $other, 6, 2 ) ),
                                $frames[ $target ]['rows']
                            );
                        }
                    }
                }
            }
        }

        return array_values( array_filter( $frames, function ( $f ) use ( $from, $to, $employee_id ) {
            return $f['ymd'] >= $from && $f['ymd'] <= $to && ( null === $employee_id || $f['employee_id'] === (int) $employee_id );
        } ) );
    }

    // ── AJAX ─────────────────────────────────────────────

    /** 1日分の確認事項 */
    public static function ajax_check() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        $ymd = TENREC_Ajax_Helper::ymd_param();
        wp_send_json_success( self::get( $ymd, $ymd ) );
    }
}
