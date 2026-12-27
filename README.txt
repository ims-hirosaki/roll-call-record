=== 点呼記録システム ===
Version: 2.14.0

== 概要 ==
日毎の点呼記録簿・リスト集計・日常点検表・マスタ（執行者／車両）を管理する WordPress 管理画面プラグイン。
v2.0.0 で他の社内プラグインと同じ構成（includes/ のクラス + admin-ajax + 画面ごとのサブメニュー）に作り直した。
v2.2.0 で、勤怠計算の元データとして使えるように入力と保存を改修した（要件は attendance-manager の docs/v7-web-requirements.md、RC-01～11）。
  ・点呼を実施した日（当日・翌日…）、社員コード、拠点を記録する
  ・変更した項目だけを保存し、ほかの人の変更と食い違えば確認を出す。保存できなければ画面に表示する
  ・訂正履歴（wp_tenrec_history）を残し、削除・クリアした行を復元できる
  ・時刻のもれ・重なりなどを「確認が必要な記録」に表示する

v2.3.0 で、日毎点呼記録に在籍中の社員を最初から並べるようにした。
  ・所属・いつもの車番・氏名を入れた行を表示する。入力するまで保存・印刷しない
  ・「表示する社員を選ぶ」でチェックを外した人は、その日の一覧に出ない（同じ拠点を開いている全員に反映。勤怠管理の休日とは連動しない）
    日ごとの選択は wp_tenrec_dayoff（user_id = 0 の行だけを使う）、毎日の初期設定は option: tenrec_roster_excluded

v2.6.0 で、拠点を選んでから入力する形にした。
  ・admin.php?page=tenrec で拠点を選ぶ。&base=拠点名 で直接開ける（ブックマーク可）。&base=all は全拠点（見る・印刷だけ）
  ・社員の拠点は所属で決まる（option: tenrec_aff_bases）。設定がなければ所属名に含まれる拠点名で決める
  ・点呼執行者は拠点ごとに wp_tenrec_daily.staff へ保存する。以前の列（supervisor など）は過去の記録として残し、書き換えない
  ・執行者マスタ・車両マスタに拠点を持たせた（空 = 全拠点、車両は乗務員の所属で決まる）
  ・拠点はマスタ管理で追加・廃止できる（option: tenrec_bases / tenrec_bases_retired）。点呼記録に拠点名が入っているため、名前は変えられない

v2.7.0 で、点呼記録簿Excel（日付シートが並ぶ月次ブック）の取込を付けた（要件 RC-10）。
  ・拠点を開いて「Excel取込」からファイルを選ぶ。登録済みとの差分を確認し、選んだ日だけを登録する
  ・登録済みの値は変えない（ない行の追加と、空欄の補完だけ）。同じファイルを何度取り込んでもよい
  ・同じ人・同じ車番の行は1行（最大3運行）にまとめる。前の点呼より早い時刻は翌日とする
  ・点呼時間のない行は、初期状態では取り込まない（運転者名があるだけで、勤怠管理が出勤とみなすため）
  ・訂正履歴に、ファイル名・シート名・Excelの行番号を残す

v2.8.0 で、執行者マスタのCSV一括登録を付けた。
  ・見出し名で列を見分ける。点呼記録簿Excelの「執行者マスタ」シートをCSVで保存したものも、そのまま読める
  ・ない行を追加するだけで、登録済みの行は変えない・消さない。読めない行は登録せず、理由を表示する
  ・CSVは UTF-8 と Shift_JIS のどちらでもよい（車両・運転者マスタのCSVも同じ）

v2.9.0 で、執行者マスタを曜日ごと・47:59 までの時刻で登録する形にした。
  ・24:00～47:59 は、その曜日の翌日の 0:00～23:59。翌日の点呼は、稼働日の曜日の24時以降の行を先に探し、なければ実際の曜日の行を探す
  ・拠点を決めた行を全拠点の行より、曜日を決めた行を「月～土」「全日」の行より優先する
  ・「月～土」は新しく登録できない。登録済みの行は、削除するまでそのまま使う

v2.9.1 で、点呼の「当日・翌日」の誤りを直した。
  ・Excel取込：33:24 のように24時を超える時刻と、日付つきの時刻は、その日で登録する（以前は日を捨てて当日にしていた）
  ・Excel取込：時刻だけでは24時間を超える勤務と区別できないため、6時間未満の勤務を確認画面で知らせる（TENREC_Excel_Import::SHORT_MIN）
  ・画面：「翌日」にした後で時刻を直すと、当日か翌日かを聞き直す。前の点呼を直したときは、後ろの点呼の「翌日」も確認する

v2.10.0 で、1日分の「入力完了」を付けた。
  ・拠点ごとに、前の日までの日を「入力を完了にする」。点呼がない社員の名前を確かめてから登録する（wp_tenrec_daily.done）
  ・勤怠管理のV7は、ここで確認した人だけを「勤務なし」と確定する。それ以外の点呼がない日は「未着」になる（tenrec_get_done_days()）
  ・完了の後で点呼を消した人などがいれば、画面で知らせる。もう一度確認して登録し直す
  ・執行者と車両の削除に、確認を付けた

v2.10.1 で、行の多い日の表示を軽くした。
  ・車番・運転者・執行者の候補は、欄に触れたときに入れる（以前は全行に全候補を入れ、1日分で数万個になっていた）

v2.11.0 で、日毎点呼記録の「月を選択」を日付の欄に替え、見たい日を直接選べるようにした。

v2.12.0 で、途中で車両を替えた人の2台目の行に、最初の乗務前点呼の「翌日」を付けた。
  ・同じ人の行が2つ以上あるときだけ選べる（g1Day）。1台目より早い時刻を入れると、当日か翌日かを確認する
  ・Excel取込：25:00 のような時刻は翌日にする。時刻だけで決められないときは、取込前に知らせる

v2.13.0 で、点呼記録の表を、拠点ごとから所属ごと（社員マスタの所属1つにつき1枚）に変えた。v2.6.0～v2.10.0 の説明の「拠点ごと」のうち、入力・印刷・入力完了・取込はこれで置き換わる。
  ・admin.php?page=tenrec で所属を選ぶ。&aff=所属の id で直接開ける。&aff=all は全所属（見る・印刷だけ）
  ・行の affId は、どの所属の表に書いた行か（運転者の所属とは限らない）。base（拠点）は affId からサーバーが決める
  ・マスタ管理で「点呼の対象にしない」にした所属は、最初の画面に出ない。その所属の人が応援で乗務する日は、乗務する所属の表に行を追加する
  ・点呼執行者は同じ拠点の所属で共通。マスタ管理で「この所属だけ別」にすると、その日から所属ごとに保存する（option: tenrec_aff_own_staff、staff のキーは a＋所属の id）
    執行者マスタも、全拠点・拠点・所属だけの3通りで登録できる（所属を決めた行を優先する。CSVでは「所属:所属名」）
  ・入力完了（done）のキーは a＋所属の id
  ・Excel取込：社員の過半数がほかの所属のブックは、取り込まずに知らせる
  ・以前の記録は、DBの更新時に所属へ割り当てる（TENREC_Sheet::assign_all）。Excel取込の行はブックの社員の過半数の所属、ほかは運転者の所属。
    決まらない行は、同じ拠点のすべての表に出し、「所属の表」の欄で選んでもらう。点呼の内容と更新日時は変えない

v2.14.0 で、Excel取込のときに、登録済みと違う値を選んで上書きできるようにした（v2.7.0 の「登録済みの値は変えない」は、選ばないときの動き）。
  ・確認画面で1件ずつ選ぶ。時刻と実施日（翌日など）は、組で上書きする。最初は何も選ばれていない
  ・画面で人が入れた・直した値には「画面で直した値」と表示する。「まとめて選ぶ」では選ばれない
  ・確認した後に登録済みの記録が変わっていれば、その日は何も変えずに知らせる
  ・Excel が空欄の項目、点呼執行者、所属は上書きしない。Excel にない登録済みの行は、消さずに知らせる
  ・上書きの前後の値は、訂正履歴に「Excelで上書き」として残す（操作名 row_import）
  ・1台目の行がないのに翌日になっている乗務前点呼は、重大な確認事項（ROL003）として出す

== 更新時の注意 ==
v2.1 以前の画面を開いたままだと保存できない（古い画面には保存エラーが表示されない）。
配置後は、全員に画面の再読み込みを案内すること。

== デプロイ ==
main への push で GitHub Actions（.github/workflows/deploy.yml）が XSERVER に FTP 配置する。
メインファイル名 tenrec-plugin.php は変更しないこと（変えるとプラグインが無効化される）。
テーブルは有効化時のほか、admin_init で DB バージョンを見て不足分を作成する（FTP 配置では有効化フックが走らないため）。

== 必要環境 ==
- WordPress 5.8 以上
- PHP 8.0 以上
- MySQL 5.7 以上（または MariaDB 10.3 以上）

== フォルダ構成 ==
roll-call-record/
├── tenrec-plugin.php              ← ブートストラップ（定数・読み込み・フック登録）
├── includes/
│   ├── class-db-install.php       ← テーブル作成・更新
│   ├── class-ajax-helper.php      ← nonce・権限チェック、パラメータ取得
│   ├── class-daily.php            ← 日次点呼記録（wp_tenrec_daily）の読み取り・保存
│   ├── class-employee.php         ← 社員マスタ（wp_emp_master）の読み取り
│   ├── class-frame.php            ← 点呼から勤務枠を作る・確認事項の検出
│   ├── class-history.php          ← 訂正履歴（wp_tenrec_history）
│   ├── class-exec.php             ← 執行者マスタ（wp_tenrec_execs）
│   ├── class-vehicle.php          ← 車両マスタ（wp_tenrec_vehicles）・社員マスタ照会
│   ├── class-base.php             ← 拠点の追加・廃止
│   ├── class-sheet.php            ← 所属ごとの表・点呼執行者の共通／別・以前の記録の割り当て
│   ├── class-excel-import.php    ← 点呼記録簿Excelの取込
│   ├── class-xlsx-reader.php     ← xlsx / xlsm の読み取り
│   ├── class-roster.php           ← いつもの車番・表示する社員の選択
│   └── class-vehicle-type.php     ← 車種リスト（option: tenrec_vehicle_types）
├── admin/
│   ├── class-admin-menu.php       ← メニュー・アセット読み込み・AJAX アクション登録
│   ├── views/
│   │   ├── daily.php              ← 日毎点呼記録
│   │   ├── list.php               ← リスト集計
│   │   ├── inspect.php            ← 日常点検表
│   │   └── master.php             ← マスタ管理
│   └── assets/
│       ├── admin.js
│       └── admin.css
├── tests/frame-regression.php     ← 勤務枠の回帰テスト（php tests/frame-regression.php）
├── tests/sheet-regression.php     ← 所属ごとの表の回帰テスト（php tests/sheet-regression.php）
├── tests/import-regression.php    ← Excel取込の回帰テスト（php tests/import-regression.php）
├── tests/exec-pick-regression.js   ← 執行者の自動入力の回帰テスト（node tests/exec-pick-regression.js）
├── tests/time-day-regression.js    ← 時刻を直したときの当日・翌日の回帰テスト（node tests/time-day-regression.js）
├── tests/exec-csv-regression.php  ← 執行者CSVの回帰テスト（php tests/exec-csv-regression.php）
└── README.txt

== 画面と権限 ==
権限は includes/class-caps.php（TENREC_Caps）にまとめている。
権限管理プラグイン（tanpopo-roles）が有効なときはツール専用の権限、ないときは今までの共通3権限で判定する。
  閲覧 tenrec_view   （共通: access_custom_plugins）         … 日毎点呼記録・リスト集計・日常点検表の表示、印刷
  編集 tenrec_edit   （共通: edit_custom_plugins）           … 入力・保存・削除、点検表のチェック、CSV 出力、マスタ管理
  管理 tenrec_manage （共通: manage_custom_plugin_settings） … 設定（現時点で該当機能なし）
閲覧のみのユーザーには入力欄・保存ボタン・CSV 出力を表示しない。

== AJAX アクション（admin-ajax.php / nonce: tenrec_nonce） ==
閲覧権限:
  tenrec_daily_get_range（from, to: YYYYMMDD）/ tenrec_daily_get_one（ymd）
  tenrec_daily_history（ymd）/ tenrec_daily_check（ymd）/ tenrec_employee_get_list / tenrec_roster_get
  tenrec_exec_get_list / tenrec_vehicle_get_list / tenrec_vehicle_type_get
編集権限:
  tenrec_daily_save_row / tenrec_daily_save_staff / tenrec_daily_delete_row
  tenrec_daily_clear / tenrec_daily_copy_prev / tenrec_daily_restore
  （tenrec_daily_save / tenrec_daily_delete は v2.1 以前の画面用。常にエラーを返す）
  tenrec_import_preview（aff, file, untimed）/ tenrec_import_run（同左＋days, over）
  tenrec_roster_select（ymd, hide, show）/ tenrec_roster_set_default（hide, show）/ tenrec_roster_set_aff_base（aff, base）
  tenrec_base_change（op, name）/ tenrec_exec_set_base（id, base）/ tenrec_aff_own_staff（aff, own）
  tenrec_exec_save / tenrec_exec_delete / tenrec_exec_bulk（items, commit。commit=1 で登録、なければ確認だけ）
  tenrec_vehicle_save / tenrec_vehicle_delete / tenrec_vehicle_bulk（CSV 取込）
  tenrec_lookup_employee（社員コード → 氏名・電話）
  tenrec_vehicle_type_add / tenrec_vehicle_type_delete

== 他プラグインとの関係 ==
wp_tenrec_daily の entries（JSON）は勤怠管理プラグイン（attendance-manager）が読み込む。
カラム構成・entries の既存項目を変える場合は勤怠管理側の対応が必要（項目の追加は可）。
勤怠管理が今使っているのは運転者名（driver）だけ。点呼時刻は g1_time という名前で読もうとしているが、
この画面が保存する名前は g1Time なので使われていない。g1_time を追加すると現行の勤怠の数字が変わるため、追加しないこと。
勤務枠は tenrec_get_work_frames( $from, $to, $employee_id ) で取得できる。

いつもの車番は、車両・運転者マスタの乗務員から取る（v2.5.0 からフェリー手当の乗車名マスタは使わない）。
車両マスタにない車両は、車番の選択肢として車両管理（vehicle-manager）のテーブルから読む。読み取りだけで、書き込まない。

拠点の初期値は 本社・札幌・熊本。マスタ管理で変更する。
