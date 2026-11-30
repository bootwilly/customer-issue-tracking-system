# CITS 部署說明

## 目前狀態（2026-11-24 凌晨部署）

- 程式碼已部署：
  - Laravel 本體：`~/app/mescits`（網址讀不到）
  - 公開檔案：`~/public_html/mescits`
- 已驗證：
  - `https://example.com/mescits/login` 可以顯示登入頁
  - HTTP 會 301 轉到 HTTPS
  - 有 HSTS 標頭，Cookie 設了 secure 和 httponly
  - `/.env` 回 404
- **還不能登入**：資料庫還沒建表，`.env` 的資料庫密碼也還沒填。

## 你要做的 3 步

### 1. 建資料表（phpMyAdmin）

cPanel → phpMyAdmin → 左側點 `cpuser_mescits` → 切到「SQL」分頁，貼上 `deploy/out/install.sql` 的全部內容後執行。

- 只能在**空的資料庫**執行一次。
- 內容是 41 張表、初始資料（狀態、流程、權限、角色、選項），以及 admin 帳號。

### 2. 填資料庫密碼

cPanel → 檔案管理員 → 打開 `app/mescits/.env`，把這一行

```
DB_PASSWORD=__FILL_IN_DB_PASSWORD__
```

改成你的資料庫密碼後存檔。

- 這個 `.env` 之後重新部署也會保留，不會被覆蓋。
- `APP_KEY` 已經隨機產生好了，**不要換**。換掉的話，之後存進去的 SMTP 密碼會解不開。

### 3. 設定 Cron

cPanel → Cron 工作 → 新增一個，頻率選「每分鐘」(`* * * * *`)，指令填：

```
/usr/local/bin/php /home/cpuser/app/mescits/artisan schedule:run >/dev/null 2>&1
```

- 如果主機的命令列 PHP 不是 8.5，排程會失敗，請把 PHP 路徑換成 `/opt/cpanel/ea-php85/root/usr/bin/php`。這個路徑是推測的，請在 cPanel 確認。
- 排程內容：每分鐘寄出 outbox 裡的通知信、跑 queue；每天清一次暫存檔。

## 登入

- 帳號：`admin`
- 密碼：在專案根目錄的 `ADMIN_PASSWORD.local.txt`（8 位數字）。這個檔案不會進 git，記下密碼後請自行刪除。
- 第一次登入後：
  1. 到「系統管理」建立專案。
  2. 建立使用者並加入專案、勾選角色。
  3. 到「MES 頁面」註冊功能頁面。

## 重新部署

```
php deploy/make_install_sql.php   # 只有資料表結構有變動時才需要
python deploy/build.py               # 產生 app.zip、public/、一次性解壓腳本
```

上傳和解壓目前是由 Claude 透過 MCP 執行的。流程如下：

1. 把 `app.zip` 上傳到 `webdav-app`。
2. 把解壓腳本上傳到 `webdav-demo`。
3. 開啟「`腳本網址?t=token`」執行解壓。腳本執行完會刪掉 zip 和自己。
4. 把 `public/` 上傳到 `webdav-demo`。

如果資料表結構有變動，要另外產生 ALTER 用的 SQL，由你在 phpMyAdmin 執行。

## CITS 唯讀 MCP 2.0 切換

### MariaDB 專用帳號權限

**在 cPanel 將 MCP 專用帳號加入正式站 `DB_DATABASE` 指定的既有 CITS 資料庫，只勾 `SELECT`。** 同一個資料庫帳號供 MCP 伺服器使用。開發者與 Agent 使用 CITS 個人權杖，能看的專案與頁面由權杖持有人的 CITS 權限決定。

| cPanel 權限 | 設定 | 用途 |
|---|---|---|
| `SELECT` | **勾選**，範圍限上述 CITS 資料庫 | 查驗權杖、專案成員與角色，查詢工作台及各模組清單、明細與統計 |
| 資料寫入，例如 `INSERT`、`UPDATE`、`DELETE` | 不勾 | MCP 查詢及權杖驗證都無需寫入 |
| 結構、程序及管理權限，例如 `CREATE`、`ALTER`、`DROP`、`EXECUTE`、`LOCK TABLES` | 不勾 | MCP 無需管理資料表、執行預存程序或鎖表 |
| `ALL PRIVILEGES`、轉授權限及其餘選項 | 不勾 | 帳號僅供查詢，授權範圍限單一資料庫 |

### cPanel 設定與切換驗收

1. 進入 **Manage My Databases**，建立專用資料庫使用者。在 **Add User To Database** 選該使用者及既有 CITS 資料庫，按 **Add**。只勾 **SELECT**，按 **Make Changes**。回到該資料庫的 **Privileged Users** 點選帳號，確認只有這一項勾選。[cPanel 官方操作說明](https://docs.cpanel.net/cpanel/databases/manage-my-databases/)
2. 在正式主機的 `~/app/mescits/.env` 填入 `MCP_DB_USERNAME`（cPanel 顯示的完整帳號，含前綴）與 `MCP_DB_PASSWORD`（該帳號的密碼）。一般網頁繼續使用原本的 `DB_USERNAME` 與 `DB_PASSWORD`。MCP 沿用同一主機、連接埠、資料庫與 TLS 設定。若站台有啟用 Laravel 設定快取，依部署流程重新載入設定。
3. 切換前，從應用主機以專用帳號連到 CITS 資料庫，執行 `SELECT 1 FROM projects LIMIT 1;`。成功執行即證明帳號能讀取該表，專案表為空時可回傳零列。唯讀性由上一步的權限清單確認。
4. 切換後，以有效個人權杖呼叫 `tools/list`，應列出 8 個工具；再呼叫 `list_projects` 核對本人專案。選其中一案呼叫 `get_my_workbench`，結果應符合本人網頁可見範圍。未設定專用帳號或帳號與 `DB_USERNAME` 相同時，MCP 回應 503。限流使用 Laravel 檔案快取，寫入快取目錄的是 PHP 執行帳號。本次無資料庫遷移。

先盤點既有 MCP 用戶端，更新工具呼叫，再安排應用程式切換。用戶端重新取得工具清單後應有 8 個工具。`list_projects` 回傳專案與模組，其餘工具必須傳 `project`；`list_issues`、`get_issue`、`list_tickets` 於切換時退場。更新後使用測試帳號確認兩個不同角色的專案、跨案拒絕、工作台及權杖撤銷。應用程式回退至舊版會重新開放舊工具與客戶單查詢，必要時先停用 MCP 端點。
