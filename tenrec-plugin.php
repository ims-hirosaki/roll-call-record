<?php
/**
 * Plugin Name: 点呼記録システム
 * Description: 有限会社たんぽぽ運送 — 点呼記録・日常点検表・執行者／車両マスタの管理
 * Version:     2.0.0
 * Author:      たんぽぽ運送システム
 * Text Domain: tenrec
 *
 * ※ メインファイル名（tenrec-plugin.php）は変更しないこと。
 *   WordPress は「フォルダ名/ファイル名」で有効化状態を記録しているため、
 *   名前を変えるとプラグインが無効化される。
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ── 定数 ─────────────────────────────────────────────
define( 'TENREC_VERSION',    '2.0.0' );
define( 'TENREC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TENREC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// テーブル名（プレフィックスは $wpdb->prefix で付与）
// ※ wp_tenrec_daily は attendance-manager（勤怠管理）も読み取っているため、
//   テーブル構造と entries の JSON 形式は変えないこと。
define( 'TENREC_TABLE_DAILY',    'tenrec_daily' );
define( 'TENREC_TABLE_EXECS',    'tenrec_execs' );
define( 'TENREC_TABLE_VEHICLES', 'tenrec_vehicles' );

// 権限（tanpopo-roles への移行時に tenrec_view / tenrec_edit / tenrec_manage へ置き換える）
define( 'TENREC_CAP_VIEW',   'access_custom_plugins' );          // 閲覧
define( 'TENREC_CAP_EDIT',   'edit_custom_plugins' );            // 登録・修正・削除、マスタ管理
define( 'TENREC_CAP_MANAGE', 'manage_custom_plugin_settings' );  // 設定（現在該当画面なし）

// ── 依存ファイル読み込み ──────────────────────────────
require_once TENREC_PLUGIN_DIR . 'includes/class-db-install.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-ajax-helper.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-daily.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-exec.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-vehicle.php';
require_once TENREC_PLUGIN_DIR . 'includes/class-vehicle-type.php';
require_once TENREC_PLUGIN_DIR . 'admin/class-admin-menu.php';

// ── 有効化フック ──────────────────────────────────────
register_activation_hook( __FILE__, array( 'TENREC_DB_Install', 'install' ) );

// FTP デプロイでは有効化フックが走らないため、DB バージョンが違えば管理画面で更新する
add_action( 'admin_init', array( 'TENREC_DB_Install', 'maybe_upgrade' ) );
