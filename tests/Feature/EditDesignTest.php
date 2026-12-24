<?php
declare(strict_types=1);

require_once N3S_TEST_ROOT . '/app/action/edit.inc.php';

test('新規プログラム編集画面は作業画面の構造と保存契約を維持する', function () {
    $_GET['page'] = 'new';
    $out = n3s_test_capture(fn() => n3s_web_edit());

    expect($out)
        ->toContain('class="n3s-mypage-page n3s-edit-page"')
        ->toContain('id="edit-workspace"')
        ->toContain('id="runButton"')
        ->toContain('id="editLayoutButton"')
        ->toContain('id="nako3code"')
        ->toContain('id="runbox"')
        ->toContain('id="canvas_w"')
        ->toContain('id="canvas_h"')
        ->toContain('id="recover_btn"')
        ->toContain('<details class="n3s-edit-version-area">')
        ->toContain('id="forceNakoVer"')
        ->toContain('id="n3s_save_form"')
        ->toContain('name="body"')
        ->toContain('新規保存');
});

test('編集画面のマイページと素材リンクは別タブで開く', function () {
    n3s_add_user('edit-design@example.com', 'password1', '編集太郎');
    expect(n3s_login('edit-design@example.com', 'password1'))->toBeTrue();

    $_GET['page'] = 'new';
    $out = n3s_test_capture(fn() => n3s_web_edit());

    expect($out)
        ->toContain('<a target="_blank" rel="noopener" href="index.php?action=mypage">マイページ</a>')
        ->toContain('<a target="_blank" rel="noopener" href="index.php?action=mypage&amp;mode=material">私の素材</a>');
});

test('実行用スクリプトはプレビュー専用データとして渡し、本番で未設定なら実行用URLを空にする', function () {
    $_SERVER['HTTP_HOST'] = 'main.example.com';
    $_GET['page'] = 'new';
    $out = n3s_test_capture(fn() => n3s_web_edit());
    expect($out)->toContain('id="previewScripts" data-base="">&lt;script');
    n3s_set_config('sandbox_url', 'https://sandbox.example.com/');
    $out = n3s_test_capture(fn() => n3s_web_edit());
    expect($out)->toContain('id="previewScripts" data-base="https://sandbox.example.com/"');
});

test('作品の両表示モードと直接配信で同一オリジン権限を付与しない', function () {
    $parent = file_get_contents(N3S_TEST_ROOT . '/app/template/widget_frame.html');
    $child = file_get_contents(N3S_TEST_ROOT . '/app/action/widget_frame.inc.php');
    expect(substr_count($parent, '<iframe sandbox="allow-scripts'))->toBe(2);
    expect($child)->toContain('Content-Security-Policy: sandbox allow-scripts');
    expect($parent . $child)->not->toContain('allow-same-origin');
});

test('作品からの画面遷移は利用者の操作がある場合だけ許可する', function () {
    $parent = file_get_contents(N3S_TEST_ROOT . '/app/template/widget_frame.html');
    $handler = file_get_contents(N3S_TEST_ROOT . '/app/action/widget_frame.inc.php');
    $editor = file_get_contents(N3S_TEST_ROOT . '/app/resource/nako3storage_edit.js');
    expect(substr_count($parent, 'allow-top-navigation-by-user-activation'))->toBe(2)
        ->and($handler)->toContain('allow-top-navigation-by-user-activation')
        ->and($editor)->toContain('allow-top-navigation-by-user-activation');
});
