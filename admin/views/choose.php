<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$tenrec_today  = TENREC_Daily::get_one( current_time( 'Ymd' ) );
$tenrec_people = array();
$tenrec_unset  = array();
foreach ( TENREC_Roster::affiliations() as $tenrec_aff ) {
    if ( '' !== $tenrec_aff['base'] ) {
        $tenrec_people[ $tenrec_aff['base'] ] = ( $tenrec_people[ $tenrec_aff['base'] ] ?? 0 ) + $tenrec_aff['count'];
    } elseif ( ! $tenrec_aff['set'] ) {
        $tenrec_unset[] = "{$tenrec_aff['name']}（{$tenrec_aff['count']}人）";
    }
}
$tenrec_rows = array_count_values( array_map( function ( $e ) {
    return (string) ( $e['base'] ?? '' );
}, $tenrec_today ? $tenrec_today['entries'] : array() ) );
?>
<div class="wrap tenrec-wrap" id="tenrec-choose-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">📋 日毎点呼記録</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>
    <?php if ( $tenrec_unset ) : ?>
        <div class="alert alert-warn" role="alert">
            拠点が決まっていない所属があります。このままでは、どの拠点の一覧にも出ません：<?php echo esc_html( implode( '、', $tenrec_unset ) ); ?>
            <?php if ( TENREC_Caps::can( TENREC_Caps::EDIT ) ) : ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=tenrec-master#tab-base' ) ); ?>">拠点を設定する</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <h2 class="base-heading">拠点を選んでください</h2>
    <div class="base-cards">
        <?php foreach ( TENREC_Base::active() as $tenrec_base ) : ?>
            <a class="base-card" href="<?php echo esc_url( TENREC_Admin_Menu::base_url( $tenrec_base ) ); ?>">
                <strong><?php echo esc_html( $tenrec_base ); ?></strong>
                <span>社員 <?php echo (int) ( $tenrec_people[ $tenrec_base ] ?? 0 ); ?>人</span>
                <span>今日の入力 <?php echo (int) ( $tenrec_rows[ $tenrec_base ] ?? 0 ); ?>行</span>
            </a>
        <?php endforeach; ?>
    </div>
    <p><a href="<?php echo esc_url( TENREC_Admin_Menu::base_url( '' ) ); ?>">全拠点をまとめて見る（見る・印刷だけ。入力はできません）</a></p>
</div>
