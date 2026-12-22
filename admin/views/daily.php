<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<div class="wrap tenrec-wrap" id="tenrec-daily-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">📋 日毎点呼記録</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>

    <div class="month-picker">
        <input type="month" id="month-select" class="tenrec-month-input">
        <button type="button" class="btn btn-primary" id="btn-load-month">📅 月を選択</button>
        <button type="button" class="btn btn-secondary" id="btn-prev-day">◀ 前日</button>
        <button type="button" class="btn btn-secondary" id="btn-next-day">翌日 ▶</button>
        <label class="tenrec-inline-field">拠点
            <select id="base-select">
                <option value="">全拠点</option>
                <?php foreach ( TENREC_Daily::bases() as $base ) : ?>
                    <option value="<?php echo esc_attr( $base ); ?>"><?php echo esc_html( $base ); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="tenrec-inline-field" data-roster-only>所属
            <select id="aff-select"></select>
        </label>
        <label class="tenrec-inline-field" data-roster-only>表示
            <select id="view-select">
                <option value="all">全員（休みを除く）</option>
                <option value="done">入力済みだけ</option>
                <option value="off">休みの人も表示</option>
            </select>
        </label>
        <div class="month-picker-right">
            <label class="tenrec-inline-field">翌日の点呼
                <select id="print-mode" title="日をまたいだ点呼を、どちらの日の表に印刷するか">
                    <option value="start">始業日の表に印刷</option>
                    <option value="actual">実施日の表に印刷</option>
                </select>
            </label>
            <button type="button" class="btn btn-secondary" id="btn-print-daily">🖨️ 日次印刷</button>
            <button type="button" class="btn btn-secondary" id="btn-print-month-open">📄 月次印刷</button>
        </div>
    </div>

    <div id="save-status" class="save-status" role="status" aria-live="polite"<?php echo TENREC_Caps::can( TENREC_Caps::EDIT ) ? '' : ' hidden'; ?>></div>
    <div id="daily-notice" class="alert alert-warn" role="alert" style="display:none"></div>
    <div id="daily-content"></div>

    <!-- 月次印刷モーダル -->
    <div class="modal-bg" id="print-month-modal">
        <div class="modal modal-narrow">
            <h3>📄 月次印刷・PDF出力</h3>
            <p class="modal-msg">対象月を選択して印刷またはPDF保存できます。</p>
            <div class="form-group modal-field">
                <label for="print-month-select">対象月</label>
                <input type="month" id="print-month-select">
            </div>
            <div class="form-group modal-field">
                <label for="print-month-scope">出力形式</label>
                <select id="print-month-scope">
                    <option value="all">全日（データあり日のみ）</option>
                    <option value="full">全日（空日含む全日程）</option>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" id="btn-print-month-cancel">キャンセル</button>
                <button type="button" class="btn btn-primary" id="btn-print-month">🖨️ 印刷・PDF出力</button>
            </div>
        </div>
    </div>
</div>
