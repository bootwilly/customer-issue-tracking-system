# 13. MCP 唯讀查詢與 Codex 設定

## 13.1 從領取權杖到查到第一張單

以下用內部成員在 Windows 設定 Codex、讀取測試專案的一張內部單走一輪。已提供 MCP 服務的站台可直接從①開始。第一次架設或升版的管理員先完成 13.7。

```mermaid
flowchart TD
    A["① 個人設定 → API Token｜建立個人權杖"] --> B["② 在 Windows 設定環境變數"]
    B --> C["③ Codex 加入 CITS 的 HTTPS 端點"]
    C --> D["④ 列出授權專案與可用模組"]
    D --> E["⑤ 依專案查工作台、DEV、Test 或 PM"]
    E --> F["⑥ 用單號讀明細，與網站同一張單核對"]
```

**流程圖 13-1**　①～③完成個人 Token 與用戶端設定；④～⑥用實際查詢核對授權專案、可用模組及單據內容。


## 13.2 ① 申請、替換與撤銷 Token

1. 用已啟用的內部帳號或系統管理員帳號登入 CITS，在「個人設定」點 **API Token**。Token 代表登入者，各專案的可見模組仍由該專案權限決定。
2. 名稱填用途，例如「Codex－手冊示範」，期限選「90 天」。下拉也提供 30 天、365 天與永不過期。按 **建立權杖**。

![填妥用途並選好九十天](img/mcp-token-form.png)
**操作圖 13-1**　①填入方便日後辨識的權杖名稱。 ②選期限，本例 90 天。 ③按「建立權杖」。

3. 在「新權杖（只會顯示這一次）」複製完整值，存入自己的密碼管理工具。在「我的權杖」核對名稱、到期日及「有效」。頁面下方的通用 JSON 範例也含相同權杖，兩處都需遮蔽。Codex 的設定見下一節。

![建立後的一次性顯示、有效狀態與已遮蔽的 JSON 範例](img/mcp-token-created.png)
**操作圖 13-2**　①從一次性顯示區複製新權杖。 ②到「我的權杖」狀態欄核對是否有效。 ③端點範例的 Bearer 值也要遮蔽。

4. 換發時先建立新權杖，在 Codex 換值並成功執行 `list_projects`，再回到舊權杖那一列按 **撤銷**、確認並核對狀態。若疑似外洩，先撤銷。遺失明碼時需另發新權杖。

![按下撤銷並確認後的狀態](img/mcp-token-revoked.png)
**操作圖 13-3**　①撤銷後核對原權杖列顯示「已撤銷」。

以上三圖取自本機瀏覽器操作 CITS 權杖頁面範本。建立及撤銷使用示範回應，明碼位置在渲染前即替換為「已遮蔽」。

## 13.3 ②③ 在 Windows 設定 Codex

在將用來啟動 Codex 的 PowerShell 執行以下指令。提示出現時貼上剛取得的 Token 明碼。第一段只設定目前程序的環境，關閉視窗後需重新輸入。

```powershell
$secret = Read-Host 'CITS 個人 Token' -AsSecureString
$env:CITS_MCP_TOKEN = [Net.NetworkCredential]::new('', $secret).Password
$endpoint = '{{APP_URL}}/mcp'
codex mcp add cits --url $endpoint --bearer-token-env-var CITS_MCP_TOKEN
codex mcp get cits
```

在同一視窗執行 `codex`。若要從開始功能表啟動桌面版，可在 Windows「編輯您帳戶的環境變數」新增使用者變數 `CITS_MCP_TOKEN`，值填個人 Token；完全結束桌面版後重新開啟。此做法會將值保存在使用者環境，後續換發也要更新該處。

![在獨立設定目錄執行 Codex CLI 後的實際輸出](img/mcp-codex.png)
**操作圖 13-4**　①核對傳輸方式為 streamable_http。 ②核對權杖變數名為 CITS_MCP_TOKEN，再開新的 Codex 對話。

圖中 `enabled: true`、`streamable_http`、端點及環境變數名稱表示設定已寫入。也可以手動編輯使用者的 `.codex/config.toml`；同名區段只保留一份。與上面指令等效的內容如下。

```toml
[mcp_servers.cits]
url = "{{APP_URL}}/mcp"
bearer_token_env_var = "CITS_MCP_TOKEN"
```

## 13.4 ④ 第一次驗證連線

開啟新的 Codex 對話，輸入「請實際呼叫 CITS 的 list_projects，只列我可用的專案代碼和模組」。成功時每筆含 `code`、`name`、`modules`。從回應挑一個含 `workbench` 的案，再問「查這個專案的我的待辦第 1 頁，列出單號和標題」。將結果與網站切到同案後的「我的待辦」核對。這一步可發現端點雖已登錄、Token 卻未傳入的問題。

![以既有連線逐一呼叫八個工具的結果摘要，省略單據及人員資料](img/mcp-queries.png)
**操作圖 13-5**　①先用 list_projects 找自己的專案與模組。 ②逐列核對工具是否成功，並查看回應欄位。

圖中是本次已驗證連線的查詢摘要。清單與明細均使用授權測試專案；表格只顯示工具名稱、執行狀態與部分回應欄位。

## 13.5 ⑤⑥ 八個工具的使用範例

以下 JSON 是各工具的呼叫參數。在 Codex 可直接說「用工具名稱搭配這組參數查詢」。把 `CITSTest` 換成自己取得的 `code`，明細單號應從同專案的清單選取。MCP 的業務查詢涵蓋內部問題單。角色與專案會影響結果和能呼叫的模組。

### 1. list_projects｜我能查哪些案？

```json
{}
```

取得專案代碼與模組。例：若某案的 `modules` 有 `dev`，可接著查 DEV 清單與明細；沒有 `pm` 時就略過該案的 PM 工具。

### 2. get_my_workbench｜我的待辦、團隊、排程與追蹤

```json
{"project":"CITSTest","tab":"todo","page":1}
```

讀 `rows` 看本頁項目，`counts` 看各頁籤數量。把 `tab` 換成 `schedule` 查我的排程、`team` 查團隊待處理、`watch` 查我的追蹤。從第 1 頁讀到 `last_page`。

### 3. dev_list_work｜找我負責的開發工作

```json
{"project":"CITSTest","tab":"active","mine":true,"page":1}
```

`active` 是待開發與進行中。查排程用 `schedule`，查全部用 `all`，查結案收尾用 `close`。可加 `overdue:true` 篩逾期、用 `q` 搜單號或標題。從 `rows` 選一張內部單。

### 4. dev_get_work｜讀開發資料交給 Agent

```json
{"project":"CITSTest","issue_no":"Test-I2026-0009"}
```

先對 `issue_no`、`title`，再讀 `development_brief`。有資料時核對狀態、版本、待釐清問題、驗收案例與參考資料；值為 `null` 表示這張單尚無開發資料。

### 5. test_list_work｜找測試與上線工作

```json
{"project":"CITSTest","tab":"active","page":1}
```

在 `rows` 看當頁測試工作。查退回或新發現用 `bounced`；查結案收尾用 `close`。要縮小清單時，可用 `mine`、`q` 或回應 `status_options` 提供的狀態代碼。

### 6. test_get_work｜測試前核對單筆明細

```json
{"project":"CITSTest","issue_no":"Test-I2026-0009"}
```

讀 `status_label` 確認目前狀態，`test_scheduled_at` 核對安排日期，搭配 `content`、`attachments` 與 `events` 找測試依據。日期為空時記作「尚未排定」。

### 7. pm_list_issues｜PM 找問題與結案收尾

```json
{"project":"CITSTest","tab":"issues","q":"Test-I2026-0009","page":1}
```

該案內部 PM 可依單號或標題找單。改成 `close` 可查結案收尾；`mine:true` 在收尾頁表示我待確認。依頁籤搭配 `status`、`stage`、`origin`、`provenance`、`tags` 或 `sort`，可用選項以回應為準。

### 8. pm_get_issue｜PM 追查單筆進度

```json
{"project":"CITSTest","issue_no":"Test-I2026-0009"}
```

讀 `assignee_dev`、`assignee_test`、`current_due` 確認負責人與交期，再核對 `blockers`、`events`、`close_tasks`。回報時附專案代碼及單號，讓 PM 能回網站核對。

## 13.6 兩個可以直接交給 Codex 的任務

**每天查工作。** 輸入「先列出我的專案，逐案讀工作台的 todo 與 schedule，讀到最後一頁。以台北今天的日期，按專案列逾期、今天與其他待辦，保留無日期項目，附單號。團隊待處理另列；哪個專案查詢失敗也列出來。」同單同時出現在待辦與排程時，以專案加單號合併並保留兩項來源；查詢成功且零筆才記「無項目」。

**接第 5.9 節的示範單。** 輸入「用 dev_get_work 讀取指定專案的 MES-I2026-0059。我交付的是可交付 Agent 第 3 版。先回報 state、revision、Q1 的答案與來源，以及 A1 的操作和預期；若版本已變，列出差異。」此處沿用手冊假設案例。應先確認 `ready` 且版本為 3，再依 A1 測試同一報工識別碼重送，交回成功筆數與累計量。欄位填法見[第 5 章 DEV 開發管理](05-dev.md)。

## 13.7 管理員部署與驗證

1. **備份與準備。** 記錄目前發布版本，備份主機實際的應用程式、公開檔及環境設定。盤點仍呼叫舊工具的用戶端。MCP 2.0 切換本身無須資料庫遷移。
2. **設定唯讀帳號。** 在 cPanel「Manage My Databases」將專用資料庫帳號加入現有 CITS 資料庫，只勾 SELECT。回到該資料庫的 Privileged Users 複查。於主機私有的 `~/app/mescits/.env` 設定 `MCP_DB_USERNAME` 與 `MCP_DB_PASSWORD`，保留網頁原有帳號。以唯讀帳號在同一資料庫執行 `SELECT 1 FROM projects LIMIT 1`；能執行且權限頁僅有 SELECT 即可。
3. **發布應用。** 依專案發布流程執行 `python deploy/build.py`，將產出的應用套件部署至 `~/app/mescits`、公開檔部署至 `~/public_html/mescits`，保留正式環境設定與 APP_KEY。若使用 Laravel 設定快取，重新載入。確認 PHP 可寫入限流用的檔案快取，HTTPS 可抵達站台的 `/mescits/mcp`。
4. **驗證協定。** 用支援 Streamable HTTP 的 MCP 用戶端連到端點。先不帶 Token 送 POST，預期 HTTP 401。設定 Bearer 後重連，觀察 `initialize` 成功、伺服器識別為 CITS，接著 `tools/list` 應列出 13.5 的八個名稱。舊工具 `list_issues`、`get_issue`、`list_tickets` 應已退場。
5. **驗證權限與資料。** 用測試成員的 Token 呼叫 `list_projects`，再用列出的代碼呼叫 `get_my_workbench`。與同帳號同專案的網站比對。在另一組不同權限的測試帳號重做，核對授權案、模組及拒絕結果。已撤銷的測試權杖應回 401。驗收記錄保留版本、工具名稱、狀態及時間，遮蔽憑證。
6. **回退。** 若唯讀隔離或權限不符，先停用 MCP 入口，再依備份還原對應程式與公開檔。舊版可能重新開放客戶單查詢；重新對外前要確認工具清單與可見範圍。

## 13.8 依畫面或回應排查

| 現象 | 核對與處理 |
|---|---|
| Codex 找不到 cits | 在同一使用者環境執行 `codex mcp get cits`，核對名稱、HTTPS 端點及變數名，重開 Codex 對話。 |
| HTTP 401 | 檢查啟動 Codex 的程序能否讀到變數。PowerShell 可用 `[bool]$env:CITS_MCP_TOKEN` 只顯示真假。回網站核對是否到期或已撤銷。 |
| HTTP 404 或傳回登入頁 HTML | 從權杖頁複製「MCP 端點」，保留站台子目錄與結尾的 `/mcp`。 |
| HTTP 429 | 依 Retry-After 等候後再試。避免平行重試同一頁；連續驗證失敗先檢查權杖。 |
| HTTP 503 且提示唯讀連線尚未設定 | 管理員檢查專用資料庫帳號是否已載入且不同於網頁帳號，再核對設定快取。 |
| 已連線，工具回報無權限或找不到單 | 用同一 Token 重查 `list_projects` 與 `modules`，核對專案、角色、內部單號。 |
| 清單為空或資料欄位為 null | 確認頁籤與篩選，回第 1 頁看 `total`。單筆欄位空值表示尚無該項資料。 |

