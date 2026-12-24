<?php
// for clickjacking
header('X-Frame-Options: SAMEORIGIN');

include_once __DIR__.'/save.inc.php';

function n3s_web_presave()
{
    $a = array();
    if (isset($_POST['body'])) {
        // POSTの全キーをテンプレートへ渡さず、フォームの項目だけを受け取る
        $cols = ['body', 'title', 'author', 'email', 'url', 'memo', 'canvas_w', 'canvas_h',
            'version', 'nakotype', 'tag', 'show_list', 'copyright', 'is_private', 'ref_id',
            'custom_head', 'app_name', 'editkey', 'agree'];
        foreach ($cols as $key) {
            if (isset($_POST[$key]) && is_string($_POST[$key])) {
                $a[$key] = $_POST[$key];
            }
        }
    }
    n3s_action_save_check_param($a);

    // default presave value
    $a["load_src"] = 'no';

    // check mode
    $mode = empty($_GET['mode']) ? 'save' : $_GET['mode'];
    if ($mode === 'afterlogin') {
        $a['load_src'] = 'yes';
    }
  
    // ログインしていないとき、ログイン後このページに戻ってくるように
    if (! n3s_is_login()) {
        $_SESSION['n3s_on_after_login'] = n3s_getURL('0', 'presave', [
      'mode' => 'afterlogin',
    ]);
    }

    // 編集トークンを埋め込む
    $a['edit_token'] = n3s_getEditToken();
    n3s_template_fw('save.html', $a);
}
