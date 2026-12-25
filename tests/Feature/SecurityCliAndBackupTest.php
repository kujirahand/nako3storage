<?php
// 有料APIテストのWeb実行、自動バックアップの公開範囲、cdn.php のフォルダ作成の回帰テスト。

declare(strict_types=1);

test('有料のコメント審査テストは、設定を読む前にCLI以外を拒否する', function () {
    $src = (string) file_get_contents(N3S_TEST_ROOT . '/tests-openrouter/comment_models.php');
    $guard = strpos($src, "PHP_SAPI !== 'cli'");
    expect($guard)->not->toBeFalse()
        ->and($guard)->toBeLessThan(strpos($src, 'require_once'));
    foreach (['tests', 'tests-openrouter', 'scripts'] as $dir) {
        expect((string) file_get_contents(N3S_TEST_ROOT . "/$dir/.htaccess"))->toContain('Deny from all');
    }
});

test('自動バックアップは nadesiko3hub だけをコミットし、他の変更や未追跡ファイルを含めない', function () {
    $src = (string) file_get_contents(N3S_TEST_ROOT . '/batch_every_hour.sh');
    expect(preg_match('/^\s*(git commit .*)$/m', $src, $m))->toBe(1);
    expect($src)->not->toMatch('/^\s*git add/m');
    // 実際のコミット行を使い捨てリポジトリで実行する
    $dir = N3S_TEST_TMP . '/' . uniqid('backup', true);
    mkdir($dir . '/nadesiko3hub', 0777, true);
    file_put_contents("$dir/run.sh", implode("\n", [
        'set -e', 'cd ' . escapeshellarg($dir), 'git init -q .',
        'git config user.name t', 'git config user.email t@example.com', 'git config commit.gpgsign false',
        'echo 1 > nadesiko3hub/a; echo 1 > tracked', 'git add nadesiko3hub tracked', 'git commit -q -m init',
        'echo 2 > nadesiko3hub/a; echo 2 > tracked; echo x > secret.zip; echo y > staged; git add staged',
        $m[1] . ' > /dev/null', 'git show --name-only --format= HEAD',
    ]));
    exec('bash ' . escapeshellarg("$dir/run.sh") . ' 2>&1', $out, $code);
    expect($code)->toBe(0)->and($out)->toBe(['nadesiko3hub/a']);
});

test('設定のコピーやログは git の対象外になる', function () {
    foreach (['n3s_config.ini.php.bak', 'n3s_config.ini.bak.php', 'php_error.log', 'n3s_main.sqlite.bak'] as $f) {
        exec('git -C ' . escapeshellarg(N3S_TEST_ROOT) . ' check-ignore -q --no-index ' . escapeshellarg($f), $o, $code);
        expect($code)->toBe(0, $f);
    }
});

test('cdn.php は取得できないバージョンのフォルダを作らない', function () {
    $dir = N3S_TEST_TMP . '/' . uniqid('cdn', true);
    mkdir("$dir/app", 0777, true);
    foreach (['cdn.php', 'nako_version.inc.php', 'nako3storage_version.inc.php', 'app/n3s_config.def.php', 'app/dlcounter_lib.inc.php'] as $f) {
        copy(N3S_TEST_ROOT . "/$f", "$dir/$f");
    }
    $code = '$_SERVER["SCRIPT_NAME"]="/cdn.php"; $_SERVER["HTTP_HOST"]="localhost"; $_GET=["v"=>"3.999.999","f"=>"release/x.js"]; require $argv[1];';
    // allow_url_fopen=0 で通信せずに取得失敗を再現する
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d allow_url_fopen=0 -r ' . escapeshellarg($code) . ' ' . escapeshellarg("$dir/cdn.php") . ' 2>&1');
    expect($out)->toContain('404 file not found from CDN')
        ->and(is_dir("$dir/cache-cdn"))->toBeTrue()
        ->and(glob("$dir/cache-cdn/*"))->toBe([]);
});
