<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 車両・運転者マスタ（wp_tenrec_vehicles）
 */
class TENREC_Vehicle {

    /** 画面側のキー => DB の列 */
    const FIELD_MAP = array(
        'seq'     => 'seq',
        'bureau'  => 'bureau',
        'classNo' => 'class_no',
        'usage'   => 'usage_type',
        'num'     => 'num',
        'type'    => 'vehicle_type',
        'driver'  => 'driver',
        'tel'     => 'tel',
    );

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . TENREC_TABLE_VEHICLES;
    }

    /**
     * 画面側の形式の配列を DB の列に変換し、無害化する。
     */
    public static function to_db( $item ) {
        $data = array();
        foreach ( self::FIELD_MAP as $key => $col ) {
            $value        = isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) ? (string) $item[ $key ] : '';
            $data[ $col ] = sanitize_text_field( $value );
        }
        // 拠点の列がない CSV で上書きしても、登録済みの拠点を消さない
        if ( isset( $item['base'] ) && is_scalar( $item['base'] ) ) {
            $data['base'] = TENREC_Base::valid( (string) $item['base'] );
        }
        return $data;
    }

    /**
     * 一覧を取得する。
     *
     * @return array [ [ id, seq, bureau, classNo, usage, num, type, driver, tel, base ], ... ]（base が空 = 乗務員の所属で決まる）
     */
    public static function get_list() {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY sort_order, CAST(seq AS UNSIGNED), id",
            ARRAY_A
        );
        return array_map( function ( $r ) {
            $item = array( 'id' => (int) $r['id'], 'base' => $r['base'] );
            foreach ( TENREC_Vehicle::FIELD_MAP as $key => $col ) {
                $item[ $key ] = $r[ $col ];
            }
            return $item;
        }, (array) $rows );
    }

    /**
     * @return int|false 追加した ID
     */
    public static function insert( $data ) {
        global $wpdb;
        $ok = $wpdb->insert( self::table(), $data );
        return $ok ? (int) $wpdb->insert_id : false;
    }

    public static function update( $id, $data ) {
        global $wpdb;
        return $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
    }

    public static function delete( $id ) {
        global $wpdb;
        return $wpdb->delete( self::table(), array( 'id' => (int) $id ) );
    }

    /**
     * CSV 一括登録。運輸支局＋分類番号＋用途区別＋一連指定番号が同じ車両は上書きする。
     *
     * @return array [ 'added' => int, 'updated' => int ]
     */
    public static function bulk_upsert( $items ) {
        global $wpdb;
        $table   = self::table();
        $added   = 0;
        $updated = 0;

        foreach ( (array) $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $data = self::to_db( $item );
            $key  = implode( '_', array( $data['bureau'], $data['class_no'], $data['usage_type'], $data['num'] ) );

            $existing = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE CONCAT(bureau,'_',class_no,'_',usage_type,'_',num) = %s",
                $key
            ) );

            if ( $existing ) {
                self::update( $existing, $data );
                $updated++;
            } else {
                self::insert( $data );
                $added++;
            }
        }

        return array( 'added' => $added, 'updated' => $updated );
    }

    /**
     * 社員コードまたは乗組員コードで、社員情報管理（wp_emp_master）の在籍社員を探す。
     *
     * @return array|WP_Error [ id, name, employee_code, crew_code ]
     */
    public static function lookup_employee( $employee_code, $crew_code ) {
        global $wpdb;
        $table = $wpdb->prefix . 'emp_master';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return new WP_Error( 'table_not_found', 'employee-manager プラグインが有効化されていないか、テーブルが存在しません。' );
        }
        if ( '' === $employee_code && '' === $crew_code ) {
            return new WP_Error( 'missing_param', 'employee_code または crew_code のいずれかを指定してください。' );
        }

        // どちらかのコードで検索（社員コード優先）
        if ( '' !== $employee_code ) {
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, employee_code, crew_code, name FROM {$table} WHERE employee_code = %s AND is_active = 1 LIMIT 1",
                $employee_code
            ), ARRAY_A );
        } else {
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, employee_code, crew_code, name FROM {$table} WHERE crew_code = %s AND is_active = 1 LIMIT 1",
                $crew_code
            ), ARRAY_A );
        }

        if ( ! $row ) {
            return new WP_Error( 'not_found', '該当する在籍社員が見つかりませんでした。' );
        }

        return array(
            'id'            => (int) $row['id'],
            'name'          => $row['name'],
            'employee_code' => $row['employee_code'],
            'crew_code'     => isset( $row['crew_code'] ) ? $row['crew_code'] : '',
        );
    }

    // ── AJAX ─────────────────────────────────────────────

    public static function ajax_get_list() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::VIEW ) );
        wp_send_json_success( self::get_list() );
    }

    /** 追加（id なし）・更新（id あり） */
    public static function ajax_save() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $data = self::to_db( TENREC_Ajax_Helper::json_param( 'vehicle' ) );
        if ( '' === $data['bureau'] ) {
            wp_send_json_error( array( 'message' => '運輸支局を入力してください。' ) );
        }

        $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        if ( $id > 0 ) {
            if ( false === self::update( $id, $data ) ) {
                wp_send_json_error( array( 'message' => '保存に失敗しました。' ) );
            }
        } else {
            $id = self::insert( $data );
            if ( ! $id ) {
                wp_send_json_error( array( 'message' => '保存に失敗しました。' ) );
            }
        }
        wp_send_json_success( array( 'id' => $id ) );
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

    public static function ajax_bulk() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        wp_send_json_success( self::bulk_upsert( TENREC_Ajax_Helper::json_param( 'items' ) ) );
    }

    /** 社員コード／乗組員コードから氏名を取得（車両マスタの入力補助） */
    public static function ajax_lookup_employee() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $result = self::lookup_employee(
            TENREC_Ajax_Helper::text_param( 'employee_code' ),
            TENREC_Ajax_Helper::text_param( 'crew_code' )
        );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array(
                'code'    => $result->get_error_code(),
                'message' => $result->get_error_message(),
            ) );
        }
        wp_send_json_success( $result );
    }
}
