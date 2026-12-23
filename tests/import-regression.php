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
    public function get_var( $sql ) { return 'wp_emp_master' === $this->args[0] ? $this->args[0] : null; }
    public function get_results( $sql, $mode ) {
        $rows = array();
        foreach ( array( 1 => '試験 一郎', 2 => '試験 二郎', 3 => '同名 太郎', 4 => '同名　太郎' ) as $id => $name ) {
            $rows[] = array( 'id' => $id, 'employee_code' => sprintf( '%03d', $id ), 'crew_code' => '1' . $id, 'name' => $name, 'is_active' => 1 );
        }
        return $rows;
    }
}
$wpdb = new Fake_WPDB();

foreach ( array( 'employee', 'daily', 'frame', 'base', 'roster', 'excel-import' ) as $f ) {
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
    $import = new TENREC_Excel_Import( '本社', array( array( 'name' => '執行花子' ) ), array(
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
check( '執行者は空白を無視して照合し、警告なし', array( $d['staff']['supervisor'], $d['warnings'] ), array( '執行花子', array() ) );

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
$p = TENREC_Daily::plan_import( array( array_merge( $now, array( 'base' => '札幌' ) ) ), $new );
check( 'ほかの拠点に同じ人の行があれば追加しない', array( $p['add'], count( $p['diffs'] ) ), array( array(), 1 ) );

echo $failed ? "\n{$failed}件失敗\n" : "\nすべて成功\n";
exit( $failed ? 1 : 0 );
