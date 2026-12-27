<?php
/**
 * 点呼記録簿Excelの取込（TENREC_Excel_Import・TENREC_Daily::plan_import）の回帰テスト。WordPress なしで動く。
 * 実行: php tests/import-regression.php　※氏名・車番はすべて架空
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

function wp_json_encode( $v ) { return json_encode( $v ); }
function sanitize_text_field( $s ) { return trim( $s ); }
function get_option( $name, $default = false ) { return $default; }

/** wp_emp_master だけを持つ $wpdb の代わり */
class Fake_WPDB {
    public $prefix = 'wp_';
    private $args  = array();
    public function esc_like( $s ) { return $s; }
    public function prepare( $sql, ...$args ) { $this->args = $args; return $sql; }
    public function get_var( $sql ) { return $this->args[0]; }
    public function get_results( $sql, $mode ) {
        if ( strpos( $sql, 'mst_affiliation' ) ) return array( array( 'id' => 1, 'name' => '本社 長距離' ), array( 'id' => 2, 'name' => '本社 地場' ) );
        $rows = array();
        foreach ( array( 1 => '試験 一郎', 2 => '試験 二郎', 3 => '同名 太郎', 4 => '同名　太郎' ) as $id => $name ) {
            $rows[] = array( 'id' => $id, 'employee_code' => sprintf( '%03d', $id ), 'crew_code' => '1' . $id, 'name' => $name, 'is_active' => 1, 'affiliation_id' => 2 === $id ? 2 : 1 );
        }
        return $rows;
    }
}
$wpdb = new Fake_WPDB();

foreach ( array( 'employee', 'daily', 'frame', 'base', 'roster', 'sheet', 'excel-import' ) as $f ) {
    require __DIR__ . "/../includes/class-{$f}.php";
}

$failed = 0;
function check( $label, $actual, $expected ) {
    global $failed;
    $ok = $actual === $expected;
    if ( ! $ok ) $failed++;
    echo ( $ok ? 'OK  ' : 'NG  ' ) . $label . ( $ok ? '' : ' 期待 ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' 実際 ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
/** 例: x( 1, '試験一郎', '仙台', '06:00', '', '12:00' ) … 車番・氏名・行き先・乗務前・途中・乗務後 */
function x( $num, $name, $dest, $before, $mid = '', $after = '' ) {
    $c = array( 'A' => $num, 'B' => $name, 'C' => $dest, 'D' => '電話', 'P' => '対面', 'H' => $before, 'T' => $after );
    return array_filter( $mid ? $c + array( 'J' => '電話', 'N' => $mid ) : $c, function ( $v ) { return '' !== $v; } );
}
function parse( $rows, $untimed = false ) {
    $sheet = array( 2 => array( 'Q' => '執行 花子' ), 4 => array( 'A' => '登録車番' ), 5 => array( 'H' => '点呼時間', 'N' => '点呼時間', 'T' => '点呼時間' ) );
    foreach ( $rows as $i => $r ) $sheet[ 7 + $i ] = $r;
    $sheet[90] = array( 'A' => '注1：欄外' );
    $sheet[91] = x( 1, '試験一郎', '欄外', '06:00' );
    $import = new TENREC_Excel_Import( TENREC_Sheet::all()[1], array( array( 'name' => '執行花子' ) ), array(
        array( 'label' => '青森 100 あ 1', 'empId' => 1 ), array( 'label' => '青森 100 い 2', 'empId' => 2 ),
        array( 'label' => '青森 100 う 7', 'empId' => 0 ), array( 'label' => '札幌 100 え 7', 'empId' => 0 ),
    ) );
    $m = new ReflectionMethod( $import, 'parse_day' );
    $m->setAccessible( true );
    return $m->invoke( $import, '20261220', $sheet, $untimed );
}
function times( $e ) {
    $out = array();
    foreach ( TENREC_Daily::PREFIXES as $p ) if ( $e[ $p . 'Time' ] ) $out[] = $p . ' ' . $e[ $p . 'Time' ] . ' ' . $e[ $p . 'Day' ];
    return $out;
}

$d = parse( array( x( 1, '試験一郎', '仙台', 0.25, '', '12:00' ), x( 1, '試験一郎', '多摩', '23:30', '', '07:00' ), x( 2, '試験二郎', '札幌', '08:00', '12:00', '03:00' ) ) );
check( '同じ人・車番の運行を1行にまとめ、翌日を付ける', times( $d['entries'][0] ), array( 'g1 06:00 ', 'g3 12:00 0', 'g4 23:30 0', 'g5 07:00 1' ) );
check( '途中点呼', times( $d['entries'][1] ), array( 'g1 08:00 ', 'g2 12:00 0', 'g3 03:00 1' ) );
check( '社員マスタ・車番・行き先', array( $d['entries'][0]['driver'], $d['entries'][0]['empId'], $d['entries'][0]['car'], $d['entries'][0]['dest'] ), array( '試験 一郎', '1', '青森 100 あ 1', '仙台／多摩' ) );
check( '元の行番号', $d['sources'], array( array( 7, 8 ), array( 9 ) ) );
check( '執行者は空白を無視して照合する。ほかの所属の社員は知らせる', array( $d['staff']['supervisor'], $d['warnings'] ), array( '執行花子', array( '試験二郎は「本社 地場」の社員です。' ) ) );

$t = x( 1, '試験一郎', '仙台', '06:00', '', '07:00' );
check( '4運行目は別の行', count( parse( array( $t, $t, $t, $t ) )['entries'] ), 2 );
check( '別の車番は別の行', count( parse( array( $t, x( 2, '試験一郎', '仙台', '08:00', '', '09:00' ) ) )['entries'] ), 2 );
$d = parse( array( x( 1, '試験一郎', '予定', '' ) ) );
check( '時間のない行は除外', array( count( $d['entries'] ), $d['skipped'] ), array( 0, array( '1 試験一郎 予定' ) ) );
check( '指定すれば時間のない行も入る', count( parse( array( x( 1, '試験一郎', '予定', '' ) ), true )['entries'] ), 1 );
$d = parse( array( x( 7, '同名太郎', '仙台', '06:00', '', '07:00' ) ) );
check( '同姓同名と車番の重複は決めない', array( $d['entries'][0]['empId'], $d['entries'][0]['car'], count( $d['warnings'] ) ), array( '', '7', 2 ) );

$new = parse( array( x( 1, '試験一郎', '仙台', '06:00', '', '03:00' ) ) )['entries'];
$now = array( 'rid' => 'e1' ) + $new[0];
$p   = TENREC_Daily::plan_import( array( $now ), $new );
check( '同じ内容なら何もしない', array( $p['add'], $p['fill'], $p['diffs'], $p['same'] ), array( array(), array(), array(), 1 ) );
$half = array_merge( $now, array( 'g3Method' => '', 'g3Kakunin' => '', 'g3Time' => '', 'g3Day' => '' ) );
$p    = TENREC_Daily::plan_import( array( $half ), $new );
check( '空欄を補う', $p['fill']['e1']['values'], array( 'g3Method' => '対面', 'g3Kakunin' => '〇', 'g3Time' => '03:00', 'g3Day' => '1' ) );
$p = TENREC_Daily::plan_import( array( array_merge( $half, array( 'g1Time' => '02:00' ) ) ), $new );
check( '時刻が違う行は補わず、違いを知らせる', array( $p['fill'], array_column( $p['diffs'], 'field' ) ), array( array(), array( 'g1Time' ) ) );
$p = TENREC_Daily::plan_import( array( array_merge( $now, array( 'affId' => '2' ) ) ), $new );
check( 'ほかの所属の表に同じ人の行があれば追加せず、その所属を知らせる', array( $p['add'], $p['diffs'] ), array( array(), array( array( 'driver' => '試験 一郎', 'field' => 'affId', 'now' => '2', 'excel' => '1' ) ) ) );


// 登録済みの値の上書き
$over = function ( $current, $incoming ) { return array_values( TENREC_Daily::overwrites( TENREC_Daily::plan_import( $current, $incoming ) ) ); };
check( '同じ内容なら上書きするものはない', $over( array( $now ), $new ), array() );
$g = $over( array( array_merge( $now, array( 'g3Time' => '09:00', 'g3Day' => '0', 'dest' => '盛岡', 'note' => 'メモ' ) ) ), $new );
check( '時刻と実施日は組で、ほかの項目は別に選ぶ。Excel が空欄の項目は含めない', array_column( $g, 'values' ), array( array( 'dest' => '仙台' ), array( 'g3Time' => '03:00', 'g3Day' => '1' ) ) );
$g = $over( array( array_merge( $half, array( 'g1Time' => '02:00' ) ) ), $new );
check( '時刻を上書きするときは、補わずにいた空欄も入れる', $g[0]['values'], array( 'g3Method' => '対面', 'g3Kakunin' => '〇', 'g3Time' => '03:00', 'g3Day' => '1', 'g1Time' => '06:00' ) );
$g = $over( array( array_merge( $now, array( 'car' => '青森 100 い 2', 'dest' => '盛岡' ) ) ), $new );
check( '登録済みも Excel も1行なら、車番の違いも1組で上書きできる', array_column( $g, 'values' ), array( array( 'car' => '青森 100 あ 1', 'dest' => '仙台' ) ) );
$p = TENREC_Daily::plan_import( array( array_merge( $now, array( 'car' => '青森 100 い 2' ) ), array_merge( $now, array( 'rid' => 'r2', 'car' => '青森 100 う 7' ) ) ), $new );
check( '登録済みが2行あれば、どちらの車番か決めない', array( TENREC_Daily::overwrites( $p ), count( $p['diffs'] ) ), array( array(), 1 ) );
$p = TENREC_Daily::plan_import( array( $now, array_merge( $now, array( 'rid' => 'e2', 'empId' => '2', 'driver' => '試験 二郎' ) ), array_merge( $now, array( 'rid' => 'e3', 'empId' => '3', 'affId' => '2' ) ) ), $new );
check( 'Excel にない行を知らせる。ほかの所属の行は含めない', array_column( $p['extra'], 'rid' ), array( 'e2' ) );
$a = TENREC_Daily::overwrites( TENREC_Daily::plan_import( array( array_merge( $now, array( 'dest' => '盛岡' ) ) ), $new ) );
$b = TENREC_Daily::overwrites( TENREC_Daily::plan_import( array( array_merge( $now, array( 'dest' => '秋田' ) ) ), $new ) );
check( '登録済みの値が変われば、別の印になる', array_intersect_key( $a, $b ), array() );
$h = function ( $action, $after ) { return array( 'rid' => 'e1', 'action' => $action, 'after' => $after ); };
check( '画面で直した項目。後から Excel で上書きした項目は除く（履歴は新しい順）', TENREC_Daily::edited_fields( array( $h( 'row_import', array( 'dest' => 'x' ) ), $h( 'row_update', array( 'dest' => 'y', 'g3Day' => '1' ) ), $h( 'day_import', array( 'entries' => array() ) ) ) ), array( 'e1' => array( 'g3Day' => true ) ) );

$p = TENREC_Daily::plan_import( array( array_merge( $now, array( 'affId' => '', 'base' => '' ) ) ), $new );
check( '所属のない行には所属と拠点を補う', $p['fill']['e1']['values'], array( 'affId' => '1', 'base' => '本社' ) );
$m = new ReflectionMethod( 'TENREC_Excel_Import', 'other_sheet' );
$m->setAccessible( true );
$book = function ( ...$ids ) { return array( array( 'entries' => array_map( function ( $id ) { return array( 'empId' => (string) $id ); }, $ids ) ) ); };
$s = TENREC_Sheet::all();
check( '違う所属のブックを見分ける。応援の人が混ざっていても止めない', array( $m->invoke( null, $book( 1, 3 ), $s[2] ), $m->invoke( null, $book( 1, 3, 2 ), $s[1] ), $m->invoke( null, $book( 1, 2 ), $s[2] ), $m->invoke( null, $book( '' ), $s[2] ) ), array( '本社 長距離', '', '', '' ) );

$one = function ( $before, $after, $mid = '' ) { return parse( array( x( 1, '試験一郎', '仙台', $before, $mid, $after ) ) ); };
check( '33:24（シリアル値）は翌日', times( $one( '05:47', 33.4 / 24 )['entries'][0] ), array( 'g1 05:47 ', 'g3 09:24 1' ) );
check( '33:24（文字）は翌日', times( $one( '05:47', '33:24' )['entries'][0] ), array( 'g1 05:47 ', 'g3 09:24 1' ) );
check( '24:00 は翌日の0時', times( $one( '05:47', 1.0 )['entries'][0] ), array( 'g1 05:47 ', 'g3 00:00 1' ) );
check( '26:30 は二重に進めない', times( $one( '05:47', 26.5 / 24 )['entries'][0] ), array( 'g1 05:47 ', 'g3 02:30 1' ) );
check( '途中点呼が翌日なら、その後の時刻だけの点呼も翌日', times( $one( '05:47', '09:24', 26.5 / 24 )['entries'][0] ), array( 'g1 05:47 ', 'g2 02:30 1', 'g3 09:24 1' ) );
$serial = 25569 + gmmktime( 0, 0, 0, 12, 20, 2026 ) / 86400;
check( '日付つきの時刻', times( $one( $serial + 0.25, $serial + 1.5 )['entries'][0] ), array( 'g1 06:00 ', 'g3 12:00 1' ) );
check( '日付が合わない時刻は読まずに知らせる', array( times( $one( '06:00', $serial - 1 )['entries'][0] ), count( $one( '06:00', $serial - 1 )['warnings'] ) ), array( array( 'g1 06:00 ' ), 2 ) );
$d = $one( 24.5 / 24, 33.4 / 24 );
check( '乗務前が24時以降なら知らせる', count( preg_grep( '/24時以降/', $d['warnings'] ) ), 1 );

$two = function ( $before ) { return parse( array( x( 1, '試験一郎', '仙台', '20:00', '', '23:00' ), x( 2, '試験一郎', '仙台', $before, '', '08:00' ) ) ); };
$d   = $two( 25 / 24 );
check( '車両を替えた2台目が25:00なら翌日', array( times( $d['entries'][1] ), count( preg_grep( '/24時以降|翌日の点呼なら/', $d['warnings'] ) ) ), array( array( 'g1 01:00 1', 'g3 08:00 1' ), 0 ) );
$d = $two( '01:00' );
check( '2台目が時刻だけなら決めずに知らせる', array( times( $d['entries'][1] ), count( preg_grep( '/翌日の点呼なら/', $d['warnings'] ) ) ), array( array( 'g1 01:00 ', 'g3 08:00 0' ), 1 ) );
check( '2台目が後の時刻なら知らせない', count( preg_grep( '/翌日の点呼なら/', $two( '23:30' )['warnings'] ) ), 0 );

$m = new ReflectionMethod( 'TENREC_Excel_Import', 'add_short_warnings' );
$m->setAccessible( true );
$short = function ( $days ) use ( $m ) { return array_map( function ( $d ) { return count( preg_grep( '/短い勤務/', $d['warnings'] ) ); }, $m->invoke( null, $days ) ); };
check( '24時間超かもしれない短い勤務を知らせる', $short( array( 20261220 => $one( '05:47', '09:24' ) ) ), array( 20261220 => 1 ) );
check( '普通の長さと、翌日と分かっている勤務は知らせない', $short( array( 20261220 => $one( '05:47', '18:00' ), 20261225 => $one( '22:00', '02:00' ) ) ), array( 20261220 => 0, 20261225 => 0 ) );
check( '翌日、先に次の勤務を始めていれば知らせない', $short( array( 20261220 => $one( '05:47', '09:24' ), 20261221 => $one( '08:00', '18:00' ) ) ), array( 20261220 => 0, 20261221 => 0 ) );

echo $failed ? "\n{$failed}件失敗\n" : "\nすべて成功\n";
exit( $failed ? 1 : 0 );
