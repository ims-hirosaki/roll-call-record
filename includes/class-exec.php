<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 執行者（点呼執行者）マスタ（wp_tenrec_execs）
 */
class TENREC_Exec {

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_EXECS;
    }

    /**
     * 一覧を取得する。
     *
     * @return array [ [ id, name, day, start, end, base ], ... ]
     */
    public static function get_list() {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results(
            "SELECT id, name, day_type, start_time, end_time, base FROM {$table} ORDER BY sort_order, id",
            ARRAY_A
        );
        return array_map( function ( $r ) {
            return array(
                'id'    => (int) $r['id'],
                'name'  => $r['name'],
                'day'   => $r['day_type'],
                'start' => $r['start_time'],
                'end'   => $r['end_time'],
                'base'  => $r['base'],
            );
        }, (array) $rows );
    }

    /**
     * 追加する。
     *
     * @return int|false 追加した ID
     */
    public static function insert( $data ) {
        global $wpdb;
        $ok = $wpdb->insert( self::table(), array(
            'name'       => $data['name'],
            'day_type'   => $data['day'],
            'start_time' => $data['start'],
            'end_time'   => $data['end'],
            'base'       => $data['base'],
        ) );
        return $ok ? (int) $wpdb->insert_id : false;
    }

    public static function delete( $id ) {
        global $wpdb;
        return $wpdb->delete( self::table(), array( 'id' => (int) $id ) );
    }

    /**
     * 担当の選択肢 [ CSV での書き方 => 保存する値 ]。拠点か、所属（「所属:名前」と書く。拠点と同じ名前の所属があるため）
     */
    private static function targets() {
        $out = array();
        foreach ( TENREC_Base::active() as $base ) {
            $out[ $base ] = $base;
        }
        foreach ( TENREC_Sheet::all() as $id => $s ) {
            $out[ '所属:' . $s['name'] ] = TENREC_Sheet::key( $id );
        }
        return $out;
    }

    /**
     * CSV の各行を調べて、登録するかどうかを決める（登録はしない）。
     * 登録済みの行は変えない。曜日区分・時刻・拠点が読めない行は、推測で直さずエラーにする
     * （空や誤りのまま入れると、点呼画面で全時間帯の執行者として選ばれてしまうため）。
     *
     * @param array $items    [ [ name, day, start, end, base ], ... ]　base がない行は、拠点の列がない CSV
     * @param array $existing get_list() の結果
     * @param array $bases    担当の選択肢（targets()）
     * @return array [ [ name, day, start, end, base, status: new|same|error, note ], ... ]
     */
    public static function plan_bulk( $items, $existing, $bases ) {
        $names = array(); // [ 空白を除いた氏名 => 登録済みの表記 ]
        $known = array(); // [ 氏名・曜日・時間帯 => [ 拠点, ... ] ]
        $key   = function ( $r ) {
            return implode( '|', array( TENREC_Employee::normalize_name( $r['name'] ), $r['day'], $r['start'], $r['end'] ) );
        };
        foreach ( $existing as $e ) {
            $names += array( TENREC_Employee::normalize_name( $e['name'] ) => $e['name'] );
            $known[ $key( $e ) ][] = $e['base'];
        }

        $plan = array();
        foreach ( (array) $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $get = function ( $field ) use ( $item ) {
                $v = $item[ $field ] ?? '';
                return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
            };
            $name   = $get( 'name' );
            $day    = self::csv_day( $get( 'day' ) );
            $start  = self::csv_time( $get( 'start' ) );
            $end    = self::csv_time( $get( 'end' ) );
            $base   = '全拠点' === $get( 'base' ) ? '' : str_replace( '：', ':', $get( 'base' ) );
            $base   = $bases[ $base ] ?? $base;
            $errors = array();
            if ( '' === TENREC_Employee::normalize_name( $name ) ) {
                $errors[] = '名前がありません';
            } elseif ( mb_strlen( $name ) > 100 ) {
                $errors[] = '名前が長すぎます';
            }
            if ( null === $day ) {
                $errors[] = '曜日区分は「月曜日」～「日曜日」か「全日」にしてください';
            }
            if ( null === $start || null === $end ) {
                $errors[] = '時刻は 9:00 のように入力してください（0:00～47:59。24:00 以降は翌日）';
            } elseif ( ( '' === $start ) !== ( '' === $end ) ) {
                $errors[] = '開始時刻と終了時刻は、両方入れるか、両方空にしてください';
            } elseif ( $end < $start && ( '全日' !== $day || $start >= '24:00' ) && ! isset( $known[ $key( compact( 'name', 'day', 'start', 'end' ) ) ] ) ) {
                $errors[] = '終了時刻が開始時刻より前です。翌日まで続く場合は、翌日の 7:59 を 31:59 のように入力してください';
            }
            if ( '' !== $base && ! in_array( $base, $bases, true ) ) {
                $errors[] = "拠点（所属）「{$base}」は登録がありません";
            }

            $row = array(
                'name'  => $names[ TENREC_Employee::normalize_name( $name ) ] ?? $name,
                'day'   => $day ?? $get( 'day' ),
                'start' => $start ?? $get( 'start' ),
                'end'   => $end ?? $get( 'end' ),
                'base'  => $base,
            );
            if ( $errors ) {
                $plan[] = $row + array( 'status' => 'error', 'note' => implode( '。', $errors ) );
                continue;
            }
            $k     = $key( $row );
            $found = $known[ $k ] ?? array();
            if ( '月～土' === $day && ! $found ) { // 以前の区分。登録済みの行だけ残す
                $plan[] = $row + array( 'status' => 'error', 'note' => '「月～土」は使わなくなりました。月曜日から土曜日まで、曜日ごとの行に分けてください' );
                continue;
            }
            if ( $found && ( ! isset( $item['base'] ) || in_array( $base, $found, true ) ) ) {
                $row['base'] = isset( $item['base'] ) ? $base : $found[0];
                $plan[]      = $row + array( 'status' => 'same', 'note' => '' );
                continue;
            }
            $names += array( TENREC_Employee::normalize_name( $name ) => $name );
            $known[ $k ][] = $base;
            $plan[] = $row + array( 'status' => 'new', 'note' => $found ? '同じ時間帯が別の拠点で登録済みです' : '' );
        }
        return $plan;
    }

    /** 曜日区分。「～」の文字の違い（Excel・Mac・半角）はそろえる。読めなければ null */
    private static function csv_day( $text ) {
        $text = str_replace( array( "\u{301C}", '~' ), '～', TENREC_Employee::normalize_name( $text ) );
        if ( '月～土' === $text || '全日' === $text ) {
            return $text;
        }
        return preg_match( '/^([月火水木金土日])(曜日?)?$/u', $text, $m ) ? $m[1] . '曜日' : null;
    }

    /** 時刻を HH:MM にそろえる（24:00～47:59 は翌日）。空は空のまま、読めなければ null */
    private static function csv_time( $text ) {
        $text = TENREC_Employee::normalize_name( mb_convert_kana( $text, 'as' ) );
        if ( '' === $text ) {
            return '';
        }
        if ( ! preg_match( '/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $text, $m ) || $m[1] > 47 || $m[2] > 59 ) {
            return null;
        }
        return sprintf( '%02d:%02d', $m[1], $m[2] );
    }

    // ── AJAX ─────────────────────────────────────────────

    /** CSV 一括登録。commit が 1 でなければ、確認用の結果だけを返す */
    public static function ajax_bulk() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $plan  = self::plan_bulk( TENREC_Ajax_Helper::json_param( 'items' ), self::get_list(), self::targets() );
        $added = 0;
        if ( '1' === TENREC_Ajax_Helper::text_param( 'commit' ) ) {
            foreach ( $plan as $row ) {
                if ( 'new' !== $row['status'] ) {
                    continue;
                }
                if ( ! self::insert( $row ) ) {
                    wp_send_json_error( array( 'message' => "{$added}件を登録したところで失敗しました。もう一度CSVを選ぶと、残りだけを登録できます。" ) );
                }
                $added++;
            }
        }
        wp_send_json_success( array( 'rows' => $plan, 'added' => $added ) );
    }

    public static function ajax_get_list() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::get_list() );
    }

    public static function ajax_save() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $item = array();
        foreach ( array( 'name', 'day', 'start', 'end', 'base' ) as $field ) {
            $item[ $field ] = TENREC_Ajax_Helper::text_param( $field );
        }
        $row = self::plan_bulk( array( $item ), self::get_list(), self::targets() )[0];
        if ( 'new' !== $row['status'] ) {
            wp_send_json_error( array( 'message' => 'same' === $row['status'] ? '同じ内容が登録済みです。' : $row['note'] ) );
        }
        $id = self::insert( $row );
        if ( ! $id ) {
            wp_send_json_error( array( 'message' => '追加に失敗しました。' ) );
        }
        unset( $row['status'], $row['note'] );
        wp_send_json_success( array( 'id' => $id ) + $row );
    }

    /** 担当する拠点か所属を変える（空 = 全拠点） */
    public static function ajax_set_base() {
        global $wpdb;
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $base = TENREC_Ajax_Helper::text_param( 'base' );
        $base = in_array( $base, self::targets(), true ) ? $base : '';
        if ( false === $wpdb->update( self::table(), array( 'base' => $base ), array( 'id' => (int) TENREC_Ajax_Helper::text_param( 'id' ) ) ) ) {
            wp_send_json_error( array( 'message' => '保存に失敗しました。' ) );
        }
        wp_send_json_success();
    }

    public static function ajax_delete() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        if ( $id <= 0 ) {
            wp_send_json_error( array( 'message' => '無効な ID です。' ) );
        }
        self::delete( $id );
        wp_send_json_success();
    }
}
