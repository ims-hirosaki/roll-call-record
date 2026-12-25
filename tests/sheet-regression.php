<?php
/**
 * 所属ごとの表（TENREC_Sheet）の回帰テスト。WordPress なしで動く。
 * 実行: php tests/sheet-regression.php　※氏名はすべて架空
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DB_NAME', 'test' );
define( 'TENREC_TABLE_DAILY', 'tenrec_daily' );
define( 'TENREC_TABLE_HISTORY', 'tenrec_history' );
define( 'TENREC_TABLE_DAYOFF', 'tenrec_dayoff' );

class WP_Error {
    private $c;
    public function __construct( $code ) { $this->c = $code; }
    public function get_error_code() { return $this->c; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_json_encode( $v ) { return json_encode( $v ); }
$options = array( 'tenrec_aff_bases' => array( 3 => '' ) ); // 事務は点呼の対象にしない
function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }
function current_time( $f ) { return 'Ymd' === $f ? '20261224' : '2026-12-24 09:00:00'; }
function wp_get_current_user() { return (object) array( 'ID' => 1, 'display_name' => '架空 担当' ); }
function wp_generate_uuid4() { static $n = 0; return 'u-' . ++$n; }

class Fake_WPDB {
    public $prefix = 'wp_', $last_error = '', $daily = array(), $history = array(), $imports = array();
    private $args  = array();
    public function esc_like( $s ) { return $s; }
    public function prepare( $sql, ...$args ) { $this->args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args; return $sql; }
    public function get_var( $sql ) { return false !== strpos( $sql, 'LOCK' ) ? '1' : $this->args[0]; }
    public function get_col( $sql ) { return array_keys( $this->daily ); }
    public function get_row( $sql ) { return $this->daily[ $this->args[0] ] ?? null; }
    public function insert( $t, $row ) { $this->history[] = $row; return 1; }
    public function query( $sql ) {
        if ( 0 === strpos( $sql, 'UPDATE' ) ) {
            list( $e, $d, $ymd ) = $this->args;
            $this->daily[ $ymd ] = array( 'entries' => $e, 'done' => $d ) + $this->daily[ $ymd ];
        } elseif ( 0 === strpos( $sql, 'INSERT' ) ) {
            $f = array( 'ymd', 'supervisor', 'manager', 'manager2', 'helper', 'helper2', 'entries', 'staff', 'done' );
            $this->daily[ $this->args[0] ] = array_combine( $f, array_slice( $this->args, 0, 9 ) ) + array( 'updated_at' => 'new' );
        }
        return 1;
    }
    public function get_results( $sql ) {
        $out = array();
        if ( false !== strpos( $sql, 'emp_master' ) ) {
            foreach ( array( 1 => array( '試験 一郎', 1 ), 2 => array( '試験 二郎', 1 ), 3 => array( '試験 三郎', 2 ), 4 => array( '事務 四郎', 3 ), 5 => array( '札幌 五郎', 4 ) ) as $id => $p ) {
                $out[] = array( 'id' => $id, 'employee_code' => "00$id", 'crew_code' => "10$id", 'name' => $p[0], 'affiliation_id' => $p[1], 'is_active' => 1 );
            }
        } elseif ( false !== strpos( $sql, 'mst_affiliation' ) ) {
            $out = array( array( 'id' => 1, 'name' => '本社 長距離' ), array( 'id' => 2, 'name' => '本社 地場' ), array( 'id' => 3, 'name' => '本社 事務' ), array( 'id' => 4, 'name' => '札幌' ) );
        } elseif ( false !== strpos( $sql, 'tenrec_history' ) ) {
            $out = $this->imports;
        }
        return $out;
    }
}
$wpdb = new Fake_WPDB();
foreach ( array( 'employee', 'history', 'daily', 'frame', 'base', 'roster', 'sheet' ) as $f ) require __DIR__ . "/../includes/class-{$f}.php";

$failed = 0;
function check( $label, $actual, $expected ) {
    global $failed;
    $ok = $actual === $expected;
    if ( ! $ok ) $failed++;
    echo ( $ok ? 'OK  ' : 'NG  ' ) . $label . ( $ok ? '' : ' ' . json_encode( array( $expected, $actual ), JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function row( $rid, $emp, $more = array() ) { return array( 'rid' => $rid, 'empId' => $emp ? (string) $emp : '', 'driver' => $emp ? '' : '社外 太郎', 'base' => '本社', 'g1Time' => '08:00' ) + $more; }
function put( $ymd, $rows, $staff = array(), $done = array() ) {
    global $wpdb;
    $wpdb->daily[ $ymd ] = array( 'ymd' => $ymd, 'supervisor' => '共通 花子', 'manager' => '', 'manager2' => '', 'helper' => '', 'helper2' => '', 'entries' => json_encode( $rows ), 'staff' => json_encode( (object) $staff ), 'done' => json_encode( (object) $done ), 'updated_at' => 'old' );
}
function affs( $ymd ) { return array_column( array_map( function ( $e ) { return array( 'rid' => $e['rid'], 'affId' => $e['affId'] ?? '' ); }, TENREC_Daily::get_one( $ymd )['entries'] ), 'affId', 'rid' ); }

$S = TENREC_Sheet::all();
check( '点呼の対象にした所属だけが表になる', array( array_keys( $S ), $S[1]['label'], $S[4]['label'], TENREC_Sheet::closed() ), array( array( 1, 2, 4 ), '本社 長距離', '札幌', array( 3 => '本社 事務' ) ) );

// 以前の記録の割り当て
put( '20261201', array( row( 'x1', 1 ), row( 'x4', 4 ), row( 'x0', 0 ), row( 'h3', 3 ), row( 'h4', 4 ), row( 'h0', 0 ) ), array(), array( '本社' => array( 'at' => 'T', 'by' => 'B', 'absent' => array( 2, 3, 4 ) ), '廃止拠点' => array( 'at' => 'T', 'by' => 'B', 'absent' => array( 9 ) ) ) );
$wpdb->imports = array( array( 'ymd' => '20261201', 'reason' => 'Excel取込：a.xlsx', 'after_json' => json_encode( array( 'entries' => array( row( 'x1', 1 ), row( 'x2', 2 ), row( 'x4', 4 ), row( 'x0', 0 ) ) ) ) ) );
$before = TENREC_Daily::get_one( '20261201' );
check( '割り当てる', TENREC_Sheet::assign_all(), true );
check( '取り込んだ行はブックの所属（応援・社外の人も）、手で入れた行は運転者の所属。決まらない行は空のまま', affs( '20261201' ), array( 'x1' => '1', 'x4' => '1', 'x0' => '1', 'h3' => '2', 'h4' => '', 'h0' => '' ) );
$after = TENREC_Daily::get_one( '20261201' );
$strip = function ( $d ) { foreach ( $d['entries'] as &$e ) unset( $e['affId'] ); unset( $e, $d['done'] ); return $d; };
check( '点呼の内容と更新日時は変わらない', $strip( $after ), $strip( $before ) );
check( '入力完了は所属ごとに分け、確認した人を落とさない', array_map( function ( $x ) { return $x['absent']; }, $after['done'] ), array( '廃止拠点' => array( 9 ), 'a1' => array( 2, 4 ), 'a2' => array( 3 ) ) );
TENREC_Sheet::assign_all();
check( 'もう一度実行しても変わらない', TENREC_Daily::get_one( '20261201' ), $after );

// 点呼執行者
put( '20261202', array( row( 'r1', 1, array( 'affId' => '1' ) ), row( 'r3', 3, array( 'affId' => '2' ) ) ), array( '本社' => array( 'manager' => '拠点 花子' ) ) );
TENREC_Daily::save_staff( '20261202', $S[2], 'manager', '拠点 花子', '新任 太郎' );
check( '執行者は同じ拠点の所属で共通', TENREC_Daily::get_one( '20261202' )['staff'], array( '本社' => array( 'supervisor' => '', 'manager' => '新任 太郎', 'manager2' => '', 'helper' => '', 'helper2' => '' ) ) );
$own = array( 'own' => '20261203' ) + $S[2];
$day = TENREC_Daily::get_one( '20261202' );
check( '分けた日より前は共通、その日からは所属のもの', array( TENREC_Sheet::staff_key( $day, '20261202', $own ), TENREC_Sheet::staff_key( $day, '20261203', $own ), TENREC_Sheet::staff_key( $day, '20261203', $S[1] ) ), array( '本社', 'a2', '本社' ) );
put( '20261203', array(), array( '本社' => array( 'manager' => '拠点 花子' ) ) );
TENREC_Daily::save_staff( '20261203', $own, 'manager', '', '所属 次郎' );
$staff = TENREC_Daily::get_one( '20261203' )['staff'];
check( '分けた所属の執行者は空から始め、共通のものを変えない', array( $staff['本社']['manager'], $staff['a2']['supervisor'], $staff['a2']['manager'] ), array( '拠点 花子', '', '所属 次郎' ) );
check( '共通に戻しても、分けて記録した日はそのまま', TENREC_Sheet::staff_key( TENREC_Daily::get_one( '20261203' ), '20261203', $S[2] ), 'a2' );

// 所属ごとの操作
TENREC_Daily::clear( '20261202', $S[1], '試験' );
$day = TENREC_Daily::get_one( '20261202' );
check( 'クリアはその所属の行だけ。共通の執行者は残す', array( array_column( $day['entries'], 'rid' ), $day['staff']['本社']['manager'] ), array( array( 'r3' ), '新任 太郎' ) );
put( '20261205', array( row( 'r1', 1, array( 'affId' => '1' ) ), row( 'r3', 3, array( 'affId' => '2' ) ), row( 'r4', 4, array( 'affId' => '1' ) ) ) );
TENREC_Daily::copy_prev( '20261206', $S[1] );
check( '前日コピーはその所属の表だけ（応援の人を含む）', array_map( function ( $e ) { return array( $e['empId'], $e['affId'], $e['g1Time'] ); }, TENREC_Daily::get_one( '20261206' )['entries'] ), array( array( '1', '1', '' ), array( '4', '1', '' ) ) );
$r = TENREC_Daily::save_row( '20261206', 'rnew', array( 'empId' => array( 'from' => '', 'to' => '5' ), 'affId' => array( 'from' => '', 'to' => '4' ) ), true, '' );
check( '所属を決めると、拠点はサーバーが決める', array_intersect_key( end( $r['entries'] ), array( 'affId' => 1, 'base' => 1 ) ), array( 'base' => '札幌', 'affId' => '4' ) );

echo $failed ? "\n{$failed}件失敗\n" : "\nすべて成功\n";
exit( $failed ? 1 : 0 );
