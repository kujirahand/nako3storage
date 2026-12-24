<?php
// --------------------------------------------------------
// n3s_lib.inc.php
// library for n3s
// --------------------------------------------------------
global $n3s_config;

// include version
require_once dirname(__DIR__) . '/nako3storage_version.inc.php';
require_once dirname(__DIR__) . '/nako_version.inc.php';
require_once __DIR__ . '/mime.inc.php';

// fw_template_engine
require_once __DIR__ . '/fw_simple/fw_template_engine.lib.php';
require_once __DIR__ . '/fw_simple/fw_database.lib.php';

// database version
define("N3S_DB_VERSION", 3);
// デフォルトのソルト（既存ユーザーの後方互換用）
define("LOGIN_HASH_SALT_DEFAULT", "97mwXXq08tku4eN6#YvbS0~cn0U8sb[PChfOjYe_ruJ5]RiVscCS");

function n3s_db_init()
{
    global $n3s_config;
    $dir_sql = $n3s_config['dir_sql'];

    // set main db
    database_set(
        $n3s_config["file_db_main"],
        $dir_sql . '/init-main.sql',
        'main'
    );
    // set log db
    database_set(
        $n3s_config['file_db_log'],
        $dir_sql . '/init-log.sql',
        'log'
    );
    // set users db
    database_set(
        $n3s_config['file_db_users'],
        $dir_sql . '/init-users.sql',
        'users'
    );
    // 既存DB(init-users.sqlが実行済み)向けの軽量マイグレーション
    n3s_db_migrate_users();
    n3s_db_migrate_comments();
    n3s_db_migrate_apps(); // 一覧掲載フラグ show_list (Issue #202)
    n3s_db_migrate_access_stats(); // アクセス統計テーブル (Issue #217)
    n3s_db_migrate_images(); // 素材アクセスランキング用 images.view / image_access_log

    // v0.7未満で利用(過去のDB参照のため) #80
    /*
    // set material db
    database_set(
      $n3s_config["file_db_material"],
      $dir_sql.'/init-material.sql',
      'material');
    $f = $n3s_config["file_db_material"];
    */
}

// init-users.sql 作成後の既存DBに google_sub カラムが無ければ追加する
// (docs/user_login_oauth_google.md #4)。init-users.sql はテーブル新規作成時にしか
// 実行されないため、既にDBファイルが存在するサイトに対してはここで追従させる。
function n3s_db_migrate_users()
{
    $columns = db_get('PRAGMA table_info(users)', [], 'users');
    if (!is_array($columns)) {
        return;
    }
    $names = [];
    foreach ($columns as $col) {
        $names[$col['name']] = true;
    }
    if (!isset($names['google_sub'])) {
        db_exec("ALTER TABLE users ADD COLUMN google_sub TEXT DEFAULT ''", [], 'users');
    }
    if (!isset($names['image_id'])) {
        db_exec('ALTER TABLE users ADD COLUMN image_id INTEGER DEFAULT 0', [], 'users');
    }
    db_exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS idx_users_google_sub ' .
            "ON users(google_sub) WHERE google_sub != ''",
        [],
        'users'
    );
}

// init-main.sql 作成後の既存DBにコメント関連のカラムやテーブルが無ければ追加する
function n3s_db_migrate_comments()
{
    // 1. comments テーブルに parent_id, status, fav がなければ追加する
    $columns = db_get('PRAGMA table_info(comments)', [], 'main');
    if (is_array($columns)) {
        $has_parent_id = false;
        $has_status = false;
        $has_fav = false;
        foreach ($columns as $col) {
            if ($col['name'] === 'parent_id') { $has_parent_id = true; }
            if ($col['name'] === 'status') { $has_status = true; }
            if ($col['name'] === 'fav') { $has_fav = true; }
        }
        if (!$has_parent_id) {
            db_exec("ALTER TABLE comments ADD COLUMN parent_id INTEGER DEFAULT 0", [], 'main');
        }
        if (!$has_status) {
            db_exec("ALTER TABLE comments ADD COLUMN status TEXT DEFAULT 'pending'", [], 'main');
        }
        if (!$has_fav) {
            db_exec("ALTER TABLE comments ADD COLUMN fav INTEGER DEFAULT 0", [], 'main');
        }
    }

    // 2. comment_likes テーブルがなければ作成する
    db_exec("CREATE TABLE IF NOT EXISTS comment_likes (
      comment_like_id INTEGER PRIMARY KEY,
      user_id         INTEGER,
      comment_id      INTEGER,
      ctime           INTEGER DEFAULT 0,
      UNIQUE(user_id, comment_id)
    )", [], 'main');

    // 3. comment_audit_cache テーブルがなければ作成する
    db_exec("CREATE TABLE IF NOT EXISTS comment_audit_cache (
      body_hash   TEXT PRIMARY KEY,
      result      TEXT DEFAULT '',
      reason      TEXT DEFAULT '',
      ctime       INTEGER DEFAULT 0
    )", [], 'main');

    $block_table = db_get1("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'comment_user_blocks'", [], 'main');
    db_exec("CREATE TABLE IF NOT EXISTS comment_user_blocks (
      user_id INTEGER PRIMARY KEY,
      ng_count INTEGER NOT NULL DEFAULT 0,
      blocked INTEGER NOT NULL DEFAULT 0,
      mtime INTEGER NOT NULL DEFAULT 0
    )", [], 'main');
    if (!$block_table) {
        db_exec("INSERT INTO comment_user_blocks (user_id, ng_count, blocked, mtime)
          SELECT user_id, COUNT(*), CASE WHEN COUNT(*) >= 3 THEN 1 ELSE 0 END, MAX(mtime)
          FROM comments WHERE status = 'ng' AND user_id > 0 GROUP BY user_id", [], 'main');
    }
}

function n3s_comment_block_contact()
{
    $email = n3s_get_config('admin_email', '');
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

// init-main.sql 作成後の既存DBに apps の追加カラムが無ければ追加する。
// show_list 追加時だけ、従来 w_noname タグで表現していた「一覧非掲載」を一度だけ引き継ぐ。
function n3s_db_migrate_apps()
{
    $columns = db_get('PRAGMA table_info(apps)', [], 'main');
    if (!is_array($columns)) {
        return;
    }
    $names = array_column($columns, 'name');
    if (!in_array('show_list', $names, true)) {
        db_exec("ALTER TABLE apps ADD COLUMN show_list INTEGER DEFAULT 1", [], 'main');
        db_exec("UPDATE apps SET show_list=0 WHERE tag LIKE '%w_noname%'", [], 'main');
    }
    if (!in_array('image_id', $names, true)) {
        db_exec("ALTER TABLE apps ADD COLUMN image_id INTEGER DEFAULT 0", [], 'main');
    }
    if (!in_array('comment_count', $names, true)) {
        db_exec("ALTER TABLE apps ADD COLUMN comment_count INTEGER DEFAULT 0", [], 'main');
        db_exec("UPDATE apps SET comment_count = (SELECT count(*) FROM comments WHERE comments.app_id = apps.app_id AND comments.status = 'approved')", [], 'main');
    }
    if (!in_array('broken_report', $names, true)) {
        db_exec("ALTER TABLE apps ADD COLUMN broken_report INTEGER DEFAULT 0", [], 'main');
    }
    if (!in_array('broken_lastip', $names, true)) {
        db_exec("ALTER TABLE apps ADD COLUMN broken_lastip TEXT DEFAULT ''", [], 'main');
    }
    // 「動かない」報告者の記録 (#267)
    db_exec("CREATE TABLE IF NOT EXISTS broken_reports (
        broken_report_id INTEGER PRIMARY KEY,
        app_id     INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        ip         TEXT DEFAULT '',
        ctime      INTEGER NOT NULL DEFAULT 0,
        UNIQUE(app_id, user_id)
    )", [], 'main');
    // 通報 (bad) の報告者の記録 (#286)。broken_reports と同じ方式で、
    // 1ユーザーが1作品に通報できるのは1回だけにし、apps.bad への加算もその時だけ行う
    db_exec("CREATE TABLE IF NOT EXISTS bad_reports (
        bad_report_id INTEGER PRIMARY KEY,
        app_id     INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        ip         TEXT DEFAULT '',
        ctime      INTEGER NOT NULL DEFAULT 0,
        UNIQUE(app_id, user_id)
    )", [], 'main');
}

// CLIバッチの多重起動防止 (#286)。同じ名前のバッチが既に実行中なら false を返す。
// ロックが取れた場合はロック用ハンドルを返すので、呼び出し側はプロセス終了まで
// 保持すること (変数が解放されるとロックも解ける)。ロックファイルを開けない
// 環境では true を返し、ロックなしで処理を続行する。
// ロックファイルはシステムの一時ディレクトリに置く (リポジトリ内を実行時
// ファイルで汚さないため)。
function n3s_cli_batch_lock($name)
{
    $file = sys_get_temp_dir() . '/n3s_batch_' .
        preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $name) . '.lock';
    $fp = @fopen($file, 'c');
    if ($fp === false) {
        return true;
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }
    return $fp;
}

// log DB にアクセス統計まわりのテーブルが無ければ作成する
// (Issue #217 / #246 の素材アクセスと同じ「生ログ + 定期集計」方式へ移行)
//  - access_stats         : 日別集計。scripts/app_count.php が書き込む
//  - access_stats_monthly : 月別集計。同上
//  - app_access_log       : 作品アクセスの生ログ。n3s_record_access() が追記する
function n3s_db_migrate_access_stats()
{
    db_exec(
        'CREATE TABLE IF NOT EXISTS access_stats (
            stat_id INTEGER PRIMARY KEY,
            date    TEXT NOT NULL,
            kind    TEXT NOT NULL,
            app_id  INTEGER DEFAULT 0,
            count   INTEGER DEFAULT 0,
            UNIQUE(date, kind, app_id)
        )',
        [],
        'log'
    );
    db_exec(
        'CREATE TABLE IF NOT EXISTS app_access_log (
            log_id INTEGER PRIMARY KEY,
            app_id INTEGER NOT NULL,
            kind   TEXT NOT NULL,
            ip     TEXT NOT NULL,
            ctime  INTEGER NOT NULL
        )',
        [],
        'log'
    );
    db_exec(
        'CREATE INDEX IF NOT EXISTS idx_app_access_log_app_id ON app_access_log(app_id)',
        [],
        'log'
    );
    // access_stats_monthly を新規作成した時だけ、既存の日別統計から一度だけ
    // 月別集計と apps.view を作り直す。CREATE TABLE IF NOT EXISTS では新規作成か
    // どうか分からないため、作成前に存在を確認しておく。
    $exists = db_get1(
        "SELECT name FROM sqlite_master WHERE type='table' AND name='access_stats_monthly'",
        [],
        'log'
    );
    db_exec(
        'CREATE TABLE IF NOT EXISTS access_stats_monthly (
            stat_id INTEGER PRIMARY KEY,
            month   TEXT NOT NULL,   /* YYYY-MM */
            kind    TEXT NOT NULL,
            app_id  INTEGER DEFAULT 0,
            count   INTEGER DEFAULT 0,
            UNIQUE(month, kind, app_id)
        )',
        [],
        'log'
    );
    if (!$exists) {
        n3s_backfill_access_stats_monthly();
    }
}

/**
 * 既存の access_stats (日別) から月別集計と apps.view を復元する。
 * n3s_db_migrate_access_stats() から一度だけ呼ばれる。
 * 移行前の access_stats は同一IPの重複を除去していない生ヒット数なので、
 * ここで復元した値は移行後に集計される値(ユニークIP数)より多めに出る。
 */
function n3s_backfill_access_stats_monthly()
{
    db_exec(
        "INSERT OR REPLACE INTO access_stats_monthly (month, kind, app_id, count)
           SELECT substr(date, 1, 7) AS month, kind, app_id, SUM(count)
             FROM access_stats
            GROUP BY month, kind, app_id",
        [],
        'log'
    );
    // トータルアクセス数 (apps.view) は show + widget の合計とする。
    // apps.view はこれまで未使用で全件 0 のため、加算ではなく上書きしてよい。
    $rows = db_get(
        "SELECT app_id, SUM(count) AS total FROM access_stats
          WHERE app_id > 0 AND kind IN ('show', 'widget')
          GROUP BY app_id",
        [],
        'log'
    );
    if (!$rows) {
        return;
    }
    foreach ($rows as $row) {
        db_exec(
            'UPDATE apps SET view=? WHERE app_id=?',
            [intval($row['total']), intval($row['app_id'])],
            'main'
        );
    }
}

/**
 * 作品へのアクセスを生ログとして記録する (Issue #217 / #246 と同方式)
 *
 * 同一IPからの重複アクセスの除去と、access_stats / access_stats_monthly /
 * apps.view への反映は scripts/app_count.php の集計時に行うため、
 * ここでは単純に1行追加するだけでよい。
 *
 * @param string $kind   'show' | 'widget' | 'api'
 * @param int    $app_id 対象の app_id
 */
function n3s_record_access($kind, $app_id)
{
    $app_id = intval($app_id);
    if ($app_id <= 0) {
        return;
    }
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    try {
        db_exec(
            'INSERT INTO app_access_log (app_id, kind, ip, ctime) VALUES (?, ?, ?, ?)',
            [$app_id, $kind, $ip, time()],
            'log'
        );
    } catch (Exception $e) {
        // ログ記録の失敗でページ表示そのものを失敗させない
    }
}

/**
 * app_access_log を集計して access_stats (日別) / access_stats_monthly (月別) /
 * apps.view (トータル) へ反映し、処理済みのログを削除する。
 * scripts/app_count.php から1時間に1回程度呼ばれることを想定している。
 *
 * 重複除去は (date, kind, app_id, ip) の組で行うが、対象はこの実行で処理する分だけ。
 * 同一IPが別々のバッチ実行にまたがってアクセスした場合はそれぞれ1回として数えられる
 * (scripts/image_count.php と同じ割り切り)。
 *
 * @return array ['log_count'=>int, 'app_count'=>int, 'daily_count'=>int,
 *                'monthly_count'=>int, 'max_log_id'=>int]
 * @throws Exception 集計に失敗した場合 (ログは削除されないので次回やり直せる)
 */
function n3s_aggregate_app_access()
{
    $empty = ['log_count' => 0, 'app_count' => 0, 'daily_count' => 0,
              'monthly_count' => 0, 'max_log_id' => 0];

    // 処理対象を実行開始時点までのログに固定する(実行中に増える分は次回に回す)
    $max_row = db_get1('SELECT MAX(log_id) AS max_log_id FROM app_access_log', [], 'log');
    $max_log_id = $max_row ? intval($max_row['max_log_id']) : 0;
    if ($max_log_id <= 0) {
        return $empty;
    }
    $rows = db_get(
        'SELECT app_id, kind, ip, ctime FROM app_access_log WHERE log_id <= ?',
        [$max_log_id],
        'log'
    );
    if (empty($rows)) {
        return $empty;
    }

    // (date, kind, app_id, ip) の組で重複除去して集計する
    $seen = [];
    $daily = [];    // "date\tkind\tapp_id" => count
    $monthly = [];  // "month\tkind\tapp_id" => count
    $app_view = []; // app_id => count (show + widget のみ)
    foreach ($rows as $row) {
        $app_id = intval($row['app_id']);
        $kind = (string) $row['kind'];
        $ip = (string) $row['ip'];
        if ($app_id <= 0 || $kind === '') {
            continue;
        }
        $date = date('Y-m-d', intval($row['ctime']));
        $month = substr($date, 0, 7);

        $seen_key = $date . "\t" . $kind . "\t" . $app_id . "\t" . $ip;
        if (isset($seen[$seen_key])) {
            continue;
        }
        $seen[$seen_key] = true;

        // 日別・月別ともに、作品単位と全体合計(app_id=0)の両方を数える
        foreach ([$app_id, 0] as $target_id) {
            $dkey = $date . "\t" . $kind . "\t" . $target_id;
            $mkey = $month . "\t" . $kind . "\t" . $target_id;
            $daily[$dkey] = isset($daily[$dkey]) ? $daily[$dkey] + 1 : 1;
            $monthly[$mkey] = isset($monthly[$mkey]) ? $monthly[$mkey] + 1 : 1;
        }
        // トータルアクセス数 (apps.view) は show + widget の合計とする
        if ($kind === 'show' || $kind === 'widget') {
            $app_view[$app_id] = isset($app_view[$app_id]) ? $app_view[$app_id] + 1 : 1;
        }
    }

    // 1) トータルアクセス数 (main DB) を更新する。
    //    失敗した場合はログを残したまま中断し、次回の実行でやり直す。
    db_begin('main');
    try {
        foreach ($app_view as $app_id => $count) {
            db_exec('UPDATE apps SET view = view + ? WHERE app_id = ?', [$count, $app_id], 'main');
        }
        db_commit('main');
    } catch (Exception $e) {
        db_rollback('main');
        throw new Exception('トータルアクセス数の更新に失敗しました: ' . $e->getMessage());
    }

    // 2) 日別・月別集計の更新と、集計済みログの削除を1つのトランザクションで行う。
    //    (途中で失敗すると apps.view だけが進んでしまうため、log DB 側はまとめて処理する)
    db_begin('log');
    try {
        foreach ($daily as $key => $count) {
            list($date, $kind, $target_id) = explode("\t", $key);
            db_exec(
                'INSERT INTO access_stats (date, kind, app_id, count)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT(date, kind, app_id) DO UPDATE SET count = count + ?',
                [$date, $kind, intval($target_id), $count, $count],
                'log'
            );
        }
        foreach ($monthly as $key => $count) {
            list($month, $kind, $target_id) = explode("\t", $key);
            db_exec(
                'INSERT INTO access_stats_monthly (month, kind, app_id, count)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT(month, kind, app_id) DO UPDATE SET count = count + ?',
                [$month, $kind, intval($target_id), $count, $count],
                'log'
            );
        }
        db_exec('DELETE FROM app_access_log WHERE log_id <= ?', [$max_log_id], 'log');
        db_commit('log');
    } catch (Exception $e) {
        db_rollback('log');
        throw new Exception(
            '日別・月別統計の更新に失敗しました' .
            '(トータルアクセス数は加算済みのため、次回実行で二重計上される可能性があります): ' .
            $e->getMessage()
        );
    }

    return [
        'log_count'     => count($rows),
        'app_count'     => count($app_view),
        'daily_count'   => count($daily),
        'monthly_count' => count($monthly),
        'max_log_id'    => $max_log_id,
    ];
}

/**
 * 作品のアクセス数 (トータル / 今月) を取得する。
 * どちらも show + widget の合計で、scripts/app_count.php が集計した値を読む。
 * リアルタイム集計ではないため、直近の集計以降のアクセスは含まれない。
 *
 * @return array ['view_total' => int, 'view_monthly' => int]
 */
function n3s_get_app_access_count($app_id)
{
    $app_id = intval($app_id);
    $result = ['view_total' => 0, 'view_monthly' => 0];
    if ($app_id <= 0) {
        return $result;
    }
    $total = db_get1('SELECT view FROM apps WHERE app_id=?', [$app_id], 'main');
    if ($total && isset($total['view'])) {
        $result['view_total'] = intval($total['view']);
    }
    $monthly = db_get1(
        "SELECT SUM(count) AS total FROM access_stats_monthly
          WHERE month=? AND app_id=? AND kind IN ('show', 'widget')",
        [date('Y-m'), $app_id],
        'log'
    );
    if ($monthly && isset($monthly['total'])) {
        $result['view_monthly'] = intval($monthly['total']);
    }
    return $result;
}

// main DB の images テーブルに view カラムが無ければ追加し、
// log DB に image_access_log (素材アクセスの生ログ) テーブルが無ければ作成する
function n3s_db_migrate_images()
{
    $columns = db_get('PRAGMA table_info(images)', [], 'main');
    if (is_array($columns)) {
        $names = array_column($columns, 'name');
        if (!in_array('view', $names, true)) {
            db_exec("ALTER TABLE images ADD COLUMN view INTEGER DEFAULT 0", [], 'main');
        }
        if (!in_array('description', $names, true)) {
            db_exec("ALTER TABLE images ADD COLUMN description TEXT DEFAULT ''", [], 'main');
        }
        if (!in_array('fav', $names, true)) {
            db_exec("ALTER TABLE images ADD COLUMN fav INTEGER DEFAULT 0", [], 'main');
        }
    }
    // 素材のいいね (#257)。カウンタは images.fav
    db_exec("CREATE TABLE IF NOT EXISTS image_likes (
      image_like_id INTEGER PRIMARY KEY,
      user_id       INTEGER,
      image_id      INTEGER,
      ctime         INTEGER DEFAULT 0,
      UNIQUE(user_id, image_id)
    )", [], 'main');
    db_exec(
        'CREATE TABLE IF NOT EXISTS image_access_log (
            log_id   INTEGER PRIMARY KEY,
            image_id INTEGER NOT NULL,
            ip       TEXT NOT NULL,
            ctime    INTEGER NOT NULL
        )',
        [],
        'log'
    );
    db_exec(
        'CREATE INDEX IF NOT EXISTS idx_image_access_log_image_id ON image_access_log(image_id)',
        [],
        'log'
    );
}

/**
 * 素材(image.php)へのアクセスを生ログとして記録する。
 * 同一IPからの重複アクセスの除去は scripts/image_count.php の集計時に行うため、
 * ここでは単純に1行追加するだけでよい。
 */
function n3s_record_image_access($image_id)
{
    $image_id = intval($image_id);
    if ($image_id <= 0) {
        return;
    }
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    try {
        db_exec(
            'INSERT INTO image_access_log (image_id, ip, ctime) VALUES (?, ?, ?)',
            [$image_id, $ip, time()],
            'log'
        );
    } catch (Exception $e) {
        // ログ記録の失敗で画像配信そのものを失敗させない
    }
}

/**
 * get config value
 */
function n3s_get_config($key, $def)
{
    global $n3s_config;
    if (isset($n3s_config[$key])) {
        return $n3s_config[$key];
    }
    return $def;
}

/**
 * コメントひな形の設定を、画面表示と投稿処理で共通に利用できる形式へ整える。
 */
function n3s_get_comment_templates()
{
    $configured = n3s_get_config('comment_templates', []);
    if (!is_array($configured)) {
        return [];
    }

    $templates = [];
    foreach ($configured as $id => $body) {
        $template_id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($template_id === false || !is_string($body)) {
            continue;
        }
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) {
            continue;
        }
        $templates[$template_id] = $body;
    }
    return $templates;
}
/**
 * set config value
 */
function n3s_set_config($key, $val)
{
    global $n3s_config;
    $n3s_config[$key] = $val;
}

function get_param($name, $def = '')
{
    if (isset($_GET[$name])) {
        return $_GET[$name];
    }
    return $def;
}

function post_param($name, $def = '')
{
    if (isset($_POST[$name])) {
        return $_POST[$name];
    }
    return $def;
}

function n3s_getURL($page, $action, $params = array())
{
    global $n3s_config;
    $baseurl = $n3s_config['baseurl'];
    if (substr($baseurl, strlen($baseurl) - 1, 1) == '/') {
        // 末尾に "/"が含まれるとき削る
        $baseurl = substr($baseurl, 0, strlen($baseurl) - 1);
    }
    $url = "{$baseurl}/index.php?page=$page&action=$action";
    foreach ($params as $k => $v) {
        $url .= '&' . urlencode($k) . '=' . urlencode($v);
    }
    return $url;
}

function n3s_jump($page, $action, $params = array())
{
    $url = n3s_getURL($page, $action, $params);
    header("location:$url");
}

function n3s_hash_editkey($key)
{
    $salt = 'H38oJpfD/K4PKg6Jf#qcvZt_1P@5XayuTmn';
    return hash('sha256', "$key::$salt");
}

// セッションクッキーの属性を返す(session_start()前に session_set_cookie_params()へ渡す)。
// todo-security.md #7: 以前は httponly/secure/samesite を明示しておらず、php.ini依存だった。
// - httponly: JSからのクッキー読み取りは不要なため常にtrue(XSS発生時の被害軽減)。
// - samesite=Lax: strictにすると Google OAuth のコールバック(トップレベルのGETリダイレクト)で
//   セッションクッキーが送られず ログインできなくなるため、Laxを使う(CSRF対策とOAuth互換性の両立)。
// - secure: HTTPS時のみtrue。常時trueにすると `php -S localhost:8000` 等のローカルhttp開発が
//   壊れるため、実際の接続方式で判定する。
function n3s_session_cookie_params()
{
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return [
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

// session_start() の直前に呼ぶこと。
function n3s_configure_session_cookie()
{
    $p = n3s_session_cookie_params();
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params($p);
    } else {
        // samesite は PHP 7.3 未満では指定できない(AGENTS.mdの要求バージョンはPHP7以上のため、
        // 古い環境でもfatal errorにはせず、対応可能な属性だけ設定するに留める)
        session_set_cookie_params($p['lifetime'], $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
}

// GETから $n3s_config へ取り込んでよいキー (許可リスト)
function n3s_request_overridable_config_keys()
{
    return ['page', 'action', 'status', 'search_word'];
}

// $_GET を $n3s_config へ取り込んだ結果を返す(副作用なしの純粋関数)。
// $n3s_config はテンプレートへ extract() されるため、任意のキーを取り込むと設定の
// 差し替え (#194) だけでなく、XSSやテンプレートエンジンの内部変数の上書きによる
// 任意ファイルの include につながる。必ず許可リストのキーだけを取り込むこと。
// その他のGET値が必要なアクションは $_GET を直接読み、検証してから使う。
function n3s_config_merge_get($config, $get)
{
    foreach (n3s_request_overridable_config_keys() as $k) {
        if (isset($get[$k]) && is_scalar($get[$k])) {
            $config[$k] = (string) $get[$k];
        }
    }
    return $config;
}

// テンプレートエンジンが extract() と同じスコープで使う内部変数か。
// 上書きされると任意ファイルの include やコード実行になるため、テンプレートへ渡さない。
function n3s_template_reserved_key($key)
{
    $key = (string) $key;
    return $key === '' || $key[0] === '_' || in_array($key, [
        'GLOBALS', 'this', 'tpl_filename', 'tpl_params', 'file_template', 'file_cache',
        'mtime_tpl', 'mtime_cache', 'templateVersion', 'fw_contents',
        'DIR_TEMPLATE', 'DIR_TEMPLATE_CACHE', 'FW_TEMPLATE_PARAMS',
    ], true);
}

// n3s_parseURI() が GET から $n3s_config に取り込んだキーの一覧を記録・取得する。
// 引数を渡すと記録し、省略すると記録済みの一覧を返す。
function n3s_request_config_keys($keys = null)
{
    static $request_keys = [];
    if ($keys !== null) {
        $request_keys = array_values(array_map('strval', $keys));
    }
    return $request_keys;
}

// テンプレートへ渡す変数を作る(副作用なしの純粋関数)。
// 基本は従来どおり $config が $params より優先されるが、GET から取り込んだキー
// ($request_keys)だけは、アクションが計算した $params の値を優先する。
// 以前は ?iframe_url=... などのGETで、アクションが計算した値(実行先iframeのURLや
// トークン等)をテンプレート上で差し替えられた (#194)。
function n3s_template_params($config, $params, $request_keys)
{
    $p = $config + $params;
    foreach ($request_keys as $k) {
        if (array_key_exists($k, $params)) {
            $p[$k] = $params[$k];
        }
    }
    foreach (array_keys($p) as $k) {
        if (n3s_template_reserved_key($k)) {
            unset($p[$k]);
        }
    }
    return $p;
}

function n3s_parseURI()
{
    global $n3s_config;
    $n3s_config['page'] = 'all';
    $n3s_config['action'] = 'list';
    $n3s_config = n3s_config_merge_get($n3s_config, $_GET);
    n3s_request_config_keys(array_keys($_GET));
    if (isset($n3s_config['status'])) {
        $n3s_config['action'] = $n3s_config['status'];
    }
    // set baseurl
    // REQUEST_URI は /index.php/任意の文字列 のように利用者が操作できるため使わない。
    $script_name = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
    $script_dir = (substr($script_name, 0, 1) === '/') ? rtrim(dirname($script_name), '/\\') : '';
    $script_dir = preg_replace('#[^a-zA-Z0-9/_.~%\-]#', '', $script_dir);
    $host = empty($_SERVER['HTTP_HOST']) ? 'localhost' : $_SERVER['HTTP_HOST'];
    $host = preg_replace('#[^a-zA-Z0-9_.:\-\[\]]#', '', $host);
    $n3s_config['baseurl'] = sprintf(
        "%s://%s%s",
        (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http',
        $host,
        $script_dir
    );
    // dynamically determine app_root_url if it is default or empty, and sandbox_url is not set (same-origin)
    $app_root_url = isset($n3s_config['app_root_url']) ? trim($n3s_config['app_root_url']) : '';
    if ($app_root_url === '' || $app_root_url === 'http://localhost/repos/nako3storage/') {
        $sandbox_url = isset($n3s_config['sandbox_url']) ? trim($n3s_config['sandbox_url']) : '';
        if ($sandbox_url === '') {
            $n3s_config['app_root_url'] = rtrim($n3s_config['baseurl'], '/') . '/';
        }
    }
}

function n3s_get_db($type = 'main')
{
    return database_get($type);
}

function n3s_template_fw($name, $params)
{
    global $n3s_config;
    global $DIR_TEMPLATE_CACHE, $DIR_TEMPLATE, $FW_TEMPLATE_PARAMS;
    $DIR_TEMPLATE = $n3s_config['dir_template'];
    $DIR_TEMPLATE_CACHE = $n3s_config['dir_cache'];
    $p = n3s_template_params($n3s_config, $params, n3s_request_config_keys());
    // IE対策のためmsieパラメータをセット
    $useragent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
    $agent = strtolower($useragent);
    $msie = false;
    if (strstr($agent, 'trident') || strstr($agent, 'msie')) {
        $msie = true;
    }
    $p['msie'] = $msie;
    //
    $FW_TEMPLATE_PARAMS = $p;
    template_render($name, []);
}

function n3s_error($title, $msg, $useHTML = false, $isAPI = false)
{
    if ($isAPI) {
        n3s_api_output(false, ['title' => $title, 'msg' => $msg]);
        return;
    }
    $template = 'error.html';
    if ($useHTML) {
        $template = 'error_raw.html';
    }
    n3s_template_fw($template, array(
        "title" => $title,
        "msg" => $msg
    ));
}

function n3s_info($title, $msg, $useHTML = false)
{
    $template = 'info.html';
    if ($useHTML) {
        $template = 'info_raw.html';
    }
    n3s_template_fw($template, array(
        "title" => $title,
        "msg" => $msg
    ));
}

function n3s_api_output($result, $data)
{
    $data['result'] = $result;
    header('content-type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

// 画面・API 共通のセキュリティヘッダを返す。
// クリックジャッキング対策 (X-Frame-Options) と MIME スニッフィング対策。
// ただし widget / widget_frame は他サイトへの iframe 埋め込みが前提の表示なので、
// X-Frame-Options は付けない (#284)。
function n3s_security_headers($action)
{
    $headers = ['X-Content-Type-Options: nosniff'];
    if ($action !== 'widget' && $action !== 'widget_frame') {
        $headers[] = 'X-Frame-Options: SAMEORIGIN';
    }
    return $headers;
}

function n3s_send_security_headers($action)
{
    foreach (n3s_security_headers($action) as $h) {
        header($h);
    }
}

// ローカル開発環境からのリクエストかどうかを判定する。
// login.inc.php の n3s_web_login_setpw_sendmail() と同じ考え方(HTTP_HOSTのホスト部分を
// ポート番号を除いて比較)で、開発時の利便性のためlocalhost/ループバックアドレスを検出する。
function n3s_is_localhost_request()
{
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    if (preg_match('/^\[([^\]]+)\]/', $host, $m)) {
        // IPv6リテラルのブラケット表記 "[::1]" や "[::1]:8000"
        $host = $m[1];
    } elseif (strpos($host, '::') === false) {
        // "host:port" 形式からポート番号を除去する
        // ("::"を含む場合はブラケット無しのIPv6リテラルとみなし、ポート分離はしない)
        $host = explode(':', $host . ':')[0];
    }
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
}

// URLから "host[:port]" を小文字で取り出す。取得できなければ ''。
function n3s_url_host($url)
{
    $parts = parse_url(trim((string)$url));
    if (!is_array($parts) || empty($parts['host'])) {
        return '';
    }
    $host = strtolower($parts['host']);
    if (!empty($parts['port'])) {
        $host .= ':' . $parts['port'];
    }
    return $host;
}

// ログインフォームの表示・ログインセッションの利用を許可するホストか (#194)
// サンドボックスは本体と同じサイト(nadesi.com)で全作品が同一オリジンを共有するため、
// そこでログインすると、任意の作品が同一オリジンのfetchでCSRFトークンを読み取り、
// アカウントを乗っ取れてしまう。そのため sandbox_url のホストでは常に不許可とする。
// - login_allowed_hosts が設定されていれば、そのホストのみ許可する
// - 未設定なら app_root_url のホストと localhost を許可する
function n3s_login_allowed_host()
{
    if (!isset($_SERVER['HTTP_HOST']) || $_SERVER['HTTP_HOST'] === '') {
        // CLI(バッチ)からの呼び出しはHTTPリクエストではないので制限しない
        return PHP_SAPI === 'cli';
    }
    $host = strtolower($_SERVER['HTTP_HOST']);
    $sandbox_host = n3s_url_host(n3s_get_config('sandbox_url', ''));
    if ($sandbox_host !== '' && $host === $sandbox_host) {
        return false;
    }
    $allowed = n3s_get_config('login_allowed_hosts', []);
    if (is_string($allowed)) {
        $allowed = explode(',', $allowed);
    }
    $allowed = array_values(array_filter(array_map(function ($h) {
        return strtolower(trim((string)$h));
    }, (array)$allowed), 'strlen'));
    if (count($allowed) > 0) {
        return in_array($host, $allowed, true);
    }
    $root_host = n3s_url_host(n3s_get_config('app_root_url', ''));
    if ($root_host !== '' && $host === $root_host) {
        return true;
    }
    return n3s_is_localhost_request();
}

function n3s_is_login()
{
    global $n3s_config;
    // @see action/login.inc.php
    if (empty($_SESSION['n3s_login'])) {
        return false;
    }
    // 許可されていないホスト(サンドボックス等)に残っているログインセッションは無効とみなす (#194)
    if (!n3s_login_allowed_host()) {
        return false;
    }
    // ログイン時にセッションへ保存した login_token が、DB側の現在の値と
    // 一致するか確認する (#286)。退会・パスワード変更でDB側のトークンが
    // ローテーションされると、既存の別セッションは失効する。
    if (!isset($_SESSION['login_token'])) {
        // トークンを持たないセッション (この仕組みより前に作られたものや、
        // ログインを経由しない経路) は、DB側の現在のトークンを取り込んで
        // 以後は照合対象にする (遅延バインド)。これにより、取り込み後の
        // ローテーションでは失効するようになる。ユーザー行が無い場合は
        // 従来の判定のままにする。
        $user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
        if ($user_id > 0) {
            $u = db_get1('SELECT name, login_token FROM users WHERE user_id=?', [$user_id], 'users');
            if ($u) {
                // 退会済みユーザーのセッションは失効させる
                if ((string) $u['name'] === '(退会ユーザー)') {
                    return false;
                }
                $db_token = (string) (isset($u['login_token']) ? $u['login_token'] : '');
                if ($db_token === '') {
                    $db_token = n3s_rotate_login_token($user_id);
                }
                $_SESSION['login_token'] = $db_token;
                $n3s_config['_login_token_cache'][$user_id] = $db_token;
            }
        }
    }
    if (isset($_SESSION['login_token'])) {
        if (!n3s_session_login_token_valid()) {
            return false;
        }
    }
    return true;
}

// users行の login_token を取得する (リクエスト内キャッシュ付き)。
// ユーザー行が無ければ null、未発行なら '' を返す。
function n3s_db_login_token($user_id)
{
    global $n3s_config;
    $user_id = intval($user_id);
    if (!isset($n3s_config['_login_token_cache']) || !is_array($n3s_config['_login_token_cache'])) {
        $n3s_config['_login_token_cache'] = [];
    }
    if (!array_key_exists($user_id, $n3s_config['_login_token_cache'])) {
        $u = db_get1('SELECT login_token FROM users WHERE user_id=?', [$user_id], 'users');
        $n3s_config['_login_token_cache'][$user_id] = $u ? (string) (isset($u['login_token']) ? $u['login_token'] : '') : null;
    }
    return $n3s_config['_login_token_cache'][$user_id];
}

// セッション内の login_token がDB側と一致するか (リクエスト内キャッシュ付き)
function n3s_session_login_token_valid()
{
    $user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
    if ($user_id <= 0 || !isset($_SESSION['login_token'])) {
        return false;
    }
    $db_token = n3s_db_login_token($user_id);
    if ($db_token === null || $db_token === '') {
        return false;
    }
    return hash_equals($db_token, (string) $_SESSION['login_token']);
}

// login_token を新しい値にローテーションし、新しいトークンを返す (#286)。
// 既存のログインセッション (セッション内のコピーと一致しなくなる) と、
// トークンに紐付けられた astorage トークンを失効させるために使う。
function n3s_rotate_login_token($user_id)
{
    global $n3s_config;
    $user_id = intval($user_id);
    $token = bin2hex(random_bytes(32));
    db_exec('UPDATE users SET login_token=? WHERE user_id=?', [$token, $user_id], 'users');
    // 同一リクエスト内のキャッシュも新しい値にそろえる
    if (isset($n3s_config['_login_token_cache']) && is_array($n3s_config['_login_token_cache'])) {
        $n3s_config['_login_token_cache'][$user_id] = $token;
    }
    return $token;
}

function n3s_get_user_id()
{
    if (! n3s_is_login()) {
        return 0;
    }
    if (isset($_SESSION['user_id'])) {
        return (int) ($_SESSION['user_id']);
    }
    return 0;
}

function n3s_get_user_name()
{
    if (! n3s_is_login()) {
        return '?';
    }
    if (isset($_SESSION['name'])) {
        return (string)$_SESSION['name'];
    }
    return '';
}

function n3s_get_login_info()
{
    if (! n3s_is_login()) {
        return [
            'user_id' => 0,
            'name' => '?',
            'screen_name' => '?',
            'profile_url' => n3s_get_user_default_image_url(),
        ];
    }
    return [
        'user_id' => $_SESSION['user_id'] ?? 0,
        'name' => $_SESSION['name'] ?? '?',
        'screen_name' => $_SESSION['screen_name'] ?? '?',
        'profile_url' => $_SESSION['profile_url'] ?? n3s_get_user_default_image_url(),
    ];
}

function n3s_is_admin()
{
    return n3s_is_admin_user(n3s_get_user_id());
}

// 指定した user_id が管理者か(セッションを使わずに判定したい場合用)
function n3s_is_admin_user($user_id)
{
    $user_id = intval($user_id);
    if ($user_id <= 0) {
        return false;
    }
    $admin_users = n3s_get_config('admin_users', [1]);
    foreach ($admin_users as $id) {
        if ($id === $user_id) {
            return true;
        }
    }
    return false;
}

function n3s_get_user_id_by_email($email)
{
    $row = db_get1(
        'SELECT user_id FROM users WHERE email=?',
        [$email],
        'users'
    );
    if ($row === false || $row === null) {
        return 0;
    }
    return $row['user_id'];
}

function n3s_generate_salt()
{
    return bin2hex(random_bytes(32));
}

// 旧方式 (SHA-256 + salt、1回計算のみ) のハッシュ生成。
// 後方互換の検証専用。新規のパスワード保存には n3s_password_hash() を使うこと。
function n3s_login_password_to_hash($password, $salt = '')
{
    if ($salt === '' || $salt === null) {
        // 後方互換: saltが未設定の既存ユーザー向け
        $hash = hash('sha256', $password . '::' . LOGIN_HASH_SALT_DEFAULT);
        return 'def::' . $hash;
    }
    // ユーザー個別のsaltを使用
    $hash = hash('sha256', $password . '::' . $salt);
    return 'salt::' . $hash;
}

// パスワードの新規保存用ハッシュ。password_hash() (PASSWORD_DEFAULT、現状bcrypt) を使い、
// ストレッチングと強固なソルトを自動的に適用する。ソルトはハッシュ文字列に内包されるため
// users.salt は不要 ('' を保存する)。'hash::' プレフィックスで旧方式 (def::/salt::) と区別する。
function n3s_password_hash($password)
{
    return 'hash::' . password_hash($password, PASSWORD_DEFAULT);
}

// 保存済みハッシュ($stored)に対してパスワードを検証する。
// 'hash::' プレフィックスなら password_verify()、それ以外は旧方式の単純比較にフォールバックする。
function n3s_password_verify($password, $stored, $legacy_salt = '')
{
    if (strpos($stored, 'hash::') === 0) {
        return password_verify($password, substr($stored, strlen('hash::')));
    }
    // 後方互換: 旧方式 (def::/salt:: プレフィックスのSHA-256)
    return $stored === n3s_login_password_to_hash($password, $legacy_salt);
}

// 保存済みハッシュが旧方式、またはコストパラメータが古いpassword_hash()形式なら
// 再ハッシュが必要と判定する。ログイン成功時に呼び、必要ならその場で移行する。
function n3s_password_needs_upgrade($stored)
{
    if (strpos($stored, 'hash::') !== 0) {
        return true; // 旧方式 (def::/salt::)
    }
    return password_needs_rehash(substr($stored, strlen('hash::')), PASSWORD_DEFAULT);
}

// ログイン成功時、現在のパスワード平文で保存ハッシュを password_hash() 形式へ更新する
// (旧方式ユーザーの段階的な移行、およびコストパラメータ変更時の再ハッシュ)。
function n3s_upgrade_password_hash($user_id, $password)
{
    $hash = n3s_password_hash($password);
    db_exec(
        'UPDATE users SET password=?, salt=? WHERE user_id=?',
        [$hash, '', $user_id],
        'users'
    );
}

function n3s_add_user($email, $password, $name)
{
    $hash = n3s_password_hash($password);
    $user_id = db_insert(
        'INSERT INTO users (email, password, name, salt) VALUES (?,?,?,?)',
        [$email, $hash, $name, ''],
        'users'
    );
    return $user_id;
}

// ログイン成功確定時のセッション設定 (パスワードログイン・Googleログイン共通)
function n3s_login_session_start($user)
{
    // セッション固定攻撃への対策: ログイン(権限昇格)の時点でセッションIDを
    // 再生成し、ログイン前に使われていたIDを無効化する (#284)
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    // セッション失効管理用の login_token を用意する (#286)。
    // 未設定のユーザーにはここで発行し、セッションにもコピーを保持する。
    $login_token = isset($user['login_token']) ? (string) $user['login_token'] : '';
    if ($login_token === '') {
        $login_token = n3s_rotate_login_token($user['user_id']);
    }
    $_SESSION['n3s_login'] = true;
    $_SESSION['user_id'] = $user['user_id'];
    $_SESSION['login_token'] = $login_token;
    $_SESSION['name'] = $user['name'];
    $_SESSION['screen_name'] = $user['screen_name'] ?? '';
    $_SESSION['profile_url'] = n3s_get_user_image_url($user);
}

function n3s_login($email, $password)
{
    $user_id = n3s_get_user_id_by_email($email);
    if ($user_id <= 0) {
        return false;
    }
    // ユーザー情報を取得してsaltを確認
    $user = db_get1(
        'SELECT * FROM users WHERE user_id=?',
        [$user_id],
        'users'
    );
    if ($user === false || $user === null) {
        return false;
    }
    $salt = isset($user['salt']) ? $user['salt'] : '';
    $stored = $user['password'];
    if (!n3s_password_verify($password, $stored, $salt)) {
        return false;
    }
    // 旧方式のハッシュ、またはコストパラメータが古い場合は password_hash() 形式へ移行する
    if (n3s_password_needs_upgrade($stored)) {
        n3s_upgrade_password_hash($user_id, $password);
    }
    n3s_login_session_start($user);
    // log
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    n3s_log("$email,ip={$ip},name={$user['name']}", "login", 1);
    return true;
}

// --------------------------------------------------------
// Google OAuth ログイン (docs/user_login_oauth_google.md)
// --------------------------------------------------------

function n3s_get_user_id_by_google_sub($sub)
{
    if ($sub === '' || $sub === null) {
        return 0;
    }
    $row = db_get1(
        'SELECT user_id FROM users WHERE google_sub=?',
        [$sub],
        'users'
    );
    if ($row === false || $row === null) {
        return 0;
    }
    return $row['user_id'];
}

// Google経由の新規ユーザー作成。パスワードは空文字のまま
// (パスワードログインは使わせず、後から「パスワードを忘れた場合」フローで設定可能)
function n3s_add_user_google($email, $name, $sub)
{
    $user_id = db_insert(
        'INSERT INTO users (email, password, name, salt, google_sub) VALUES (?,?,?,?,?)',
        [$email, '', $name, '', $sub],
        'users'
    );
    return $user_id;
}

// 既存ユーザーにGoogleアカウントを紐付ける (パスワードログインとの併用が可能になる)
function n3s_link_google_account($user_id, $sub)
{
    db_exec(
        'UPDATE users SET google_sub=? WHERE user_id=?',
        [$sub, $user_id],
        'users'
    );
}

// Googleの認可エンドポイントURLを組み立てる
function n3s_google_get_auth_url($state)
{
    $params = [
        'client_id' => n3s_get_config('google_oauth_client_id', ''),
        'redirect_uri' => n3s_get_config('google_oauth_redirect_uri', ''),
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'access_type' => 'online',
        'prompt' => 'select_account',
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

// application/x-www-form-urlencoded なPOSTを行う(トークン交換専用)。
// テストでは $n3s_config['_google_http_post'] に Closure (function($url, $params): array|false) を
// 差し込むことで、実際のネットワーク呼び出しを行わずに検証できる。
// 文字列などの callable は、GET パラメータ経由で注入され得るため受け付けない (#284)。
function n3s_google_http_post($url, $params)
{
    $override = n3s_get_config('_google_http_post', null);
    if ($override instanceof Closure) {
        return call_user_func($override, $url, $params);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $http_code !== 200) {
        return false;
    }
    $data = json_decode($body, true);
    return is_array($data) ? $data : false;
}

// 認可コードをGoogleのトークンエンドポイントでアクセストークン/ID Tokenに交換する
function n3s_google_exchange_code($code)
{
    $params = [
        'code' => $code,
        'client_id' => n3s_get_config('google_oauth_client_id', ''),
        'client_secret' => n3s_get_config('google_oauth_client_secret', ''),
        'redirect_uri' => n3s_get_config('google_oauth_redirect_uri', ''),
        'grant_type' => 'authorization_code',
    ];
    return n3s_google_http_post('https://oauth2.googleapis.com/token', $params);
}

// ID Token(JWT)のclaimsを検証して返す。失敗時はfalse。
// このID Tokenはサーバー間の直接通信(client_secretで認証済みのHTTPS接続)で
// 受け取ったものであり、ブラウザ経由の改ざん経路を通っていないため、
// 署名検証(JWKS取得)は行わずclaimsの妥当性チェックのみ行う
// (docs/user_login_oauth_google.md #7.2 手順4 参照)。
function n3s_google_verify_id_token($id_token)
{
    $parts = explode('.', (string) $id_token);
    if (count($parts) !== 3) {
        return false;
    }
    $payload_json = base64_decode(strtr($parts[1], '-_', '+/'));
    $payload = $payload_json === false ? null : json_decode($payload_json, true);
    if (!is_array($payload)) {
        return false;
    }
    $client_id = n3s_get_config('google_oauth_client_id', '');
    if ($client_id === '' || ($payload['aud'] ?? '') !== $client_id) {
        return false;
    }
    if (!in_array($payload['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)) {
        return false;
    }
    if (($payload['exp'] ?? 0) < time()) {
        return false;
    }
    $email_verified = $payload['email_verified'] ?? false;
    if ($email_verified !== true && $email_verified !== 'true') {
        return false;
    }
    if (empty($payload['sub']) || empty($payload['email'])) {
        return false;
    }
    return $payload;
}

// 検証済みclaims(sub/email/name)から、ログイン対象ユーザーの行を検索・作成・紐付けする。
// 優先順位: google_sub一致 → email一致(アカウントリンク) → 新規作成
// (docs/user_login_oauth_google.md #7.2 手順5, #7.3)
function n3s_google_find_or_create_user($claims)
{
    $sub = $claims['sub'];
    $email = $claims['email'];
    $name = empty($claims['name']) ? $email : $claims['name'];

    $user_id = n3s_get_user_id_by_google_sub($sub);
    if ($user_id > 0) {
        return db_get1('SELECT * FROM users WHERE user_id=?', [$user_id], 'users');
    }

    $user_id = n3s_get_user_id_by_email($email);
    if ($user_id > 0) {
        n3s_link_google_account($user_id, $sub);
        return db_get1('SELECT * FROM users WHERE user_id=?', [$user_id], 'users');
    }

    $user_id = n3s_add_user_google($email, $name, $sub);
    if ($user_id <= 0) {
        return false;
    }
    return db_get1('SELECT * FROM users WHERE user_id=?', [$user_id], 'users');
}

//------------------------------------------------------------------
// 貯蔵庫API(アプリ内ストレージ)用の署名付き実行トークン (#194)
// 形式: base64url(JSON {"a":app_id,"u":user_id,"e":有効期限}) + "." + base64url(HMAC-SHA256)
// セッションを使わずに app_id と user_id を検証できるため、サンドボックスオリジン
// (ログイン不可)からも利用できる。詳細は docs/api.md を参照。
//------------------------------------------------------------------
function n3s_base64url_encode($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function n3s_base64url_decode($data)
{
    if (!is_string($data) || !preg_match('/^[A-Za-z0-9_-]*$/', $data)) {
        return false;
    }
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

// 署名鍵を返す。設定(astorage_token_secret)が無ければメインDBのinfoに生成して保存する。
function n3s_astorage_token_secret()
{
    $secret = n3s_get_config('astorage_token_secret', '');
    if (is_string($secret) && strlen($secret) >= 16) {
        return $secret;
    }
    $secret = n3s_getInfoTag('astorage_token_secret', '');
    if ($secret === '' || $secret === null) {
        n3s_setInfo('astorage_token_secret', 0, bin2hex(random_bytes(32)));
        // 同時に生成された場合でも、DBに先に入った値を全員が使うよう読み直す
        $secret = n3s_getInfoTag('astorage_token_secret', '');
    }
    return (string)$secret;
}

function n3s_astorage_token_sign($payload)
{
    return n3s_base64url_encode(hash_hmac('sha256', "astorage:$payload", n3s_astorage_token_secret(), true));
}

// トークンを作る。app_id が無効(未保存の作品など)なら '' を返す。
function n3s_astorage_token_create($app_id, $user_id, $ttl = null)
{
    $app_id = intval($app_id);
    $user_id = max(0, intval($user_id));
    if ($app_id <= 0) {
        return '';
    }
    if ($ttl === null) {
        $ttl = intval(n3s_get_config('astorage_token_ttl', 60 * 60 * 6));
    }
    $payload_data = [
        'a' => $app_id,
        'u' => $user_id,
        'e' => time() + $ttl,
    ];
    // ユーザーに紐付くトークンには login_token の指紋を含める (#286)。
    // 退会・パスワード変更で login_token がローテーションされると、
    // 発行済みトークンも失効するようになる。
    if ($user_id > 0) {
        $u = db_get1('SELECT login_token FROM users WHERE user_id=?', [$user_id], 'users');
        if ($u) {
            $lt = (string) (isset($u['login_token']) ? $u['login_token'] : '');
            if ($lt === '') {
                // 未発行のまま指紋なしで発行すると失効連動しなくなるため、
                // ログイン時と同じくその場で発行する
                $lt = n3s_rotate_login_token($user_id);
            }
            $payload_data['t'] = substr(hash('sha256', $lt), 0, 16);
        }
    }
    $payload = n3s_base64url_encode(json_encode($payload_data));
    return $payload . '.' . n3s_astorage_token_sign($payload);
}

// トークンを検証する。正しければ ['app_id'=>, 'user_id'=>, 'expire'=>]、不正・期限切れなら null。
function n3s_astorage_token_verify($token)
{
    if (!is_string($token) || strlen($token) > 512) {
        return null;
    }
    if (!preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $token, $m)) {
        return null;
    }
    if (!hash_equals(n3s_astorage_token_sign($m[1]), $m[2])) {
        return null;
    }
    $json = n3s_base64url_decode($m[1]);
    $data = ($json === false) ? null : json_decode($json, true);
    if (!is_array($data) || !isset($data['a'], $data['u'], $data['e'])) {
        return null;
    }
    if (!is_int($data['a']) || !is_int($data['u']) || !is_int($data['e'])) {
        return null;
    }
    if ($data['a'] <= 0 || $data['u'] < 0 || $data['e'] < time()) {
        return null;
    }
    // login_token の指紋が含まれていれば、現在の値と一致するか確認する (#286)。
    // 指紋のない旧トークンは有効期限までそのまま受け入れる。
    if (isset($data['t']) && $data['u'] > 0) {
        if (!is_string($data['t'])) {
            return null;
        }
        $u = db_get1('SELECT login_token FROM users WHERE user_id=?', [$data['u']], 'users');
        $lt = $u ? (string) (isset($u['login_token']) ? $u['login_token'] : '') : '';
        if ($lt === '' || !hash_equals(substr(hash('sha256', $lt), 0, 16), $data['t'])) {
            return null;
        }
    }
    return [
        'app_id' => $data['a'],
        'user_id' => $data['u'],
        'expire' => $data['e'],
    ];
}


// LIKE検索用に、検索語中のエスケープ文字 (\) とワイルドカード (% _) を
// 無効化する。SQL側では `LIKE ? ESCAPE '\'` と組み合わせて使うこと (#286)
function n3s_like_escape($word)
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $word);
}

function n3s_getEditToken($key = 'default', $update = true)
{
    global $n3s_config;
    $sname = "n3s_edit_token_$key";
    // キーごとのリクエスト内キャッシュ。
    // 注意: $n3s_config['edit_token'] という「素の」キーには保存しないこと。
    // n3s_template_fw() は $n3s_config + $params でテンプレート変数をマージするため、
    // ここに値を置くと save.html/upload.html などが明示的に渡している
    // 'edit_token' パラメータを ($n3s_config 側が優先されて) 上書きしてしまう。
    if (!isset($n3s_config['_edit_token_cache']) || !is_array($n3s_config['_edit_token_cache'])) {
        $n3s_config['_edit_token_cache'] = [];
    }
    if ($update === false) {
        if (isset($_SESSION[$sname])) {
            $n3s_config['_edit_token_cache'][$key] = $_SESSION[$sname];
            return $n3s_config['_edit_token_cache'][$key];
        }
    }
    if (!isset($n3s_config['_edit_token_cache'][$key])) {
        $t = bin2hex(random_bytes(32));
        $n3s_config['_edit_token_cache'][$key] = $t;
        $_SESSION[$sname] = $t;
    }
    return $n3s_config['_edit_token_cache'][$key];
}

function n3s_checkEditToken($key = 'default')
{
    $sname = "n3s_edit_token_$key";
    $ses = isset($_SESSION[$sname]) ? $_SESSION[$sname] : '';
    $get = isset($_REQUEST['edit_token']) ? $_REQUEST['edit_token'] : '';
    if ($ses !== '' && $ses === $get) {
        return true;
    }
    return false;
}

function n3s_setBackURL($url)
{
    $_SESSION['n3s_backurl'] = $url;
}

function n3s_getBackURL()
{
    $url = isset($_SESSION['n3s_backurl']) ? $_SESSION['n3s_backurl'] : '';
    unset($_SESSION['n3s_backurl']);
    return $url;
}

/// 画像ファイルのフォルダを返す
// アップロードが一時停止中か (#282)。
// 素材アップロードだけでなく、扉絵・プロフィール画像の経路からも参照するため
// ライブラリ側に置く (#284)。
function n3s_upload_is_stopped()
{
    return !n3s_get_config('upload.allow', TRUE);
}

function n3s_getImageDir($id)
{
    $dir_images = n3s_get_config('dir_images', '');
    $dir_id = floor($id / 100);
    $dir = $dir_images . '/' . sprintf('%03d', $dir_id);
    return $dir;
}

/// 画像ファイルのパスを取得する
function n3s_getImageFile($id, $ext, $create = false, $token = '')
{
    $dir = n3s_getImageDir($id);
    if ($create) {
        if (! file_exists($dir)) {
            $b = mkdir($dir, 0755, true);
            if (!$b) {
                throw new Exception("Failed to create directory: $dir");
            }
        }
    }
    if (substr($ext, 0, 1) !== '.') {
        $ext = '.' . $ext;
    }
    if ($token) {
        // トークン付きの場合
        $file = $dir . "/{$id}-{$token}{$ext}";
    } else {
        $file = $dir . "/{$id}{$ext}";
    }
    return $file;
}

function n3s_delete_image_record_and_file($image_id)
{
    $image_id = intval($image_id);
    if ($image_id <= 0) {
        return;
    }
    $im = db_get1('SELECT * FROM images WHERE image_id=? LIMIT 1', [$image_id]);
    if (!$im) {
        return;
    }
    $filename = isset($im['filename']) ? $im['filename'] : '';
    $ext = '.' . pathinfo($filename, PATHINFO_EXTENSION);
    if ($ext === '.') {
        $ext = '.jpg';
    }
    $targetFile = n3s_getImageFile($image_id, $ext, false, $im['token']);
    db_exec('DELETE FROM images WHERE image_id=?', [$image_id]);
    db_exec('DELETE FROM image_likes WHERE image_id=?', [$image_id]);
    if (file_exists($targetFile)) {
        @unlink($targetFile);
    }
    // 表示用サムネイル (プロフィール画像で生成される) も一緒に消す。
    // image.php は DB ではなくファイルの存在だけで配信するため、
    // 残しておくと削除したはずの画像が引き続き取得できてしまう (#284)。
    $thumbFile = n3s_getImageThumbnailFile($image_id, 32, false, isset($im['token']) ? $im['token'] : '');
    if (file_exists($thumbFile)) {
        @unlink($thumbFile);
    }
}

function n3s_cover_image_type_supported($type)
{
    if ($type === IMAGETYPE_JPEG || $type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF) {
        return true;
    }
    if (defined('IMAGETYPE_WEBP') && $type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
        return true;
    }
    return false;
}

function n3s_gd_load_image($path, $type)
{
    switch ($type) {
        case IMAGETYPE_JPEG:
            return @imagecreatefromjpeg($path);
        case IMAGETYPE_PNG:
            return @imagecreatefrompng($path);
        case IMAGETYPE_GIF:
            return @imagecreatefromgif($path);
        default:
            if (defined('IMAGETYPE_WEBP') && $type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
                return @imagecreatefromwebp($path);
            }
    }
    return false;
}

function n3s_gd_resize_center_crop($srcPath, $destPath, $w, $h, $image_label)
{
    $info = @getimagesize($srcPath);
    if (!$info || !isset($info[0], $info[1], $info[2])) {
        throw new Exception("{$image_label}として使える画像ファイルではありません。");
    }
    $srcW = intval($info[0]);
    $srcH = intval($info[1]);
    $type = intval($info[2]);
    if ($srcW <= 0 || $srcH <= 0 || !n3s_cover_image_type_supported($type)) {
        throw new Exception("{$image_label}は JPEG/PNG/GIF/WebP の画像を指定してください。");
    }
    // 画素数の上限を超える画像は受け付けない。ファイルサイズが小さくても
    // 巨大な寸法を宣言できる画像 (デコンプレッション爆弾) を GD で展開すると
    // メモリを枯渇させてしまうため、展開前に寸法で弾く (#284)。
    // 出力は扉絵・プロフィール画像のサイズへ縮小されるため実用上の支障はない。
    if ($srcW > 10000 || $srcH > 10000 || $srcW * $srcH > 50000000) {
        throw new Exception("{$image_label}の画素数が大きすぎます。");
    }
    $src = n3s_gd_load_image($srcPath, $type);
    if (!$src) {
        throw new Exception("{$image_label}を読み込めませんでした。");
    }
    $dst = imagecreatetruecolor($w, $h);
    if (!$dst) {
        throw new Exception("{$image_label}を作成できませんでした。");
    }
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefill($dst, 0, 0, $white);
    $scale = max($w / $srcW, $h / $srcH);
    $scaledW = (int)ceil($srcW * $scale);
    $scaledH = (int)ceil($srcH * $scale);
    $dstX = (int)floor(($w - $scaledW) / 2);
    $dstY = (int)floor(($h - $scaledH) / 2);
    $ok = imagecopyresampled($dst, $src, $dstX, $dstY, 0, 0, $scaledW, $scaledH, $srcW, $srcH);
    if (!$ok || !imagejpeg($dst, $destPath, 90)) {
        throw new Exception("{$image_label}の保存に失敗しました。");
    }
}

function n3s_gd_cover_resize($srcPath, $destPath, $w, $h)
{
    n3s_gd_resize_center_crop($srcPath, $destPath, $w, $h, '扉絵画像');
}

function n3s_getImageThumbnailFile($id, $size, $create = false, $token = '')
{
    $dir = n3s_getImageDir($id);
    if ($create && !file_exists($dir) && !mkdir($dir, 0755, true)) {
        throw new Exception("Failed to create directory: $dir");
    }
    $suffix = $token ? "-{$token}" : '';
    return $dir . "/{$id}{$suffix}-{$size}.jpg";
}

function n3s_get_user_default_image_url()
{
    return n3s_get_config('user_default_image_url', 'https://n3s.nadesi.com/image.php?f=726.png');
}

function n3s_get_user_image_url($user, $size = 32)
{
    $image_id = intval(isset($user['image_id']) ? $user['image_id'] : 0);
    if ($image_id > 0) {
        $image = db_get1('SELECT image_id,filename,token FROM images WHERE image_id=? LIMIT 1', [$image_id]);
        if ($image && !empty($image['filename'])) {
            $baseurl = rtrim(n3s_get_config('baseurl', '.'), '/');
            $url = $baseurl . '/image.php?f=' . rawurlencode($image['filename']);
            if (intval($size) === 32) {
                $url .= '&s=32';
            }
            if (!empty($image['token'])) {
                $url .= '&t=' . rawurlencode($image['token']);
            }
            return $url;
        }
    }
    return n3s_get_user_default_image_url();
}

function n3s_save_user_image($user_id, $file)
{
    if (!extension_loaded('gd')) {
        throw new Exception('プロフィール画像機能には GD 拡張が必要です。');
    }
    $user_id = intval($user_id);
    if ($user_id <= 0) {
        throw new Exception('プロフィール画像を設定するにはログインが必要です。');
    }
    if (!$file || !isset($file['error']) || intval($file['error']) === UPLOAD_ERR_NO_FILE) {
        return 0;
    }
    if (intval($file['error']) !== UPLOAD_ERR_OK) {
        throw new Exception('プロフィール画像のアップロードに失敗しました。');
    }
    $size_upload_max = n3s_get_config('size_upload_max', 1024 * 1024 * 7);
    if (intval($file['size']) > $size_upload_max) {
        $mb = floor($size_upload_max / (1024 * 1024));
        throw new Exception("プロフィール画像のファイルサイズが最大の{$mb}MBを超えています。");
    }
    $tmp_name = isset($file['tmp_name']) ? $file['tmp_name'] : '';
    $info = @getimagesize($tmp_name);
    if (!$info || !isset($info[2]) || !n3s_cover_image_type_supported(intval($info[2]))) {
        throw new Exception('プロフィール画像は JPEG/PNG/GIF/WebP の画像を指定してください。');
    }
    $user = db_get1('SELECT name, image_id FROM users WHERE user_id=? LIMIT 1', [$user_id], 'users');
    if (!$user) {
        throw new Exception('プロフィール画像を設定するユーザーが見つかりません。');
    }
    $old_image_id = intval(isset($user['image_id']) ? $user['image_id'] : 0);
    $title = mb_substr('プロフィール画像: ' . $user['name'], 0, 512);
    $token = bin2hex(random_bytes(8));
    $image_id = 0;
    $path = '';
    $thumbnail_path = '';
    db_exec('begin');
    try {
        $now = time();
        $image_id = db_insert(
            'INSERT INTO images (title,user_id,copyright,app_id,image_name,token,ctime,mtime)VALUES(?,?,?,?,?,?,?,?)',
            [$title, $user_id, 'SELF', 0, '', $token, $now, $now]
        );
        $filename = "{$image_id}.jpg";
        $path = n3s_getImageFile($image_id, '.jpg', true, $token);
        $thumbnail_path = n3s_getImageThumbnailFile($image_id, 32, true, $token);
        db_exec('UPDATE images SET filename=? WHERE image_id=?', [$filename, $image_id]);
        n3s_gd_resize_center_crop($tmp_name, $path, 500, 500, 'プロフィール画像');
        n3s_gd_resize_center_crop($tmp_name, $thumbnail_path, 32, 32, 'プロフィール画像');
        db_exec('UPDATE users SET image_id=?, mtime=? WHERE user_id=?', [$image_id, $now, $user_id], 'users');
        db_exec('commit');
    } catch (Exception $e) {
        db_exec('rollback');
        if ($path !== '' && file_exists($path)) { @unlink($path); }
        if ($thumbnail_path !== '' && file_exists($thumbnail_path)) { @unlink($thumbnail_path); }
        throw $e;
    }
    // 差し替え前のプロフィール画像は専用素材なので、実体ごと削除する (#286)。
    // 削除に失敗しても保存自体は成功扱いにする。
    if ($old_image_id > 0 && $old_image_id !== $image_id) {
        try {
            n3s_delete_image_record_and_file($old_image_id);
        } catch (Exception $e) {
            n3s_log("profile image delete failed: image_id={$old_image_id}, {$e->getMessage()}", 'userinfo', 0);
        }
    }
    return $image_id;
}

function n3s_save_cover_image($app_id, $user_id, $file)
{
    if (!extension_loaded('gd')) {
        throw new Exception('扉絵機能には GD 拡張が必要です。');
    }
    $app_id = intval($app_id);
    $user_id = intval($user_id);
    if ($app_id <= 0 || $user_id <= 0) {
        throw new Exception('扉絵を設定するにはログインが必要です。');
    }
    if (!$file || !isset($file['error']) || intval($file['error']) === UPLOAD_ERR_NO_FILE) {
        return 0;
    }
    if (intval($file['error']) !== UPLOAD_ERR_OK) {
        throw new Exception('扉絵のアップロードに失敗しました。');
    }
    $size_upload_max = n3s_get_config('size_upload_max', 1024 * 1024 * 7);
    if (intval($file['size']) > $size_upload_max) {
        $mb = floor($size_upload_max / (1024 * 1024));
        throw new Exception("扉絵のファイルサイズが最大の{$mb}MBを超えています。");
    }
    $tmp_name = isset($file['tmp_name']) ? $file['tmp_name'] : '';
    $info = @getimagesize($tmp_name);
    if (!$info || !isset($info[2]) || !n3s_cover_image_type_supported(intval($info[2]))) {
        throw new Exception('扉絵は JPEG/PNG/GIF/WebP の画像を指定してください。');
    }
    $app = db_get1('SELECT title, image_id FROM apps WHERE app_id=? LIMIT 1', [$app_id]);
    if (!$app) {
        throw new Exception('扉絵を設定する作品が見つかりません。');
    }
    $old_image_id = intval(isset($app['image_id']) ? $app['image_id'] : 0);
    $title = mb_substr('扉絵: ' . $app['title'], 0, 512);
    $token = bin2hex(random_bytes(8));
    $image_id = 0;
    $path = '';
    db_exec('begin');
    try {
        $now = time();
        $image_id = db_insert(
            'INSERT INTO images (title,user_id,copyright,app_id,image_name,token,ctime,mtime)VALUES(?,?,?,?,?,?,?,?)',
            [$title, $user_id, 'SELF', $app_id, '', $token, $now, $now]
        );
        $filename = "{$image_id}.jpg";
        $path = n3s_getImageFile($image_id, '.jpg', true, $token);
        db_exec('UPDATE images SET filename=? WHERE image_id=?', [$filename, $image_id]);
        n3s_gd_cover_resize($tmp_name, $path, intval(n3s_get_config('cover_width', 600)), intval(n3s_get_config('cover_height', 240)));
        db_exec('UPDATE apps SET image_id=? WHERE app_id=?', [$image_id, $app_id]);
        db_exec('commit');
    } catch (Exception $e) {
        db_exec('rollback');
        if ($path !== '' && file_exists($path)) {
            @unlink($path);
        }
        throw $e;
    }
    // 差し替え前の扉絵が専用アップロードなら、実体ごと削除する (#286)
    if ($old_image_id > 0 && $old_image_id !== $image_id &&
        n3s_is_dedicated_cover_image($app_id, $old_image_id)) {
        try {
            n3s_delete_image_record_and_file($old_image_id);
        } catch (Exception $e) {
            n3s_log("cover image delete failed: image_id={$old_image_id}, {$e->getMessage()}", 'cover', 0);
        }
    }
    return $image_id;
}

// 扉絵が n3s_save_cover_image() による専用アップロードかどうか (#286)。
// 専用アップロードは images.app_id が作品自身を指し、copyright='SELF'、
// タイトルが「扉絵: 」で始まる。一般素材を扉絵に流用している場合は false を返し、
// その場合は参照を外すだけで実体は削除しない。
function n3s_is_dedicated_cover_image($app_id, $image_id)
{
    $img = db_get1('SELECT app_id, copyright, title FROM images WHERE image_id=?', [intval($image_id)]);
    if (!$img) {
        return false;
    }
    return intval($img['app_id']) === intval($app_id)
        && $img['copyright'] === 'SELF'
        && strpos((string) $img['title'], '扉絵:') === 0;
}

function n3s_unset_cover_image($app_id)
{
    $app_id = intval($app_id);
    if ($app_id <= 0) {
        return;
    }
    $app = db_get1('SELECT image_id FROM apps WHERE app_id=?', [$app_id]);
    $old_image_id = $app ? intval($app['image_id']) : 0;
    db_exec('UPDATE apps SET image_id=0 WHERE app_id=?', [$app_id]);
    // 専用アップロードの扉絵は、解除時に実体ごと削除する (#286)
    if ($old_image_id > 0 && n3s_is_dedicated_cover_image($app_id, $old_image_id)) {
        try {
            n3s_delete_image_record_and_file($old_image_id);
        } catch (Exception $e) {
            n3s_log("cover image delete failed: image_id={$old_image_id}, {$e->getMessage()}", 'cover', 0);
        }
    }
}

function n3s_delete_cover_image($app_id)
{
    n3s_unset_cover_image($app_id);
}

// 保存先のDBを調べる
function n3s_getMaterialDB($material_id)
{
    $dir_app = n3s_get_config('dir_app', dirname(__DIR__));
    $dir_data = n3s_get_config('dir_data', "{$dir_app}/data");
    $db_id = floor($material_id / 100);
    $file_db = "{$dir_data}/sub_material_{$db_id}.sqlite3";
    $file_sql = "{$dir_app}/sql/init-material.sql";
    $dbname = basename($file_db);
    database_set($file_db, $file_sql, $dbname);
    return $dbname;
}

// 実際のプログラムを取得する
function n3s_getMaterialData($app_id)
{
    if ($app_id <= 0) {
        return null;
    }
    $dbname = n3s_getMaterialDB($app_id);
    $m = db_get1('SELECT * FROM materials WHERE material_id=?', [$app_id], $dbname);
    return $m;
}

// 行がコメント行なら「#」「###」「//」などの記号を除いた本文を返す。コメント行でなければ null。
function n3s_nako3_comment_text($line)
{
    $t = trim($line);
    if ($t === '') {
        return null;
    }
    if (preg_match('/^(#+|\/{2,})\s*(.*)$/u', $t, $m)) {
        // "#-----" "//=====" のような区切り用の罫線は説明に含めない
        return trim(preg_replace('/[-=＝─━ー*＊#]{4,}/u', '', $m[2]));
    }
    return null;
}

// なでしこ3のプログラム本文から「●」で始まる関数定義を簡易的にスキャンし、
// 関数名・引数・説明(DocString)の一覧を返す (#276)。あくまで作品ページに表示するための
// 簡易パーサーであり、なでしこ本体の構文解析とは独立している。
// 対応する記法:
//   ●(引数の)関数名とは:
//       ### 関数の説明
//   ●(引数の)関数名とは
//       ### 関数の説明
//   ここまで
//   ●(引数の)関数名とは: # 関数の説明
//   ●関数名(引数の)         # 「とは」を省略したインデント構文形式
//     ○ 直前の連続したコメント行(#/###/// のいずれか)があればDocStringとして使う
function n3s_parse_nako3_functions($body)
{
    $result = [];
    if (!is_string($body) || $body === '') {
        return $result;
    }
    // "/* ... */" のブロックコメント内は実際のコードではないため、関数定義の
    // スキャン対象から除外する（コメント内に「●命令名(引数)」の説明一覧が
    // 書かれているケースがあり、誤検出の原因になるため）。改行は保持して
    // 行番号がずれないようにする。
    $body = preg_replace_callback('/\/\*.*?\*\//s', function ($m) {
        return str_repeat("\n", substr_count($m[0], "\n"));
    }, $body);
    $lines = preg_split('/\r\n|\r|\n/', $body);
    $count = count($lines);
    // 直後のDocString行として既に使われた行番号。前の関数の説明が次の関数に
    // 漏れて再利用されないよう、直前コメントのフォールバックで参照させない。
    $consumed = [];
    for ($i = 0; $i < $count; $i++) {
        $trim = trim($lines[$i]);
        if ($trim === '' || mb_substr($trim, 0, 1) !== '●') {
            continue;
        }
        $rest = trim(mb_substr($trim, 1)); // 先頭の「●」を除去
        if ($rest === '') {
            continue;
        }

        // 行末のインラインコメント（"# ..." / "// ..."）があれば取り出す。
        // 例: ●(Aの)関数名とは: # 説明   /   ●関数名(Aの) # 説明
        $desc = '';
        $head_full = $rest;
        $scan = ' ' . $rest; // 行頭でもマッチできるよう番兵のスペースを付ける
        $parts = preg_split('/\s(#+|\/{2,})\s*/u', $scan, 2);
        if (count($parts) === 2) {
            $head_full = trim($parts[0]);
            $desc = trim($parts[1]);
        }

        // 「とは」があれば "(引数)関数名とは" 形式、無ければ "関数名(引数)" 形式とみなす。
        $pos = mb_strrpos($head_full, 'とは');
        $head = ($pos !== false) ? mb_substr($head_full, 0, $pos) : $head_full;
        $head = preg_replace('/[\s:：、,]+$/u', '', $head);

        // 引数と関数名を分離する（"(Aの)(Bの)関数名" のような並びを想定。
        // 全角括弧「（）」を使った表記にも対応する）
        $args = [];
        if (preg_match_all('/[\(（]([^\)）]*)[\)）]/u', $head, $mm)) {
            $args = $mm[1];
        }
        $name = trim(preg_replace('/[\(（][^\)）]*[\)）]/u', '', $head));
        if ($name === '') {
            continue;
        }

        // インラインコメントがなければ、続く最初の非空行をDocStringとして扱う
        // 例: ●(Aの)関数名とは
        //         ### 関数の説明
        //     ここまで
        if ($desc === '') {
            for ($j = $i + 1; $j < $count; $j++) {
                $next = trim($lines[$j]);
                if ($next === '') {
                    continue;
                }
                $c = n3s_nako3_comment_text($next);
                if ($c !== null) {
                    $desc = $c;
                    $consumed[$j] = true;
                }
                break;
            }
        }

        // それでも見つからなければ、直前に連続するコメント行を説明として使う
        // （"//説明" を関数の直前に書くのが実際の投稿では一般的なため）。
        // ただし、既に別の関数のDocStringとして使われた行に行き当たったら
        // そこで打ち切り、説明の漏れ引き継ぎを防ぐ。
        if ($desc === '') {
            $prev_lines = [];
            for ($k = $i - 1; $k >= 0; $k--) {
                if (isset($consumed[$k])) {
                    break;
                }
                $ptrim = trim($lines[$k]);
                if ($ptrim === '') {
                    break;
                }
                $c = n3s_nako3_comment_text($ptrim);
                if ($c === null) {
                    break;
                }
                array_unshift($prev_lines, $c);
            }
            $prev_lines = array_filter($prev_lines, function ($v) {
                return $v !== '';
            });
            if ($prev_lines) {
                $desc = implode(' ', $prev_lines);
            }
        }

        $result[] = [
            'name' => $name,
            'args' => $args,
            'args_str' => implode('、', $args),
            'desc' => $desc,
        ];
    }
    return $result;
}

function n3s_saveNewProgram(&$data)
{
    // データを $a でアクセス
    $a = $data;

    // 日付を指定
    $a['ctime'] = $a['mtime'] = time();

    // ログインしていれば強制的にuser_idを書き換える
    if (n3s_is_login()) {
        $a['user_id'] = n3s_get_user_id();
        $a['author'] = n3s_get_user_name();
    }

    // update で正しい値を入れるので適当にタイトルだけ挿入
    // メインDBに入れる
    $sql = 'INSERT INTO apps (title, user_id, ctime) VALUES (?,?,?)';
    $app_id = db_insert($sql, [$a['title'], $a['user_id'], $a['ctime']]);
    // プログラムのDBに入れる
    $dbname = n3s_getMaterialDB($app_id);
    // 削除済み作品の残骸行があってもapp_id再利用時に主キー衝突しないよう REPLACE を使う
    db_insert(
        'INSERT OR REPLACE INTO materials (material_id) VALUES (?)',
        [$app_id],
        $dbname
    );
    $data['app_id'] = $app_id;
    // log
    n3s_log("app_id={$app_id},user_id={$a['user_id']},author={$a['author']},", '新規投稿');
    // 実際のデータに反映するようにアップデート
    n3s_updateProgram($data);
    return $app_id;
}

function n3s_updateProgram($data)
{
    $a = $data;
    // check
    $a["mtime"] = time(); // 確実に毎回アップデートする (#158)
    $a['body'] = trim($a['body']);
    $a['prog_hash'] = hash('sha256', $a['body']);
    // 一覧掲載フラグ。0以外(未設定含む)は掲載扱いに倒す (#202)
    $a['show_list'] = (isset($a['show_list']) && intval($a['show_list']) === 0) ? 0 : 1;
    // update info
    $sql = <<< EOS
        UPDATE apps SET
            app_name=:app_name,
            title=:title,
            author=:author,
            email=:email,
            url=:url, memo=:memo,
            canvas_w=:canvas_w, canvas_h=:canvas_h,
            access_key=:access_key,
            version=:version,
            is_private=:is_private,
            custom_head=:custom_head,
            copyright=:copyright,
            editkey=:editkey,
            nakotype=:nakotype,
            tag=:tag,
            show_list=:show_list,
            prog_hash=:prog_hash,
            ref_id=:ref_id, 
            ip=:ip,
            mtime=:mtime
        WHERE
            app_id=:app_id;
EOS;
    db_exec($sql, [
        ":app_id"     => $a['app_id'],
        ":app_name"   => $a['app_name'],
        ":title"      => $a['title'],
        ":author"     => $a['author'],
        ":url"        => $a['url'],
        ":email"      => $a['email'],
        ":memo"       => $a['memo'],
        ":canvas_w"   => $a['canvas_w'],
        ":canvas_h"   => $a['canvas_h'],
        ":version"    => $a['version'],
        ":is_private" => $a['is_private'],
        ":ref_id"     => $a['ref_id'],
        ":canvas_w"   => $a['canvas_w'],
        ":canvas_h"   => $a['canvas_h'],
        ":ip"         => $a['ip'],
        ":mtime"      => $a['mtime'],
        ":access_key" => $a['access_key'],
        ":custom_head" => $a['custom_head'],
        ":editkey"    => $a['editkey'],
        ":copyright"  => $a['copyright'],
        ":nakotype"   => $a['nakotype'],
        ":tag"        => $a['tag'],
        ":show_list"  => $a['show_list'],
        ":prog_hash"  => $a['prog_hash']
    ]);
    // update body
    $app_id = $a['app_id'];
    $dbname = n3s_getMaterialDB($app_id);
    db_exec(
        'UPDATE materials SET body=?, app_id=? WHERE material_id=?',
        [$a['body'], $app_id, $app_id],
        $dbname
    );
    n3s_log("app_id={$app_id},author={$a['author']},title={$a['title']},user_id={$a['user_id']},", '作品更新');
    // save to nadesiko3hub
    n3s_nadesiko3hub_save($app_id, $a);
    // discord webhook
    n3s_discord_webhook($a);
    return $app_id;
}

function n3s_discord_webhook($a)
{
    $app_root_url = n3s_get_config('app_root_url', '');
    $discord_webhook_url = n3s_get_config('discord_webhook_url', '');
    if ($discord_webhook_url == '') {
        return;
    }
    //
    $title = $a['title'];
    $author = $a['author'];
    $app_id = $a['app_id'];
    $app_key = "$app_id";
    $memo = $a['memo'];
    $is_prvate = $a['is_private'];
    $show_list = intval(isset($a['show_list']) ? $a['show_list'] : 1);
    // 公開設定かつ一覧掲載の時のみ通知を行う (#202)
    if ($is_prvate !== 0 || $show_list === 0) {
        return;
    }
    // -------------------------------------------
    // 3時間以内に同じ投稿があっても無視する
    // check interval
    $last_times = json_decode(n3s_getInfoTag('discord_webhook_last_times', '{}'), TRUE);
    // N時間以内のエントリのみ残す
    $remain = [];
    $limit = time() - 60 * 60 * 24 * 3; // 3日間
    // ~~~~~~~~~ $limit -----$val------ $now
    foreach ($last_times as $key => $val) {
        if ($limit < $val) {
            $remain[$key] = $val;
        }
    }
    $last_times = $remain;
    // check interval
    $last_t = isset($last_times[$app_key]) ? $last_times[$app_key] : 0;
    if ($last_t == 0) { // new post
        $last_times[$app_key] = time();
        n3s_setInfoTag('discord_webhook_last_times', json_encode($last_times));
    } else {
        return;
    }
    // -------------------------------------------

    $app_url = "{$app_root_url}id.php?{$app_id}";
    //メッセージの内容を定義
    $contents = "{$author}さんが「{$title}」を投稿しました。\n{$app_url}\n{$memo}";
    $message = array(
        'username' => n3s_get_config('discord_webhook_name', 'なでしこ3貯蔵庫'),
        'content'  => $contents,
        // 投稿タイトルやメモに含まれる @everyone / @here / ロールメンションで
        // Webhook先サーバーのメンバーへ通知が飛ばないようにする (#286)
        'allowed_mentions' => array('parse' => array()),
    );
    $message_json = json_encode($message);
    // curlを利用してポスト(非同期)
    $curl_command = n3s_discord_webhook_curl_command($discord_webhook_url, $message_json);
    @exec($curl_command);
    /*
    // curlのオプションを設定してPOST
    // PHP code
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $discord_webhook_url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json; charset=utf-8'));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($message));
    $_resp = curl_exec($ch);
    curl_close($ch);
    */
}

// Discord Webhook用のcurlコマンド文字列を組み立てる(副作用なし。execはしない)。
// todo-security.md #10: 従来は常に --insecure を付けてTLS証明書検証を無効化していた。
// 現在は n3s_config.def.php の既定値が webhook_secure=true で、TLS証明書検証を
// 行うのが既定。自己署名証明書・中間証明書未設置などで検証がエラーになる環境では
// webhook_secure=false に設定すると --insecure 付きで送信する。
// (この関数のフォールバック既定値 false は、設定が未定義の場合の後方互換用)
function n3s_discord_webhook_curl_command($url, $json)
{
    $secure = n3s_get_config('webhook_secure', false);
    $insecure_flag = $secure ? '' : ' --insecure';
    return sprintf(
        'curl -X POST %s -H "Content-Type: application/json; charset=utf-8" -d %s%s > /dev/null 2>&1 &',
        escapeshellarg($url),
        escapeshellarg($json),
        $insecure_flag
    );
}

function n3s_getInfo($key, $def = null)
{
    $info = db_get1("SELECT * from info WHERE key=?", [$key]);
    if ($info) {
        return $info;
    }
    return $def;
}

function n3s_setInfo($key, $value = 0, $tag = "")
{
    $info = db_get1("SELECT * from info WHERE key=?", [$key]);
    if ($info) {
        db_exec("UPDATE info SET value=?, tag=? WHERE key=?", [$value, $tag, $key]);
    } else {
        db_exec("INSERT INTO info (key, value, tag) VALUES (?,?,?)", [$key, $value, $tag]);
    }
}

function n3s_getInfoTag($key, $def = "")
{
    $info = db_get1("SELECT * from info WHERE key=?", [$key]);
    if ($info) {
        return $info["tag"];
    }
    return $def;
}

function n3s_setInfoTag($key, $tag)
{
    n3s_setInfo($key, 0, $tag);
}

// nadesiko3hubへの出力先ファイルパスを返す (dirは作成しない)。
// nadesiko3hub_dir が未設定の場合は空文字を返す。
function n3s_nadesiko3hub_get_savefile($app_id)
{
    $nadesiko3hub_dir = n3s_get_config('nadesiko3hub_dir', '');
    if ($nadesiko3hub_dir == '') {
        return '';
    }
    // 保存先を決定(フォルダ1つずつに500件)
    $dirno = floor($app_id / 500) * 500;
    $dirname = sprintf('%05d', $dirno);
    return $nadesiko3hub_dir . '/' . $dirname . '/' . $app_id . '.nako3';
}

// nadesiko3hubへ出力済みのファイルを削除する (作品の削除・退会時に使う)。
// 実際にファイルを削除した場合は true を返す。
function n3s_nadesiko3hub_delete($app_id)
{
    $nadesiko3hub_enabled = n3s_get_config('nadesiko3hub_enabled', FALSE);
    $savefile = n3s_nadesiko3hub_get_savefile($app_id);
    if (!$nadesiko3hub_enabled || $savefile == '') {
        return false;
    }
    if (file_exists($savefile)) {
        unlink($savefile);
        return true;
    }
    return false;
}

// nadesiko3hubへの保存を行う。実際に .nako3 ファイルを書き出した場合のみ true を返す
// (無効化・出力先未設定・スキップ・非公開・本文なし・ライセンス未指定などで
// 書き出さなかった場合は false)。
function n3s_nadesiko3hub_save($app_id, $data, $skip_if_exists = false)
{
    // ライセンスを確認して問題なければ、nadesiko3hubに保存
    $nadesiko3hub_enabled = n3s_get_config('nadesiko3hub_enabled', FALSE);
    $savefile = n3s_nadesiko3hub_get_savefile($app_id);
    if (!$nadesiko3hub_enabled || $savefile == '') {
        return false;
    }
    // 既にファイルがある場合は処理をスキップする (#270 定期バッチの取りこぼし補完用)
    if ($skip_if_exists && file_exists($savefile)) {
        return false;
    }
    // プログラムが空ならばスキップ
    $body = empty($data['body']) ? '' : $data['body'];
    // ライセンスの確認 (ライセンスがない場合は保存しない)
    $copyright = $data['copyright'];
    if ($copyright == '未指定' || $copyright == '自分用') {
        $copyright = '';
    } // 未指定と自分用は保存しない
    $savedir = dirname($savefile);
    if (!file_exists($savedir)) {
        @mkdir($savedir);
    }
    // 公開(is_private=0)でなければ保存しない(また非公開・限定公開にされたり、
    // 著作権を自分用にされたら削除)。限定公開(2)は editkey を知る人だけが
    // 閲覧できる前提なので、公開リポジトリである nadesiko3hub へ出してはならない。
    if (intval(isset($data['is_private']) ? $data['is_private'] : 0) !== 0 || $body == '' || $copyright == '') {
        if (file_exists($savefile)) {
            unlink($savefile);
        }
        return false;
    }
    // メタ情報を追加 (各項目は1行形式なので改行コードを削除する)
    $meta_line = function ($v) {
        return preg_replace('#[\r\n]#', '', (string) $v);
    };
    $memo = $meta_line(empty($data['memo']) ? '' : $data['memo']);
    // mtime
    if (empty($data['mtime'])) {
        $data['mtime'] = $data['ctime'];
    }
    $mtime = date('Y-m-d H:i:s', $data['mtime']);
    //
    $meta  = "### [作品情報]\n";
    $meta .= "### 掲載URL=https://n3s.nadesi.com/id.php?{$app_id}\n";
    $meta .= "### タイトル=" . $meta_line(isset($data['title']) ? $data['title'] : '') . "\n";
    $meta .= "### 作者=" . $meta_line(isset($data['author']) ? $data['author'] : '') . "(user_id={$data['user_id']})\n";
    $meta .= "### ライセンス=" . $meta_line($data['copyright']) . "\n";
    $meta .= "### 説明={$memo}\n";
    $meta .= "### 対象バージョン=" . $meta_line(isset($data['version']) ? $data['version'] : '') . "\n";
    $meta .= "### URL=" . $meta_line(isset($data['url']) ? $data['url'] : '') . "\n";
    $meta .= "### 種類=" . $meta_line(isset($data['nakotype']) ? $data['nakotype'] : '') . "\n";
    $meta .= "### タグ=" . $meta_line(isset($data['tag']) ? $data['tag'] : '') . "\n";
    $meta .= "### 更新日時={$mtime}\n";
    $meta .= "###\n\n";
    // 保存
    $body = str_replace("\r\n", "\n", $body); // 改行コードを統一
    $body = str_replace("\r", "\n", $body);
    $written = file_put_contents($savefile, $meta . $body);
    if ($written === false) {
        return false;
    }
    n3s_log("app_id={$app_id}", 'ハブ保存');
    return true;
}

function n3s_nadesiko3hub_update_all()
{
    $all = db_get('SELECT * FROM apps WHERE is_private=0 ORDER BY app_id DESC');
    foreach ($all as $a) {
        $app_id = $a['app_id'];
        $body = n3s_getMaterialData($app_id);
        $a['body'] = empty($body['body']) ? '' : $body['body'];
        $len = mb_strlen($a['body']);
        echo "[$app_id] {$a['title']}({$len}字)\n";
        n3s_nadesiko3hub_save($app_id, $a);
    }
    /*
    # update mtime (mtime=0の作品がいくつかあったので緊急の処置)
    $all = db_get('SELECT * FROM apps ORDER BY app_id DESC');
    foreach ($all as $a) {
        $app_id = $a['app_id'];
        $mtime = $a['mtime'];
        $ctime = $a['ctime'];
        $title = $a['title'];
        if (!empty($mtime)) { continue; }
        db_exec("UPDATE apps SET mtime=$ctime WHERE app_id=$app_id");
        echo "update mtime app_id=$app_id $title\n";
    }
    */
}

// nadesiko3hubへの取りこぼし補完バッチ (#270)。
// 1日1回程度 cron から実行することを想定し、既に出力済み(.nako3が存在する)の
// 投稿はスキップして未出力の公開投稿だけを書き出す。
// $since_ts を指定すると、投稿日時(ctime)または更新日時(mtime)がそれ以降の
// 作品のみをスキャン対象にする(0の場合は全期間)。
function n3s_nadesiko3hub_sync($since_ts = 0)
{
    $nadesiko3hub_enabled = n3s_get_config('nadesiko3hub_enabled', FALSE);
    if (!$nadesiko3hub_enabled) {
        return ['total' => 0, 'saved' => 0, 'skipped' => 0, 'not_saved' => 0];
    }
    $sql = 'SELECT app_id FROM apps WHERE is_private=0';
    $params = [];
    if ($since_ts > 0) {
        $sql .= ' AND (ctime >= ? OR mtime >= ?)';
        $params = [$since_ts, $since_ts];
    }
    $sql .= ' ORDER BY app_id DESC';
    $rows = db_get($sql, $params);
    $saved = 0;
    $skipped = 0; // 既に .nako3 が存在するためスキャン対象から除外した件数
    $not_saved = 0; // 出力先未設定・本文なし・ライセンス未指定などで実際には書き出せなかった件数
    foreach ($rows as $row) {
        $app_id = $row['app_id'];
        $savefile = n3s_nadesiko3hub_get_savefile($app_id);
        if ($savefile != '' && file_exists($savefile)) {
            $skipped++;
            continue;
        }
        $a = db_get1('SELECT * FROM apps WHERE app_id=?', [$app_id]);
        if (!$a) {
            continue;
        }
        $body = n3s_getMaterialData($app_id);
        $a['body'] = empty($body['body']) ? '' : $body['body'];
        // n3s_nadesiko3hub_save() は実際にファイルを書き出した場合のみ true を返す。
        // 本文なし・ライセンス未指定・出力先未設定などで書き出せなかった場合は false。
        if (n3s_nadesiko3hub_save($app_id, $a, true)) {
            $saved++;
        } else {
            $not_saved++;
        }
    }
    return ['total' => count($rows), 'saved' => $saved, 'skipped' => $skipped, 'not_saved' => $not_saved];
}

function n3s_list_setIcon(&$list)
{
    foreach ($list as &$i) {
        $nakotype = isset($i['nakotype']) ? $i['nakotype'] : '';
        $i['icon'] = in_array($nakotype, ['wnako', 'cnako', 'gonako', 'lnako', 'vnako'], true)
            ? 'https://n3s.nadesi.com/image.php?f=727.png'
            : 'https://n3s.nadesi.com/image.php?f=729.png';
    }
}

function n3s_cover_url_from_image_row($image)
{
    $filename = isset($image['filename']) ? $image['filename'] : '';
    if ($filename === '') {
        return n3s_get_config('cover_default_url', 'https://n3s.nadesi.com/image.php?f=721.png');
    }
    $baseurl = rtrim(n3s_get_config('baseurl', '.'), '/');
    $url = $baseurl . '/image.php?f=' . rawurlencode($filename);
    $token = isset($image['token']) ? $image['token'] : '';
    if ($token !== '') {
        $url = $baseurl . '/image.php?t=' . rawurlencode($token) . '&f=' . rawurlencode($filename);
    }
    return $url;
}

function n3s_get_cover_url($app_row)
{
    $image_id = intval(isset($app_row['image_id']) ? $app_row['image_id'] : 0);
    if ($image_id <= 0) {
        return n3s_get_config('cover_default_url', 'https://n3s.nadesi.com/image.php?f=721.png');
    }
    $image = db_get1('SELECT image_id,filename,token FROM images WHERE image_id=? LIMIT 1', [$image_id]);
    if (!$image) {
        return n3s_get_config('cover_default_url', 'https://n3s.nadesi.com/image.php?f=721.png');
    }
    return n3s_cover_url_from_image_row($image);
}

function n3s_list_setCoverURL(&$rows)
{
    if (!is_array($rows) || count($rows) === 0) {
        return;
    }
    $ids = [];
    foreach ($rows as $row) {
        $image_id = intval(isset($row['image_id']) ? $row['image_id'] : 0);
        if ($image_id > 0) {
            $ids[$image_id] = true;
        }
    }
    $images = [];
    if (count($ids) > 0) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $image_rows = db_get(
            "SELECT image_id,filename,token FROM images WHERE image_id IN ($placeholders)",
            array_keys($ids)
        );
        foreach ($image_rows as $image) {
            $images[intval($image['image_id'])] = $image;
        }
    }
    foreach ($rows as &$row) {
        $image_id = intval(isset($row['image_id']) ? $row['image_id'] : 0);
        if ($image_id > 0 && isset($images[$image_id])) {
            $row['cover_url'] = n3s_cover_url_from_image_row($images[$image_id]);
        } else {
            $row['cover_url'] = n3s_get_config('cover_default_url', 'https://n3s.nadesi.com/image.php?f=721.png');
        }
    }
}

function n3s_list_setTagLink(&$list)
{
    foreach ($list as &$i) {
        $i['tag'] = isset($i['tag']) ? $i['tag'] : '';
        $i['tag_link'] = n3s_makeTagLink($i['tag']);
    }
}

function n3s_makeTagLink($tag)
{
    if ($tag == '') {
        return '-';
    }
    $tag_a = explode(',', $tag);
    $tag_link = [];
    foreach ($tag_a as $t) {
        $label = htmlspecialchars($t, ENT_QUOTES);
        $tagenc = urlencode($t);
        $tag_link[] = "<a href='index.php?search_word={$tagenc}&action=search&target=tag'>$label</a>";
    }
    return implode(', ', $tag_link);
}

function n3s_log($msg, $kind = 'info', $level = 0)
{
    db_exec('INSERT INTO logs(log_level, kind, body, ctime) VALUES (?,?,?,?)', [
        intval($level),
        $kind,
        $msg,
        time(),
    ], 'log');
}

function n3s_warn($msg)
{
    $kind = 'warn';
    $level = 1;
    n3s_log($msg, $kind, $level);
}

function n3s_getUserInfo($user_id)
{
    $user = db_get1('SELECT * FROM users WHERE user_id=?', [$user_id], 'users');
    if ($user) {
        $user['profile_url'] = n3s_get_user_image_url($user);
        $user['profile_url_large'] = n3s_get_user_image_url($user, 0);
    }
    return $user;
}

function n3s_logout()
{
    // logout info
    $name = empty($_SESSION['name']) ? '?' : $_SESSION['name'];
    $user_id = empty($_SESSION['user_id']) ? 0 : $_SESSION['user_id'];
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    // unset session
    unset($_SESSION['n3s_login']);
    unset($_SESSION['user_id']);
    unset($_SESSION['n3s_backurl']);
    unset($_SESSION['name']);
    unset($_SESSION['login_token']);
    // log
    if ($user_id > 0) {
        n3s_log("user_id=$user_id,name={$name},ip={$ip}", "logout", 0);
    }
    // セッション自体も破棄し、セッションIDや残りのセッションデータを
    // 使い回せないようにする (#286)
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }
}

// --------------------------------------------------------
// 非公開・限定公開の作品を、現在のリクエストで閲覧してよいか判定する共通ロジック。
// show / widget / widget_frame / api など、閲覧系アクションすべてで使う (todo-security.md #6)。
//
// 以前は show.inc.php が保存時に指定された editkey を見る一方、widget_frame.inc.php は
// 常に未使用のまま空文字が入っている access_key カラムを見ていた。そのため widget/widget_frame
// 経由では「保存されたキー('')」と「GETで渡されなかった場合のデフォルト('')」が常に一致してしまい、
// 限定公開のチェックが実質機能していなかった。
// --------------------------------------------------------

// $a (apps テーブルの1行) を、キー $key を提示した状態で閲覧してよいか判定する。
// 副作用なし(exitや画面出力をしない)の純粋な判定関数。
function n3s_private_access_allowed($a, $key)
{
    if (!$a) {
        return false;
    }
    $is_private = intval(isset($a['is_private']) ? $a['is_private'] : 0);
    if ($is_private !== 1 && $is_private !== 2) {
        return true; // 公開作品(0)、あるいは想定外の値は許可(既存挙動を踏襲)
    }
    if (n3s_is_admin()) {
        return true;
    }
    $stored_key = isset($a['editkey']) ? (string)$a['editkey'] : '';
    $given_key = (string)$key;
    $owner_user_id = intval(isset($a['user_id']) ? $a['user_id'] : 0);
    if ($owner_user_id === 0) {
        // ログインなしで投稿された作品は、editkeyの一致でのみ閲覧できる
        // (匿名投稿には「本人」の概念がないため)
        return trim($stored_key) !== '' && hash_equals($stored_key, $given_key);
    }
    if ($owner_user_id === n3s_get_user_id()) {
        return true; // 投稿者本人は常に閲覧可能
    }
    if ($is_private === 1) {
        return false; // 非公開は本人・管理者のみ閲覧可能(editkeyでの迂回は不可)
    }
    // is_private === 2 (限定公開): editkeyが一致すれば第三者も閲覧できる
    // キー未設定の作品は、空文字同士が一致して誰でも閲覧できてしまうため拒否する
    return trim($stored_key) !== '' && hash_equals($stored_key, $given_key);
}

// n3s_private_access_allowed() が false のときの共通の拒否処理。
// ログインユーザーの非公開(1)は入力の余地がないためエラー表示のみ(agent=apiならJSON)。
// それ以外(匿名投稿の非公開/限定公開、ログインユーザーの限定公開)は
// editkey の入力画面を表示し、リトライできるようにする。
function n3s_deny_private_access($a, $agent, $action)
{
    $is_private = intval(isset($a['is_private']) ? $a['is_private'] : 0);
    $owner_user_id = intval(isset($a['user_id']) ? $a['user_id'] : 0);
    if ($owner_user_id > 0 && $is_private === 1) {
        n3s_error(
            "非公開の投稿($agent)",
            'この投稿は非公開です。',
            false,
            ($agent === 'api')
        );
        exit;
    }
    n3s_template_fw('show_input_editkey.html', [
        'app_id' => isset($a['app_id']) ? $a['app_id'] : 0,
        'author' => isset($a['author']) ? $a['author'] : '',
        'run' => empty($_GET['run']) ? 0 : intval($_GET['run']),
        'allow' => empty($_GET['allow']) ? 0 : intval($_GET['allow']),
        'back' => $action,
    ]);
    exit;
}

function n3s_randomIntStr($length = 7)
{
    // パスワード再設定の認証番号などに使われるため、予測不能な乱数(CSPRNG)を使う。
    // 以前は rand() (Mersenne Twister) を使っており、内部状態を推測されると
    // 認証番号を予測される恐れがあった (todo-security.md #5)。
    $r = '';
    for ($i = 0; $i < $length; $i++) {
        $r .= '' . random_int(0, 9);
    }
    return $r;
}
