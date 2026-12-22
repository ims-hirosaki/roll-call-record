<?php
/**
 * 点呼記録の権限。
 *
 * 権限管理プラグイン（tanpopo-roles）が有効なときは、ツール専用の権限で判定する。
 *   閲覧（view）  ：日毎点呼記録・リスト集計・日常点検表の表示、日次・月次の印刷
 *   編集（edit）  ：点呼記録の入力・保存・削除、点検表のチェック、リスト集計のCSV出力、マスタ管理
 *   管理（manage）：該当する画面なし（将来の設定画面用）
 * 権限管理プラグインがないサイトでは、今までの共通3権限で判定する（配置の順番に関係なく使えるようにするため）。
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TENREC_Caps {

    const VIEW   = 'view';
    const EDIT   = 'edit';
    const MANAGE = 'manage';

    /**
     * 段階に対応する権限名を返す。
     * 権限管理プラグインの読み込みを待つため、定数ではなく呼び出し時に判定する。
     */
    public static function cap( $level ) {
        if ( class_exists( 'Tanpopo_Roles_Tools' ) ) {
            return 'tenrec_' . $level;
        }
        $legacy = array(
            self::VIEW   => 'access_custom_plugins',
            self::EDIT   => 'edit_custom_plugins',
            self::MANAGE => 'manage_custom_plugin_settings',
        );
        return $legacy[ $level ] ?? 'manage_options';
    }

    public static function can( $level ) {
        return current_user_can( self::cap( $level ) );
    }

    /**
     * 権限管理プラグインに、点呼記録がツール専用の権限に切り替え済みであることを知らせる。
     */
    public static function register_ready( $tools ) {
        $tools[] = 'tenrec';
        return $tools;
    }
}
