<?php
/**
 * 勤務枠（TENREC_Frame）の回帰テスト。WordPress なしで動く。
 * 実行: php tests/frame-regression.php
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ );
define( 'TENREC_TABLE_DAILY', 'tenrec_daily' );

function wp_json_encode( $v ) { return json_encode( $v ); }

/** wp_emp_master と wp_tenrec_daily だけを持つ $wpdb の代わり */
class Fake_WPDB {
    public $prefix = 'wp_';
    public $days   = array();
    private $args  = array();
    public function esc_like( $s ) { return $s; }
    public function prepare( $sql, ...$args ) { $this->args = $args; return $sql; }
    public function get_var( $sql ) { return $this->args[0]; }
    public function get_results( $sql, $mode ) {
        if ( strpos( $sql, 'emp_master' ) ) {
            $rows = array();
            foreach ( array( 1 => '試験 一郎', 2 => '試験 二郎', 3 => '同名 太郎', 4 => '同名　太郎' ) as $id => $name ) {
                $rows[] = array( 'id' => $id, 'employee_code' => sprintf( '%03d', $id ), 'crew_code' => '1' . $id, 'name' => $name, 'is_active' => 1 );
            }
            return $rows;
        }
        $out = array();
        foreach ( $this->days as $ymd => $entries ) {
            if ( (string) $ymd < $this->args[0] || (string) $ymd > $this->args[1] ) continue;
            $out[] = array_fill_keys( array( 'supervisor', 'manager', 'manager2', 'helper', 'helper2' ), '' )
                + array( 'ymd' => (string) $ymd, 'entries' => json_encode( $entries ), 'updated_at' => '2026-12-22 00:00:00' );
        }
        return $out;
    }
}
define( 'ARRAY_A', 'ARRAY_A' );
$wpdb = new Fake_WPDB();

require __DIR__ . '/../includes/class-employee.php';
require __DIR__ . '/../includes/class-daily.php';
require __DIR__ . '/../includes/class-frame.php';

$failed = 0;
function check( $label, $actual, $expected ) {
    global $failed;
    $ok = $actual === $expected;
    if ( ! $ok ) $failed++;
    echo ( $ok ? 'OK  ' : 'NG  ' ) . $label . ( $ok ? '' : ' 期待 ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' 実際 ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
/** 例: row( 1, 'g1 20:00', 'g3 02:30 1' ) … 最後の数字は稼働日からの日数 */
function row( $emp, ...$points ) {
    $e = is_int( $emp ) ? array( 'driver' => 'x', 'empId' => (string) $emp ) : array( 'driver' => $emp );
    foreach ( $points as $p ) {
        $a = explode( ' ', $p );
        $e[ $a[0] . 'Time' ] = $a[1];
        $e[ $a[0] . 'Day' ]  = $a[2] ?? ( 'g1' === $a[0] ? '' : '0' );
    }
    return $e;
}
function frames( $days, $from = '20261220', $to = null ) {
    global $wpdb;
    $wpdb->days = $days;
    return TENREC_Frame::get( $from, $to ?: $from );
}
function codes( $f ) {
    $c = array_values( array_unique( array_column( $f['issues'], 'code' ) ) );
    sort( $c );
    return $c;
}
function one( ...$rows ) { return frames( array( '20261220' => $rows ) )[0]; }

$f = one( row( 1, 'g1 20:00', 'g3 02:30 1' ) );
check( '日またぎ 20:00～翌2:30 = 6:30', array( $f['length_min'], $f['end_at'], codes( $f ) ), array( 390, '2026-12-21 02:30:00', array() ) );
$f = one( row( 1, 'g1 05:47', 'g3 09:24 1' ) );
check( 'W01 05:47～翌09:24 = 27:37', array( $f['length_min'], codes( $f ) ), array( 1657, array() ) );
foreach ( array( '23:59' => 1439, '00:00' => 1440 ) as $t => $len ) {
    $f = one( row( 1, 'g1 00:00', 'g3 ' . $t . ( 1440 === $len ? ' 1' : '' ) ) );
    check( "T04 枠長 {$len}分は例外なし", array( $f['length_min'], codes( $f ) ), array( $len, array() ) );
}
$f = one( row( 1, 'g1 00:00', 'g3 23:59 1' ) );
check( 'T04 47:59は例外なし', array( $f['length_min'], codes( $f ) ), array( 2879, array() ) );
$f = one( row( 1, 'g1 00:00', 'g3 00:00 2' ) );
check( '48:00は例外として残す', array( $f['length_min'], codes( $f ) ), array( 2880, array( 'ROL048' ) ) );

$f = one( row( 1, 'g1 06:00', 'g3 10:00' ), row( 1, 'g1 13:00', 'g3 17:00' ) );
check( '同じ日の2行は最早～最遅の1枠', array( $f['start_min'], $f['end_min'], $f['rows'], codes( $f ) ), array( 360, 1020, array( 1, 2 ), array() ) );
$f = one( row( 1, 'g1 20:00', 'g3 23:00' ), row( 1, 'g1 01:00 1', 'g3 08:00 1' ) );
check( '0時過ぎに車両を替えても1台目の始業から', array( $f['start_min'], $f['end_min'], codes( $f ) ), array( 1200, 1920, array() ) );
$f = one( row( 1, 'g1 01:00 1', 'g3 08:00 1' ) );
check( '1台目の行がない翌日の乗務前は例外', codes( $f ), array( 'ROL003' ) );
$f = one( row( 1, 'g1 06:00', 'g3 10:00', 'g4 12:00', 'g5 15:00', 'g6 20:00', 'g7 01:00 1' ) );
check( '1行に3業務', array( $f['start_min'], $f['end_min'], codes( $f ) ), array( 360, 1500, array() ) );
$f = one( row( 1, 'g1 06:00', 'g2 23:00', 'g3 20:00' ) );
check( '途中点呼は枠に使わず、順序の異常は例外', array( $f['end_min'], codes( $f ) ), array( 1200, array( 'ROL003' ) ) );

check( 'ROL001 乗務前なし', codes( one( row( 1, 'g3 10:00' ) ) ), array( 'ROL001' ) );
check( 'ROL002 乗務後なし', codes( one( row( 1, 'g1 10:00' ) ) ), array( 'ROL002' ) );
check( 'ROL002 2業務目の乗務後なし', codes( one( row( 1, 'g1 06:00', 'g3 10:00', 'g4 12:00' ) ) ), array( 'ROL002' ) );
check( 'ROL003 終了が開始より前', codes( one( row( 1, 'g1 20:00', 'g3 02:30' ) ) ), array( 'ROL003' ) );
$old = array( 'driver' => '試験　一郎', 'g1Time' => '05:47', 'g3Time' => '09:24' );
$f   = one( $old );
check( '以前のデータ：氏名の空白差は照合、翌日は推測しない', array( $f['employee_code'], codes( $f ) ), array( '001', array( 'ROL003' ) ) );
check( 'ROL004 完全一致の重複', codes( one( row( 1, 'g1 06:00', 'g3 10:00' ) + array( 'rid' => 'a' ), row( 1, 'g1 06:00', 'g3 10:00' ) + array( 'rid' => 'b' ) ) ), array( 'ROL004' ) );
check( 'ROL005 時間の重なり', codes( one( row( 1, 'g1 06:00', 'g3 10:00' ), row( 1, 'g1 09:00', 'g3 12:00' ) ) ), array( 'ROL005' ) );
check( 'ROL006 同一開始・異なる終了', codes( one( row( 1, 'g1 06:00', 'g3 10:00' ), row( 1, 'g1 06:00', 'g3 12:00' ) ) ), array( 'ROL006' ) );

$days = array( '20261220' => array( row( 1, 'g1 20:00', 'g3 09:00 1' ) ), '20261221' => array( row( 1, 'g1 08:00', 'g3 17:00' ), row( 2, 'g1 08:00', 'g3 17:00' ) ) );
check( 'ROL007 前日側', codes( frames( $days, '20261220' )[0] ), array( 'ROL007' ) );
check( 'ROL007 翌日側・別の社員は対象外', array_map( 'codes', frames( $days, '20261221' ) ), array( array( 'ROL007' ), array() ) );
check( '接しているだけなら重なりではない', codes( frames( array( '20261231' => array( row( 1, 'g1 20:00', 'g3 08:00 1' ) ), '20270101' => array( row( 1, 'g1 08:00', 'g3 17:00' ) ) ), '20270101' )[0] ), array() );

check( '同姓同名は決めない', codes( one( row( '同名太郎', 'g1 06:00', 'g3 10:00' ) ) ), array( 'EMP002' ) );
check( '社員マスタにない氏名', codes( one( row( '不明 者', 'g1 06:00', 'g3 10:00' ) ) ), array( 'EMP001' ) );
check( '氏名なしの2行を1人にまとめない', count( frames( array( '20261220' => array( row( '', 'g1 06:00' ), row( '', 'g1 07:00' ) ) ) ) ), 2 );
check( '時刻のない行は勤務にしない', frames( array( '20261220' => array( row( 1 ) ) ) ), array() );

echo $failed ? "\n{$failed}件失敗\n" : "\nすべて成功\n";
exit( $failed ? 1 : 0 );
