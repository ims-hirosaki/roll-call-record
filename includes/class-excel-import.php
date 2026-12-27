<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 点呼記録簿 Excel の取込（V7 要件 RC-10）
 *
 * 日付シート（YYYYMMDD）が並ぶ月次ブックを読み、点呼記録の行に変換する。
 * 先に preview で差分を見せ、選んだ日だけを TENREC_Daily::import_day() で保存する。
 * 登録済みの値は、確認画面で選んだものだけを上書きする。
 *
 * ・Excel は 1 運行 1 行。同じ人・同じ車番の行は、画面と同じく 1 行（最大 3 運行）にまとめる
 * ・前の点呼より早い時刻は翌日とし、確認画面に「翌」と表示する。33:24 のように日を含む時刻は、その日を使う
 * ・時刻だけで24時間を超える勤務は当日と区別できないため、短すぎる勤務を知らせる
 * ・社員・車番が 1 つに決まらないときは推測せず、Excel の値のまま入れて知らせる
 */
class TENREC_Excel_Import {

    const FIRST_ROW = 7;

    /** これより短い勤務は、終わりが翌日（24時間超）でないかを知らせる（分） */
    const SHORT_MIN = 360;

    /** 点呼執行者（2行目） */
    const STAFF_COLS = array( 'supervisor' => 'Q', 'manager' => 'R', 'manager2' => 'S', 'helper' => 'T', 'helper2' => 'U' );

    /** 点呼1回分の列 */
    const CALL_COLS = array(
        'before' => array( 'Method' => 'D', 'Alco' => 'E', 'AlcoVal' => 'F', 'Time' => 'H', 'Exec' => 'I' ),
        'mid'    => array( 'Method' => 'J', 'Alco' => 'K', 'AlcoVal' => 'L', 'Time' => 'N', 'Exec' => 'O' ),
        'after'  => array( 'Method' => 'P', 'Alco' => 'Q', 'AlcoVal' => 'R', 'Time' => 'T', 'Exec' => 'U' ),
    );

    /** 何運行目をどの欄に入れるか（途中点呼の欄は1運行目だけ） */
    const TRIP_SLOTS = array(
        array( 'before' => 'g1', 'mid' => 'g2', 'after' => 'g3' ),
        array( 'before' => 'g4', 'after' => 'g5' ),
        array( 'before' => 'g6', 'after' => 'g7' ),
    );

    private $sheet;
    private $execs      = array(); // [ 空白を除いた氏名 => マスタの氏名 ]
    private $cars       = array(); // [ 照合用の番号 => [ 車番の表記 => 社員id ] ]
    private $excel_cars = array(); // [ 照合用の番号 => Excel 側の車番の表記 ]

    /**
     * @param array  $sheet 取り込む先の表（TENREC_Sheet::all() の1件）
     * @param array  $execs TENREC_Exec::get_list()
     * @param array  $cars  TENREC_Roster::get()['cars']
     */
    public function __construct( $sheet, $execs, $cars ) {
        $this->sheet = $sheet;
        foreach ( $execs as $e ) {
            $this->execs[ TENREC_Employee::normalize_name( $e['name'] ) ] = $e['name'];
        }
        foreach ( $cars as $c ) {
            $parts = explode( ' ', $c['label'] );
            $this->cars[ TENREC_Roster::normalize_num( end( $parts ) ) ][ $c['label'] ] = (int) $c['empId'];
        }
    }

    /**
     * @param bool $include_untimed 点呼時間が1つもない行（予定など）も取り込むか
     * @return array [ YYYYMMDD => [ staff, entries, sources, skipped, warnings ] ]
     */
    public function parse( $path, $include_untimed = false ) {
        $book = new TENREC_XLSX_Reader( $path );
        foreach ( $book->rows( '車両_運転者マスタ' ) as $r => $cells ) {
            $num = TENREC_Roster::normalize_num( $cells['E'] ?? '' );
            if ( $r > 1 && '' !== $num && ! isset( $this->excel_cars[ $num ] ) ) {
                $this->excel_cars[ $num ] = implode( ' ', array_filter( array_map( function ( $col ) use ( $cells ) {
                    return trim( (string) ( $cells[ $col ] ?? '' ) );
                }, array( 'B', 'C', 'D', 'E' ) ), 'strlen' ) );
            }
        }

        $days = array();
        foreach ( $book->sheet_names() as $name ) {
            if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $name, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
                $days[ $name ] = $this->parse_day( $name, $book->rows( $name ), $include_untimed );
            }
        }
        if ( ! $days ) {
            throw new RuntimeException( '日付（YYYYMMDD）のシートがありません。点呼記録簿の Excel か確認してください。' );
        }
        return self::add_short_warnings( $days );
    }

    /**
     * 終わりが翌日だと24時間を超える勤務は、時刻だけの Excel では当日の短い勤務と区別できない。
     * 推測では直さず、短い勤務を知らせる。翌日のその時刻より前に次の勤務を始めている人は、当日で正しいので除く。
     */
    private static function add_short_warnings( $days ) {
        $frames = array();
        foreach ( $days as $ymd => $d ) {
            foreach ( TENREC_Frame::build_day( (string) $ymd, $d['entries'] ) as $f ) {
                $frames[ $ymd ][ $f['employee_id'] ? 'e' . $f['employee_id'] : 'n' . $f['driver'] ] = $f;
            }
        }
        foreach ( $frames as $ymd => $list ) {
            $next = gmdate( 'Ymd', gmmktime( 0, 0, 0, (int) substr( $ymd, 4, 2 ), (int) substr( $ymd, 6, 2 ) + 1, (int) substr( $ymd, 0, 4 ) ) );
            foreach ( $list as $who => $f ) {
                $start = $frames[ $next ][ $who ]['start_min'] ?? null;
                if ( null === $f['length_min'] || $f['length_min'] >= self::SHORT_MIN || $f['end_min'] >= 1440 || ( null !== $start && $start < $f['end_min'] ) ) {
                    continue;
                }
                $days[ $ymd ]['warnings'][] = sprintf(
                    '%s：%02d:%02d ～ %02d:%02d の短い勤務です。終わりが翌日の場合は、取り込んだ後に画面で「翌日」を選んでください。',
                    $f['driver'], intdiv( $f['start_min'], 60 ), $f['start_min'] % 60, intdiv( $f['end_min'], 60 ), $f['end_min'] % 60
                );
            }
        }
        return $days;
    }

    private static function text( $cells, $col ) {
        return sanitize_text_field( (string) ( $cells[ $col ] ?? '' ) );
    }

    private function parse_day( $ymd, $rows, $include_untimed ) {
        $day = array( 'staff' => array(), 'entries' => array(), 'sources' => array(), 'skipped' => array(), 'warnings' => array() );

        // 列の位置が違う様式を、ずれたまま取り込まない
        $expected = array( array( 4, 'A', '登録車番' ), array( 5, 'H', '点呼時間' ), array( 5, 'N', '点呼時間' ), array( 5, 'T', '点呼時間' ) );
        foreach ( $expected as list( $r, $col, $label ) ) {
            if ( false === strpos( self::text( $rows[ $r ] ?? array(), $col ), $label ) ) {
                $day['warnings'][] = '見出しの位置が想定と違うため、このシートは読み取れません。';
                return $day;
            }
        }
        $open = array(); // [ 人と車番 => [ entries の添字, 入れた運行数 ] ]
        foreach ( $rows as $r => $cells ) {
            if ( $r < self::FIRST_ROW ) {
                continue;
            }
            $num = self::text( $cells, 'A' );
            if ( 0 === strpos( $num, '注' ) ) {
                break; // 欄外の注記
            }
            $name = self::text( $cells, 'B' );
            $name = '0' === $name ? '' : $name; // 乗務員が空欄の車両を引いた数式の結果
            $dest = self::text( $cells, 'C' );
            $note = self::text( $cells, 'V' );
            $note = in_array( $note, array( '[指示事項]', '[報告事項]' ), true ) ? '' : $note; // 欄の見出し
            $who  = "{$r}行目 " . ( '' !== $name ? $name : "車番{$num}" );

            $calls = array();
            $timed = false;
            foreach ( self::CALL_COLS as $kind => $cols ) {
                $raw  = $cells[ $cols['Time'] ] ?? '';
                list( $time, $date ) = self::to_time( $raw, $ymd );
                if ( '' === $time && '' !== $raw ) {
                    $day['warnings'][] = "{$who}：点呼時間「{$raw}」を読み取れません。";
                }
                $method = self::text( $cells, $cols['Method'] );
                if ( '' === $time && '' === $method ) {
                    continue;
                }
                if ( ! in_array( $method, array( '', '電話', '対面' ), true ) ) {
                    $day['warnings'][] = "{$who}：点呼方法「{$method}」は画面の選択肢にありません。";
                }
                $timed          = $timed || '' !== $time;
                $calls[ $kind ] = array(
                    'Method'  => $method,
                    'Alco'    => self::text( $cells, $cols['Alco'] ) ?: '有',
                    'AlcoVal' => '' !== self::text( $cells, $cols['AlcoVal'] ) ? self::text( $cells, $cols['AlcoVal'] ) : '0',
                    'Kakunin' => '' !== $method ? '〇' : '', // 画面と同じく、点呼方法に連動させる
                    'Time'    => $time,
                    'Day'     => $date > 0 ? (string) $date : '', // set_days() で決め直す
                    'Exec'    => $this->exec_name( self::text( $cells, $cols['Exec'] ), $day['warnings'] ),
                );
            }

            if ( ! $timed && ( ! $include_untimed || ( ! $calls && '' === $dest ) ) ) {
                if ( $calls || '' !== $dest ) {
                    $day['skipped'][] = trim( "{$num} {$name} {$dest}" );
                }
                if ( '' !== $note ) {
                    $day['warnings'][] = "{$r}行目の指示・報告事項は取り込みません：{$note}";
                }
                continue;
            }

            $hit  = TENREC_Employee::match_name( $name );
            $emp  = 1 === count( $hit ) ? $hit[0] : null;
            $car  = $this->car_label( $num, $emp, $day['warnings'] );
            $key  = ( $emp ? $emp['id'] : $name ) . '|' . $car;
            $trip = '' !== $name && isset( $open[ $key ] ) ? $open[ $key ][1] : 0;
            if ( ! isset( self::TRIP_SLOTS[ $trip ] ) || ( $trip && isset( $calls['mid'] ) ) ) {
                $day['warnings'][] = "{$who}：1行に収まらない運行のため、別の行にします。";
                $trip              = 0;
            }
            if ( 0 === $trip ) {
                $e            = TENREC_Daily::empty_entry();
                $e['car']     = $car;
                $e['driver']  = $emp ? $emp['name'] : $name;
                $e['empId']   = $emp ? (string) $emp['id'] : '';
                $e['empCode'] = $emp ? $emp['code'] : '';
                $e['base']    = $this->sheet['base'];
                $e['affId']   = (string) $this->sheet['id'];

                $day['entries'][] = $e;
                $day['sources'][] = array();
                $open[ $key ]     = array( count( $day['entries'] ) - 1, 0 );
                if ( $emp && $emp['affId'] !== $this->sheet['id'] ) {
                    $day['warnings'][] = "{$name}は「" . ( '' !== $emp['aff'] ? $emp['aff'] : '未所属' ) . '」の社員です。';
                }
            }

            $i = $open[ $key ][0];
            foreach ( $calls as $kind => $call ) {
                foreach ( $call as $f => $v ) {
                    $day['entries'][ $i ][ self::TRIP_SLOTS[ $trip ][ $kind ] . $f ] = $v;
                }
            }
            foreach ( array( 'dest' => $dest, 'note' => $note ) as $f => $v ) {
                $day['entries'][ $i ][ $f ] = implode( '／', array_filter( array( $day['entries'][ $i ][ $f ], $v ), 'strlen' ) );
            }
            $day['sources'][ $i ][] = $r;
            $open[ $key ][1]++;
        }

        if ( ! $day['entries'] ) {
            return $day;
        }
        foreach ( self::STAFF_COLS as $field => $col ) {
            $day['staff'][ $field ] = $this->exec_name( self::text( $rows[2] ?? array(), $col ), $day['warnings'] );
        }
        $day['entries'] = self::set_start_days( $day['entries'], $day['warnings'] );
        foreach ( TENREC_Frame::build_day( $ymd, $day['entries'] ) as $frame ) {
            foreach ( $frame['issues'] as $issue ) {
                $day['warnings'][] = ( '' !== $frame['driver'] ? $frame['driver'] : '運転者なし' ) . '：' . $issue['message'];
            }
        }
        $day['warnings'] = array_values( array_unique( $day['warnings'] ) );
        return $day;
    }

    /**
     * 途中で車両を替えた人は、車両ごとに行が分かれる。2台目の乗務前点呼が24時以降なら、翌日とする。
     * 時刻だけでは翌日か当日か（行の順が逆なだけか）を決められないときは、推測せずに知らせる。
     */
    private static function set_start_days( $entries, &$warnings ) {
        $first = array(); // [ 人 => 当日の乗務前点呼の時刻 ]
        $who   = function ( $e ) {
            return '' !== $e['empId'] ? 'e' . $e['empId'] : ( '' !== $e['driver'] ? 'n' . $e['driver'] : '' );
        };
        foreach ( $entries as $e ) {
            if ( '' !== $e['g1Time'] && 0 === (int) $e['g1Day'] && '' !== $who( $e ) ) {
                $first[ $who( $e ) ][] = $e['g1Time'];
            }
        }
        $seen = array();
        foreach ( $entries as $i => $e ) {
            $key  = $who( $e );
            $next = '' !== $e['g1Time'] && (int) $e['g1Day'] > 0;
            if ( $next && ! isset( $first[ $key ] ) ) {
                $warnings[] = ( $e['driver'] ?: '運転者なし' ) . '：乗務前の点呼時間が24時以降です。稼働日が正しいか確認してください。';
                $next       = false;
            } elseif ( ! $next && '' !== $key && '' !== $e['g1Time'] ) {
                if ( isset( $seen[ $key ] ) && $e['g1Time'] < $seen[ $key ] ) {
                    $warnings[] = "{$e['driver']}（{$e['car']}）：乗務前の点呼 {$e['g1Time']} が、前の行の {$seen[ $key ]} より早い時刻です。車両を替えた翌日の点呼なら、取り込んだ後に画面で「翌日」を選んでください。";
                }
                $seen[ $key ] = max( $seen[ $key ] ?? '', $e['g1Time'] );
            }
            $entries[ $i ] = self::set_days( $e, $next );
        }
        return $entries;
    }

    /** 実施日を入れる。Excel の時刻に日が含まれていればそれを使い、前の点呼より早い時刻は翌日とみなす */
    private static function set_days( $e, $next = false ) {
        $prev = 0;
        foreach ( TENREC_Daily::PREFIXES as $p ) {
            if ( '' === $e[ $p . 'Time' ] ) {
                continue;
            }
            $day             = max( intdiv( $prev, 1440 ), 'g1' === $p && ! $next ? 0 : (int) $e[ $p . 'Day' ] );
            $e[ $p . 'Day' ] = (string) $day;
            if ( TENREC_Frame::minutes( $e, $p ) < $prev ) {
                $e[ $p . 'Day' ] = (string) ( $day + 1 );
            }
            $prev = TENREC_Frame::minutes( $e, $p );
        }
        if ( ! $next ) {
            $e['g1Day'] = ''; // 1回目の点呼をした日が稼働日。2台目の行が翌日のときだけ値を持つ
        }
        return $e;
    }

    /**
     * Excel の時刻（シリアル値）または "H:MM" を [ "HH:MM", 何日後か ] にする。読み取れなければ時刻は空。
     * 1.39（33:24）のような1以上の値は翌日以降、日付つきの値はシートの日付からの日数とする。
     */
    private static function to_time( $v, $ymd ) {
        if ( ( is_int( $v ) || is_float( $v ) ) && $v >= 0 ) {
            $min = (int) round( $v * 1440 );
            $day = intdiv( $min, 1440 );
            if ( $day > TENREC_Frame::MAX_DAY ) {
                // 25569 = 1970-01-01 のシリアル値
                $day -= 25569 + intdiv( gmmktime( 0, 0, 0, (int) substr( $ymd, 4, 2 ), (int) substr( $ymd, 6, 2 ), (int) substr( $ymd, 0, 4 ) ), 86400 );
            }
            $min %= 1440;
        } elseif ( preg_match( '/^(\d{1,3}):([0-5]\d)(:\d{2})?$/', trim( (string) $v ), $m ) ) {
            $day = intdiv( (int) $m[1], 24 );
            $min = (int) $m[1] % 24 * 60 + (int) $m[2];
        } else {
            return array( '', 0 );
        }
        return $day < 0 || $day > TENREC_Frame::MAX_DAY ? array( '', 0 ) : array( sprintf( '%02d:%02d', intdiv( $min, 60 ), $min % 60 ), $day );
    }

    private function exec_name( $name, &$warnings ) {
        $key = TENREC_Employee::normalize_name( $name );
        if ( '' === $key || isset( $this->execs[ $key ] ) ) {
            return '' === $key ? '' : $this->execs[ $key ];
        }
        $warnings[] = "点呼執行者「{$name}」が執行者マスタにありません。";
        return $name;
    }

    /** Excel の車番（一連指定番号）を、画面の車番の表記にする */
    private function car_label( $num, $emp, &$warnings ) {
        if ( '' === $num ) {
            return '';
        }
        $key   = TENREC_Roster::normalize_num( $num );
        $hits  = $this->cars[ $key ] ?? array();
        $excel = $this->excel_cars[ $key ] ?? $num;
        if ( 1 === count( $hits ) ) {
            return (string) key( $hits );
        }
        if ( isset( $hits[ $excel ] ) ) {
            return $excel;
        }
        $own = $emp ? array_keys( $hits, $emp['id'], true ) : array();
        if ( 1 === count( $own ) ) {
            return (string) $own[0];
        }
        $warnings[] = $hits ? "車番「{$num}」の車両が複数あり、決められません。" : "車番「{$num}」が車両マスタにありません。";
        return $excel;
    }

    // ── 確認画面 ─────────────────────────────────────────

    /** 確認画面に出す1行の説明 */
    private static function describe( $e ) {
        $times = array();
        foreach ( TENREC_Daily::PREFIXES as $p ) {
            if ( '' !== $e[ $p . 'Time' ] ) {
                $n       = (int) $e[ $p . 'Day' ];
                $times[] = ( $n ? ( 1 === $n ? '翌' : "{$n}日後" ) : '' ) . $e[ $p . 'Time' ];
            }
        }
        return implode( '　', array( $e['driver'] ?: '運転者なし', $e['car'], $e['dest'], implode( ' → ', $times ) ?: '時間なし' ) );
    }

    /** ブックは所属ごとに分かれている。開いている表と違う所属のブックらしければ、その所属名 */
    private static function other_sheet( $days, $sheet ) {
        $affs = array();
        foreach ( $days as $d ) {
            foreach ( $d['entries'] as $e ) {
                $emp = '' !== $e['empId'] ? TENREC_Employee::find( $e['empId'] ) : null;
                if ( $emp ) {
                    $affs[ $emp['id'] ] = $emp['affId'];
                }
            }
        }
        $sheets = TENREC_Sheet::all();
        $id     = $affs ? TENREC_Sheet::majority( $affs, $sheets ) : 0;
        return $id && $id !== $sheet['id'] ? $sheets[ $id ]['name'] : '';
    }

    /** 送られたファイルを読む。問題があればエラーを返して終了する */
    private static function parse_upload( $sheet ) {
        $file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
            wp_send_json_error( array( 'message' => 'ファイルを受け取れませんでした。ファイルが大きすぎないか確認してください。' ) );
        }
        try {
            $roster = TENREC_Roster::get();
            $execs  = array_filter( TENREC_Exec::get_list(), function ( $e ) use ( $sheet ) {
                return in_array( $e['base'], array( '', $sheet['base'], TENREC_Sheet::key( $sheet['id'] ) ), true );
            } );
            $import = new self( $sheet, $execs, $roster['cars'] );
            $days   = $import->parse( $file['tmp_name'], '1' === TENREC_Ajax_Helper::text_param( 'untimed' ) );
            $other  = self::other_sheet( $days, $sheet );
            if ( '' !== $other ) {
                throw new RuntimeException( "このファイルの社員は、半分より多くが「{$other}」の所属です。「{$other}」の表を開いて取り込んでください。" );
            }
            return $days;
        } catch ( RuntimeException $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /** 読み取った内容と、登録済みの記録との差分を返す（保存しない） */
    public static function ajax_preview() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $sheet = TENREC_Sheet::param();
        $days  = self::parse_upload( $sheet );
        $saved = TENREC_Daily::get_range( (string) min( array_keys( $days ) ), (string) max( array_keys( $days ) ) );
        $out   = array();
        foreach ( $days as $ymd => $d ) {
            $plan  = TENREC_Daily::plan_import( $saved[ $ymd ]['entries'] ?? array(), $d['entries'] );
            foreach ( $d['entries'] ? TENREC_Daily::staff_diffs( $saved[ $ymd ] ?? null, (string) $ymd, $sheet, $d['staff'] ) : array() as $f => $now ) {
                $plan['diffs'][] = array( 'driver' => '点呼執行者', 'field' => $f, 'now' => $now, 'excel' => $d['staff'][ $f ] );
            }
            $over   = TENREC_Daily::overwrites( $plan );
            $edited = $over ? TENREC_Daily::edited_fields( TENREC_History::get_day( (string) $ymd ) ) : array();
            foreach ( $over as $sig => $g ) {
                $over[ $sig ] = array( 'sig' => $sig, 'driver' => $g['driver'], 'items' => $g['items'], 'edited' => (bool) array_intersect_key( $edited[ $g['rid'] ] ?? array(), $g['values'] ) );
            }
            $out[] = array(
                'ymd'      => (string) $ymd,
                'over'     => array_values( $over ),
                'extra'    => array_map( array( __CLASS__, 'describe' ), $plan['extra'] ),
                'added'    => array_map( function ( $i ) use ( $d ) {
                    return self::describe( $d['entries'][ $i ] );
                }, $plan['add'] ),
                'filled'   => array_values( $plan['fill'] ),
                'diffs'    => array_values( array_filter( $plan['diffs'], function ( $d ) {
                    return ! isset( $d['rid'] );
                } ) ),
                'same'     => $plan['same'],
                'skipped'  => $d['skipped'],
                'warnings' => $d['warnings'],
            );
        }
        wp_send_json_success( $out );
    }

    /** 選んだ日を保存する。画面から送られた値は使わず、ファイルを読み直す */
    public static function ajax_run() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $sheet  = TENREC_Sheet::param();
        $days   = self::parse_upload( $sheet );
        $file   = mb_substr( sanitize_text_field( wp_unslash( $_FILES['file']['name'] ) ), 0, 150 );
        $saved  = array();
        $failed = array();
        $over   = TENREC_Ajax_Helper::json_param( 'over' ); // [ 日付 => 上書きする組の印 ]
        foreach ( array_unique( array_map( 'strval', TENREC_Ajax_Helper::json_param( 'days' ) ) ) as $ymd ) {
            $result = isset( $days[ $ymd ] ) ? TENREC_Daily::import_day( $ymd, $sheet, $days[ $ymd ], $file, array_values( array_unique( array_map( 'strval', (array) ( $over[ $ymd ] ?? array() ) ) ) ) ) : new WP_Error( 'sheet', 'シートがありません。' );
            if ( is_wp_error( $result ) ) {
                $failed[] = array( 'ymd' => $ymd, 'message' => $result->get_error_message() );
            } else {
                $saved[] = $ymd;
            }
        }
        wp_send_json_success( array( 'saved' => $saved, 'failed' => $failed ) );
    }
}
