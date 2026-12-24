<?php
// license
require_once dirname(__DIR__) . '/license.inc.php';

function n3s_api_save()
{
    n3s_api_output(false, ["msg" => 'すみません。API経由のアクセスは現在廃止されました。WebのUIを使ってください。']);
}

function n3s_web_save()
{
    // check mode
    $mode = empty($_GET['mode']) ? '?' : $_GET['mode'];
    switch ($mode) {
        case 'edit': // DBに保存
            return n3s_action_save_data($_POST, 'web');
        case 'delete': // 投稿を削除
            return n3s_action_save_delete($_POST, 'web');
        case 'reset_bad': // 迷惑投稿をリセット
            return n3s_action_save_reset_bad($_POST, 'web');
        case 'reset_broken': // 「動かない」報告をリセット (#267)
            return n3s_action_save_reset_broken($_POST, 'web');
        default:
            // なでしこ簡易エディタなどからの投稿
            return n3s_show_save_form($mode);
    }
}

function n3s_show_save_form($mode)
{
    // $_GET['app_id'] のみチェックする
    $app_id = intval(isset($_GET['page']) ? $_GET['page'] : 0);
    $a = array();
    if ($app_id > 0) {
        n3s_web_save_check($app_id, $a);
        $a['agree'] = 'checked';
    }
    $_GET['load_src'] = empty($_GET['load_src']) ? '' : $_GET['load_src'];

    if (!empty($_POST['body'])) {
        $cols = ["body", "canvas_w", "canvas_h", "version"];
        foreach ($cols as $key) {
            $a[$key] = empty($_POST[$key]) ? '' : $_POST[$key];
        }
    }
    // パラメータチェックを行う (ここでチェックは行わない)
    n3s_action_save_check_param($a, false);

    // load_src パラメータのチェック
    //      yes : localStorageからデータを読み出してフォームを埋める(ログイン後に内容を復元する)
    //      no : localStorageへデータを保存(ページ遷移しても大丈夫なように)
    //      session : セッション load_src_session から復元する
    //      @see save.html
    if (empty($_GET['load_src'])) {
        ($_GET['load_src'] = 'no');
    }
    $a['load_src'] = 'no';
    if ($_GET['load_src'] == 'yes' || $_GET['load_src'] == 'session' || $_GET['load_src'] == 'no') {
        $a['load_src'] = $_GET['load_src'];
        if ($_GET['load_src'] == 'session' && isset($_SESSION["load_src_session"]["body"])) {
            $a['body'] = $_SESSION["load_src_session"]["body"]; // rewrite body
        }
    }

    // ログイン情報を反映させる
    if ($app_id == 0 && n3s_is_login()) {
        $user = n3s_get_login_info();
        $a['user_id'] = $user['user_id'];
        $a['author'] = $user['name'];
    }
    $a['presave'] = 'no';
    $a['edit_token'] = n3s_getEditToken();
    $a['cover_url'] = n3s_get_cover_url($a);
    // set backurl (ログインした後、戻って来れるように)
    n3s_setBackURL(n3s_getURL($app_id, 'save', ['load_src' => 'yes']));
    n3s_template_fw('save.html', $a);
}

function n3s_web_save_check($app_id, &$a)
{
    global $n3s_config;
    $msg = '';
    $a = db_get1('SELECT * FROM apps WHERE app_id=?', [$app_id]);
    if (!$a) {
        n3s_jump(0, 'save'); // 新規保存のページを表示
        exit;
    }
    // ログインしていない投稿
    if ($a['user_id'] == 0) {
        // エラーにしない
    } else {
        if (!n3s_is_login()) {
            // ログインが必要 - ただし投稿した内容が消えないように配慮
            if (isset($_REQUEST['body'])) {
                $_SESSION["load_src_session"] = $_POST;
            }
            n3s_setBackURL(n3s_getURL($app_id, 'save', ['load_src' => 'session']));
            n3s_error('ログインが必要', '編集するには <a class="pure-button" href="index.php?action=login">ログイン</a> してください。', true);
            exit;
        }
    }
    if (n3s_is_admin()) {
        // ok
    } else {
        $a_user_id = $a['user_id'];
        $my_user_id = n3s_get_user_id();
        if ($a_user_id != $my_user_id) {
            n3s_error('自分の作品だけ編集できます', '他人の作品は編集できません。');
            exit;
        }
    }
}

function n3s_action_save_post_by_web()
{
    n3s_action_save_data($_POST);
}

function n3s_action_save_load_body(&$a)
{
    $material_id = intval(isset($a['app_id']) ? $a['app_id'] : 0);
    if ($material_id > 0) {
        $m = n3s_getMaterialData($material_id);
        if ($m) {
            $a['body'] = $m['body'] . "\n"; // エディタに余白が必要
        }
    } else {
        $a['body'] = '';
    }
}

function n3s_check_field_size(&$a)
{
    // get max size
    $size_source_max = n3s_get_config('size_source_max', 1024 * 1024 * 5); // 5MB
    $size_field_max = n3s_get_config('size_field_max', 1024 * 5); // 5KB
    // check size & trim data
    foreach ($a as $k => &$v) {
        if (!isset($v) || !is_string($v)) {
            continue;
        }
        $v = trim($v); // 値は自動でトリムする
        $size = strlen($v);
        // body ?
        if ($k == 'body') {
            if ($size > $size_source_max) {
                throw new Exception('プログラムが最大文字数を超えています。');
            }
            continue;
        }
        // other
        if ($size > $size_field_max) {
            throw new Exception('フィールドが最大文字数を超えています。');
        }
    }
}


function n3s_action_save_check_param(&$a, $check_error = false)
{
    if ($check_error) {
        n3s_check_field_size($a);
    }
    $a['app_id'] = isset($a['app_id']) ? intval($a['app_id']) : 0;
    $a['title'] = empty($a['title']) ? '' : $a['title'];
    $a['author'] = empty($a['author']) ? '' : $a['author'];
    $a['email'] = isset($a['email']) ? $a['email'] : '';
    $a['url'] = isset($a['url']) ? $a['url'] : '';
    $a['nakotype'] = isset($a['nakotype']) ? $a['nakotype'] : 'wnako';
    $a['tag'] = isset($a['tag']) ? $a['tag'] : '';
    // 一覧掲載フラグ (#202)。1=掲載, 0=非掲載, -1=未指定(フォーム外や旧クライアントからのPOST)
    $a['show_list'] = array_key_exists('show_list', $a)
        ? ((intval($a['show_list']) !== 0) ? 1 : 0)
        : -1;
    $a['memo'] = isset($a['memo']) ? $a['memo'] : '';
    $a['body'] = isset($a['body']) ? $a['body'] : '';
    $a['version'] = isset($a['version']) ? $a['version'] : NAKO_DEFAULT_VERSION;
    $a['ip'] = isset($a['ip']) ? $a['ip'] : '';
    $a['copyright'] = isset($a['copyright']) ? $a['copyright'] : '未指定';
    $a['is_private'] = isset($a['is_private']) ? intval($a['is_private']) : 0;
    $a['ref_id'] = isset($a['ref_id']) ? intval($a['ref_id']) : -1;
    $a['canvas_w'] = isset($a['canvas_w']) ? intval($a['canvas_w']) : 300;
    $a['canvas_h'] = isset($a['canvas_h']) ? intval($a['canvas_h']) : 300;
    $a['user_id'] = isset($a['user_id']) ? intval($a['user_id']) : 0;
    $a['access_key'] = isset($a['access_key']) ? $a['access_key'] : '';
    $a['custom_head'] = isset($a['custom_head']) ? $a['custom_head'] : '';
    $a['edit_token'] = isset($a['edit_token']) ? $a['edit_token'] : '';
    $a['fav'] = intval(isset($a['fav']) ? $a['fav'] : 0);
    $a['image_id'] = intval(isset($a['image_id']) ? $a['image_id'] : 0);
    $a['nakotype'] = isset($a['nakotype']) ? $a['nakotype'] : '';
    $a['app_name'] = isset($a['app_name']) ? $a['app_name'] : '';
    $a['editkey'] = isset($a['editkey']) ? $a['editkey'] : '';
    $a['app_name'] = trim(preg_replace("/[^0-9a-zA-Z_\-]/", "", $a['app_name']));
    // check copyright
    global $copyright_list, $copyright_desc;
    $a['copyright_list'] = $copyright_list;
    $a['copyright_desc'] = $copyright_desc;
    if (!isset($copyright_list[$a['copyright']])) {
        $a['copyright'] = '未指定';
    }
    // calc version int
    $version = preg_replace("/[^0-9.]/", "", $a['version']);
    $ver_a = explode(".", $version . '.0.0');
    $major = intval($ver_a[0]); // 3_00_00
    $minor = intval($ver_a[1]); // 3_99_00
    $patch = intval($ver_a[2]); // 3_11_99
    $ver_i = $major * 10000 + $minor * 100 + $patch;
    if ($ver_i < 30119) { // 古すぎるバージョンは無視する #89
        $ver_i = 30119;
        $a['version'] = '3.1.19';
    }
    $a['version_int'] = $ver_i;
    $a['agree'] = empty($a['agree']) ? '' : 'checked';

    // check params
    if (!$check_error) {
        return;
    }
    if ($a['body'] == '') {
        throw new Exception('プログラムが空だと保存できません。');
    }
    if (strlen($a['body']) < 30) {
        throw new Exception('プログラムは30字以上にしてください。');
    }
    if (strlen($a['author']) < 2) {
        throw new Exception('作者名は2文字以上にしてください。');
    }
    if (strlen($a['author']) > 200) {
        throw new Exception('作者名が200文字以下にしてください。');
    }
    if (intval($a['user_id']) == 0 && $a['nakotype'] != 'wnako') {
        throw new Exception("ログインしていない場合、なでしこ以外の言語は選べません。");
    }
    // 公開設定は 0=公開 / 1=非公開 / 2=限定公開 のみ許可する (#286)。
    // 想定外の値は経路ごとに扱いが割れる (show では公開扱い・plain では 403・
    // hub へは出力される) ため、保存時に弾く。
    if (!in_array(intval($a['is_private']), [0, 1, 2], true)) {
        throw new Exception("公開設定の値が不正です。");
    }
    // 限定公開(is_private=2)はログインユーザーのみが使える機能とする (todo-security.md #6)。
    // 匿名投稿の限定公開は editkey のみが閲覧の拠り所になり、editkeyが空のまま保存されると
    // 誰でも閲覧できてしまう等、保護が弱くなりやすいため。
    if (intval($a['user_id']) == 0 && intval($a['is_private']) == 2) {
        throw new Exception("ログインしていない場合、限定公開は選べません。");
    }
}

// タグ(カンマ区切り)に w_noname が含まれるか (#202)
function n3s_tag_has_w_noname($tag)
{
    foreach (explode(',', strval($tag)) as $t) {
        if (trim($t) === 'w_noname') {
            return true;
        }
    }
    return false;
}

// 保存時の show_list を決定する (#202)
// $a: n3s_action_save_check_param() 正規化済みの入力 (show_list: 1|0|-1)
// $b: 更新対象の既存レコード (新規投稿なら [])
function n3s_save_decide_show_list($a, $b)
{
    // 後方互換: タグに w_noname が含まれるなら常に非掲載
    if (n3s_tag_has_w_noname($a['tag'])) {
        return 0;
    }
    if ($a['show_list'] === 0 || $a['show_list'] === 1) {
        return $a['show_list']; // フォームからの明示指定
    }
    // 未指定(旧クライアント等): 更新なら既存値を維持、新規なら掲載
    if (is_array($b) && isset($b['show_list'])) {
        return intval($b['show_list']);
    }
    return 1;
}

// save
function n3s_action_save_data($data, $agent = 'web')
{
    global $n3s_config;
    // セキュリティ対策のためAPI経由での保存を禁止した(#51)
    if ($agent == 'api') {
        n3s_api_output(false, array("msg" => "You could not save from API access."));
        return;
    }
    try {
        $data['user_id'] = n3s_get_user_id();
        $app_id = n3s_action_save_data_raw($data, $agent);
        try {
            n3s_action_save_cover_after($app_id);
        } catch (Exception $cover_error) {
            $show_url = n3s_getURL($app_id, 'show');
            $edit_url = n3s_getURL($app_id, 'edit');
            n3s_info(
                '投稿を保存しました',
                '<p>投稿本体は保存しましたが、扉絵の処理に失敗しました。</p>' .
                    '<p>' . htmlspecialchars($cover_error->getMessage(), ENT_QUOTES) . '</p>' .
                    "<p><a class='pure-button pure-button-primary' href='$show_url'>作品を見る</a> " .
                    "<a class='pure-button' href='$edit_url'>扉絵を再設定する</a></p>",
                true
            );
            return;
        }
        n3s_jump($app_id, 'show');
    } catch (Exception $e) {
        $app_id = intval(n3s_get_config('page', 0));
        $url = "index.php?action=edit&page=$app_id#recover_btn";
        n3s_error(
            "保存に失敗",
            "<p>" . $e->getMessage() . "</p>" .
                "<p><a class='pure-button' href='$url'>戻る</a></p>",
            true
        );
    }
}

function n3s_action_save_cover_after($app_id)
{
    $has_upload = isset($_FILES['cover_image']) &&
        isset($_FILES['cover_image']['error']) &&
        intval($_FILES['cover_image']['error']) !== UPLOAD_ERR_NO_FILE;
    $delete_cover = isset($_POST['cover_delete']) && intval($_POST['cover_delete']) === 1;
    if (!$has_upload && !$delete_cover) {
        return;
    }
    if (!n3s_is_login()) {
        throw new Exception('扉絵を設定するにはログインが必要です。');
    }
    if ($has_upload) {
        // アップロード一時停止中は扉絵も受け付けない (#284)
        if (n3s_upload_is_stopped()) {
            throw new Exception('現在メンテナンスをしており、アップロードを停止しています。');
        }
        n3s_save_cover_image($app_id, n3s_get_user_id(), $_FILES['cover_image']);
        return;
    }
    if ($delete_cover) {
        n3s_unset_cover_image($app_id);
    }
}

function n3s_action_save_data_raw($data, $agent)
{
    global $n3s_config;

    $is_admin = n3s_is_admin();
    $app_id = intval(n3s_get_config('page', 0));
    $a = $data;
    $b = array();
    $a['app_id'] = $app_id;
    try {
        n3s_action_save_check_param($a, true);
    } catch (Exception $e) {
        $msg = $e->getMessage();
        n3s_error('投稿エラー', "[投稿エラー] {$msg}");
        exit;
    }
    $a['ip'] = $_SERVER['REMOTE_ADDR'];

    // カスタムヘッダのチェック (scriptタグのみ許可する。許可できないものが
    // 含まれていたら保存を拒否する)
    $custom_head_error = '';
    if (!n3s_check_custom_head($a, $custom_head_error)) {
        throw new Exception('カスタムヘッダに指定したJavaScriptが許可されていません。' . $custom_head_error);
    }

    // CSRF対策
    if (!n3s_checkEditToken()) {
        throw new Exception(
            '保存に失敗しました。別のページを開いていれば閉じてください。改めて保存ボタンをクリックしてください。'
        );
    }
    // app_nameが設定されている？
    if ($a['app_name'] != '') {
        $b = db_get1('SELECT * FROM apps WHERE app_name=?', [$a['app_name']]);
        // 既に app_name が登録されている？
        if ($b) {
            if ($b['app_id'] != $app_id) {
                throw new Exception("既にライブラリ名「{$b['app_name']}」は使われています。");
            }
        }
    }
    // NGワードを含んでいたらエラーとする
    $ng_words = n3s_get_config('ng_words', []);
    foreach ($ng_words as $ng) {
        $target = $a['body'] . $a['title'] . $a['author'] . $a['memo'];
        if (strpos($target, $ng) !== false) {
            throw new Exception("申し訳ありません。NGワード「{$ng}」が含まれており、保存できません。");
        }
    }
    // nakotypeは、アルファベットのみに制限
    $a['nakotype'] = preg_replace("/[^0-9a-zA-Z_\-]/", "", $a['nakotype']);
    if ($a['nakotype'] == '') {
        $a['nakotype'] = 'wnako';
    }

    if (!is_string($a['editkey']) || (!$a['user_id'] && trim($a['editkey']) === '')) {
        throw new Exception('匿名投稿には編集キーが必要です。');
    }
    if (intval($a['is_private']) === 2 && trim($a['editkey']) === '') {
        throw new Exception('限定公開にするには限定公開キーが必要です。');
    }
    // 上書き保存か？
    if ($app_id > 0) {
        // check editkey
        $b = db_get1('SELECT * FROM apps WHERE app_id=?', [$app_id]);
        if (!$b) {
            throw new Exception('app_idが不正です。');
        }
        $b_user_id = $b['user_id'];
        // admin?
        if (!$is_admin) {
            if ($b_user_id > 0) {
                $user_id = n3s_get_user_id();
                if ($user_id != $b_user_id) {
                    throw new Exception('他人の投稿です。自分の投稿しか編集できません！');
                }
            } else {
                // user_id = 0、つまりログインしていないユーザー
                // 認証キーの比較には定数時間比較を使う
                if (trim((string)$b['editkey']) === '' || !hash_equals((string)$b['editkey'], $a['editkey'])) {
                    throw new Exception('編集キーが間違っています。');
                }
            }
        }
    }
    // 連続投稿を防ぐ
    $a['body'] = trim($a['body']);
    $hash = $a['prog_hash'] = hash('sha256', $a['body']);
    // 連続で同じ内容の投稿を防ぐ(投稿ミスを防ぐ)
    $r = db_get1('SELECT * FROM apps WHERE prog_hash=? AND user_id=?', [$hash, $a['user_id']]);
    if ($r && $r['app_id'] != $a['app_id']) {
        n3s_error(
            '連続投稿のエラー',
            "あなたは既に同じ内容のプログラム(<a href='id.php?{$r['app_id']}'>app_id:{$r['app_id']}</a>)を".
            "投稿しています。そのため今回は保存しません。ご了承ください。", TRUE);
        exit;
    }
    /*
    // ------------------------------------------------------------------
    // 以前は、他人の投稿と同じ内容は投稿できなかったが
    // 練習のため同じプログラムを投稿したいときがあるため、制限を緩和した。
    // ------------------------------------------------------------------
    if (0 == $a['is_private']) { // 公開
        // 公開されている内容のプログラムと同じ内容の投稿は不可
        $r = db_get1('SELECT * FROM apps WHERE prog_hash=? AND is_private=0', [$hash]);
        if ($r && $r['app_id'] != $a['app_id']) {
            n3s_error('投稿エラー', 'すみません。既に同じ投稿が公開されており保存できませんでした。');
            exit;
        }
    } else {
        // 非公開だが全く同じ投稿は拒否する
        $r = db_get1('SELECT * FROM apps WHERE prog_hash=? AND author=?', [$hash, $a['author']]);
        if ($r && $r['app_id'] != $a['app_id']) {
            n3s_error('投稿エラー', 'すみません。あなたが既に同じ内容で投稿されているようです。そのため保存しません。');
            exit;
        }
    }
    // ------------------------------------------------------------------
    */
    // 一覧掲載フラグを確定する (#202)
    // $b は app_name 重複チェックでも代入されるため、更新時に引き直した行だけを渡す
    $a['show_list'] = n3s_save_decide_show_list($a, ($app_id > 0) ? $b : []);
    // 新規投稿の場合
    if ($app_id == 0) {
        return n3s_saveNewProgram($a);
    }
    // 更新の場合
    return n3s_updateProgram($a);
}

function n3s_action_save_delete($params)
{
    global $n3s_config;
    // トークンのチェック
    if (!n3s_checkEditToken()) {
        n3s_error('トークンが無効', '再度実行してください。');
        return;
    }
    $app_id = intval(empty($_GET['page']) ? 0 : $_GET['page']);
    if ($app_id <= 0) {
        n3s_error('IDの不正', 'IDのエラー');
        exit;
    }
    $yesno = empty($_POST['yesno']) ? 'no' : $_POST['yesno'];
    if ($yesno != 'yes') {
        n3s_error('戻ってやり直してください', 'チェックボックスにチェックを入れてください。。');
        return;
    }

    $a = db_get1('SELECT * FROM apps WHERE app_id=?', [$app_id]);
    if (!$a) {
        n3s_error('指定のIDのアプリがありません', 'IDのエラー');
        exit;
    }
    $user = n3s_get_login_info();
    $user_id = $user['user_id'];
    $a_user_id = $a['user_id'];
    if (n3s_is_admin()) {
        // ok
    } elseif ($user_id == $a_user_id && $user_id > 0) {
        // ok
    } else {
        if ($a_user_id == 0) {
            n3s_error('管理者に連絡してください', '削除するには管理者に連絡してください。');
        } else {
            n3s_error('自分の作品しか削除できません', '自分のIDでない作品を削除しようとしています。');
        }
        return;
    }
    // 削除
    n3s_unset_cover_image($app_id);
    db_begin();
    db_exec('DELETE FROM apps WHERE app_id=?', [$app_id]);
    // 「動かない」報告者の記録も削除 (残すとapp_id再利用時に新作品を報告できなくなる #267)
    db_exec('DELETE FROM broken_reports WHERE app_id=?', [$app_id]);
    // 通報者の記録も同様に削除する (#286)
    db_exec('DELETE FROM bad_reports WHERE app_id=?', [$app_id]);
    // 関連データも削除する。残すと app_id 再利用時に新しい作品へ
    // 旧作品のコメント・お気に入り・素材が付いてしまう (#284)
    $comment_rows = db_get('SELECT comment_id FROM comments WHERE app_id=?', [$app_id]);
    if ($comment_rows) {
        $comment_ids = array_map(function ($r) {
            return intval($r['comment_id']);
        }, $comment_rows);
        $in = implode(',', $comment_ids);
        db_exec("DELETE FROM comment_likes WHERE comment_id IN ($in)", []);
    }
    db_exec('DELETE FROM comments WHERE app_id=?', [$app_id]);
    db_exec('DELETE FROM bookmarks WHERE app_id=?', [$app_id]);
    db_commit();
    // 素材(画像レコードと実ファイル)も削除する
    $image_rows = db_get('SELECT image_id FROM images WHERE app_id=?', [$app_id]);
    if ($image_rows) {
        foreach ($image_rows as $im) {
            n3s_delete_image_record_and_file(intval($im['image_id']));
        }
    }
    // 本文も削除 (残すとapp_id再利用時にmaterialsの主キー衝突が起きる)
    $dbname = n3s_getMaterialDB($app_id);
    db_exec('DELETE FROM materials WHERE material_id=?', [$app_id], $dbname);
    // アプリ内ストレージ(app領域)のDBファイルも削除する
    $dir_astorage = n3s_get_config('dir_astorage', '');
    if ($dir_astorage !== '') {
        $astorage_app_db = $dir_astorage . '/apps/app' . sprintf('%06d', $app_id) . '.sqlite3';
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($astorage_app_db . $suffix)) {
                @unlink($astorage_app_db . $suffix);
            }
        }
    }
    // nadesiko3hub へ出力済みのファイルも削除する
    n3s_nadesiko3hub_delete($app_id);
    // 情報
    n3s_template_fw('basic.html', [
        'contents' => "{$app_id} を削除しました。",
    ]);
}

function n3s_action_save_reset_bad($params)
{
    global $n3s_config;
    // 状態変更なので POST を必須とする (トークンがURLに載ったGETでは実行しない, #286)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        n3s_error('リクエストが不正', '再度実行してください。');
        return;
    }
    // トークンのチェック
    // (n3s_error は表示のみで処理を止めないため、必ず return で止めること #286)
    if (!n3s_checkEditToken()) {
        n3s_error('トークンが無効', '再度実行してください。');
        return;
    }
    // check app id
    $app_id = intval(empty($_GET['page']) ? 0 : $_GET['page']);
    if ($app_id <= 0) {
        n3s_error('IDの不正', 'IDのエラー');
        exit;
    }
    // 値を何に変更するか
    $bad_value = intval(empty($_POST['bad_value']) ? '0' : $_POST['bad_value']);
    // check app_id exists
    $a = db_get1('SELECT * FROM apps WHERE app_id=?', [$app_id]);
    if (!$a) {
        n3s_error('指定のIDのアプリがありません', 'IDのエラー');
        exit;
    }
    // 管理者キーを確認する
    if (n3s_is_admin()) {
        // ok
    } else {
        n3s_error('通報更新失敗', '管理者のみが更新できます。');
        exit;
    }
    // 通報リセット
    $time = time();
    db_exec('UPDATE apps SET bad=?,mtime=? WHERE app_id=?', [$bad_value, $time, $app_id]);
    // 報告者の記録も消し、リセット後に同じユーザーが再び通報できるようにする (#286)
    db_exec('DELETE FROM bad_reports WHERE app_id=?', [$app_id]);
    // 情報
    n3s_template_fw('basic.html', [
        'contents' => "{$app_id} の通報を {$bad_value}に変更しました。",
    ]);
}

// 「動かない」報告 (broken_report) を0にリセットする。本人または管理者のみ実行可能 (#267)
function n3s_action_save_reset_broken($params)
{
    // 状態変更なので POST を必須とする (トークンがURLに載ったGETでは実行しない, #286)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        n3s_error('リクエストが不正', '再度実行してください。');
        return;
    }
    // トークンのチェック
    // (n3s_error は表示のみで処理を止めないため、必ず return で止めること #286)
    if (!n3s_checkEditToken()) {
        n3s_error('トークンが無効', '再度実行してください。');
        return;
    }
    // check app id
    $app_id = intval(empty($_GET['page']) ? 0 : $_GET['page']);
    if ($app_id <= 0) {
        n3s_error('IDの不正', 'IDのエラー');
        exit;
    }
    // check app_id exists
    $a = db_get1('SELECT * FROM apps WHERE app_id=?', [$app_id]);
    if (!$a) {
        n3s_error('指定のIDのアプリがありません', 'IDのエラー');
        exit;
    }
    // 本人または管理者のみリセット可能
    $user = n3s_get_login_info();
    $user_id = $user['user_id'];
    if (n3s_is_admin()) {
        // ok
    } elseif ($user_id > 0 && $user_id == $a['user_id']) {
        // ok
    } else {
        n3s_error('リセット失敗', '本人または管理者のみリセットできます。');
        exit;
    }
    // リセット
    $time = time();
    db_begin();
    db_exec('UPDATE apps SET broken_report=0,broken_lastip=?,mtime=? WHERE app_id=?', ['', $time, $app_id]);
    // 報告者の記録も消し、修正後に再び動かなくなった場合に同じユーザーが再報告できるようにする (#267)
    db_exec('DELETE FROM broken_reports WHERE app_id=?', [$app_id]);
    db_commit();
    // 情報
    n3s_template_fw('basic.html', [
        'contents' => "{$app_id} の「動かない」報告をリセットしました。",
    ]);
}

function randomStr($length = 8)
{
    return substr(bin2hex(random_bytes($length)), 0, $length);
}

// カスタムヘッダ(custom_head)の検証と正規化。
// custom_head は widget.html(サンドボックス側)だけでなく edit.html(本体オリジン)でも
// エスケープなし(|raw)で出力されるため、任意のHTMLを保存できると本体オリジンの
// 保存型XSSになる。そのため、許可するのは外部スクリプトを読み込む
// <script src="..."> タグとHTMLコメントのみとし、タグは許可属性だけで再構築する。
// (2021年に #29/#51 で導入した check_custom_head() が、DB分割(#80)の
// リファクタリングで失われていたものを復元し、src のスキーム制限を追加した。)
// 許可できない内容が含まれていれば false を返し、$err に理由を設定する。
// 問題なければ $a['custom_head'] を再構築後の安全な値に置き換えて true を返す。
function n3s_check_custom_head(&$a, &$err)
{
    $err = '';
    $head = isset($a['custom_head']) && is_string($a['custom_head']) ? $a['custom_head'] : '';
    if ($head === '') {
        $a['custom_head'] = '';
        return true;
    }
    // HTMLコメントはそのまま許可する。ただしコメント本文にタグ区切りが
    // 含まれると、ブラウザのコメント終了規則 (--!> での早期終了など) により
    // コメントの外へマークアップが漏れ出すため、そのようなコメントは許可しない
    $comment = '';
    if (preg_match_all('|<!--(.*?)-->|s', $head, $m)) {
        foreach ($m[1] as $inner) {
            if (preg_match('/<|>|--/', $inner)) {
                $err = 'HTMLコメントにタグや「--」を含めることはできません。';
                return false;
            }
        }
        $comment = trim(implode("\n", $m[0])) . "\n";
    }
    // スクリプトタグの一覧を得る
    if (!preg_match_all('|<script\s[^>]*>|i', $head, $m)) {
        if ($comment === '') {
            $err = '利用できるのは<script>タグのみです。';
            return false;
        }
        $a['custom_head'] = $comment;
        return true;
    }
    $scr_res = [];
    foreach ($m[0] as $script) {
        $script = str_replace("'", '"', $script);
        if (!preg_match_all('|([a-zA-Z-]+)="([^"]*)"|', $script, $am)) {
            continue;
        }
        $res = [];
        foreach ($am[1] as $n => $key) {
            $res[strtolower($key)] = $am[2][$n];
        }
        $src = isset($res['src']) ? trim($res['src']) : '';
        if ($src === '') {
            continue; // srcのないインラインスクリプトは許可しない
        }
        // src は http/https/プロトコル相対/相対パスのみ許可する
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $src, $sm) &&
            !in_array(strtolower($sm[1]), ['http', 'https'], true)) {
            continue;
        }
        if (preg_match('/[\s"\'<>]/', $src)) {
            continue;
        }
        $rr = [
            'src' => $src,
            'integrity' => isset($res['integrity']) ? $res['integrity'] : '',
            'crossorigin' => isset($res['crossorigin']) ? $res['crossorigin'] : '',
            '_sync' => '',
        ];
        if (preg_match('/\bdefer\b/i', $script)) {
            $rr['_sync'] = 'defer';
        } elseif (preg_match('/\basync\b/i', $script)) {
            $rr['_sync'] = 'async';
        }
        $scr_res[] = $rr;
    }
    if (count($scr_res) === 0) {
        $err = '利用できるのは外部ファイルを読み込む<script src="...">タグのみです。';
        return false;
    }
    // タグを許可属性だけで再構築する
    $script = '';
    foreach ($scr_res as $r) {
        $script .= '<script ' . ($r['_sync'] !== '' ? $r['_sync'] . ' ' : '') .
            'src="' . htmlspecialchars($r['src'], ENT_QUOTES, 'UTF-8') . '"';
        if ($r['integrity'] !== '') {
            $script .= ' integrity="' . htmlspecialchars($r['integrity'], ENT_QUOTES, 'UTF-8') . '"';
        }
        if ($r['crossorigin'] !== '') {
            $script .= ' crossorigin="' . htmlspecialchars($r['crossorigin'], ENT_QUOTES, 'UTF-8') . '"';
        }
        $script .= "></script>\n";
    }
    $a['custom_head'] = $comment . $script;
    return true;
}
