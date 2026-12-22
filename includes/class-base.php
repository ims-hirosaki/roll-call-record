<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 拠点マスタ（option）
 *
 * 点呼記録には拠点名がそのまま入る。過去の記録と結び付かなくなるため、名前の変更はできない。
 * 使わなくなった拠点は「廃止」にする。新しい入力には使えないが、過去の記録は見る・印刷ができる。
 */
class TENREC_Base {

    /** 使っている拠点名の配列（画面に出す順） */
    const OPTION_ACTIVE  = 'tenrec_bases';
    /** 廃止した拠点名の配列 */
    const OPTION_RETIRED = 'tenrec_bases_retired';

    private static function names( $option, $default ) {
        $v = get_option( $option, $default );
        return is_array( $v ) ? array_values( array_filter( array_map( 'strval', $v ), 'strlen' ) ) : array();
    }

    public static function active() {
        return self::names( self::OPTION_ACTIVE, array( '本社', '札幌', '熊本' ) );
    }

    public static function retired() {
        return array_values( array_diff( self::names( self::OPTION_RETIRED, array() ), self::active() ) );
    }

    /** 使っている拠点でなければ空にする */
    public static function valid( $base ) {
        return in_array( $base, self::active(), true ) ? $base : '';
    }

    /** 所属名に含まれる拠点。複数あれば長い名前を優先する（「札幌」と「札幌東」など） */
    public static function guess( $text ) {
        $found = '';
        foreach ( self::active() as $base ) {
            if ( false !== mb_strpos( $text, $base ) && mb_strlen( $base ) > mb_strlen( $found ) ) {
                $found = $base;
            }
        }
        return $found;
    }

    /** 点呼記録（行・点呼執行者）で使われているか */
    private static function is_used( $base ) {
        global $wpdb;
        $like = '%' . $wpdb->esc_like( wp_json_encode( $base ) ) . '%';
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}" . TENREC_TABLE_DAILY . ' WHERE entries LIKE %s OR staff LIKE %s LIMIT 1',
            $like, $like
        ) );
    }

    /**
     * @param string $op add（廃止した拠点の再開を兼ねる）/ retire / delete
     * @return string エラーメッセージ。成功なら空
     */
    public static function change( $op, $name ) {
        $active  = self::active();
        $retired = self::retired();
        if ( 'add' === $op ) {
            if ( '' === $name || mb_strlen( $name ) > 20 || 'all' === $name ) {
                return '拠点名は1～20文字で入力してください。';
            }
            if ( in_array( $name, $active, true ) ) {
                return '同じ名前の拠点があります。';
            }
            $active[] = $name;
            $retired  = array_diff( $retired, array( $name ) );
        } elseif ( 'retire' === $op && in_array( $name, $active, true ) ) {
            if ( count( $active ) < 2 ) {
                return '最後の1拠点は廃止できません。';
            }
            $active    = array_diff( $active, array( $name ) );
            $retired[] = $name;
        } elseif ( 'delete' === $op && in_array( $name, $retired, true ) ) {
            if ( self::is_used( $name ) ) {
                return 'この拠点の点呼記録があるため、削除できません。廃止のままにしてください。';
            }
            $retired = array_diff( $retired, array( $name ) );
        } else {
            return '拠点が見つかりません。画面を再読み込みしてください。';
        }
        update_option( self::OPTION_ACTIVE, array_values( $active ), false );
        update_option( self::OPTION_RETIRED, array_values( $retired ), false );
        return '';
    }

    public static function ajax_change() {
        TENREC_Ajax_Helper::verify( TENREC_Caps::cap( TENREC_Caps::EDIT ) );
        $error = self::change( TENREC_Ajax_Helper::text_param( 'op' ), trim( TENREC_Ajax_Helper::text_param( 'name' ) ) );
        if ( '' !== $error ) {
            wp_send_json_error( array( 'message' => $error ) );
        }
        wp_send_json_success( array( 'bases' => self::active(), 'retired' => self::retired() ) );
    }
}
