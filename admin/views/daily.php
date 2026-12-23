<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$tenrec_base     = (string) TENREC_Admin_Menu::current_base();
$tenrec_readonly = '' === TENREC_Base::valid( $tenrec_base );
?>
<div class="wrap tenrec-wrap" id="tenrec-daily-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">📋 日毎点呼記録
            <span class="base-badge"><?php echo esc_html( ( '' === $tenrec_base ? '全拠点' : $tenrec_base . ( $tenrec_readonly ? '【廃止】' : '' ) ) . ( $tenrec_readonly ? '（見る・印刷だけ）' : '' ) ); ?></span>
            <a class="btn btn-secondary btn-sm" id="btn-change-base" href="<?php echo esc_url( admin_url( 'admin.php?page=tenrec' ) ); ?>">拠点を変える</a></h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>

    <?php if ( '' === $tenrec_base && TENREC_Base::retired() ) : ?>
        <p>廃止した拠点の記録：
            <?php foreach ( TENREC_Base::retired() as $tenrec_name ) : ?>
                <a href="<?php echo esc_url( TENREC_Admin_Menu::base_url( $tenrec_name ) ); ?>"><?php echo esc_html( $tenrec_name ); ?></a>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <div class="month-picker">
        <input type="month" id="month-select" class="tenrec-month-input">
        <button type="button" class="btn btn-primary" id="btn-load-month">📅 月を選択</button>
        <button type="button" class="btn btn-secondary" id="btn-prev-day">◀ 前日</button>
        <button type="button" class="btn btn-secondary" id="btn-next-day">翌日 ▶</button>
        <label class="tenrec-inline-field" data-roster-only>所属
            <select id="aff-select"></select>
        </label>
        <label class="tenrec-inline-field" data-roster-only<?php echo $tenrec_readonly ? ' hidden' : ''; ?>>表示
            <select id="view-select">
                <option value="all">未入力の人も表示</option>
                <option value="done">入力済みだけ</option>
            </select>
        </label>
        <div class="month-picker-right">
            <label class="tenrec-inline-field">翌日の点呼
                <select id="print-mode" title="日をまたいだ点呼を、どちらの日の表に印刷するか">
                    <option value="start">始業日の表に印刷</option>
                    <option value="actual">実施日の表に印刷</option>
                </select>
            </label>
            <?php if ( TENREC_Caps::can( TENREC_Caps::EDIT ) && ! $tenrec_readonly ) : ?>
                <button type="button" class="btn btn-secondary" id="btn-import-open">📥 Excel取込</button>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary" id="btn-print-daily">🖨️ 日次印刷</button>
            <button type="button" class="btn btn-secondary" id="btn-print-month-open">📄 月次印刷</button>
        </div>
    </div>

    <?php if ( TENREC_Caps::can( TENREC_Caps::EDIT ) && ! $tenrec_readonly ) : ?>
    <div class="card card-csv" id="import-panel" hidden>
        <div class="card-title card-title-csv">📥 点呼記録簿Excelの取込（<?php echo esc_html( $tenrec_base ); ?>）</div>
        <div class="alert alert-info">すべての行を「<?php echo esc_html( $tenrec_base ); ?>」の記録として取り込みます。登録済みの値は変えず、ない行の追加と空欄の補完だけを行います。「登録」を押すまで保存しません。</div>
        <div class="csv-buttons">
            <label class="btn btn-primary btn-file">📂 Excelファイルを選択<input type="file" id="import-file" accept=".xlsx,.xlsm"></label>
            <button type="button" class="btn btn-secondary" id="btn-import-close">閉じる</button>
        </div>
        <label class="import-option"><input type="checkbox" id="import-untimed"> 点呼時間がない行（予定など）も取り込む ※現行の勤怠管理では、取り込んだ日が「出勤」になります</label>
        <div id="import-result"></div>
    </div>
    <?php endif; ?>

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
