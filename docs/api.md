# 貯蔵庫API (アプリ内ストレージ) の仕様と制限

Issue: [#194](https://github.com/kujirahand/nako3storage/issues/194)

貯蔵庫APIは、投稿された作品(なでしこプログラム)がサーバー側にデータを保存するためのAPIです。
ユーザーごとの保存領域 `user_db` と、作品ごとの共有領域 `app_db` があります。

このAPIは **「完全には偽装を防げない、不完全なモデル」** です。
仕組みと限界を理解したうえで、重要なデータ(個人情報・パスワード・お金に関わる情報など)は保存しないでください。

---

## 1. なぜこの方式なのか

投稿作品はサンドボックス用ホストから配信します。

- 実行フレームごとに独立したオリジン（opaque origin）を割り当てます。ブラウザが別のフレームや本体への直接アクセスを制限します。
- サンドボックスと本体(`n3s.nadesi.com`)は **同じサイト**(`nadesi.com`)です。

以前は、サンドボックスでログインさせ、そのセッションで API を使う設計でした。
この設計には次の問題がありました。

- 任意の作品が同一オリジンの `fetch()` で編集画面を読み、`edit_token` を取得して、ログイン中のユーザーとして作品の保存・削除・プロフィール変更などを行えた(アカウント乗っ取り)。
- 作品が同一オリジンのログインページを iframe に開き、パスワード入力を盗み見ることができた。
- `api_token` は `edit`/`widget` を開くだけで任意の `app_id` について発行できたため、他作品のデータを読み書きできた。

作品ごとにオリジンを分ける(サブドメインを割り当てる)のは運用上難しいため、
**サンドボックスではログインさせず、本体オリジンの実行画面が発行する署名付きトークンで `app_id` と `user_id` を渡す** 方式にしました。

---

## 2. 全体の流れ

```
[本体オリジン] 作品ページ (show)
   └─「プログラムを実行」→ widget.php?<app_id>&run=1&allow=1&ui=1   … 親ページ (本体オリジン)
         ├─ サーバーが token = sign({app_id, user_id, 期限}) を発行
         └─ <iframe src="(sandbox)/index.php?action=widget_frame&page=<app_id>&api_token=<token>">
               [実行フレーム固有のオリジン] 作品が実行される
                  └─ api.php?action=api&page=<メソッド>&token=<token>   (CORS・Cookie不要)
                        └─ サーバーは署名と期限を検証し、token 内の app_id / user_id だけを使う
```

- 親ページ(`widget`)は本体オリジンで開くため、本体のログイン状態から `user_id` を取れます。
- 作品は従来どおりサンドボックスの iframe で実行されます。
- API はセッションを一切見ません。サンドボックス側の `api.php` でも本体側の `api.php` でも、同じトークンで動きます。

---

## 3. トークン

### 形式

```
base64url(JSON {"a": app_id, "u": user_id, "e": 有効期限(UNIX時刻), "t": login_tokenの指紋(任意)}) + "." + base64url(HMAC-SHA256)
```

- 署名は `hash_hmac('sha256', "astorage:" . ペイロード, 署名鍵)`。
- 実装: `n3s_astorage_token_create()` / `n3s_astorage_token_verify()` (`app/n3s_lib.inc.php`)。
- サーバーにトークンを保存しない(ステートレス)。失効させたい場合は署名鍵を変更する(全トークンが無効になる)。
- `user_id > 0` のトークンには、発行時点の `users.login_token` の指紋 (`t`, SHA-256の先頭16文字) が入る (#286)。退会・パスワード変更で `login_token` がローテーションされると、そのユーザーの発行済みトークンは有効期限前でも失効する。指紋のない旧トークンは有効期限まで有効。

### 署名鍵のローテーション手順 (#286)

署名鍵が漏えいした疑いがある場合などに、全トークンを失効させる手順。

1. 新しい鍵を用意する (64文字の16進文字列など、十分に長いランダム値)。
2. 鍵の置き場所に応じて差し替える。
   - `n3s_config.ini.php` で `astorage_token_secret` を設定している場合: その値を新しい鍵に書き換える (こちらが優先される)。
   - 未設定 (自動生成) の場合: メインDB (`data/n3s_main.sqlite`) の `info` テーブルの `key='astorage_token_secret'` の値を新しい鍵に更新する。行を削除した場合は、次回アクセス時に新しい鍵が自動生成される。
3. 反映は即時で、発行済みの全トークンが無効になる。利用者は作品のページを開き直せば新しいトークンが発行されるため、事前告知は不要。
4. ローテーションしなくても、トークンの有効期間は既定6時間 (`astorage_token_ttl`) で切れる。

特定のユーザーだけを失効させたい場合は、そのユーザーの `login_token` をローテーションする (退会・パスワード再設定では自動で行われる)。

### 設定 (`n3s_config.ini.php`)

| キー | 既定値 | 説明 |
|---|---|---|
| `astorage_token_secret` | `""` | 署名鍵。16文字以上を指定する。空ならメインDBの `info` テーブル(`key='astorage_token_secret'`)に乱数で自動生成して保存する |
| `astorage_token_ttl` | `21600` (6時間) | トークンの有効期間(秒)。期限が切れたら作品を再実行する必要がある |

既定設定・`n3s_config.ini.php` で定義済みのキーは、GET パラメータで上書きできません(`page` / `action` / `search_word` を除く。`n3s_config_merge_get()`)。以前は全 GET キーを `$n3s_config` にコピーしていたため、`?astorage_token_secret=...` で署名鍵を差し替えてトークンを偽造できました。

### 発行する場所

| 画面 | オリジン | トークンの `user_id` |
|---|---|---|
| `widget.php?<id>&ui=1`(作品ページの「プログラムを実行」) | 本体 | ログイン中なら自分の `user_id`、未ログインなら 0 |
| `widget.php?<id>`(`ui` なし・ブログ等への iframe 埋め込み用) | 本体 | 常に 0(ゲスト) |
| `index.php?action=edit&page=<id>`(編集画面) | 本体 | ログイン中なら自分の `user_id` |
| 上記をサンドボックスのホストで開いた場合 | サンドボックス | 常に 0(サンドボックスではログインできないため) |

- 未保存の作品(`app_id=0`)にはトークンを発行しません。作品を一度保存してから使ってください。
- 互換性のため親ページを出さずに `widget_frame` へ直接リダイレクトする作品(`n3s_widget_is_redirect_app()`、現在は 991)は、`ui=1` の保護ヘッダが最終ページに効かないため、常にゲストのトークンにします。
- `ui=1` の実行画面には `Content-Security-Policy: frame-ancestors 'none'` と `Cross-Origin-Opener-Policy: same-origin` を付けます。他の作品がこのページを iframe に埋め込んだり `window.open` で開いたりして、中の作品が受け取ったトークンを読むことを防ぐためです。
- `ui` なしの埋め込み用 widget は、他サイトやサンドボックス上の作品からも埋め込めます。そのためゲストのトークンしか渡しません。
- トークンは iframe の URL に含まれるため、`widget_frame` は `Referrer-Policy: strict-origin` を返し、作品が読み込む外部リソースへフルURLが漏れないようにしています。

---

## 4. 権限

`ctx.user_id` はトークン内の `user_id`、「作者」は `apps.user_id`(非ログイン投稿の作品には作者がいない)、「管理者」は `admin_users` です。

| API | ゲスト (`user_id=0`) | ログインユーザー |
|---|---|---|
| `is_logined` / `get_user` | ○ | ○ |
| `*_as_user`(全部) | × | ○(自分 × この作品の領域のみ) |
| `list_key_as_app` / `get_key_as_app` / `select_items_as_app` | ○ | ○ |
| `set_key_as_app` | × | 新規キーは○。既存キーは、作成者・作者・管理者のみ |
| `delete_key_as_app` | × | 作成者・作者・管理者のみ |
| `deleteall_key_as_app` | × | 作者・管理者のみ |
| `insert_item_as_app` | × | ○(書き込んだ `user_id` を記録) |
| `update_item_as_app` / `delete_item_as_app` | × | 書き込んだ本人・作者・管理者のみ |

- `app_db` の `items` / `keys` には `user_id`(書き込んだユーザー)列があります。
  以前から存在する app DB には、初回アクセス時に `n3s_astorage_migrate_app_db()` が列を追加します。移行前の行は `user_id=0` となり、作者・管理者だけが変更・削除できます。
- 作者が他人のキーを上書きしても、そのキーの作成者(`user_id`)は変わりません。
- 共有のハイスコアのように「誰でも上書きできる1つの値」はキーでは作れません。各ユーザーがアイテムを追加し、読み出す側で集計してください。

---

## 5. API一覧

リクエスト: `api.php?action=api&page=<メソッド名>&token=<トークン>&...`(GET/POST どちらでも可)。
レスポンスは JSON で、必ず `result`(true/false)を含みます。エラー時は `reason` にメッセージが入ります(`is_logined` は未ログインのとき `result=false`・`logined=false` を返し、`reason` はありません)。

呼び出せるメソッドは `n3s_astorage_api_pages()` の一覧に限ります。

### 共通

| メソッド | パラメータ | 戻り値 |
|---|---|---|
| `is_logined` | なし | `logined`: トークンの `user_id>0` か |
| `get_user` | `user_id`(省略/0ならトークンのユーザー) | `user_id`, `name` |

### user 領域(ログインユーザー × app_id)

| メソッド | パラメータ | 戻り値 |
|---|---|---|
| `list_key_as_user` | なし | `keys` |
| `get_key_as_user` | `key` | `value`(無ければ null), `mtime` |
| `set_key_as_user` | `key`, `value` | |
| `delete_key_as_user` | `key` | |
| `deleteall_key_as_user` | なし | |
| `insert_item_as_user` | `key`, `value` | `item_id` |
| `select_items_as_user` | `key`, `offset`, `limit`(最大30), `sort`(ASC/DESC) | `values`: `[{item_id, value, mtime}]` |
| `delete_item_as_user` | `key`, `item_id` | |
| `update_item_as_user` | `key`, `item_id`, `value` | |

### app 領域(作品ごとの共有)

| メソッド | パラメータ | 戻り値 |
|---|---|---|
| `list_key_as_app` | なし | `keys` |
| `get_key_as_app` | `key` | `value`(無ければ null), `mtime` |
| `set_key_as_app` | `key`, `value` | |
| `delete_key_as_app` | `key` | |
| `deleteall_key_as_app` | なし | |
| `insert_item_as_app` | `key`, `value` | `item_id` |
| `select_items_as_app` | `key`, `offset`, `limit`(最大30), `sort`(ASC/DESC) | `values`: `[{item_id, value, mtime, user_id}]` |
| `delete_item_as_app` | `key`, `item_id` | |
| `update_item_as_app` | `key`, `item_id`, `value` | |

### サイズ上限

| 設定 | 既定値 |
|---|---|
| `size_astorage_key_max` | 256 バイト |
| `size_astorage_value_max` | 64KB |

### ユーザー領域の上限

`astorage_user_limits`(ユーザー全体の件数・容量・1分あたりの書き込み回数)と `astorage_user_app_limits`(1作品あたりの件数・容量)で制限します。上限に達しても、読み取り・削除・小さくする更新はできます(更新は回数制限の対象)。

### 共有領域の上限

| 設定 | 件数 `rows` | 容量 `bytes` | 毎分の書き込み `per_minute` |
|---|---:|---:|---:|
| `astorage_app_limits`（作品全体） | 10,000 | 16 MiB | 600 |
| `astorage_writer_limits`（作品内の各ユーザー） | 2,000 | 4 MiB | 120 |

設定を変更する場合は `n3s_config.ini.php` で各配列の要素を変更してください。件数と容量は `keys` と `items` を合算し、キーと値のバイト数で計算します。変更時も元の作成者に計上します。書き込み回数は操作したユーザーに計上し、毎分00秒にリセットします。拒否した操作は加算しません。

既存データの自動削除はありません。容量超過中も値の縮小は可能です（書き込み頻度の制限は適用）。削除は制限の対象外です。個人領域にはこの共有領域用の制限は適用しません。

---

## 6. ログインできるホストの制限

サンドボックスでログインできると、1章の問題がすべて起きます。そのため、ログインを許可するホストを制限しています。

- 実装: `n3s_login_allowed_host()` (`app/n3s_lib.inc.php`)
- `sandbox_url` のホストは **常に不許可**(`login_allowed_hosts` に書いても不許可)。
- `login_allowed_hosts` を設定した場合は、そのホストだけを許可する(`host` または `host:port`。localhost も明示が必要)。
- 未設定なら、`app_root_url` のホストと localhost(`localhost` / `127.0.0.1` / `::1`)を許可する。
- 許可されていないホストでは、次のように扱います。
  - `index.php?action=login`(登録・パスワード再設定・Googleログインを含む)はログインフォームを出さず、本体のログインページへのリンクだけを表示する。
  - `n3s_is_login()` は常に false を返す。過去にサンドボックスでログインして残っていたセッションも未ログイン扱いになる。

```php
// n3s_config.ini.php の例
$n3s_config['app_root_url'] = 'https://n3s.nadesi.com/';
$n3s_config['sandbox_url'] = 'https://n3s-sandbox.nadesi.com/';
// 必要なら明示する (未設定なら app_root_url のホストのみ)
$n3s_config['login_allowed_hosts'] = ['n3s.nadesi.com'];
```

---

## 7. 実行環境と互換性

作品の実行画面と埋め込み表示では iframe の sandbox 属性を使います。直接配信する `widget_frame` にも CSP の sandbox を設定します。編集画面の「実行」は入力中のコードとカスタムスクリプトを独立した iframe で実行し、「クリア」でそのフレームを破棄します。localhost 以外で `sandbox_url` が未設定の場合、編集と保存だけが可能です。

- 利用者が作品内のリンクをクリックした場合は、ログイン案内などから画面全体を移動できます。クリックを伴わない画面全体の移動は制限します。
- 埋め込みで実行ボタンを押すと、Cookieを使わずに実行回数を記録します。限定公開作品では、閲覧に使ったキーを記録用リクエストにも渡します。
- 作品から従来の `localStorage`、`sessionStorage`、IndexedDB、Cookie を直接利用できません。古いデータは削除しません。共有領域にある旧データを個別作品へ自動移行すると帰属を確認できないため、自動転送は行いません。永続化が必要な作品は貯蔵庫APIの個人領域を使用してください。
- ブラウザ内の保存機能や Worker、外部リソースの読み込みに依存する作品は互換性を確認してください。外部APIには CORS 対応が必要です。貯蔵庫APIは署名トークンで認証し、Cookie を必要としません。
- 作品自体は入力された情報とその作品用のトークンを利用できます。信頼できない作品に個人情報を入力しないでください。

### 今後の課題

- 同一サイトであることに起因する既存リスクへの対策(別PRで対応予定):
  - Service Worker 登録の拒否(`nakotype=js` の作品がサンドボックス全体のリクエストを横取りできる可能性がある)。
  - 本体セッション Cookie の `__Host-` 化(サンドボックスから `Domain=nadesi.com` の Cookie を書き込まれる cookie tossing 対策)。

---

## 8. なでしこ用ライブラリ (`api.nako3`)

新しい仕様に合わせて書き直したライブラリを [`docs/api.nako3`](api.nako3) に置いています。

ライブラリ本体(`https://n3s.nadesi.com/plain/api.nako3`)は貯蔵庫に投稿された作品(`id.php?2814`)なので、このリポジトリの外にあります。この PR をデプロイするときに、作品の本文を `docs/api.nako3` の内容に差し替えてください。

```
!「https://n3s.nadesi.com/plain/api.nako3」を取り込む。
```

### 旧版からの主な変更点

| 項目 | 旧版 | 新版 |
|---|---|---|
| `ログイン確認` | サンドボックスのログインページへ移動 | 本体のログインページと作品ページへのリンク(`target="_top"`)を表示し、`いいえ` を返す。未保存(トークンなし)の場合は保存を促す |
| `ログイン中` | なし | 案内を出さずに、ログイン中かどうかだけを返す |
| 書き込み系命令(`〜設定` / `〜削除` / `〜更新` / `〜全削除`) | API の戻り値(辞書)をそのまま返す | `はい` / `いいえ` を返す |
| `USERアイテム追加` | API の戻り値(辞書) | `item_id`(失敗時は 0) |
| `〜アイテム末尾取得` | `OFFSET` を無視 | `OFFSET` も反映する |
| `APPアイテム取得` の結果 | `item_id`, `value`, `mtime` | 上記に加えて `user_id`(書き込んだユーザー) |
| `APPキー全削除` | なし | 追加(作品の作者のみ実行できる) |
| `貯蔵庫APIエラー取得` | なし | 最後に失敗した理由(サーバーの `reason`)を返す |
| `ユーザーID取得` の失敗時 | `「」` | `0` |
| エラー処理 | JSON 以外の応答で例外になる | `エラー監視` で捕まえ、`result=false` として扱う |

書き込み系命令の戻り値を辞書として扱っている作品(例: `それ["result"]`)は、`はい` / `いいえ` の判定に書き換える必要があります。

### 使用例

```
!「https://n3s.nadesi.com/plain/api.nako3」を取り込む。

# 掲示板の一覧はログインしていなくても読める
一覧=「bbs」の0から10だけAPPアイテム末尾取得
一覧を反復
    「{対象["value"]} (user_id={対象["user_id"]})」を表示。
ここまで。

# 書き込みはログインが必要
もし、ログイン確認ならば
    もし、「bbs」に「こんにちは」をAPPアイテム追加が0ならば
        「書き込みに失敗: {貯蔵庫APIエラー取得}」を表示。
    ここまで。
ここまで。
```
