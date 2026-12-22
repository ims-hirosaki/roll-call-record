<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<div class="wrap tenrec-wrap" id="tenrec-list-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">📊 リスト集計</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>

    <div class="card">
        <div class="card-title">📊 集計期間</div>
        <div class="form-row">
            <div class="form-group"><label for="list-from">開始月</label><input type="month" id="list-from"></div>
            <div class="form-group"><label for="list-to">終了月</label><input type="month" id="list-to"></div>
            <div class="form-group form-group-actions">
                <button type="button" class="btn btn-primary" id="btn-build-list">🔄 集計実行</button>
                <?php if ( TENREC_Caps::can( TENREC_Caps::EDIT ) ) : ?>
                    <button type="button" class="btn btn-secondary" id="btn-export-list">💾 CSV出力</button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div id="list-stats" class="stats-bar"></div>
    <div id="list-content"></div>
</div>
