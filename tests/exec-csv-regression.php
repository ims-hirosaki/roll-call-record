<?php
/**
 * 執行者マスタのCSV一括登録（TENREC_Exec::plan_bulk）の回帰テスト。WordPress なしで動く。
 * 実行: php tests/exec-csv-regression.php　※氏名はすべて架空
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ );
function sanitize_text_field( $s ) { return trim( $s ); }
require __DIR__ . '/../includes/class-employee.php';
require __DIR__ . '/../includes/class-exec.php';

$failed = 0;
function check( $label, $actual, $expected ) {
    global $failed;
    $ok = $actual === $expected;
    if ( ! $ok ) $failed++;
    echo ( $ok ? 'OK  ' : 'NG  ' ) . $label . ( $ok ? '' : ' 期待 ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' 実際 ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function r( $name, $day, $start, $end, $base = null ) {
    return array( 'name' => $name, 'day' => $day, 'start' => $start, 'end' => $end ) + ( null === $base ? array() : array( 'base' => $base ) );
}
/** 各行を「状態 氏名 曜日 開始-終了 拠点」にまとめる */
function plan( $items, $existing = array() ) {
    return array_map( function ( $p ) {
        return trim( "{$p['status']} {$p['name']} {$p['day']} {$p['start']}-{$p['end']} {$p['base']}" );
    }, TENREC_Exec::plan_bulk( $items, $existing, array( '本社', '札幌' ) ) );
}
$saved = array( r( '執行 花子', '月～土', '09:00', '16:59', '本社' ) );

check( '時刻を HH:MM にそろえる', plan( array( r( '甲', '月～土', '9:00', '16:59:00' ), r( '甲', '全日', '０：００', '23:59' ) ) ), array( 'new 甲 月～土 09:00-16:59', 'new 甲 全日 00:00-23:59' ) );
check( '「～」の文字の違いと「日曜」', plan( array( r( '甲', "月\u{301C}土", '', '' ), r( '甲', '月~土', '1:00', '2:00' ), r( '甲', '日曜', '', '' ) ) ), array( 'new 甲 月～土 -', 'new 甲 月～土 01:00-02:00', 'new 甲 日曜日 -' ) );
check( '日をまたぐ時間帯', plan( array( r( '甲', '全日', '17:00', '0:59' ) ) ), array( 'new 甲 全日 17:00-00:59' ) );
check( '拠点の列がなければ登録済みと同じとみなす', plan( array( r( '執行花子', '月～土', '9:00', '16:59' ) ), $saved ), array( 'same 執行 花子 月～土 09:00-16:59 本社' ) );
check( '氏名は登録済みの表記に合わせる', plan( array( r( '執行花子', '日曜日', '', '' ) ), $saved ), array( 'new 執行 花子 日曜日 -' ) );
check( '拠点が違えば追加', plan( array( r( '執行花子', '月～土', '9:00', '16:59', '札幌' ), r( '執行花子', '月～土', '9:00', '16:59', '本社' ) ), $saved ), array( 'new 執行 花子 月～土 09:00-16:59 札幌', 'same 執行 花子 月～土 09:00-16:59 本社' ) );
check( 'CSVの中の重複は1件だけ', plan( array( r( '甲', '全日', '', '' ), r( '甲', '全日', '', '' ) ) ), array( 'new 甲 全日 -', 'same 甲 全日 -' ) );
check( '「全拠点」は空にする', plan( array( r( '甲', '全日', '', '', '全拠点' ) ) ), array( 'new 甲 全日 -' ) );
$bad = array( r( '　', '全日', '', '' ), r( '甲', '', '', '' ), r( '甲', '火', '', '' ), r( '甲', '全日', '24:00', '25:00' ), r( '甲', '全日', '9時', '10:00' ), r( '甲', '全日', '9:00', '' ), r( '甲', '全日', '', '', '大阪' ), r( str_repeat( 'あ', 101 ), '全日', '', '' ) );
check( '読めない行はエラー', array_unique( array_column( TENREC_Exec::plan_bulk( $bad, array(), array( '本社' ) ), 'status' ) ), array( 'error' ) );
check( '配列でない行は無視', plan( array( 'x', null ) ), array() );

echo $failed ? "\n{$failed}件失敗\n" : "\nすべて成功\n";
exit( $failed ? 1 : 0 );
