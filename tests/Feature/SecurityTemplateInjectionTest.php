<?php
// GET/POST からのテンプレート変数注入 (任意ファイルinclude・XSS)、削除のCSRF、
// 認証番号の画面表示、キーなし限定公開、退会時の実ファイル削除、ユーザー領域の上限の回帰テスト。

declare(strict_types=1);

require_once N3S_TEST_ROOT . '/app/action/save.inc.php';
require_once N3S_TEST_ROOT . '/app/action/presave.inc.php';
require_once N3S_TEST_ROOT . '/app/action/kiyaku.inc.php';
require_once N3S_TEST_ROOT . '/app/action/api.inc.php';
require_once N3S_TEST_ROOT . '/app/action/mypage.inc.php';

function _tplinj_marker(): string
{
    $file = N3S_TEST_TMP . '/marker.txt';
    file_put_contents($file, '<?php echo "INCLUDED-" . (6 * 7);');
    return $file;
}

test('GETの file_cache でテンプレートの include 先を差し替えられない', function () {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    n3s_test_capture(fn() => n3s_web_kiyaku()); // キャッシュを作る
    $_GET = ['action' => 'kiyaku', 'file_cache' => _tplinj_marker(), '__file_cache' => _tplinj_marker()];
    n3s_parseURI();
    expect(n3s_test_capture(fn() => n3s_web_kiyaku()))->not->toContain('INCLUDED-42');
});

test('POST (presave) でも include 先を差し替えられず、フォーム項目は引き継がれる', function () {
    $_POST = ['body' => 'KEEP-BODY', 'file_cache' => _tplinj_marker(), '__fw_contents' => 'x'];
    n3s_test_capture(fn() => n3s_web_presave());
    $out = n3s_test_capture(fn() => n3s_web_presave());
    expect($out)->not->toContain('INCLUDED-42')->toContain('KEEP-BODY');
});

test('テンプレートエンジンの内部変数は設定・パラメータのどちらからも渡らない', function () {
    $p = n3s_template_params(['file_cache' => 'a', 'ok' => 1], ['__fw_contents' => 'b', 'DIR_TEMPLATE' => 'c', 'title' => 't'], []);
    expect($p)->toBe(['ok' => 1, 'title' => 't']);
});

test('news_at_login と _edit_token_cache はGETから注入できない', function () {
    global $n3s_config;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_GET = ['action' => 'login', 'news_at_login' => '<script>X</script>', '_edit_token_cache' => ['default' => '"><script>X</script>']];
    n3s_parseURI();
    expect($n3s_config['news_at_login'])->toBe('')
        ->and(n3s_getEditToken())->toMatch('/^[0-9a-f]{64}$/');
});

test('baseurl に PATH_INFO や不正な Host の記号が混ざらない', function () {
    global $n3s_config;
    $_SERVER['SCRIPT_NAME'] = '/repos/n3s/index.php';
    $_SERVER['REQUEST_URI'] = "/repos/n3s/index.php/';alert(1);'/?action=edit";
    $_SERVER['HTTP_HOST'] = "example.com:8000'<";
    n3s_parseURI();
    expect($n3s_config['baseurl'])->toBe('http://example.com:8000/repos/n3s');
});

test('保存エラー画面の戻り先に page の値がそのまま出力されない', function () {
    global $n3s_config;
    $n3s_config['page'] = "'><script>X</script>";
    $out = n3s_test_capture(fn() => n3s_action_save_data(['title' => 'x', 'author' => 'abcd', 'body' => str_repeat('a', 40)]));
    expect($out)->toContain('保存に失敗')->not->toContain('<script>X</script>');
});

test('作品の削除はトークンが無効なら実行されない', function () {
    $user_id = (int) n3s_add_user('del@example.com', 'password123', '削除');
    $app_id = (int) db_insert('INSERT INTO apps (title,user_id) VALUES (?,?)', ['t', $user_id]);
    $_SESSION = ['n3s_login' => true, 'user_id' => $user_id];
    $_GET = ['page' => (string) $app_id];
    $_POST = ['yesno' => 'yes'];
    n3s_test_capture(fn() => n3s_action_save_delete($_POST));
    expect(db_get1('SELECT app_id FROM apps WHERE app_id=?', [$app_id]))->not->toBeFalse();
    // 正しいトークンがあれば削除できる
    $_REQUEST['edit_token'] = n3s_getEditToken();
    n3s_test_capture(fn() => n3s_action_save_delete($_POST));
    expect(db_get1('SELECT app_id FROM apps WHERE app_id=?', [$app_id]))->toBeFalse();
});

test('認証番号は Host が localhost でも表示せず、debug_show_mail のときだけ表示する', function () {
    global $n3s_config;
    $user_id = (int) n3s_add_user('host@example.com', 'password123', 'ホスト');
    $send = fn() => n3s_web_login_setpw_sendmail($user_id, 'host@example.com', 'forgot');
    expect(n3s_test_capture($send))->toBe('');
    $n3s_config['debug_show_mail'] = true;
    $out = n3s_test_capture($send);
    $n3s_config['debug_show_mail'] = false;
    expect($out)->toMatch('/\d{3}-\d{4}/');
});

test('限定公開キーのない作品は第三者が閲覧できず、新たに保存もできない', function () {
    $a = ['is_private' => 2, 'user_id' => 999, 'editkey' => ''];
    expect(n3s_private_access_allowed($a, ''))->toBeFalse();
    $user_id = (int) n3s_add_user('lim@example.com', 'password123', '限定');
    $_SESSION = ['n3s_login' => true, 'user_id' => $user_id];
    $_REQUEST['edit_token'] = n3s_getEditToken();
    $data = ['title' => 't', 'author' => '限定', 'user_id' => $user_id, 'body' => str_repeat('a', 40), 'is_private' => 2, 'editkey' => ' '];
    expect(fn() => n3s_action_save_data_raw($data, 'web'))->toThrow(Exception::class, '限定公開キー');
});

test('退会すると自分専用素材の実ファイルとサムネイルも消える', function () {
    // 退会処理は最後に exit するため別プロセスで実行する
    $code = <<<'PHP'
require $argv[1] . '/tests/bootstrap.php';
require_once N3S_TEST_ROOT . '/app/action/mypage.inc.php';
$dir = n3s_test_setup();
$GLOBALS['n3s_config']['dir_images'] = $dir . '/images';
$GLOBALS['n3s_config']['dir_astorage'] = $dir . '/astorage';
$uid = (int) n3s_add_user('bye@example.com', 'password123', '退会');
$id = (int) db_insert('INSERT INTO images (title,user_id,copyright,filename,token) VALUES (?,?,?,?,?)', ['i', $uid, 'SELF', '1.jpg', 'tok']);
$f = n3s_getImageFile($id, 'jpg', true, 'tok');
$t = n3s_getImageThumbnailFile($id, 32, true, 'tok');
touch($f); touch($t);
$_SESSION = ['n3s_login' => true, 'user_id' => $uid];
$_POST = ['confirm' => 'yes', 'q' => 'たいかい', 'token' => n3s_getEditToken("del_account__$uid", false)];
register_shutdown_function(function () use ($f, $t) {
    echo 'RESULT:', json_encode([file_exists($f), file_exists($t)]);
});
n3s_mypage_mode_del_account($uid);
PHP;
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg(N3S_TEST_ROOT) . ' 2>&1');
    expect($out)->toContain('退会しました')->toContain('RESULT:[false,false]');
});

test('ユーザー領域は件数・容量・回数の上限を超えられない', function () {
    global $n3s_config;
    $saved = [$n3s_config['astorage_user_limits'], $n3s_config['astorage_user_app_limits'], $n3s_config['dir_astorage']];
    $n3s_config['dir_astorage'] = N3S_TEST_TMP . '/' . uniqid('as', true);
    mkdir($n3s_config['dir_astorage']);
    try {
        $write = function (int $app_id, string $value, $old = null, int $now = 6000) {
            $ctx = ['app_id' => $app_id, 'user_id' => 5];
            n3s_api_astorage_db($app_id, 5);
            n3s_astorage_write_app(function () use ($ctx, $value, $old, $now) {
                n3s_astorage_charge_user($ctx, 'k', $value, $old, $now);
                if (!$old) {
                    db_exec('INSERT INTO items (app_id,key,value) VALUES (?,?,?)', [$ctx['app_id'], 'k', $value], AS_USER);
                }
            }, AS_USER);
        };
        $n3s_config['astorage_user_limits'] = ['rows' => 3, 'bytes' => 100, 'per_minute' => 100];
        $n3s_config['astorage_user_app_limits'] = ['rows' => 2, 'bytes' => 50];
        $write(1, 'a');
        $write(1, 'a');
        expect(fn() => $write(1, 'a'))->toThrow(DomainException::class); // 作品あたりの件数
        expect(fn() => $write(2, str_repeat('x', 60)))->toThrow(DomainException::class); // 作品あたりの容量
        $write(2, 'a');
        expect(fn() => $write(3, 'a'))->toThrow(DomainException::class); // 全体の件数
        $write(1, '', ['value' => 'a']); // 上限でも小さくする更新はできる
        $n3s_config['astorage_user_limits']['per_minute'] = 1;
        $write(1, '', ['value' => 'a'], 12000);
        expect(fn() => $write(1, '', ['value' => 'a'], 12000))->toThrow(DomainException::class); // 回数
    } finally {
        list($n3s_config['astorage_user_limits'], $n3s_config['astorage_user_app_limits'], $n3s_config['dir_astorage']) = $saved;
    }
});
