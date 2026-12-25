<?php
/**
 * 入力完了（TENREC_Daily::done_state・set_done・unset_done）の回帰テスト。WordPress なしで動く。
 * 実行: php tests/done-regression.php　※氏名はすべて架空
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DB_NAME', 'x' );
define( 'TENREC_TABLE_DAILY', 'tenrec_daily' );
define( 'TENREC_TABLE_HISTORY', 'tenrec_history' );
define( 'TENREC_TABLE_DAYOFF', 'tenrec_dayoff' );

class WP_Error {
    private $code;
    public function __construct( $code ) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_option( $name, $default = false ) { return $default; }
function current_time( $f ) { return 'Ymd' === $f ? '20261224' : '2026-12-24 09:00:00'; }
function wp_get_current_user() { return (object) array( 'ID' => 1, 'display_name' => '架空 担当' ); }

/** 社員・所属・日次記録だけを持つ $wpdb の代わり */
class Fake_WPDB {
    public $prefix = 'wp_', $last_error = '', $daily = array(), $history = array();
    public $people = array( 1 => array( '試験 一郎', 1, 1 ), 2 => array( '試験 二郎', 1, 1 ), 3 => array( '試験 三郎', 2, 1 ), 4 => array( '退職 今月', 1, 0 ), 5 => array( '退職 以前', 1, 0 ) );
    private $args  = array();
    public function esc_like( $s ) { return $s; }
    public function prepare( $sql, ...$args ) { $this->args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args; return $sql; }
    public function get_var( $sql ) { return false !== strpos( $sql, 'LOCK' ) ? '1' : $this->args[0]; }
    public function get_row( $sql ) { return $this->daily[ $this->args[0] ] ?? null; }
    public function insert( $t, $row ) { $this->history[] = $row; return 1; }
    public function query( $sql ) {
        if ( 0 === strpos( $sql, 'INSERT' ) ) {
            $f = array( 'ymd', 'supervisor', 'manager', 'manager2', 'helper', 'helper2', 'entries', 'staff', 'done' );
            $this->daily[ $this->args[0] ] = array_combine( $f, array_slice( $this->args, 0, 9 ) ) + array( 'updated_at' => '' );
        }
        return 1;
    }
    public function get_results( $sql ) {
        $out = array();
        if ( false !== strpos( $sql, 'emp_master' ) ) {
            foreach ( $this->people as $id => $p ) $out[] = array( 'id' => $id, 'employee_code' => "00$id", 'crew_code' => "10$id", 'name' => $p[0], 'affiliation_id' => $p[1], 'is_active' => $p[2] );
        } elseif ( false !== strpos( $sql, 'mst_affiliation' ) ) {
            $out = array( array( 'id' => 1, 'name' => '本社' ), array( 'id' => 2, 'name' => '札幌' ) );
        } elseif ( false !== strpos( $sql, 'tenrec_daily' ) ) {
            foreach ( $this->daily as $ymd => $r ) if ( $ymd >= $this->args[0] && $ymd <= $this->args[1] ) $out[] = $r;
        }
        return $out;
    }
}
$wpdb = new Fake_WPDB();
foreach ( array( 'employee', 'history', 'daily', 'frame', 'base', 'roster', 'sheet' ) as $f ) require __DIR__ . "/../includes/class-{$f}.php";

function put( $ymd, $rows, $done = '' ) {
    global $wpdb;
    $wpdb->daily[ $ymd ] = array( 'ymd' => $ymd, 'supervisor' => '', 'manager' => '', 'manager2' => '', 'helper' => '', 'helper2' => '', 'entries' => json_encode( $rows ), 'staff' => '', 'done' => $done, 'updated_at' => '' );
}
function row( $id, $name, $time = '08:00' ) { return array( 'rid' => "e$id", 'empId' => (string) $id, 'driver' => $name, 'base' => '本社', 'g1Time' => $time ); }
$HQ = array( 'id' => 1, 'name' => '本社', 'label' => '本社', 'base' => '本社', 'own' => '', 'count' => 2 );
$SP = array( 'id' => 2, 'name' => '札幌', 'label' => '札幌', 'base' => '札幌', 'own' => '', 'count' => 1 );
function ids( $state ) { return array_column( $state['absent'], 'id' ); }
function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'ok'; }

$failed = 0;
function check( $label, $actual, $expected ) {
    global $failed;
    $ok = $actual === $expected;
    if ( ! $ok ) $failed++;
    echo ( $ok ? 'OK  ' : 'NG  ' ) . $label . ( $ok ? '' : ' ' . json_encode( array( $expected, $actual ), JSON_UNESCAPED_UNICODE ) ) . "\n";
}

put( '20261223', array( row( 1, '試験 一郎' ) ) );
$s = TENREC_Daily::done_state( '20261223', $HQ );
check( 'まだ完了でない。ほかの所属と、以前の退職者は数えない', array( $s['done'], ids( $s ) ), array( null, array( 2 ) ) );
put( '20261205', array( row( 4, '退職 今月' ) ) );
check( 'その月に点呼がある退職者は、確認の対象に入れる', ids( TENREC_Daily::done_state( '20261223', $HQ ) ), array( 2, 4 ) );
put( '20261222', array( row( 1, '試験 一郎' ), row( 2, '試験 二郎', '' ), array( 'driver' => '社外 太郎', 'base' => '本社', 'g1Time' => '08:00' ), array( 'driver' => '社外 次郎', 'base' => '札幌', 'g1Time' => '08:00' ) ) );
$s = TENREC_Daily::done_state( '20261222', $HQ );
check( '時刻のない行は点呼とみなさない。運転者が決まらない点呼を数える', array( ids( $s ), $s['unresolved'] ), array( array( 2, 4 ), 1 ) );

check( '確認した人が今の記録と違えば登録しない', code( TENREC_Daily::set_done( '20261223', $HQ, array( 2 ) ) ), 'changed' );
check( '当日は完了にできない', code( TENREC_Daily::set_done( '20261224', $HQ, array( 1, 2, 4 ) ) ), 'not_past' );
check( '完了にする', code( TENREC_Daily::set_done( '20261223', $HQ, array( 4, 2 ) ) ), 'ok' );
$day = TENREC_Daily::get_one( '20261223' );
check( '確認した人と、点呼の記録が残る', array( $day['done']['a1']['absent'], $day['done']['a1']['by'], count( $day['entries'] ), end( $wpdb->history )['action'] ), array( array( 2, 4 ), '架空 担当', 1, 'day_done' ) );
check( 'ほかの所属は完了にならない', TENREC_Daily::done_state( '20261223', $SP )['done'], null );
put( '20261223', array(), $wpdb->daily['20261223']['done'] );
$s = TENREC_Daily::done_state( '20261223', $HQ );
check( '完了の後で点呼を消した人は、確認済みにならない', array_column( $s['absent'], 'confirmed', 'id' ), array( 1 => false, 2 => true, 4 => true ) );
check( '取り消す', array( code( TENREC_Daily::unset_done( '20261223', $HQ ) ), TENREC_Daily::done_state( '20261223', $HQ )['done'], end( $wpdb->history )['action'] ), array( 'ok', null, 'day_undone' ) );

echo $failed ? "\n{$failed}件失敗\n" : "\nすべて成功\n";
exit( $failed ? 1 : 0 );
