<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<div class="wrap tenrec-wrap" id="tenrec-inspect-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">🔍 日常点検表</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>

    <div class="card">
        <div class="card-title">🔍 日常点検表 — 車番別</div>
        <div class="form-row">
            <div class="form-group"><label for="inspect-month">対象月</label><input type="month" id="inspect-month"></div>
            <div class="form-group">
                <label for="inspect-car">車番</label>
                <select id="inspect-car"><option value="">— 車番を選択 —</option></select>
            </div>
            <div class="form-group form-group-actions">
                <button type="button" class="btn btn-primary" id="btn-build-inspect">🔍 点検表生成</button>
            </div>
        </div>
    </div>

    <div id="inspect-content"></div>
</div>
