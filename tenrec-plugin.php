<?php
/**
 * Plugin Name: 点呼記録システム
 * Description: 有限会社たんぽぽ運送 — 点呼記録・日常点検表・執行者／車両マスタの管理
 * Version:     2.13.0
 * Author:      たんぽぽ運送システム
 * Text Domain: tenrec
 *
 * ※ メインファイル名（tenrec-plugin.php）は変更しないこと。
 *   WordPress は「フォルダ名/ファイル名」で有効化状態を記録しているため、
 *   名前を変えるとプラグインが無効化される。
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ── 定数 ─────────────────────────────────────────────
define( 'TENREC_VERSION',    '2.13.0' );
define( 'TENREC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TENREC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// テーブル名（プレフィックスは $wpdb->prefix で付与）
// ※ wp_tenrec_daily は attendance-manager（勤怠管理）も読み取っているため、
//   既存の列と entries の既存項目（driver、g1Time など）は変えないこと。項目の追加は可。
define( 'TENREC_TABLE_DAILY',    'tenrec_daily' );
define( 'TENREC_TABLE_EXECS',    'tenrec_execs' );
define( 'TENREC_TABLE_VEHICLES', 'tenrec_vehicles' );
define( 'TENREC_TABLE_HISTORY',  'tenrec_history' );
define( 'TENREC_TABLE_DAYOFF',   'tenrec_dayoff' );

// ── 依存ファイル読み込み ──────────────────────────────
require_once TENREC_PLUGIN_DIR . 'includes/class-caps.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-db-install.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-ajax-helper.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-employee.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-history.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-daily.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-frame.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-exec.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-vehicle.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-vehicle-type.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-base.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-roster.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-sheet.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-xlsx-reader.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-excel-import.php';
require_once TENREC_PLUGIN_DIR . 'admin/class-admin-menu.php';

// ── 有効化フック ──────────────────────────────────────
register_activation_hook( __FILE__, array( 'TENREC_DB_Install', 'install' ) );

// FTP デプロイでは有効化フックが走らないため、DB バージョンが違えば管理画面で更新する
add_action( 'admin_init', array( 'TENREC_DB_Install', 'maybe_upgrade' ) );

// 権限管理（tanpopo-roles）に、ツール専用の権限へ切り替え済みであることを知らせる
add_filter( 'tanpopo_roles_ready_tools', array( 'TENREC_Caps', 'register_ready' ) );

/**
 * 【公開関数】期間内の勤務枠を返す。勤怠管理など、ほかのプラグインから使う。
 * 時刻は稼働日の0時からの分数（start_min / end_min）と日時（start_at / end_at）の両方で返す。
 * issues に level = critical があるものは、確定した勤務として扱わないこと。
 *
 * @param string   $from        稼働日 YYYYMMDD
 * @param string   $to          稼働日 YYYYMMDD
 * @param int|null $employee_id wp_emp_master.id（省略時は全員）
 */
function tenrec_get_work_frames( $from, $to, $employee_id = null ) {
    return TENREC_Frame::get( $from, $to, $employee_id );
}

/**
 * 【公開関数】「入力完了」にした日と、その日に点呼がない（勤務していない）と確認した社員を返す。
 * ここに社員がいない日は、点呼の入れ忘れかもしれないため、「勤務なし」と確定しないこと。
 *
 * @param string $from 稼働日 YYYYMMDD
 * @param string $to   稼働日 YYYYMMDD
 * @return array [ 'YYYYMMDD' => [ 表のキー（tenrec_get_sheets()。v2.12.0 以前は拠点名） => [ at, by, absent => [ wp_emp_master.id, ... ] ] ] ]
 */
function tenrec_get_done_days( $from, $to ) {
    return array_filter( array_map( function ( $day ) {
        return $day['done'];
    }, TENREC_Daily::get_range( $from, $to ) ) );
}

/**
 * 【公開関数】点呼記録の表（所属1つにつき1枚）。v2.13.0 で追加。
 *
 * @return array [ 表のキー（'a' + 所属の id。行の affId と対応） => 所属名 ]
 */
function tenrec_get_sheets() {
    $out = array();
    foreach ( TENREC_Sheet::all() as $id => $s ) {
        $out[ TENREC_Sheet::key( $id ) ] = $s['name'];
    }
    return $out;
}
