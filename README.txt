=== 点呼記録システム ===
Version: 2.5.0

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
  ・「表示する社員を選ぶ」でチェックを外した人は、その日の一覧に出ない（v2.5.0 から本人の画面だけ。勤怠管理の休日とは連動しない）
    日ごとの選択は wp_tenrec_dayoff（ユーザーごと）、毎日の初期設定は user_meta: tenrec_roster_default
    全員を外した所属は所属として覚えるため、あとから入社した人にも効く
    自分の初期設定がない人には、v2.4.0 の共通設定（option: tenrec_roster_excluded）を使う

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
  tenrec_roster_select（ymd, hide, show）/ tenrec_roster_set_default（hide）
  tenrec_exec_save / tenrec_exec_delete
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

拠点の選択肢は option: tenrec_bases（初期値 本社・札幌・熊本）。
