// file: nako3storage_edit.js
// =======================================
// エディタ＋表示ページで表示する際に使うファイル
// =======================================
// 各種設定オブジェクト
const config = {
  'editLayout': 'UD', // UD 上下 / LR 左右
  'aceEditorOption': {
    enableBasicAutocompletion: false,
    enableLiveAutocompletion: false,
    enableSnippets: false
  }
}
// IE対策
var isIE = function() {
  var userAgent = window.navigator.userAgent.toUpperCase();
  var msie = false;
  if (userAgent.indexOf('MSIE') >= 0 || userAgent.indexOf('TRIDENT') >= 0) {
    msie = true
  }
  if (msie) {console.log("isIE")}
  return msie
}
// AceEditorを使う
let useAce = !isIE() 
let initAce = false
const qid = function (id) { return document.getElementById(id) }
// ライブラリ読み込みに失敗してもgetValueが使えるようにする
var setValue = null
var getValue = function () { return qid('nako3code').value } 

function setupEditor() {
  // loaded?
  if (navigator.nako3 === undefined) {
    setTimeout(function() { setupEditor() }, 100);
    return
  }
  // ブレイクポイントのための設定
  navigator.nako3.__breakpoints = []
  // setup editor
  if (window.ace && navigator.nako3.setupEditor && useAce) {
    setupAceEditor()
  } else {
    setupTextEditor()
  }
  setupEditorSize()
}

function setupAceEditor() {
  // get textarea
  const nako3code = document.getElementById('nako3code')
  // textareaをdivで置換してからace editorとして使う。
  const div = document.createElement('div')
  div.id = 'nako3code'
  const parent = nako3code.parentElement
  parent.removeChild(nako3code)
  parent.appendChild(div)
  div.dataset.nako3Resizable = true
  div.textContent = nako3code.value

  editorObjects = navigator.nako3.setupEditor("nako3code");
  editorObjects.editor.setOptions(config.aceEditorOption)
  if (nako3code.readOnly) {
    editorObjects.editor.setReadOnly(true)
  }
  editorObjects.editor.on("change", function(e) {
    localStorage["n3s_body"] = editorObjects.editor.getValue()
  })
  setValue = function(text) { editorObjects.editor.setValue(text) }
  getValue = function() { return editorObjects.editor.getValue() }
  navigator.__aceEditor = editorObjects.editor
  if (typeof syncAceBreakpoints === 'function') {
    syncAceBreakpoints()
  }
  initAce = true
}

function setupTextEditor() {
  // textareaを使う場合
  var body = ''
  if (initAce) {
    // ace と textarea を置換して textarea として使う
    body = getValue()
    const ace = qid('nako3code')
    const txt = document.createElement('textarea')
    txt.id = 'nako3code'
    txt.value = body
    const parent = ace.parentElement
    parent.removeChild(ace)
    parent.appendChild(txt)
  }
  const nako3code = qid('nako3code')
  nako3code.addEventListener("change", function(e) {
    localStorage["n3s_body"] = nako3code.value
  })
  setValue = function(text) {
    nako3code.value = text 
  }
  getValue = function() {
    return nako3code.value
  }
  console.log('setupTextEditor')
}


function setupShortcut() {
  // setup shortcut key
  document.addEventListener("keydown", function(e) {
    if (e.isComposing === true) return; // 変換中なら何もしない
    switch (e.code) {
      case 'F9':
        e.preventDefault()
        const runButton = document.getElementById('runButton')
        runButton.click()
        break;
      case 'F10':
        e.preventDefault()
        const clearButton = document.getElementById('clearButton')
        clearButton.click()
        break;
      case 'KeyS':
        if (e.metaKey || e.ctrlKey) {
          e.preventDefault()
          tmepSaveClick()
        }
        console.log(e)
    }
  });
  const recover_btn = document.querySelector('#recover_btn')
  if (recover_btn) {
    recover_btn.onclick = function () {
      if (!localStorage['n3s_body']) {
        alert('直前に何も一保存していません。')
        return
      }
      const b = confirm('本当に復元しますか？')
      if (!b) { return }
      setValue(localStorage['n3s_body'])
    }
  }
}

function setupEditorSize() {
  // sizeSwitch
  const sizeSwitch = document.querySelector('#sizeSwitch');
  const nako3code = document.querySelector('#nako3code');
  const full_h = '25em';
  const mini_h = '15em';
  nako3code.style.height = mini_h
  sizeSwitch.onclick = function () {
    if (nako3code.style.height == full_h) {
      nako3code.style.height = mini_h;
      sizeSwitch.innerHTML = '高さを拡大';
    } else {
      nako3code.style.height = full_h;
      sizeSwitch.innerHTML = '高さを縮小';
    }
  };
  
  // editSwitch
  const editSwitch = document.querySelector('#editSwitch');
  if (editSwitch) {
    editSwitch.onclick = function () {
      useAce = !useAce
      editSwitch.innerHTML = useAce ? '標準テキストに切替' : 'Ace Editorに切替'
      setupEditor()
    };
  }

  // edit-layout-lr
  const editLayoutButton = document.querySelector('#editLayoutButton');
  if (editLayoutButton) {
    const nako3code = qid('nako3code')
    const runbox = qid('runbox')
    editLayoutButton.onclick = function () {
      if (config.editLayout == 'UD') {
        config.editLayout = 'LR'
        editLayoutButton.innerHTML = '上下に配置'
        qid('edit-layout-l').appendChild(nako3code)
        qid('edit-layout-r').appendChild(runbox)
      } else {
        config.editLayout = 'UD'
        editLayoutButton.innerHTML = '左右に配置'
        qid('edit-layout-u').appendChild(nako3code)
        qid('edit-layout-d').appendChild(runbox)
      }
    };
  }

  // isIE
  if (isIE()) {
    sizeSwitch.style.display = 'none';
    editSwitch.style.display = 'none';
  }
}

//--------------------------
// fav
const fav_button = document.getElementById('fav_button')
if (fav_button) { // fav_button が非表示になることがある
  const fav = document.getElementById('fav')
  // 限定公開作品では閲覧キー (editkey) を引き継がないと、
  // サーバー側の公開範囲判定で fav の表示・登録ができない
  const fav_editkey = (typeof window.n3s_editkey !== 'undefined' && window.n3s_editkey)
    ? '&editkey=' + encodeURIComponent(window.n3s_editkey) : ''
  fav_button.onclick = function () {
    fav_button.disabled = true
    ajaxPost('api.php?page=' + app_id + '&action=fav&q=up' + fav_editkey, function(txt, r){
      fav_button.disabled = false
      // 応答はJSON形式 {result, fav, bookmark, msg}
      let res = null
      try { res = JSON.parse(txt) } catch (e) { /* 旧形式(数値のみ)など */ }
      if (!res) {
        fav.innerHTML = txt
        return
      }
      if (!res.result) {
        // 自分の作品へのお気に入りなど、登録できなかったとき
        if (res.msg) { alert(res.msg) }
        return
      }
      fav.innerHTML = res.fav
      // ボタン表示はサーバーが返した登録状態に合わせる
      if (res.bookmark == 1) {
        fav_button.innerHTML = '🌟 解除'
      } else {
        fav_button.innerHTML = '🌟 気に入った'
      }
      fav_button.setAttribute('data-bookmark', res.bookmark)
    })
  }
  // favの値を取得する --- 現在不使用
  function getFavCount(){
    ajax('api.php?page=' + app_id + '&action=fav' + fav_editkey, function(txt, r){
      fav.innerHTML = txt
    })
  }
}

//--------------------------
// 通報(bad)
const bad_button = document.getElementById('bad_button')
const bad = document.getElementById('bad')
if (bad_button) { //  非表示になることがあるので
  bad_button.onclick = function () {
    var b = confirm('本当に通報しますか？')
    if (!b) {return}
    bad_button.disabled = true
    ajaxPost('api.php?page=' + app_id + '&action=bad&q=up', function(txt, r){
      bad.innerHTML = txt
    })
    alert('ありがとうございました。通報しました。')
  }
  setTimeout(function(){
    ajax('api.php?page=' + app_id + '&action=bad', function(txt, r){
      bad.innerHTML = txt
    })
  }, 2000)
}

function ajax(url, callback) {
  const req = new XMLHttpRequest();
  req.onreadystatechange = function() {
    if (req.readyState == 4) { // 通信の完了時
      if (req.status == 200) { // 通信の成功時
        callback(req.responseText, req)
      }
    }
  }
  req.open('GET', url)
  req.send()
}

// 状態変更用 (お気に入り・通報)。edit_token を付けて POST する
function ajaxPost(url, callback) {
  const req = new XMLHttpRequest();
  req.onreadystatechange = function() {
    if (req.readyState == 4) { // 通信の完了時
      if (req.status == 200) { // 通信の成功時
        callback(req.responseText, req)
      }
    }
  }
  req.open('POST', url)
  req.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded')
  const token = (typeof window.n3s_edit_token !== 'undefined') ? window.n3s_edit_token : ''
  req.send('edit_token=' + encodeURIComponent(token))
}

// check modified
document.addEventListener("DOMContentLoaded", function() {
  setupEditor();
  setupShortcut();
});


//--------------------------
// canvas_w * canvas_h
const canvas_w_txt = document.getElementById("canvas_w")
const canvas_h_txt = document.getElementById("canvas_h")
if (canvas_w_txt) {
  canvas_w_txt.onchange = function () { canvas_size_change() }
  canvas_h_txt.onchange = function () { canvas_size_change() }
}
function canvas_size_change() {
  const w = parseInt(canvas_w_txt.value)
  const h = parseInt(canvas_h_txt.value)
  if (w >= 0 && h >= 0) {
    const cv = qid('nako3_canvas')
    cv.width = w
    cv.height = h
  }
}
const no_need_canvas = document.getElementById('no_need_canvas')
if (no_need_canvas) {
  no_need_canvas.onclick = function () {
    canvas_w_txt.value = '0'
    canvas_h_txt.value = '0'
    const cv = qid('nako3_canvas')
    cv.width = 0
    cv.height = 0
  }
}
//--------------------------
// save button
function saveClick(checkLength) {
  const body = getValue()    
  const flagHTML = (body.indexOf('<!DOCTYPE html>') >= 0)
  if ((runCount == 0 && checkLength) && !flagHTML) {
    var b = confirm(
      "エラーがないか確認してから保存することを推奨しています。\n" +
      "強制的に保存しますか？")
    if (!b) { return }
  }
  if (saveAppData(checkLength)) {
    const cols = ['canvas_w', 'canvas_h', 'version', 'body', 'action_time']
    cols.forEach(key => {
      qid('save_form_' + key).value = localStorage['n3s_' + key]
    });
    askBeforeUnload = false
    qid('n3s_save_form').submit()
  }
}

function tmepSaveClick() {
  saveAppData(false)
}

function saveAppData(checkLength) {
  // 本文データを取得
  let body = ''
  try {
    body = getValue()
    body = body.replace(/^\s+/, '') // trim first
    if (checkLength && body.length < 30) {
      alert('本文が短すぎると保存できません。30文字以上にしてください。')
      return false
    }
  } catch (e) {
    console.log(e)
  }
  // save to localStorage
  localStorage["n3s_action_time"] = (new Date()).getTime()
  localStorage["n3s_save_id"] = app_id
  localStorage["n3s_body"] = body
  localStorage["n3s_canvas_w"] = canvas_w_txt.value
  localStorage["n3s_canvas_h"] = canvas_h_txt.value
  localStorage["n3s_version"] = document.querySelector('#forceNakoVer').value
  // 保存したデータを復元できることを強調
  console.log('save to temp')
  const recover_btn = document.querySelector('#recover_btn')
  const tempInfoLabel = document.querySelector('#tempInfoLabel')
  if (recover_btn) {
    recover_btn.style.backgroundColor = 'yellow';
    tempInfoLabel.innerHTML = '一時保存しました'
    setTimeout(() => {
      recover_btn.style.backgroundColor = 'white';
      tempInfoLabel.innerHTML = ''
    }, 600)
  }
  return true
}

function changeNakoVersion() {
  if (saveAppData(false)) {
    const ver = document.querySelector('#forceNakoVer').value
    location.href = `index.php?action=edit&page=${app_id}&forceNakoVer=${ver}`;
  }
}

function changeNakoNewVersion() {
  if (saveAppData(false)) {
    location.href = `index.php?action=edit&page=${app_id}&forceNakoVer=${newNakoVersion}`;
  }
}

// 投稿コードとカスタムスクリプトは実行専用の opaque origin だけで読み込む。
function stopPreview() {
  const frame = qid('previewFrame')
  if (frame) frame.remove()
  qid('runbox').style.display = 'none'
}

function runPreview() {
  const scripts = qid('previewScripts')
  const frame = document.createElement('iframe')
  if (!scripts.dataset.base || !('sandbox' in frame) || !('srcdoc' in frame)) {
    alert('安全な実行環境を利用できません。編集と保存は可能です。')
    return
  }
  const code = getValue()
  if (!code.trim()) return
  if (code.trim().startsWith('<!DOCTYPE html>')) {
    alert('HTMLを実行するには一度保存してください。')
    return
  }
  stopPreview()
  localStorage['n3s_body'] = code
  frame.id = 'previewFrame'
  frame.title = '実行結果'
  frame.setAttribute('sandbox', 'allow-scripts allow-modals allow-downloads allow-pointer-lock allow-top-navigation-by-user-activation')
  frame.style.cssText = 'width:100%;border:0;height:' + Math.max(240, qid('nako3_canvas').height + 80) + 'px'
  const base = document.createElement('base')
  base.href = scripts.dataset.base
  const runtime = document.createElement('script')
  runtime.src = qid('previewRuntime').getAttribute('src')
  runtime.defer = true
  const data = JSON.stringify({
    code, app_id, nako_version, baseurl, token: qid('api_token').textContent,
    debug: qid('debugCheck').checked, lines: navigator.nako3.__breakpoints
  }).replace(/</g, '\\u003c')
  frame.srcdoc = `<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer">
    ${base.outerHTML}
    <div id="runbox">${qid('previewElements').innerHTML}</div>
    <div hidden><button id="runButton"></button><button id="clearButton"></button>
    <input type="checkbox" id="debugCheck"><div id="api_token"></div><div id="app_id"></div></div>
    <script>
      const preview = ${data}
      const {app_id, nako_version, baseurl} = preview
      const getValue = () => preview.code
      const editorObjects = null
      document.getElementById('api_token').textContent = preview.token
      document.getElementById('app_id').textContent = app_id
      document.getElementById('debugCheck').checked = preview.debug
      window.addEventListener('message', e => {
        if (e.source === parent && e.data && e.data.action === 'nako3storage.breakpoints' && Array.isArray(e.data.lines)) {
          navigator.nako3.__breakpoints = e.data.lines.filter(n => Number.isInteger(n) && n > 0)
          if (navigator.nako3.__global) {
            navigator.nako3.__global.__setSysVar('__DEBUGブレイクポイント一覧', navigator.nako3.__breakpoints)
          }
        }
        if (e.source === parent && e.data === 'Play') breakpointPlay()
        if (e.source === parent && e.data === 'Next') breakpointNext()
        if (e.source === window && e.data && e.data.action === 'nako3storage.debug.line') {
          parent.postMessage(e.data, '*')
        }
      })
      document.addEventListener('DOMContentLoaded', () => {
        if (!navigator.nako3 || typeof runButtonOnClick !== 'function') {
          const error = document.getElementById('nako3_error')
          error.textContent = 'なでしこを読み込めませんでした。'
          error.style.display = 'block'
          return
        }
        navigator.nako3.__breakpoints = preview.lines
        runButtonOnClick()
      })
    </script>${scripts.value}${runtime.outerHTML}`
  qid('runbox').appendChild(frame)
  qid('runbox').style.display = 'block'
  runCount++
}
