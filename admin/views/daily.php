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
        <div class="month-picker-right">
            <button type="button" class="btn btn-secondary" id="btn-print-daily">🖨️ 日次印刷</button>
            <button type="button" class="btn btn-secondary" id="btn-print-month-open">📄 月次印刷</button>
        </div>
    </div>

    <div id="daily-content"></div>

    <!-- 確認モーダル -->
    <div class="modal-bg" id="modal">
        <div class="modal">
            <h3 id="modal-title"></h3>
            <p id="modal-msg" class="modal-msg"></p>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" id="modal-cancel">キャンセル</button>
                <button type="button" class="btn btn-primary" id="modal-ok">OK</button>
            </div>
        </div>
    </div>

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
