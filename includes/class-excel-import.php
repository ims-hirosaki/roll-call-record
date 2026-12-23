<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 点呼記録簿 Excel の取込（V7 要件 RC-10）
 *
 * 日付シート（YYYYMMDD）が並ぶ月次ブックを読み、点呼記録の行に変換する。
 * 先に preview で差分を見せ、選んだ日だけを TENREC_Daily::import_day() で保存する。
 *
 * ・Excel は 1 運行 1 行。同じ人・同じ車番の行は、画面と同じく 1 行（最大 3 運行）にまとめる
 * ・前の点呼より早い時刻は翌日とし、確認画面に「翌」と表示する
 * ・社員・車番が 1 つに決まらないときは推測せず、Excel の値のまま入れて知らせる
 */
class TENREC_Excel_Import {

    const FIRST_ROW = 7;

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

    private $base;
    private $execs      = array(); // [ 空白を除いた氏名 => マスタの氏名 ]
    private $cars       = array(); // [ 照合用の番号 => [ 車番の表記 => 社員id ] ]
    private $excel_cars = array(); // [ 照合用の番号 => Excel 側の車番の表記 ]

    /**
     * @param string $base  取り込む先の拠点
     * @param array  $execs TENREC_Exec::get_list()
     * @param array  $cars  TENREC_Roster::get()['cars']
     */
    public function __construct( $base, $execs, $cars ) {
        $this->base = $base;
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
                $time = self::to_time( $raw );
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
                $e['base']    = $this->base;

                $day['entries'][] = $e;
                $day['sources'][] = array();
                $open[ $key ]     = array( count( $day['entries'] ) - 1, 0 );
                $emp_base         = $emp ? TENREC_Roster::base_of( $emp ) : '';
                if ( '' !== $emp_base && $emp_base !== $this->base ) {
                    $day['warnings'][] = "{$name}は「{$emp_base}」の社員です。";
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
        $day['entries'] = array_map( array( __CLASS__, 'set_days' ), $day['entries'] );
        foreach ( TENREC_Frame::build_day( $ymd, $day['entries'] ) as $frame ) {
            foreach ( $frame['issues'] as $issue ) {
                $day['warnings'][] = ( '' !== $frame['driver'] ? $frame['driver'] : '運転者なし' ) . '：' . $issue['message'];
            }
        }
        $day['warnings'] = array_values( array_unique( $day['warnings'] ) );
        return $day;
    }

    /** 実施日を入れる。前の点呼より早い時刻は翌日とみなす（画面で時刻を入れたときと同じ決め方） */
    private static function set_days( $e ) {
        $prev = 0;
        foreach ( TENREC_Daily::PREFIXES as $p ) {
            if ( '' === $e[ $p . 'Time' ] ) {
                continue;
            }
            $day             = intdiv( $prev, 1440 );
            $e[ $p . 'Day' ] = (string) $day;
            if ( TENREC_Frame::minutes( $e, $p ) < $prev ) {
                $e[ $p . 'Day' ] = (string) ( $day + 1 );
            }
            $prev = TENREC_Frame::minutes( $e, $p );
        }
        $e['g1Day'] = ''; // 1回目の点呼をした日が稼働日なので、画面でも持たない
        return $e;
    }

    /** Excel の時刻（シリアル値）または "H:MM" を "HH:MM" にする。読み取れなければ空 */
    private static function to_time( $v ) {
        if ( ( is_int( $v ) || is_float( $v ) ) && $v >= 0 ) {
            $min = (int) round( ( $v - floor( $v ) ) * 1440 ) % 1440;
            return sprintf( '%02d:%02d', intdiv( $min, 60 ), $min % 60 );
        }
        return preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)(:\d{2})?$/', trim( (string) $v ), $m ) ? sprintf( '%02d:%02d', $m[1], $m[2] ) : '';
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

    /** 送られたファイルを読む。問題があればエラーを返して終了する */
    private static function parse_upload( $base ) {
        $file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
            wp_send_json_error( array( 'message' => 'ファイルを受け取れませんでした。ファイルが大きすぎないか確認してください。' ) );
        }
        try {
            $roster = TENREC_Roster::get();
            $execs  = array_filter( TENREC_Exec::get_list(), function ( $e ) use ( $base ) {
                return '' === $e['base'] || $base === $e['base'];
            } );
            $import = new self( $base, $execs, $roster['cars'] );
            return $import->parse( $file['tmp_name'], '1' === TENREC_Ajax_Helper::text_param( 'untimed' ) );
        } catch ( RuntimeException $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /** 読み取った内容と、登録済みの記録との差分を返す（保存しない） */
    public static function ajax_preview() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $base  = TENREC_Daily::base_param();
        $days  = self::parse_upload( $base );
        $saved = TENREC_Daily::get_range( (string) min( array_keys( $days ) ), (string) max( array_keys( $days ) ) );
        $out   = array();
        foreach ( $days as $ymd => $d ) {
            $plan  = TENREC_Daily::plan_import( $saved[ $ymd ]['entries'] ?? array(), $d['entries'] );
            $out[] = array(
                'ymd'      => (string) $ymd,
                'added'    => array_map( function ( $i ) use ( $d ) {
                    return self::describe( $d['entries'][ $i ] );
                }, $plan['add'] ),
                'filled'   => array_values( $plan['fill'] ),
                'diffs'    => $plan['diffs'],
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
        $base   = TENREC_Daily::base_param();
        $days   = self::parse_upload( $base );
        $file   = mb_substr( sanitize_text_field( wp_unslash( $_FILES['file']['name'] ) ), 0, 150 );
        $saved  = array();
        $failed = array();
        foreach ( array_unique( array_map( 'strval', TENREC_Ajax_Helper::json_param( 'days' ) ) ) as $ymd ) {
            $result = isset( $days[ $ymd ] ) ? TENREC_Daily::import_day( $ymd, $base, $days[ $ymd ], $file ) : new WP_Error( 'sheet', 'シートがありません。' );
            if ( is_wp_error( $result ) ) {
                $failed[] = array( 'ymd' => $ymd, 'message' => $result->get_error_message() );
            } else {
                $saved[] = $ymd;
            }
        }
        wp_send_json_success( array( 'saved' => $saved, 'failed' => $failed ) );
    }
}
