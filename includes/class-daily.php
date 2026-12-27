<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 日毎点呼記録（wp_tenrec_daily）
 *
 * 1日1行。運行記録（車番・運転者・7回分の点呼・指示事項）は entries 列に JSON 配列で保存する。
 * entries の既存の項目は attendance-manager も読み取っているため変更しないこと（追加は可）。
 *
 * v2.2.0 で追加した項目:
 *   rid             行の識別子（保存・履歴の対象を特定する）。e＋社員id は、社員一覧から入力した行
 *   empId, empCode  社員（wp_emp_master の id と社員コード）。driver には社員マスタの氏名が入る
 *   affId           どの所属の表に書いた行か（wp_mst_affiliation.id。空は未設定）
 *   base            拠点（affId の所属の拠点）
 *   g1Day～g7Day    点呼を実施した日。稼働日から何日後か（0=当日、1=翌日…）。空は「未確認」（以前のデータ）
 *   updAt, updBy    行の最終更新日時・更新者
 *
 * 保存は1日分の上書きではなく、変更した項目だけを、変更前の値と照合して書き込む。
 */
class TENREC_Daily {

    /** 点呼執行者の列 */
    const STAFF_FIELDS = array( 'supervisor', 'manager', 'manager2', 'helper', 'helper2' );

    /** 7回分の点呼。g1・g4・g6＝乗務前、g2＝途中、g3・g5・g7＝乗務後 */
    const PREFIXES = array( 'g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7' );

    /** 画面から変更できる項目（7回分の点呼の項目は is_editable_field() で判定） */
    const ROW_FIELDS   = array( 'car', 'driver', 'empId', 'dest', 'affId', 'note' );
    const POINT_FIELDS = array( 'Method', 'Alco', 'AlcoVal', 'Kakunin', 'Time', 'Day', 'Exec' );

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_DAILY;
    }

    private static function is_ymd( $ymd ) {
        return (bool) preg_match( '/^\d{8}$/', (string) $ymd );
    }

    /** 新しい運行記録 1 行（admin.js の emptyEntry と同じ内容にすること） */
    public static function empty_entry() {
        $e = array( 'car' => '', 'driver' => '', 'dest' => '' );
        foreach ( self::PREFIXES as $p ) {
            $e[ $p . 'Method' ]  = '';
            $e[ $p . 'Alco' ]    = '有';
            $e[ $p . 'AlcoVal' ] = '0';
            $e[ $p . 'Kakunin' ] = '';
            $e[ $p . 'Time' ]    = '';
            $e[ $p . 'Exec' ]    = '';
            $e[ $p . 'Day' ]     = '';
        }
        $e['note']    = '';
        $e['empId']   = '';
        $e['empCode'] = '';
        $e['base']    = '';
        $e['affId']   = '';
        return $e;
    }

    // ── 読み取り ─────────────────────────────────────────

    private static function format_row( $row ) {
        $day = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            $day[ $f ] = (string) $row[ $f ];
        }
        $entries          = json_decode( $row['entries'], true );
        $day['entries']   = self::with_rids( is_array( $entries ) ? $entries : array() );
        $staff            = json_decode( (string) ( $row['staff'] ?? '' ), true );
        $day['staff']     = is_array( $staff ) ? $staff : array();
        $done             = json_decode( (string) ( $row['done'] ?? '' ), true );
        $day['done']      = is_array( $done ) ? $done : array();
        $day['updatedAt'] = (string) $row['updated_at'];
        return $day;
    }

    /**
     * 識別子のない行（v2.1 以前のデータ）に、並び順から決まる識別子を付ける。
     * 最初の保存までは並びが変わらないため、読むたびに同じ値になる。
     */
    private static function with_rids( $entries ) {
        $out = array();
        foreach ( array_values( $entries ) as $i => $e ) {
            if ( ! is_array( $e ) ) {
                continue;
            }
            if ( empty( $e['rid'] ) ) {
                $e['rid'] = 'L' . $i;
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * 期間内の日次記録を取得する。
     *
     * @return array [ 'YYYYMMDD' => [ supervisor, manager, manager2, helper, helper2, staff, done, entries, updatedAt ] ]
     */
    public static function get_range( $from, $to ) {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT ymd, supervisor, manager, manager2, helper, helper2, entries, staff, done, updated_at FROM {$table} WHERE ymd BETWEEN %s AND %s ORDER BY ymd",
            $from, $to
        ), ARRAY_A );

        $result = array();
        foreach ( (array) $rows as $row ) {
            $result[ $row['ymd'] ] = self::format_row( $row );
        }
        return $result;
    }

    /**
     * 1日分を取得する。なければ null。
     */
    public static function get_one( $ymd ) {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT supervisor, manager, manager2, helper, helper2, entries, staff, done, updated_at FROM {$table} WHERE ymd = %s",
            $ymd
        ), ARRAY_A );
        return $row ? self::format_row( $row ) : null;
    }

    private static function empty_day() {
        return array_fill_keys( self::STAFF_FIELDS, '' ) + array( 'staff' => array(), 'done' => array(), 'entries' => array(), 'updatedAt' => '' );
    }

    /**
     * 点呼執行者。拠点ごとの記録がない日（v2.5.0 以前）は、全拠点共通だった記録を使う。
     *
     * @param string $key TENREC_Sheet::staff_key()（拠点名か、分けた所属のキー）
     */
    private static function staff_of( $day, $key ) {
        $src = $day['staff'][ $key ] ?? ( TENREC_Sheet::is_key( $key ) ? array() : $day );
        $out = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            $out[ $f ] = isset( $src[ $f ] ) ? (string) $src[ $f ] : '';
        }
        return $out;
    }

    // ── 書き込み ─────────────────────────────────────────

    private static function error( $code, $message, $data = array() ) {
        return new WP_Error( $code, $message, $data );
    }

    /**
     * 1日分を排他ロックして読み、$fn で変更し、履歴と一緒に書き込む。
     *
     * @param callable $fn function( array $day ): array|WP_Error
     *                     返り値は [ 'day' => 変更後, 'log' => [ [ rid, action, before, after ], ... ] ]
     * @return array|WP_Error 保存後の1日分
     */
    private static function mutate( $ymd, $reason, $fn ) {
        global $wpdb;
        $table = self::table();
        $lock  = 'tenrec_' . md5( DB_NAME . $table . $ymd );

        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
            return self::error( 'busy', 'ほかの人の保存と重なりました。もう一度お試しください。' );
        }

        $wpdb->query( 'START TRANSACTION' );
        $current = self::get_one( $ymd );
        if ( null === $current && $wpdb->last_error ) {
            $result = self::error( 'db', '記録を読み込めなかったため、保存していません。' );
        } else {
            $result = call_user_func( $fn, $current ? $current : self::empty_day() );
        }

        if ( ! is_wp_error( $result ) && $result['log'] ) {
            // 履歴を先に書く。履歴を残せないときは本体も変更しない
            $ok = true;
            foreach ( $result['log'] as $l ) {
                $ok = $ok && TENREC_History::add( $ymd, $l[0], $l[1], $l[2], $l[3], $reason );
            }
            $ok     = $ok && false !== self::write( $ymd, $result['day'] );
            $result = $ok ? $result : self::error( 'db', '保存に失敗しました。' );
        }
        $wpdb->query( is_wp_error( $result ) ? 'ROLLBACK' : 'COMMIT' );
        $saved = is_wp_error( $result ) ? null : self::get_one( $ymd );
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

        if ( is_wp_error( $result ) ) {
            return $result;
        }
        return $saved ? $saved : self::empty_day();
    }

    /**
     * 行の割り当て（TENREC_Sheet::assign_all）のためだけの書き換え。点呼の内容を変えないこと。
     * 勤怠管理が「元データが変わった」と判定しないよう、更新日時も変えない。
     *
     * @return bool
     */
    public static function rewrite_quietly( $ymd, $fn ) {
        global $wpdb;
        $table = self::table();
        $lock  = 'tenrec_' . md5( DB_NAME . $table . $ymd );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
            return false;
        }
        $day = self::get_one( $ymd );
        $ok  = (bool) $day;
        $new = $day ? call_user_func( $fn, $day ) : null;
        if ( $new !== $day ) {
            $ok = false !== $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET entries = %s, done = %s, updated_at = updated_at WHERE ymd = %s",
                wp_json_encode( array_values( $new['entries'] ) ), wp_json_encode( (object) $new['done'] ), $ymd
            ) );
        }
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        return $ok;
    }

    /** 1日分を書き込む。必ず mutate() の中から呼ぶこと */
    private static function write( $ymd, $day ) {
        global $wpdb;
        $table  = self::table();
        $values = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            $values[] = $day[ $f ];
        }
        $values[] = wp_json_encode( array_values( $day['entries'] ) );
        $values[] = wp_json_encode( (object) $day['staff'] );
        $values[] = wp_json_encode( (object) $day['done'] );

        return $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (ymd, supervisor, manager, manager2, helper, helper2, entries, staff, done)
             VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE supervisor=%s, manager=%s, manager2=%s, helper=%s, helper2=%s, entries=%s, staff=%s, done=%s",
            array_merge( array( $ymd ), $values, $values )
        ) );
    }

    private static function find_row( $entries, $rid ) {
        foreach ( $entries as $i => $e ) {
            if ( $e['rid'] === $rid ) {
                return $i;
            }
        }
        return -1;
    }

    private static function is_editable_field( $field ) {
        return in_array( $field, self::ROW_FIELDS, true )
            || ( preg_match( '/^g[1-7]([A-Za-z]+)$/', $field, $m ) && in_array( $m[1], self::POINT_FIELDS, true ) );
    }

    /** 値の形式を確認する。問題があればメッセージを返す */
    private static function validate_value( $field, $value ) {
        if ( '' === $value ) {
            return '';
        }
        if ( preg_match( '/^g[1-7]Time$/', $field ) && ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
            return '点呼時間の形式が正しくありません。';
        }
        if ( preg_match( '/^g[1-7]Day$/', $field ) && ! preg_match( '/^[0-' . TENREC_Frame::MAX_DAY . ']$/', $value ) ) {
            return '点呼を実施した日の指定が正しくありません。';
        }
        return '';
    }

    /** 訂正理由が必要な項目（勤務時間と運転者に関わるもの） */
    private static function needs_reason( $field ) {
        return in_array( $field, array( 'driver', 'empId' ), true ) || (bool) preg_match( '/^g[1-7](Time|Day)$/', $field );
    }

    private static function stamp( $entry ) {
        $entry['updAt'] = current_time( 'mysql' );
        $entry['updBy'] = (string) wp_get_current_user()->display_name;
        return $entry;
    }

    /**
     * 変更前の値（from）が今の値と違えば、ほかの人が先に変更している。
     *
     * @return array 食い違った項目 [ 項目 => 今の値 ]
     */
    private static function conflicts( $current, $changes ) {
        $conflict = array();
        foreach ( $changes as $field => $c ) {
            $now = isset( $current[ $field ] ) ? (string) $current[ $field ] : '';
            if ( $now !== $c['from'] && $now !== $c['to'] ) {
                $conflict[ $field ] = $now;
            }
        }
        return $conflict;
    }

    /**
     * 1行の、変更した項目だけを保存する。
     *
     * @param array $changes [ 項目 => [ from, to ] ]
     * @param bool  $is_new  画面で追加した、まだ保存されていない行か
     */
    public static function save_row( $ymd, $rid, $changes, $is_new, $reason ) {
        return self::mutate( $ymd, $reason, function ( $day ) use ( $ymd, $rid, $changes, $is_new, $reason ) {
            $i       = self::find_row( $day['entries'], $rid );
            $adding  = $i < 0;
            if ( $adding && ! $is_new ) {
                return self::error( 'row_gone', 'この行は、ほかの人が削除しました。最新の内容を表示して確認してください。' );
            }
            $row = $adding ? array( 'rid' => $rid ) + self::empty_entry() : $day['entries'][ $i ];

            $conflict = self::conflicts( $row, $changes );
            if ( $conflict ) {
                return self::error( 'conflict', 'ほかの人が先に変更しました。', array( 'current' => $conflict, 'by' => isset( $row['updBy'] ) ? $row['updBy'] : '' ) );
            }

            $before = array();
            $after  = array();
            foreach ( $changes as $field => $c ) {
                $before[ $field ] = isset( $row[ $field ] ) ? (string) $row[ $field ] : '';
                $row[ $field ]    = $c['to'];
                $after[ $field ]  = $c['to'];
            }

            if ( isset( $changes['affId'] ) ) {
                $row['base'] = TENREC_Sheet::all()[ (int) $row['affId'] ]['base'] ?? '';
            }

            // 運転者：氏名と社員コードは、必ず社員マスタの値を使う
            if ( isset( $changes['empId'] ) || isset( $changes['driver'] ) ) {
                $before += array( 'driver' => isset( $day['entries'][ $i ]['driver'] ) ? $day['entries'][ $i ]['driver'] : '', 'empCode' => isset( $row['empCode'] ) ? $row['empCode'] : '' );
                if ( ! empty( $row['empId'] ) && isset( $changes['empId'] ) ) {
                    $emp = TENREC_Employee::find( $row['empId'] );
                    if ( ! $emp ) {
                        return self::error( 'employee', '社員マスタに、選択した社員が見つかりません。' );
                    }
                    $row['driver']  = $emp['name'];
                    $row['empCode'] = $emp['code'];
                } else {
                    $row['empId']   = '';
                    $row['empCode'] = '';
                }
                $after['driver']  = $row['driver'];
                $after['empCode'] = $row['empCode'];
            }

            foreach ( $before as $field => $v ) {
                if ( (string) $v === (string) $after[ $field ] ) {
                    unset( $before[ $field ], $after[ $field ] );
                }
            }
            if ( ! $before ) {
                return array( 'day' => $day, 'log' => array() );
            }

            // 過去の日の、入力済みの時刻・運転者を直すときは理由が必要（空欄への入力は不要）
            if ( '' === $reason && $ymd < current_time( 'Ymd' ) ) {
                foreach ( $before as $field => $v ) {
                    $linking = 'empId' === $field || ( 'driver' === $field && TENREC_Employee::normalize_name( $v ) === TENREC_Employee::normalize_name( $after['driver'] ) );
                    if ( '' !== (string) $v && self::needs_reason( $field ) && ! $linking ) {
                        return self::error( 'reason_required', '過去の日の記録を訂正します。理由を入力してください。' );
                    }
                }
            }

            $row = self::stamp( $row );
            if ( $adding ) {
                $day['entries'][] = $row;
            } else {
                $day['entries'][ $i ] = $row;
            }
            return array( 'day' => $day, 'log' => array( array( $rid, $adding ? 'row_add' : 'row_update', $before, $after ) ) );
        } );
    }

    /** 点呼執行者の1項目を保存する（同じ拠点の所属で共通。分けた所属は、その所属だけ） */
    public static function save_staff( $ymd, $sheet, $field, $from, $to ) {
        return self::mutate( $ymd, '', function ( $day ) use ( $ymd, $sheet, $field, $from, $to ) {
            $base     = TENREC_Sheet::staff_key( $day, $ymd, $sheet );
            $staff    = self::staff_of( $day, $base );
            $conflict = self::conflicts( $staff, array( $field => array( 'from' => $from, 'to' => $to ) ) );
            if ( $conflict ) {
                return self::error( 'conflict', 'ほかの人が先に変更しました。', array( 'current' => $conflict, 'by' => '' ) );
            }
            if ( $staff[ $field ] === $to ) {
                return array( 'day' => $day, 'log' => array() );
            }
            $before                = array( $field => $staff[ $field ] );
            $staff[ $field ]       = $to;
            $day['staff'][ $base ] = $staff;
            return array( 'day' => $day, 'log' => array( array( '', 'staff_update', $before, array( $field => $to, 'base' => $base ) ) ) );
        } );
    }

    // ── 入力完了（要件 RC-12。V7の「勤務なし」の確定に使う） ──

    /**
     * その日に点呼がない、その所属の社員。
     * 退職済みの社員は、同じ月に点呼がある（その月は在籍していた）人だけを含める。
     *
     * @return array [ absent => [ TENREC_Employee の1件, ... ], unresolved => 社員が決まらない点呼の数 ]
     */
    private static function absent( $ymd, $sheet, $entries ) {
        $sheets     = TENREC_Sheet::all();
        $present    = array();
        $unresolved = 0;
        foreach ( TENREC_Frame::build_day( $ymd, $entries ) as $f ) {
            if ( $f['employee_id'] ) {
                $present[ $f['employee_id'] ] = true;
                continue;
            }
            $row         = array_values( $entries )[ $f['rows'][0] - 1 ];
            $unresolved += self::in_sheet( $row, $sheet, $sheets ) ? 1 : 0;
        }

        $absent = array();
        $worked = null;
        foreach ( TENREC_Employee::all() as $e ) {
            if ( isset( $present[ $e['id'] ] ) || $e['affId'] !== $sheet['id'] ) {
                continue;
            }
            if ( ! $e['active'] ) {
                if ( null === $worked ) {
                    $worked = array();
                    foreach ( self::get_range( substr( $ymd, 0, 6 ) . '01', substr( $ymd, 0, 6 ) . '31' ) as $d => $day ) {
                        foreach ( TENREC_Frame::build_day( (string) $d, $day['entries'] ) as $f ) {
                            $worked[ (int) $f['employee_id'] ] = true;
                        }
                    }
                }
                if ( ! isset( $worked[ $e['id'] ] ) ) {
                    continue;
                }
            }
            $absent[] = $e;
        }
        return array( 'absent' => $absent, 'unresolved' => $unresolved );
    }

    /** 画面でその表に出る行か。所属が決まらない行は、見落とさないよう同じ拠点のすべての表に出す（admin.js の inSheet と同じ） */
    private static function in_sheet( $row, $sheet, $sheets ) {
        $id = TENREC_Sheet::of( $row, $sheets );
        return $id ? $id === $sheet['id'] : in_array( (string) ( $row['base'] ?? '' ), array( '', $sheet['base'] ), true );
    }

    /**
     * 入力完了の状態。
     * missing は、点呼がなく、休みと確認されてもいない社員（完了の後に点呼を消した・所属が変わったなど）。
     */
    public static function done_state( $ymd, $sheet ) {
        $day    = self::get_one( $ymd );
        $day    = $day ? $day : self::empty_day();
        $done   = $day['done'][ TENREC_Sheet::key( $sheet['id'] ) ] ?? null;
        $known  = $done ? array_map( 'intval', (array) $done['absent'] ) : array();
        $now    = self::absent( $ymd, $sheet, $day['entries'] );
        $hidden = TENREC_Roster::hidden( $ymd );
        $people = array();
        foreach ( $now['absent'] as $e ) {
            $people[] = array( 'id' => $e['id'], 'code' => $e['code'], 'name' => $e['name'], 'hidden' => in_array( $e['id'], $hidden, true ), 'confirmed' => in_array( $e['id'], $known, true ) );
        }
        return array(
            'past'       => $ymd < current_time( 'Ymd' ),
            'done'       => $done ? array( 'at' => (string) $done['at'], 'by' => (string) $done['by'] ) : null,
            'absent'     => $people,
            'unresolved' => $now['unresolved'],
        );
    }

    /**
     * その所属の1日分を「入力完了」にする。
     *
     * @param int[] $ids 画面で「点呼なし＝勤務していない」と確認した社員。今の記録と違えば、確認し直してもらう
     */
    public static function set_done( $ymd, $sheet, $ids ) {
        if ( $ymd >= current_time( 'Ymd' ) ) {
            return self::error( 'not_past', '入力完了にできるのは、前の日までです。' );
        }
        return self::mutate( $ymd, '', function ( $day ) use ( $ymd, $sheet, $ids ) {
            $key = TENREC_Sheet::key( $sheet['id'] );
            $now = array_column( self::absent( $ymd, $sheet, $day['entries'] )['absent'], 'id' );
            sort( $now );
            sort( $ids );
            if ( $now !== $ids ) {
                return self::error( 'changed', '確認している間に、点呼の記録か社員の情報が変わりました。もう一度確認してください。' );
            }
            $before              = $day['done'][ $key ] ?? null;
            $day['done'][ $key ] = array( 'at' => current_time( 'mysql' ), 'by' => (string) wp_get_current_user()->display_name, 'absent' => $now );
            return array( 'day' => $day, 'log' => array( array( '', 'day_done', array( 'absent' => $before ? $before['absent'] : array() ), array( 'affId' => $sheet['id'], 'absent' => $now ) ) ) );
        } );
    }

    public static function unset_done( $ymd, $sheet ) {
        return self::mutate( $ymd, '', function ( $day ) use ( $sheet ) {
            $key = TENREC_Sheet::key( $sheet['id'] );
            if ( ! isset( $day['done'][ $key ] ) ) {
                return array( 'day' => $day, 'log' => array() );
            }
            $before = $day['done'][ $key ];
            unset( $day['done'][ $key ] );
            return array( 'day' => $day, 'log' => array( array( '', 'day_undone', array( 'absent' => $before['absent'] ), array( 'affId' => $sheet['id'] ) ) ) );
        } );
    }

    /** 何も入力されていない行か（初期値だけの行） */
    private static function is_blank( $row ) {
        foreach ( self::empty_entry() as $field => $default ) {
            $v = isset( $row[ $field ] ) ? (string) $row[ $field ] : '';
            if ( ! in_array( $field, array( 'base', 'affId' ), true ) && $v !== $default && '' !== $v ) {
                return false;
            }
        }
        return true;
    }

    public static function delete_row( $ymd, $rid, $reason ) {
        return self::mutate( $ymd, $reason, function ( $day ) use ( $rid, $reason ) {
            $i = self::find_row( $day['entries'], $rid );
            if ( $i < 0 ) {
                return array( 'day' => $day, 'log' => array() );
            }
            $row = $day['entries'][ $i ];
            if ( '' === $reason && ! self::is_blank( $row ) ) {
                return self::error( 'reason_required', 'この行を削除します。理由を入力してください。' );
            }
            array_splice( $day['entries'], $i, 1 );
            return array( 'day' => $day, 'log' => array( array( $rid, 'row_delete', array( 'entries' => array( $row ) ), array() ) ) );
        } );
    }

    /**
     * その所属の1日分の行を消す。点呼執行者は、所属で分けているときだけ消す（共通のものは、ほかの所属も使うため）。
     */
    public static function clear( $ymd, $sheet, $reason ) {
        if ( '' === $reason ) {
            return self::error( 'reason_required', 'クリアします。理由を入力してください。' );
        }
        return self::mutate( $ymd, $reason, function ( $day ) use ( $ymd, $sheet ) {
            $sheets  = TENREC_Sheet::all();
            $removed = array();
            $kept    = array();
            foreach ( $day['entries'] as $e ) {
                if ( TENREC_Sheet::of( $e, $sheets ) === $sheet['id'] ) {
                    $removed[] = $e;
                } else {
                    $kept[] = $e;
                }
            }
            $base  = TENREC_Sheet::staff_key( $day, $ymd, $sheet );
            $own   = TENREC_Sheet::is_key( $base );
            $staff = $own ? self::staff_of( $day, $base ) : array();
            if ( ! $removed && ! array_filter( $staff ) ) {
                return array( 'day' => $day, 'log' => array() );
            }
            if ( $own ) {
                $day['staff'][ $base ] = array_fill_keys( self::STAFF_FIELDS, '' );
            }
            $day['entries'] = $kept;
            return array( 'day' => $day, 'log' => array( array( '', 'day_clear', array( 'entries' => $removed, 'staff' => $staff ), array( 'base' => $base, 'affId' => $sheet['id'] ) ) ) );
        } );
    }

    /**
     * 前日の車番・運転者などを追加する。入力済みの行は消さず、その日にすでに行がある人・表示しない人は追加しない。
     * 点呼そのもの（方法・確認・時間・実施日・測定結果・執行者）と指示事項は引き継がない。
     */
    public static function copy_prev( $ymd, $sheet ) {
        $prev_ymd = gmdate( 'Ymd', gmmktime( 0, 0, 0, (int) substr( $ymd, 4, 2 ), (int) substr( $ymd, 6, 2 ) - 1, (int) substr( $ymd, 0, 4 ) ) );
        $prev     = self::get_one( $prev_ymd );
        $rows     = array();
        $sheets   = TENREC_Sheet::all();
        foreach ( $prev ? $prev['entries'] : array() as $e ) {
            if ( ! self::is_blank( $e ) && TENREC_Sheet::of( $e, $sheets ) === $sheet['id'] ) {
                $rows[] = $e;
            }
        }
        if ( ! $rows ) {
            return self::error( 'no_prev', '前日のデータがありません。' );
        }

        $hidden = array_map( function ( $id ) {
            $e = TENREC_Employee::find( $id );
            return $e ? TENREC_Employee::normalize_name( $e['name'] ) : '';
        }, TENREC_Roster::hidden( $ymd ) );

        return self::mutate( $ymd, '', function ( $day ) use ( $ymd, $prev_ymd, $prev, $rows, $hidden, $sheet, $sheets ) {
            // 運転者がいる行は人で、いない行は車番と所属で比べる
            $key = function ( $e ) use ( $sheets ) {
                $name = TENREC_Employee::normalize_name( $e['driver'] ?? '' );
                return '' !== $name ? $name : wp_json_encode( array( $e['car'] ?? '', TENREC_Sheet::of( $e, $sheets ) ) );
            };
            $exists = array_map( $key, $day['entries'] );
            $added  = array();
            foreach ( $rows as $e ) {
                if ( in_array( $key( $e ), $exists, true ) || in_array( $key( $e ), $hidden, true ) ) {
                    continue;
                }
                $new = array( 'rid' => 'r' . str_replace( '-', '', wp_generate_uuid4() ) ) + self::empty_entry();
                foreach ( array( 'car', 'driver', 'empId', 'empCode', 'dest' ) as $f ) {
                    $new[ $f ] = isset( $e[ $f ] ) ? $e[ $f ] : '';
                }
                $new['affId'] = (string) $sheet['id'];
                $new['base']  = $sheet['base'];
                foreach ( self::PREFIXES as $p ) {
                    $new[ $p . 'Alco' ] = isset( $e[ $p . 'Alco' ] ) ? $e[ $p . 'Alco' ] : '有';
                }
                $added[] = self::stamp( $new );
            }
            $base  = TENREC_Sheet::staff_key( $day, $ymd, $sheet );
            $staff = self::fill_staff( $day, $base, self::staff_of( $prev, TENREC_Sheet::staff_key( $prev, $prev_ymd, $sheet ) ) );
            if ( ! $added && ! $staff ) {
                return array( 'day' => $day, 'log' => array() );
            }
            $day['entries'] = array_merge( $day['entries'], $added );
            return array( 'day' => $day, 'log' => array( array( '', 'day_copy', array(), array( 'entries' => $added, 'staff' => $staff, 'base' => $base, 'affId' => $sheet['id'] ) ) ) );
        } );
    }

    /**
     * Excel から読んだ行を、登録済みの行と突き合わせる。登録済みの値は変えず、空欄だけを補う。
     * 違う値のうち、どの行のことか決まるものには rid と、一緒に上書きする組（key）を付ける。
     *
     * @return array [ add => 追加する行の添字, fill => [ rid => [ driver, values ] ], diffs => [ [ driver, field, now, excel, rid, key ] ],
     *                 held => [ rid => [ key => 上書きするまで補わない空欄 ] ], extra => Excel にない登録済みの行, same => 変更のない行数 ]
     */
    public static function plan_import( $current, $incoming ) {
        // 社員が分かる行は人で、分からない行は氏名（なければ車番）で比べる
        $who = function ( $e ) {
            if ( ! empty( $e['empId'] ) ) {
                return 'e' . (int) $e['empId'];
            }
            $hit = TENREC_Employee::match_name( $e['driver'] ?? '' );
            return 1 === count( $hit ) ? 'e' . $hit[0]['id'] : 'n' . ( TENREC_Employee::normalize_name( $e['driver'] ?? '' ) ?: ( $e['car'] ?? '' ) );
        };
        $plan = array( 'add' => array(), 'fill' => array(), 'diffs' => array(), 'held' => array(), 'extra' => array(), 'same' => 0 );
        $used = array();
        $sheets = TENREC_Sheet::all();
        $people = array_count_values( array_map( $who, $incoming ) );
        foreach ( $incoming ? $current : array() as $e ) {
            if ( ! self::is_blank( $e ) && ! isset( $people[ $who( $e ) ] ) && TENREC_Sheet::of( $e, $sheets ) === (int) $incoming[0]['affId'] ) {
                $plan['extra'][] = $e;
            }
        }

        foreach ( $incoming as $i => $new ) {
            $rows = array_values( array_filter( $current, function ( $e ) use ( $who, $new ) {
                return ! self::is_blank( $e ) && $who( $e ) === $who( $new );
            } ) );
            if ( ! $rows ) {
                $plan['add'][] = $i;
                continue;
            }
            $free = array_values( array_filter( $rows, function ( $e ) use ( $used, $new, $sheets ) {
                return ! isset( $used[ $e['rid'] ] ) && in_array( $e['car'] ?? '', array( '', $new['car'] ), true ) && in_array( TENREC_Sheet::of( $e, $sheets ), array( 0, (int) $new['affId'] ), true );
            } ) );
            // 車番だけが違っても、登録済みも Excel も1行ずつなら同じ行と分かる
            $moved = ! $free && 1 === count( $rows ) && 1 === $people[ $who( $new ) ] && '' !== $new['car'] && in_array( TENREC_Sheet::of( $rows[0], $sheets ), array( 0, (int) $new['affId'] ), true );
            $free  = $moved ? $rows : $free;
            if ( ! $free ) {
                $other = array_values( array_filter( $rows, function ( $e ) use ( $new ) {
                    return ( $e['car'] ?? '' ) === $new['car'];
                } ) );
                if ( $other && ! in_array( (int) $new['affId'], array_map( function ( $e ) use ( $sheets ) {
                    return TENREC_Sheet::of( $e, $sheets );
                }, $other ), true ) ) { // 同じ人・同じ車番の行が、別の所属の表にある
                    $plan['diffs'][] = array( 'driver' => $new['driver'], 'field' => 'affId', 'now' => (string) TENREC_Sheet::of( $other[0], $sheets ), 'excel' => $new['affId'] );
                    continue;
                }
                $plan['diffs'][] = array( 'driver' => $new['driver'], 'field' => 'car', 'now' => implode( '・', array_column( $rows, 'car' ) ), 'excel' => $new['car'] );
                continue;
            }
            $row                 = $free[0];
            $used[ $row['rid'] ] = true;
            $values              = array();
            $differs             = false;
            $time_differs        = false;
            $defaults            = self::empty_entry();
            foreach ( $new as $f => $v ) {
                $now = isset( $row[ $f ] ) ? (string) $row[ $f ] : '';
                if ( $now === $v || '' === $v || in_array( $f, array( 'driver', 'empCode', 'base' ), true ) ) {
                    continue;
                }
                if ( preg_match( '/^(g[1-7])(Alco|AlcoVal|Day)$/', $f, $m ) ) {
                    // 初期値のままか入力した値かは、点呼が入っているかで見分ける。実施日は、その時刻のものだけを使う
                    $empty = 'Day' === $m[2]
                        ? '' === $now && in_array( (string) ( $row[ $m[1] . 'Time' ] ?? '' ), array( '', $new[ $m[1] . 'Time' ] ), true )
                        : '' === (string) ( $row[ $m[1] . 'Method' ] ?? '' ) && '' === (string) ( $row[ $m[1] . 'Time' ] ?? '' ) && in_array( $now, array( '', $defaults[ $f ] ), true );
                } else {
                    $empty = '' === $now;
                }
                if ( $empty ) {
                    $values[ $f ] = $v;
                } else {
                    $diff = array( 'driver' => $new['driver'], 'field' => $f, 'now' => $now, 'excel' => $v );
                    if ( ! in_array( $f, array( 'affId', 'empId' ), true ) ) {
                        // 時刻と実施日は組で決まる。確認事項は点呼方法に連動する
                        $key   = preg_match( '/(Time|Day)$/', $f ) ? 'times' : str_replace( 'Kakunin', 'Method', $f );
                        $diff += array( 'rid' => $row['rid'], 'key' => $moved ? 'row' : $key );
                    }
                    $plan['diffs'][] = $diff;
                    $differs         = true;
                    $time_differs    = $time_differs || (bool) preg_match( '/(Time|Day)$/', $f );
                }
            }
            // 実施日（翌日など）はほかの時刻から決めているため、時刻が違う行を一部だけ補うと誤った勤務になる
            if ( $values ) {
                if ( isset( $values['affId'] ) ) {
                    $values['base'] = $new['base'];
                }
                if ( isset( $values['empId'] ) ) {
                    $values['driver']  = $new['driver'];
                    $values['empCode'] = $new['empCode'];
                }
            }
            if ( $values && ( $time_differs || $moved ) ) {
                $plan['held'][ $row['rid'] ] = array( $moved ? 'row' : 'times' => $values );
            } elseif ( $values ) {
                $plan['fill'][ $row['rid'] ] = array( 'driver' => $new['driver'], 'values' => $values );
            } elseif ( ! $differs ) {
                $plan['same']++;
            }
        }
        return $plan;
    }

    /**
     * 登録済みと違う値を、上書きする組ごとにまとめる。
     *
     * @return array [ 印 => [ rid, driver, items => [ [ field, now, excel ] ], values => 上書きする値 ] ]
     *               印は登録済みの値と Excel の値から作る。確認した後にどちらかが変われば、別の印になる
     */
    public static function overwrites( $plan ) {
        $groups = array();
        foreach ( $plan['diffs'] as $d ) {
            if ( ! isset( $d['rid'] ) ) {
                continue;
            }
            $g = &$groups[ $d['rid'] . '|' . $d['key'] ];
            $g = $g ? $g : array( 'rid' => $d['rid'], 'driver' => $d['driver'], 'items' => array(), 'values' => $plan['held'][ $d['rid'] ][ $d['key'] ] ?? array() );
            $g['items'][]              = array( 'field' => $d['field'], 'now' => $d['now'], 'excel' => $d['excel'] );
            $g['values'][ $d['field'] ] = $d['excel'];
            unset( $g );
        }
        $out = array();
        foreach ( $groups as $key => $g ) {
            $out[ md5( $key . wp_json_encode( array( $g['items'], $g['values'] ) ) ) ] = $g;
        }
        return $out;
    }

    /** 画面で人が入れた・直した項目 [ rid => [ 項目 => true ] ]。その後で Excel から上書きした項目は除く */
    public static function edited_fields( $history ) {
        $out = array();
        foreach ( array_reverse( $history ) as $h ) { // 古い順にする
            foreach ( in_array( $h['action'], array( 'row_add', 'row_update', 'row_import' ), true ) ? array_keys( (array) $h['after'] ) : array() as $f ) {
                if ( 'row_import' === $h['action'] ) {
                    unset( $out[ $h['rid'] ][ $f ] );
                } else {
                    $out[ $h['rid'] ][ $f ] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Excel から読んだ1日分を取り込む。登録済みの値は、確認画面で選んだものだけを上書きする。
     *
     * @param array    $data  TENREC_Excel_Import::parse() の1日分
     * @param string[] $picks 上書きする組の印（overwrites()）
     */
    public static function import_day( $ymd, $sheet, $data, $file, $picks = array() ) {
        return self::mutate( $ymd, 'Excel取込：' . $file, function ( $day ) use ( $ymd, $sheet, $data, $picks ) {
            $plan    = self::plan_import( $day['entries'], $data['entries'] );
            $over    = $picks ? array_intersect_key( self::overwrites( $plan ), array_flip( $picks ) ) : array();
            if ( count( $over ) !== count( $picks ) ) {
                return self::error( 'changed', '確認している間に、登録済みの記録が変わりました。この日は何も変えていません。もう一度ファイルを選んで確認してください。' );
            }
            $added   = array();
            $sources = array(); // [ rid => Excel の行番号 ]
            foreach ( $plan['add'] as $i ) {
                $e   = $data['entries'][ $i ];
                $rid = 'e' . $e['empId']; // 社員一覧から入力した行と同じ識別子にし、同時に入力されても1行にまとまるようにする
                if ( '' === $e['empId'] || self::find_row( $day['entries'], $rid ) >= 0 ) {
                    $rid = 'r' . str_replace( '-', '', wp_generate_uuid4() );
                }
                $e                = self::stamp( array( 'rid' => $rid ) + $e );
                $added[]          = $e;
                $day['entries'][] = $e;
                $sources[ $rid ]  = $data['sources'][ $i ];
            }
            foreach ( $plan['fill'] as $rid => $fill ) {
                $i                    = self::find_row( $day['entries'], (string) $rid );
                $day['entries'][ $i ] = self::stamp( array_merge( $day['entries'][ $i ], $fill['values'] ) );
            }
            $before = array();
            $after  = array();
            foreach ( $over as $g ) {
                $i = self::find_row( $day['entries'], $g['rid'] );
                foreach ( $g['values'] as $f => $v ) {
                    $before[ $g['rid'] ][ $f ]  = (string) ( $day['entries'][ $i ][ $f ] ?? '' );
                    $after[ $g['rid'] ][ $f ]   = $v;
                    $day['entries'][ $i ][ $f ] = $v;
                }
                $day['entries'][ $i ] = self::stamp( $day['entries'][ $i ] );
            }
            $log = array();
            foreach ( $after as $rid => $values ) {
                $log[] = array( (string) $rid, 'row_import', $before[ $rid ], $values );
            }
            // 点呼が1件もない日（予定だけのシート）には、執行者も入れない
            $base  = TENREC_Sheet::staff_key( $day, $ymd, $sheet );
            $staff = $data['entries'] ? self::fill_staff( $day, $base, $data['staff'] ) : array();
            if ( ! $added && ! $plan['fill'] && ! $staff ) {
                return array( 'day' => $day, 'log' => $log );
            }
            $import = array( 'entries' => $added, 'filled' => $plan['fill'], 'staff' => $staff, 'base' => $base, 'affId' => $sheet['id'], 'sheet' => $ymd, 'sources' => $sources );
            return array( 'day' => $day, 'log' => array_merge( array( array( '', 'day_import', array(), $import ) ), $log ) );
        } );
    }

    /** 登録済みの点呼執行者のうち、Excel と違うもの [ 項目 => 登録済みの値 ] */
    public static function staff_diffs( $day, $ymd, $sheet, $values ) {
        $out = array();
        foreach ( $day ? self::staff_of( $day, TENREC_Sheet::staff_key( $day, $ymd, $sheet ) ) : array() as $f => $now ) {
            if ( '' !== $now && '' !== (string) ( $values[ $f ] ?? '' ) && $now !== $values[ $f ] ) {
                $out[ $f ] = $now;
            }
        }
        return $out;
    }

    /** 点呼執行者のうち、空欄のところだけを埋める。埋めた項目を返す */
    private static function fill_staff( &$day, $base, $values ) {
        $staff  = self::staff_of( $day, $base );
        $filled = array();
        foreach ( self::STAFF_FIELDS as $f ) {
            if ( '' === $staff[ $f ] && '' !== (string) ( $values[ $f ] ?? '' ) ) {
                $staff[ $f ]  = (string) $values[ $f ];
                $filled[ $f ] = $staff[ $f ];
            }
        }
        if ( $filled && '' !== $base ) {
            $day['staff'][ $base ] = $staff;
        } elseif ( $filled ) {
            $day = $staff + $day; // 拠点を分ける前の履歴からの復元
        }
        return $filled;
    }

    /**
     * 履歴から、消した行を戻す。今ある行は変更しない。執行者は空欄のところだけ戻す。
     */
    public static function restore( $history_id ) {
        $h = TENREC_History::get( $history_id );
        if ( ! $h || ! in_array( $h['action'], array( 'row_delete', 'day_clear' ), true ) ) {
            return self::error( 'not_found', '復元できる履歴が見つかりません。' );
        }
        return self::mutate( $h['ymd'], '履歴 #' . $h['id'] . ' から復元', function ( $day ) use ( $h ) {
            foreach ( TENREC_History::get_day( $h['ymd'] ) as $x ) {
                if ( 'restore' === $x['action'] && isset( $x['after']['from'] ) && $x['after']['from'] === $h['id'] ) {
                    return self::error( 'restored', 'すでに復元されています。' );
                }
            }
            $added = array();
            foreach ( isset( $h['before']['entries'] ) ? $h['before']['entries'] : array() as $e ) {
                if ( self::find_row( $day['entries'], $e['rid'] ) >= 0 ) {
                    if ( ! preg_match( '/^e\d/', $e['rid'] ) ) {
                        continue;
                    }
                    // 社員一覧の行は識別子が社員ごとに決まっている。消したあとに入力し直した行は、別の行として残す
                    $e['rid'] = 'r' . str_replace( '-', '', wp_generate_uuid4() );
                }
                $added[] = $e;
            }
            // v2.5.0 以前に拠点を選んでクリアした履歴には、staff が入っていない
            $base  = (string) ( $h['after']['base'] ?? '' );
            $staff = self::fill_staff( $day, $base, $h['before']['staff'] ?? array() );
            if ( ! $added && ! $staff ) {
                return self::error( 'restored', 'すでに復元されています。' );
            }
            $day['entries'] = array_merge( $day['entries'], $added );
            return array( 'day' => $day, 'log' => array( array( '', 'restore', array(), array( 'entries' => $added, 'staff' => $staff, 'from' => $h['id'], 'base' => $base ) ) ) );
        } );
    }

    // ── AJAX ─────────────────────────────────────────────

    /** 保存系の共通の返却 */
    private static function respond( $result ) {
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array(
                'code'    => $result->get_error_code(),
                'message' => $result->get_error_message(),
                'detail'  => $result->get_error_data(),
            ) );
        }
        wp_send_json_success( $result );
    }

    private static function reason_param() {
        return mb_substr( trim( TENREC_Ajax_Helper::text_param( 'reason' ) ), 0, 200 );
    }

    /** 期間の日次記録を取得 */
    public static function ajax_get_range() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        $from = TENREC_Ajax_Helper::text_param( 'from', '00000000' );
        $to   = TENREC_Ajax_Helper::text_param( 'to', '99999999' );
        if ( ! self::is_ymd( $from ) || ! self::is_ymd( $to ) ) {
            wp_send_json_error( array( 'message' => '日付形式が不正です(YYYYMMDD)' ) );
        }
        wp_send_json_success( (object) self::get_range( $from, $to ) );
    }

    /** 1日分を取得 */
    public static function ajax_get_one() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        $ymd = TENREC_Ajax_Helper::ymd_param();
        $day = self::get_one( $ymd );
        wp_send_json_success( ( $day ? $day : self::empty_day() ) + array( 'hidden' => TENREC_Roster::hidden( $ymd ) ) );
    }

    /**
     * v2.1 以前の画面（1日分を丸ごと上書き）からの保存・削除を断る。
     * ほかの人の入力を消してしまうため。更新前から開いたままの画面だけがここに来る。
     */
    public static function ajax_old_client() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        wp_send_json_error( array( 'code' => 'old_client', 'message' => '画面が古いため保存できません。ページを再読み込みしてください。' ) );
    }

    public static function ajax_save_row() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ymd = TENREC_Ajax_Helper::ymd_param();
        $rid = TENREC_Ajax_Helper::text_param( 'rid' );
        if ( ! preg_match( '/^[A-Za-z0-9]{1,40}$/', $rid ) ) {
            wp_send_json_error( array( 'message' => '行の指定が不正です。' ) );
        }

        $changes = array();
        foreach ( TENREC_Ajax_Helper::json_param( 'changes' ) as $field => $c ) {
            if ( 'base' === $field ) { // v2.12.0 以前の画面
                self::ajax_old_client();
            }
            if ( ! self::is_editable_field( (string) $field ) || ! is_array( $c ) || ! isset( $c['from'], $c['to'] ) || ! is_scalar( $c['from'] ) || ! is_scalar( $c['to'] ) ) {
                wp_send_json_error( array( 'message' => '保存できない項目が含まれています。' ) );
            }
            $to      = sanitize_text_field( (string) $c['to'] );
            if ( 'affId' === $field && '' !== $to && ! isset( TENREC_Sheet::all()[ (int) $to ] ) ) {
                wp_send_json_error( array( 'message' => 'その所属は、点呼の対象になっていません。画面を再読み込みしてください。' ) );
            }
            $invalid = self::validate_value( $field, $to );
            if ( '' !== $invalid ) {
                wp_send_json_error( array( 'message' => $invalid ) );
            }
            $changes[ $field ] = array( 'from' => (string) $c['from'], 'to' => $to );
        }
        if ( ! $changes ) {
            wp_send_json_error( array( 'message' => '変更内容がありません。' ) );
        }
        self::respond( self::save_row( $ymd, $rid, $changes, '1' === TENREC_Ajax_Helper::text_param( 'isNew' ), self::reason_param() ) );
    }

    public static function ajax_save_staff() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $field = TENREC_Ajax_Helper::text_param( 'field' );
        if ( ! in_array( $field, self::STAFF_FIELDS, true ) ) {
            wp_send_json_error( array( 'message' => '保存できない項目が含まれています。' ) );
        }
        self::respond( self::save_staff( TENREC_Ajax_Helper::ymd_param(), TENREC_Sheet::param(), $field, TENREC_Ajax_Helper::text_param( 'from' ), TENREC_Ajax_Helper::text_param( 'to' ) ) );
    }

    public static function ajax_delete_row() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        self::respond( self::delete_row( TENREC_Ajax_Helper::ymd_param(), TENREC_Ajax_Helper::text_param( 'rid' ), self::reason_param() ) );
    }

    public static function ajax_clear() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        self::respond( self::clear( TENREC_Ajax_Helper::ymd_param(), TENREC_Sheet::param(), self::reason_param() ) );
    }

    public static function ajax_copy_prev() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        self::respond( self::copy_prev( TENREC_Ajax_Helper::ymd_param(), TENREC_Sheet::param() ) );
    }

    public static function ajax_done_state() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::done_state( TENREC_Ajax_Helper::ymd_param(), TENREC_Sheet::param() ) );
    }

    public static function ajax_set_done() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $ymd  = TENREC_Ajax_Helper::ymd_param();
        $sheet = TENREC_Sheet::param();
        $ids  = array_map( 'intval', array_filter( TENREC_Ajax_Helper::json_param( 'absent' ), 'is_scalar' ) );
        self::respond( '1' === TENREC_Ajax_Helper::text_param( 'done' ) ? self::set_done( $ymd, $sheet, $ids ) : self::unset_done( $ymd, $sheet ) );
    }

    public static function ajax_restore() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        self::respond( self::restore( (int) TENREC_Ajax_Helper::text_param( 'id' ) ) );
    }
}
