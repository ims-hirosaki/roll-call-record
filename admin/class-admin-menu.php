<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 管理画面メニュー・アセット読み込み・AJAX 登録
 */
class TENREC_Admin_Menu {

    /** 画面 slug => [ 必要な権限, ビュー, JS の画面キー ] */
    public static function pages() {
        return array(
            'tenrec'         => array( TENREC_Caps::cap( TENREC_Caps::VIEW ), 'daily.php',   'daily' ),
            'tenrec-list'    => array( TENREC_Caps::cap( TENREC_Caps::VIEW ), 'list.php',    'list' ),
            'tenrec-inspect' => array( TENREC_Caps::cap( TENREC_Caps::VIEW ), 'inspect.php', 'inspect' ),
            'tenrec-master'  => array( TENREC_Caps::cap( TENREC_Caps::EDIT ), 'master.php',  'master' ),
        );
    }

    public static function init() {
        add_action( 'admin_menu',            array( __CLASS__, 'register_menus' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

        // AJAX フック: action => [ クラス, メソッド ]
        $actions = array(
            'tenrec_daily_get_range'      => array( 'TENREC_Daily', 'ajax_get_range' ),
            'tenrec_daily_get_one'        => array( 'TENREC_Daily', 'ajax_get_one' ),
            'tenrec_daily_save'           => array( 'TENREC_Daily', 'ajax_old_client' ),
            'tenrec_daily_delete'         => array( 'TENREC_Daily', 'ajax_old_client' ),
            'tenrec_daily_save_row'       => array( 'TENREC_Daily', 'ajax_save_row' ),
            'tenrec_daily_save_staff'     => array( 'TENREC_Daily', 'ajax_save_staff' ),
            'tenrec_daily_delete_row'     => array( 'TENREC_Daily', 'ajax_delete_row' ),
            'tenrec_daily_clear'          => array( 'TENREC_Daily', 'ajax_clear' ),
            'tenrec_daily_copy_prev'      => array( 'TENREC_Daily', 'ajax_copy_prev' ),
            'tenrec_daily_restore'        => array( 'TENREC_Daily', 'ajax_restore' ),
            'tenrec_daily_history'        => array( 'TENREC_History', 'ajax_get_day' ),
            'tenrec_daily_check'          => array( 'TENREC_Frame', 'ajax_check' ),
            'tenrec_employee_get_list'    => array( 'TENREC_Employee', 'ajax_get_list' ),
            'tenrec_roster_get'           => array( 'TENREC_Roster', 'ajax_get' ),
            'tenrec_roster_day_off'       => array( 'TENREC_Roster', 'ajax_set_day_off' ),
            'tenrec_roster_exclude'       => array( 'TENREC_Roster', 'ajax_set_excluded' ),
            'tenrec_exec_get_list'        => array( 'TENREC_Exec', 'ajax_get_list' ),
            'tenrec_exec_save'            => array( 'TENREC_Exec', 'ajax_save' ),
            'tenrec_exec_delete'          => array( 'TENREC_Exec', 'ajax_delete' ),
            'tenrec_vehicle_get_list'     => array( 'TENREC_Vehicle', 'ajax_get_list' ),
            'tenrec_vehicle_save'         => array( 'TENREC_Vehicle', 'ajax_save' ),
            'tenrec_vehicle_delete'       => array( 'TENREC_Vehicle', 'ajax_delete' ),
            'tenrec_vehicle_bulk'         => array( 'TENREC_Vehicle', 'ajax_bulk' ),
            'tenrec_lookup_employee'      => array( 'TENREC_Vehicle', 'ajax_lookup_employee' ),
            'tenrec_vehicle_type_get'     => array( 'TENREC_Vehicle_Type', 'ajax_get_list' ),
            'tenrec_vehicle_type_add'     => array( 'TENREC_Vehicle_Type', 'ajax_add' ),
            'tenrec_vehicle_type_delete'  => array( 'TENREC_Vehicle_Type', 'ajax_delete' ),
        );
        foreach ( $actions as $action => $callback ) {
            add_action( 'wp_ajax_' . $action, $callback );
        }
    }

    public static function register_menus() {
        add_menu_page(
            '点呼記録システム',
            '点呼記録',
            TENREC_Caps::cap( TENREC_Caps::VIEW ),
            'tenrec',
            array( __CLASS__, 'render_page' ),
            'dashicons-microphone',
            30
        );
        add_submenu_page( 'tenrec', '日毎点呼記録', '日毎点呼記録', TENREC_Caps::cap( TENREC_Caps::VIEW ), 'tenrec',         array( __CLASS__, 'render_page' ) );
        add_submenu_page( 'tenrec', 'リスト集計',   'リスト集計',   TENREC_Caps::cap( TENREC_Caps::VIEW ), 'tenrec-list',    array( __CLASS__, 'render_page' ) );
        add_submenu_page( 'tenrec', '日常点検表',   '日常点検表',   TENREC_Caps::cap( TENREC_Caps::VIEW ), 'tenrec-inspect', array( __CLASS__, 'render_page' ) );
        add_submenu_page( 'tenrec', 'マスタ管理',   'マスタ管理',   TENREC_Caps::cap( TENREC_Caps::EDIT ), 'tenrec-master',  array( __CLASS__, 'render_page' ) );
    }

    /** 表示中の点呼記録の画面 slug（点呼記録の画面でなければ空文字） */
    private static function current_page() {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return isset( self::pages()[ $page ] ) ? $page : '';
    }

    public static function enqueue_assets( $hook ) {
        // $hook はサブメニューで親メニュー名が入り不安定なため、既存プラグインと同様に $_GET['page'] で判定する
        $page = self::current_page();
        if ( '' === $page ) return;

        $def = self::pages()[ $page ];

        wp_enqueue_style(
            'tenrec-admin',
            TENREC_PLUGIN_URL . 'admin/assets/admin.css',
            array(),
            TENREC_VERSION
        );
        wp_enqueue_script(
            'tenrec-admin',
            TENREC_PLUGIN_URL . 'admin/assets/admin.js',
            array(),
            TENREC_VERSION,
            true
        );
        wp_localize_script( 'tenrec-admin', 'tenrecData', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( TENREC_Ajax_Helper::NONCE_ACTION ),
            'page'    => $def[2],
            'canEdit' => TENREC_Caps::can( TENREC_Caps::EDIT ),
            'bases'   => TENREC_Daily::bases(),
            'today'   => current_time( 'Ymd' ),
        ) );
    }

    public static function render_page() {
        $page = self::current_page();
        if ( '' === $page ) return;

        $def = self::pages()[ $page ];
        if ( ! current_user_can( $def[0] ) ) {
            wp_die( '権限がありません。', '', array( 'response' => 403 ) );
        }
        require TENREC_PLUGIN_DIR . 'admin/views/' . $def[1];
    }
}

TENREC_Admin_Menu::init();
