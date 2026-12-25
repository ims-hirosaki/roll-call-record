<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$tenrec_today  = TENREC_Daily::get_one( current_time( 'Ymd' ) );
$tenrec_sheets = TENREC_Sheet::all();
$tenrec_unset  = array();
$tenrec_none   = 0;
foreach ( TENREC_Roster::affiliations() as $tenrec_aff ) {
    if ( $tenrec_aff['id'] <= 0 ) {
        $tenrec_none = $tenrec_aff['count'];
    } elseif ( '' === $tenrec_aff['base'] && ! $tenrec_aff['set'] ) {
        $tenrec_unset[] = "{$tenrec_aff['name']}（{$tenrec_aff['count']}人）";
    }
}
$tenrec_rows = array_count_values( array_map( function ( $e ) use ( $tenrec_sheets ) {
    return TENREC_Sheet::of( $e, $tenrec_sheets );
}, $tenrec_today ? $tenrec_today['entries'] : array() ) );
$tenrec_groups = array();
foreach ( $tenrec_sheets as $tenrec_id => $tenrec_sheet ) {
    $tenrec_groups[ $tenrec_sheet['base'] ][ $tenrec_id ] = $tenrec_sheet;
}
?>
<div class="wrap tenrec-wrap" id="tenrec-choose-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">📋 日毎点呼記録</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>
    <?php if ( $tenrec_unset ) : ?>
        <div class="alert alert-warn" role="alert">
            点呼をするかどうかが決まっていない所属があります。このままでは、下に出ません：<?php echo esc_html( implode( '、', $tenrec_unset ) ); ?>
            <?php if ( TENREC_Caps::can( TENREC_Caps::EDIT ) ) : ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=tenrec-master#tab-base' ) ); ?>">設定する</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ( $tenrec_none ) : ?>
        <div class="alert alert-warn" role="alert">社員マスタで所属が決まっていない社員が <?php echo (int) $tenrec_none; ?>人います。どの所属の一覧にも出ません。社員マスタで所属を登録してください。</div>
    <?php endif; ?>
    <h2 class="base-heading">所属を選んでください</h2>
    <?php foreach ( $tenrec_groups as $tenrec_base => $tenrec_list ) : ?>
        <h3 class="base-group"><?php echo esc_html( $tenrec_base ); ?></h3>
        <div class="base-cards">
            <?php foreach ( $tenrec_list as $tenrec_id => $tenrec_sheet ) : ?>
                <a class="base-card" href="<?php echo esc_url( TENREC_Admin_Menu::aff_url( $tenrec_id ) ); ?>">
                    <strong><?php echo esc_html( $tenrec_sheet['name'] ); ?></strong>
                    <span>社員 <?php echo (int) $tenrec_sheet['count']; ?>人</span>
                    <span>今日の入力 <?php echo (int) ( $tenrec_rows[ $tenrec_id ] ?? 0 ); ?>行</span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <p><a href="<?php echo esc_url( TENREC_Admin_Menu::aff_url( 0 ) ); ?>">全所属をまとめて見る（見る・印刷だけ。入力はできません）</a></p>
    <?php if ( TENREC_Sheet::closed() ) : ?>
        <p>点呼の対象にしていない所属の過去の記録：
            <?php foreach ( TENREC_Sheet::closed() as $tenrec_id => $tenrec_name ) : ?>
                <a href="<?php echo esc_url( TENREC_Admin_Menu::aff_url( $tenrec_id ) ); ?>"><?php echo esc_html( $tenrec_name ); ?></a>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>
</div>
