=== 点呼記録システム ===
Version: 2.1.0

== 概要 ==
日毎の点呼記録簿・リスト集計・日常点検表・マスタ（執行者／車両）を管理する WordPress 管理画面プラグイン。
v2.0.0 で他の社内プラグインと同じ構成（includes/ のクラス + admin-ajax + 画面ごとのサブメニュー）に作り直した。
機能・DB テーブル・保存データの形式は v1 から変更していない。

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
│   ├── class-daily.php            ← 日次点呼記録（wp_tenrec_daily）
│   ├── class-exec.php             ← 執行者マスタ（wp_tenrec_execs）
│   ├── class-vehicle.php          ← 車両マスタ（wp_tenrec_vehicles）・社員マスタ照会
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
  tenrec_exec_get_list / tenrec_vehicle_get_list / tenrec_vehicle_type_get
編集権限:
  tenrec_daily_save / tenrec_daily_delete
  tenrec_exec_save / tenrec_exec_delete
  tenrec_vehicle_save / tenrec_vehicle_delete / tenrec_vehicle_bulk（CSV 取込）
  tenrec_lookup_employee（社員コード → 氏名・電話）
  tenrec_vehicle_type_add / tenrec_vehicle_type_delete

== 他プラグインとの関係 ==
wp_tenrec_daily の entries（JSON）は勤怠管理プラグイン（attendance-manager）が読み込む。
カラム構成・entries の形式を変える場合は勤怠管理側の対応が必要。
