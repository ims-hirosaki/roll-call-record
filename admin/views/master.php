<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<div class="wrap tenrec-wrap" id="tenrec-master-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">⚙️ マスタ管理</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>

    <div class="tab-bar">
        <button type="button" class="tab-btn active" data-tab="tab-exec">執行者マスタ</button>
        <button type="button" class="tab-btn" data-tab="tab-vehicle">車両・運転者マスタ</button>
        <button type="button" class="tab-btn" data-tab="tab-base">拠点と所属</button>
    </div>

    <!-- 執行者マスタ -->
    <div class="tab-content active" id="tab-exec">
        <div class="card card-csv">
            <div class="card-title card-title-csv">📥 CSV一括登録</div>
            <div class="csv-actions">
                <div class="alert alert-info">1行目の見出し（執行者・曜日区分・開始時刻・終了時刻・拠点）で列を見分けます。1つの所属だけの執行者は、拠点の列に「所属:所属名」と書きます。登録済みの行は変わりません。</div>
                <div class="csv-buttons">
                    <label class="btn btn-primary btn-file">📂 CSVファイルを選択<input type="file" id="exec-csv-input" accept=".csv"></label>
                    <button type="button" class="btn btn-secondary" id="btn-exec-csv-template">⬇ テンプレートDL</button>
                    <button type="button" class="btn btn-secondary" id="btn-exec-csv-export">💾 現在のデータをCSV出力</button>
                </div>
            </div>
            <div id="exec-csv-preview" role="status"></div>
        </div>
        <div class="card">
            <div class="card-title">👤 執行者（点呼執行者）マスタ</div>
            <div class="form-row">
                <div class="form-group"><label for="exec-name">名前</label><input type="text" id="exec-name" placeholder="例：山田 太郎"></div>
                <div class="form-group">
                    <label for="exec-day">曜日区分</label>
                    <select id="exec-day"><option>月曜日</option><option>火曜日</option><option>水曜日</option><option>木曜日</option><option>金曜日</option><option>土曜日</option><option>日曜日</option><option>全日</option></select>
                </div>
                <div class="form-group"><label for="exec-start">開始時刻</label><input type="text" id="exec-start" placeholder="例：17:00" maxlength="5"></div>
                <div class="form-group"><label for="exec-end">終了時刻</label><input type="text" id="exec-end" placeholder="例：31:59" maxlength="5"></div>
                <div class="form-group">
                    <label for="exec-base">拠点・所属</label>
                    <select id="exec-base"><option value="">全拠点</option></select>
                </div>
                <div class="form-group form-group-actions">
                    <button type="button" class="btn btn-primary" id="btn-add-exec">＋ 追加</button>
                </div>
            </div>
            <div class="alert alert-info">翌日の時刻は 24:00～47:59 で入力します（月曜日の 32:00 ＝ 火曜日の 8:00）。</div>
        </div>
        <p id="exec-note" class="vehicle-note" role="status"></p>
        <div id="exec-table"></div>
    </div>

    <!-- 車両・運転者マスタ -->
    <div class="tab-content" id="tab-vehicle">
        <div class="card card-csv">
            <div class="card-title card-title-csv">📥 CSV一括登録</div>
            <div class="csv-actions">
                <div class="alert alert-info">1行目はヘッダ行として読み飛ばします。</div>
                <div class="csv-buttons">
                    <label class="btn btn-primary btn-file">📂 CSVファイルを選択<input type="file" id="csv-file-input" accept=".csv"></label>
                    <button type="button" class="btn btn-secondary" id="btn-csv-template">⬇ テンプレートDL</button>
                    <button type="button" class="btn btn-secondary" id="btn-csv-export">💾 現在のデータをCSV出力</button>
                </div>
            </div>
            <div id="csv-preview"></div>
        </div>

        <div class="card" id="veh-form-card">
            <div class="card-title" id="veh-form-title">🚛 車両・運転者マスタ（手動追加）</div>

            <!-- 車両情報 -->
            <div class="form-row">
                <div class="form-group fg-w80"><label for="veh-seq">ID</label><input type="text" id="veh-seq" placeholder="1"></div>
                <div class="form-group"><label for="veh-bureau">運輸支局</label><input type="text" id="veh-bureau" placeholder="例：青森"></div>
                <div class="form-group fg-w90"><label for="veh-class">分類番号</label><input type="text" id="veh-class" placeholder="100"></div>
                <div class="form-group fg-w80"><label for="veh-usage">用途区別</label><input type="text" id="veh-usage" placeholder="あ"></div>
                <div class="form-group fg-w100"><label for="veh-num">一連指定番号</label><input type="text" id="veh-num" placeholder="1234"></div>
                <div class="form-group fg-type">
                    <label for="veh-type">形状</label>
                    <input type="text" id="veh-type" list="veh-type-list" placeholder="選択または自由入力">
                    <datalist id="veh-type-list"></datalist>
                </div>
            </div>

            <!-- 乗務員コード検索 -->
            <div class="form-row form-row-lookup">
                <div class="form-group fg-w160">
                    <label for="veh-employee-code">社員コード</label>
                    <input type="text" id="veh-employee-code" placeholder="例：E0001">
                </div>
                <div class="form-group fg-w160">
                    <label for="veh-crew-code">乗組員コード</label>
                    <input type="text" id="veh-crew-code" placeholder="例：C001">
                </div>
                <div class="form-group fg-driver">
                    <label for="veh-driver">乗務員氏名 <span id="veh-lookup-status" class="lookup-status"></span></label>
                    <input type="text" id="veh-driver" placeholder="コード入力で自動取得、または直接入力">
                </div>
                <div class="form-group fg-w180">
                    <label for="veh-tel">携帯電話番号</label>
                    <input type="tel" id="veh-tel" placeholder="090-xxxx-xxxx">
                </div>
                <div class="form-group fg-w180">
                    <label for="veh-base">拠点</label>
                    <select id="veh-base"><option value="">自動（乗務員の所属）</option></select>
                </div>
            </div>

            <div class="form-actions">
                <button type="button" class="btn btn-secondary" id="veh-cancel-btn" style="display:none;">キャンセル</button>
                <button type="button" class="btn btn-primary" id="veh-save-btn">＋ 追加</button>
            </div>
        </div>
        <div class="alert alert-info">点呼画面に最初から入る車番と氏名は、この表の「乗務員」から取ります。乗務員が空欄の車両は、氏名が入りません。</div>
        <p id="vehicle-note" class="vehicle-note" role="status"></p>
        <div id="vehicle-table"></div>
    </div>

    <!-- 所属の拠点 -->
    <div class="tab-content" id="tab-base">
        <div class="card">
            <div class="card-title">🏢 拠点</div>
            <div class="form-row">
                <div class="form-group"><label for="base-name">新しい拠点の名前</label><input type="text" id="base-name" maxlength="20" placeholder="例：仙台"></div>
                <div class="form-group form-group-actions"><button type="button" class="btn btn-primary" id="btn-add-base">＋ 追加</button></div>
            </div>
            <p id="base-error" class="alert alert-warn" role="alert" hidden></p>
            <div id="base-table"></div>
            <p class="row-count">廃止すると、その拠点の所属は、新しい入力ができなくなります（下の表で別の拠点を選べば、続けて使えます）。過去の記録は残ります。名前の変更はできません。</p>
        </div>
        <div class="alert alert-info">点呼記録の表は、所属1つにつき1枚です。拠点は、点呼執行者と車両をまとめる単位です。事務など点呼をしない所属は「点呼の対象にしない」にすると、最初の画面に出ません（応援で乗務する日は、乗務する所属の表に「行を追加」して選びます）。変更はすぐに保存されます。</div>
        <p id="aff-note" class="vehicle-note" role="status"></p>
        <div id="aff-table"></div>
    </div>
</div>
