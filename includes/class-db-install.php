<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * テーブル作成・マイグレーション
 */
class TENREC_DB_Install {

    /** スキーマのバージョン（テーブル構造を変えたときだけ上げる） */
    const DB_VERSION = '1.7.0';

    public static function install() {
        global $wpdb;
        $charset  = $wpdb->get_charset_collate();
        $daily    = $wpdb->prefix . TENREC_TABLE_DAILY;
        $execs    = $wpdb->prefix . TENREC_TABLE_EXECS;
        $vehicles = $wpdb->prefix . TENREC_TABLE_VEHICLES;

        // 日次記録（1日1行。運行記録は entries に JSON 配列で保存）
        $sql_daily = "CREATE TABLE IF NOT EXISTS {$daily} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ymd CHAR(8) NOT NULL COMMENT 'YYYYMMDD',
            supervisor VARCHAR(100) DEFAULT '',
            manager VARCHAR(100) DEFAULT '',
            manager2 VARCHAR(100) DEFAULT '',
            helper VARCHAR(100) DEFAULT '',
            helper2 VARCHAR(100) DEFAULT '',
            entries LONGTEXT NOT NULL DEFAULT '[]' COMMENT 'JSON array of entry objects',
            staff LONGTEXT NULL COMMENT '拠点ごと（分けた所属は所属ごと）の点呼執行者（JSON）',
            done LONGTEXT NULL COMMENT '所属ごとの入力完了と、点呼がないことを確認した社員（JSON）',
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY ymd (ymd)
        ) {$charset};";

        // 執行者マスタ
        $sql_execs = "CREATE TABLE IF NOT EXISTS {$execs} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            day_type VARCHAR(20) DEFAULT '全日',
            start_time VARCHAR(5) DEFAULT '',
            end_time VARCHAR(5) DEFAULT '',
            base VARCHAR(50) NOT NULL DEFAULT '',
            sort_order INT DEFAULT 0,
            PRIMARY KEY (id)
        ) {$charset};";

        // 車両・運転者マスタ
        $sql_vehicles = "CREATE TABLE IF NOT EXISTS {$vehicles} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            seq VARCHAR(20) DEFAULT '',
            bureau VARCHAR(50) DEFAULT '',
            class_no VARCHAR(20) DEFAULT '',
            usage_type VARCHAR(20) DEFAULT '',
            num VARCHAR(20) DEFAULT '',
            vehicle_type VARCHAR(50) DEFAULT '',
            driver VARCHAR(100) DEFAULT '',
            tel VARCHAR(30) DEFAULT '',
            base VARCHAR(50) NOT NULL DEFAULT '',
            sort_order INT DEFAULT 0,
            PRIMARY KEY (id)
        ) {$charset};";

        // 訂正履歴（追記のみ）
        $history     = $wpdb->prefix . TENREC_TABLE_HISTORY;
        $sql_history = "CREATE TABLE IF NOT EXISTS {$history} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ymd CHAR(8) NOT NULL,
            rid VARCHAR(40) NOT NULL DEFAULT '',
            action VARCHAR(20) NOT NULL,
            before_json LONGTEXT,
            after_json LONGTEXT,
            reason VARCHAR(255) NOT NULL DEFAULT '',
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            user_name VARCHAR(250) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY ymd (ymd)
        ) {$charset};";

        // 表示する社員の選択（日ごと。shown = 0 は一覧に出さない。user_id は v2.5.0 の名残で、今は 0 だけを使う）
        $dayoff     = $wpdb->prefix . TENREC_TABLE_DAYOFF;
        $sql_dayoff = "CREATE TABLE IF NOT EXISTS {$dayoff} (
            ymd CHAR(8) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            employee_id BIGINT UNSIGNED NOT NULL,
            shown TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (ymd, user_id, employee_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql_dayoff );
        dbDelta( $sql_history );
        dbDelta( $sql_daily );
        dbDelta( $sql_execs );
        dbDelta( $sql_vehicles );

        // 既存テーブルへのカラム追加（dbDelta が検出できない場合に備える）
        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$daily}", 0 );
        if ( ! in_array( 'supervisor', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$daily} ADD COLUMN supervisor VARCHAR(100) DEFAULT '' AFTER ymd" );
        }
        if ( ! in_array( 'manager2', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$daily} ADD COLUMN manager2 VARCHAR(100) DEFAULT '' AFTER manager" );
        }
        if ( ! in_array( 'helper2', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$daily} ADD COLUMN helper2 VARCHAR(100) DEFAULT '' AFTER helper" );
        }

        // v2.3.0 で作った表には shown がない（すべて「出さない」の記録）
        if ( ! in_array( 'shown', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$dayoff}", 0 ), true ) ) {
            $wpdb->query( "ALTER TABLE {$dayoff} ADD COLUMN shown TINYINT(1) NOT NULL DEFAULT 0 AFTER employee_id" );
            if ( ! in_array( 'shown', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$dayoff}", 0 ), true ) ) {
                return;
            }
        }

        // v2.4.0 以前の表
        $has_user_key = function () use ( $wpdb, $dayoff ) {
            return in_array( 'user_id', (array) $wpdb->get_col( "SHOW KEYS FROM {$dayoff} WHERE Key_name = 'PRIMARY'", 4 ), true );
        };
        if ( ! $has_user_key() ) {
            $wpdb->query( "ALTER TABLE {$dayoff} DROP PRIMARY KEY, ADD PRIMARY KEY (ymd, user_id, employee_id)" );
            if ( ! $has_user_key() ) {
                return;
            }
        }

        // v2.6.0：拠点ごとの点呼執行者・執行者マスタ・車両マスタ／v2.10.0：入力完了
        foreach ( array(
            array( $daily, 'staff', 'LONGTEXT NULL' ),
            array( $daily, 'done', 'LONGTEXT NULL' ),
            array( $execs, 'base', "VARCHAR(50) NOT NULL DEFAULT ''" ),
            array( $vehicles, 'base', "VARCHAR(50) NOT NULL DEFAULT ''" ),
        ) as $c ) {
            if ( in_array( $c[1], (array) $wpdb->get_col( "SHOW COLUMNS FROM {$c[0]}", 0 ), true ) ) {
                continue;
            }
            $wpdb->query( "ALTER TABLE {$c[0]} ADD COLUMN {$c[1]} {$c[2]}" );
            if ( ! in_array( $c[1], (array) $wpdb->get_col( "SHOW COLUMNS FROM {$c[0]}", 0 ), true ) ) {
                return;
            }
        }

        // テーブルが足りない状態で完了扱いにしない（次に管理画面を開いたときに再実行される）
        foreach ( array( $history, $dayoff ) as $t ) {
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
                return;
            }
        }

        // v2.13.0：所属ごとの表。途中で失敗したら、次に管理画面を開いたときに残りを行う
        if ( ! TENREC_Sheet::assign_all() ) {
            return;
        }

        update_option( 'tenrec_db_version', self::DB_VERSION );
    }

    /**
     * DB バージョンが現在の定義と違う場合だけ install() を実行する。
     */
    public static function maybe_upgrade() {
        if ( get_option( 'tenrec_db_version' ) === self::DB_VERSION ) {
            return;
        }
        self::install();
    }
}
