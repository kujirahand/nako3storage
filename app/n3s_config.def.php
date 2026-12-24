<?php
// include version
include_once dirname(__DIR__).'/nako3storage_version.inc.php';
include_once dirname(__DIR__).'/nako_version.inc.php';
define('N3S_APP_TITLE', '🍯 プログラム貯蔵庫');

// default config
global $n3s_config;
$root = dirname(__DIR__);
$app_dir = __DIR__;
$url_root = empty($_SERVER['REQUEST_URI']) ? './' : dirname($_SERVER['REQUEST_URI']);
$n3s_config = [
    "page_title" => N3S_APP_TITLE,
    "top_message" => "",
    "news_at_login" => "", // ログイン画面に表示するお知らせ(HTML)
    "admin_users" => [1],
    "user_default_image_url" => "https://n3s.nadesi.com/image.php?f=726.png",
    "admin_email" => "", // 管理者のメルアドを書いてください
    // trueにすると認証番号メールの本文を画面にも表示する。ローカル開発専用。本番では絶対に有効にしないこと
    "debug_show_mail" => false,
    "mail_from" => "", // メールの送信元情報の指定
    "admin_contact_link" => "(Please set admin_contact_link in config file.)",
    "dir_data" => "{$root}/data",
    "dir_images" => "{$root}/images",
    "url_images" => "{$url_root}/images",
    "dir_app" => __DIR__,
    "dir_template" => "{$root}/app/template",
    "dir_resource" => "{$root}/app/resource",
    'dir_cache' => $root.'/cache',
    "dir_action" => "{$root}/app/action",
    "dir_astorage" => "{$root}/data_astorage",
    "dir_sql" => "{$root}/app/sql",
    "file_db_main" => "sqlite:{$root}/data/n3s_main.sqlite",
    "file_db_log" => "sqlite:{$root}/data/n3s_log.sqlite",
    "file_db_material" => "sqlite:{$root}/data/n3s_material.sqlite",
    "file_db_users" => "sqlite:{$root}/data/n3s_users.sqlite",
    "size_source_max" => 1024 * 1024 * 3, // 最大保存サイズ3MB
    "size_field_max" => 1024 * 3,        // 最大フィールドサイズ3KB
    "size_upload_max" => 1024 * 1024 * 7, // 最大アップロードサイズ
    "upload.allow" => TRUE,               // FALSEにすると素材のアップロードを一時停止する (#282)
    "cover_width" => 600,                 // 扉絵の幅
    "cover_height" => 240,                // 扉絵の高さ
    "cover_default_url" => "https://n3s.nadesi.com/image.php?f=721.png", // 扉絵なしの画像
    // 共有領域の作品全体と作品内の各ユーザーの上限
    "astorage_app_limits" => ['rows'=>10000, 'bytes'=>16777216, 'per_minute'=>600],
    "astorage_writer_limits" => ['rows'=>2000, 'bytes'=>4194304, 'per_minute'=>120],
    // ユーザー領域の、ユーザー全体と1作品あたりの上限
    "astorage_user_limits" => ['rows'=>20000, 'bytes'=>33554432, 'per_minute'=>300],
    "astorage_user_app_limits" => ['rows'=>5000, 'bytes'=>8388608],
    "size_astorage_key_max" => 256,        // アプリ内ストレージAPIのkey最大サイズ(バイト)
    "size_astorage_value_max" => 1024 * 64, // アプリ内ストレージAPIのvalue最大サイズ(64KB)
    "astorage_token_secret" => "",          // 貯蔵庫APIトークンの署名鍵(空ならメインDBのinfoに自動生成) (#194)
    "astorage_token_ttl" => 60 * 60 * 6,    // 貯蔵庫APIトークンの有効期間(秒) (#194)
    // ログインフォームを表示・ログインを許可するホスト(例: ["n3s.nadesi.com"])。
    // 空なら app_root_url のホストと localhost のみ許可する。sandbox_url のホストは常に不許可 (#194)
    "login_allowed_hosts" => [],
    "extra_header_html" => "",
    "search_word" => "",
    "n3s_css_mtime" => filemtime("$app_dir/resource/basic.css"),
    "nako3storage_version" => N3S_APP_VERSION,
    "nako_default_version" => NAKO_DEFAULT_VERSION,
    "session_lifetime" => 60 * 60 * 24, // 24時間セッションを保持
    "use_image_name_shortcut" => TRUE, // "/images/app_id/image_name"のショートカットを有効にする
    // for analytics
    "analytics" => "",
    // sandbox
    // "sandbox_url" => "https://n3s-sandbox.nadesi.com/", // 末尾にスラッシュをいれること!!
    "sandbox_url" => "", 
    // "app_root_url" => "https://n3s.nadesi.com/", // 末尾にスラッシュを入れること!!
    "app_root_url" => "http://localhost/repos/nako3storage/",
    "sandbox_params" => "allow-same-origin allow-modals allow-forms allow-scripts allow-popups allow-top-navigation-by-user-activation allow-downloads",
    // hub
    "nadesiko3hub_enabled" => false,
    "nadesiko3hub_dir" => "$root/nadesiko3hub",
    // NG Words
    "ng_words" => ["NGワードのテスト"],
    // コメントひな形。n3s_config.ini.php で ID => 本文 の配列を指定して上書き可能。
    "comment_templates" => [
        1 => "⚠︎ エラーが出るので確認してください。",
        2 => "😊 スゴイですね！",
        3 => "😊 可愛いです！",
        4 => "😊 とても良い作品ですね！",
        5 => "😊 参考になりました！",
        6 => "😊 面白い作品ですね！",
        7 => "😉 コメントありがとうございます！",
        8 => "😊 嬉しいです",
        9 => "📖 勉強になりました！",
        10 => "😮 ビックリです",
    ],
    // -----------------------------------------------------
    // Discord
    "discord_webhook_name" => "なでしこ3貯蔵庫",
    "discord_webhook_url" => "",
    // Webhook送信時にTLS証明書検証を行うか (todo-security.md #10)。
    // 既定はtrue(TLS証明書検証を行う)。自己署名証明書や中間証明書の未設置などで
    // 検証がエラーになる環境では、n3s_config.ini.php で false にすると
    // --insecure 付き(検証なし)で送信する。
    "webhook_secure" => true,
    // -----------------------------------------------------
    // Google OAuth ログイン (docs/user_login_oauth_google.md)
    "google_oauth_client_id" => "",
    "google_oauth_client_secret" => "",
    // 例: "https://n3s.nadesi.com/index.php?action=login&page=google_callback"
    "google_oauth_redirect_uri" => "",
    // トークン交換を差し替えるテスト専用フック (Closure のみ有効)。
    // 未定義のままだと n3s_config_merge_get() が GET パラメータを取り込んで
    // しまうため、既定キーとして定義して GET からの注入を防ぐ (#284)。
    "_google_http_post" => null,
    // -----------------------------------------------------
    // OpenRouter APIキーとモデル (コメント審査用)
    "openrouter_api_key" => "",
    "comment_audit_model" => "~typesafe/jev-latest",
    // コメント審査の自動承認モード (true: 審査をスキップして自動承認、false: 審査を行う)
    "comment_audit_auto_approve" => false,
    // コメント投稿のレート制限: 同一ユーザーまたは同一IPから1時間に投稿できる件数 (#286)。
    // 審査バッチが投稿ごとに有料APIを呼ぶため、大量投稿による費用増幅を抑える。
    "comment_post_limit_per_hour" => 30,
];

// timezone
date_default_timezone_set('Asia/Tokyo');
