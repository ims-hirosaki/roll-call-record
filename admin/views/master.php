<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<div class="wrap tenrec-wrap" id="tenrec-master-page">
    <div class="tenrec-page-header">
        <h1 class="tenrec-page-title">⚙️ マスタ管理</h1>
        <div class="tenrec-today" id="tenrec-today"></div>
    </div>

    <div class="tab-bar">
        <button type="button" class="tab-btn active" data-tab="tab-exec">執行者マスタ</button>
        <button type="button" class="tab-btn" data-tab="tab-vehicle">車両・運転者マスタ</button>
        <button type="button" class="tab-btn" data-tab="tab-roster">社員・いつもの車番</button>
    </div>

    <!-- 執行者マスタ -->
    <div class="tab-content active" id="tab-exec">
        <div class="card">
            <div class="card-title">👤 執行者（点呼執行者）マスタ</div>
            <div class="form-row">
                <div class="form-group"><label for="exec-name">名前</label><input type="text" id="exec-name" placeholder="例：山田 太郎"></div>
                <div class="form-group">
                    <label for="exec-day">曜日区分</label>
                    <select id="exec-day"><option>月～土</option><option>日曜日</option><option>全日</option></select>
                </div>
                <div class="form-group"><label for="exec-start">開始時刻</label><input type="time" id="exec-start"></div>
                <div class="form-group"><label for="exec-end">終了時刻</label><input type="time" id="exec-end"></div>
                <div class="form-group form-group-actions">
                    <button type="button" class="btn btn-primary" id="btn-add-exec">＋ 追加</button>
                </div>
            </div>
        </div>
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
            </div>

            <div class="form-actions">
                <button type="button" class="btn btn-secondary" id="veh-cancel-btn" style="display:none;">キャンセル</button>
                <button type="button" class="btn btn-primary" id="veh-save-btn">＋ 追加</button>
            </div>
        </div>
        <div id="vehicle-table"></div>
    </div>

    <!-- 社員・いつもの車番 -->
    <div class="tab-content" id="tab-roster">
        <div class="card">
            <div class="card-title">👥 日毎点呼記録に最初から並べる社員</div>
            <p>在籍中の社員が、所属・いつもの車番・氏名の入った状態で並びます。点呼をしない人は、チェックを外すと並ばなくなります（全日共通）。</p>
            <?php if ( class_exists( 'FA_Boarding_Name' ) ) : ?>
                <p>いつもの車番は、フェリー手当の<a href="<?php echo esc_url( admin_url( 'admin.php?page=ferry-allowance-master&tab=boarding-names' ) ); ?>">「乗車名マスタ」</a>の登録を使います。変更もそちらで行ってください。登録がない人は「車両・運転者マスタ」の氏名で補います。</p>
            <?php else : ?>
                <p>フェリー手当のプラグインが有効でないため、いつもの車番は「車両・運転者マスタ」の氏名から決めています。</p>
            <?php endif; ?>
        </div>
        <div id="roster-table"></div>
    </div>
</div>
