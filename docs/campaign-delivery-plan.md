# NOW Mailer 電子報寄送修復計畫

此為 1.4.0 寄送引擎的歷史設計與驗收目標，實際操作請參閱 [維運文件](operations.md)。對照本機 FluentCRM Core 與 Pro 3.3.1、NOW Mailer 1.3.1 及工作區未提交的 Campaign 修改。本文依據程式碼，沒有採用正式站數據。下列時間、批量和驗收門檻都是設計值，並非實測成績。

## 決策

採用 FluentCRM 預設寄送路徑。確認寄送後立即喚醒背景工作，在同一個 PHP 請求內持續領取小批工作。快到執行上限時釋放鎖，再由背景請求接手。每分鐘排程負責補救中斷、喚醒到期工作。保留現有 WordPress 寄信服務、NOW 的工作資料表和逐封安全檢查。只有一條寄送路徑，後台、CLI、排程與背景請求共用。

先完成單執行器版本。FluentCRM 的第二執行器需要開啟實驗設定，且預設至少有 300 筆到期工作才啟動。無法從安裝版本推定過去實際啟用了它。第一版不引入並行寄送，也不要求使用者調高速率或更換 SMTP。

## 程式核對

以下參照位置以本機 plugins/fluent-crm/app 為根目錄。寄送主流程在 Core，獨立實作相同行為，不引入 Fluent 執行期依賴。

| 環節 | FluentCRM 3.3.1 | NOW 現況及決策 |
|---|---|---|
| 首次啟動 | Hooks/Handlers/Scheduler.php 的 fireSendNowRequest 以非阻塞請求喚醒寄送器，另有建立收件人工作的接續流程 | Campaign/Delivery.php 的 confirm 在交易中建立寄送工作，提交後呼叫 Queue::schedule。保留 INSERT SELECT 與確認時的收件人快照，將立即喚醒移到提交後 |
| 連續取批 | Services/Libs/Mailer/Handler.php 與 BaseHandler.php 的 processBatchEmails 預設每批 20，批間休息 10 ms，反覆取批直到空或時間到 | Email/Queue.php 的 run 每次只取一批，預設 50，process_rows 有 20 秒預算。有剩餘工作時排到 1 秒後，實際啟動仍要等排程器 |
| 時間與接續 | Handler::isSystemOk 依主機調整預設 50 秒，BaseHandler 檢查 70% 記憶體門檻。時間到後釋放鎖，callBackGround 視排程狀況接續 | 改用整輪共用的時間與記憶體上限，正常批次之間不重啟 WordPress |
| 限速 | GlobalRateLimiter.php 單執行器在記憶體安排間距，多執行器共用資料庫時槽。其預設計算有扣 3 與最低 4 的規則 | 保留 NOW 設定的每秒上限，包含 1 至 3 封的低速設定。每輪和跨批接續都不可重置限速 |
| 中斷 | BaseHandler::sendEmails 在呼叫 Mailer 前先標 sent，降低重寄但存在中斷空窗。Scheduler::resetStaleProcessingEmails 回收卡住的 processing | NOW 的 release_stale 把整批逾期 sending 都改成 unknown。改為逐封記錄交付邊界，安全回收尚未交付的工作 |
| 實際寄信 | Services/Libs/Mailer/Mailer.php 透過 wp_mail 送出 | Email/EmailDispatcher.php 同樣使用 wp_mail。保留 Message-ID、退訂標頭、追蹤、SES 關聯與回條 |

## 第一階段必做，依相依順序交付

### 1. 先處理中斷和重寄

修改 includes/Support/Schema.php、includes/Email/EmailJobRepository.php、Queue.php、EmailDispatcher.php。

- 在 email_jobs 增加可空的交付階段欄位。舊列預設 NULL，只有新版 claim 成功時才寫入 claimed。每批用全新 claim_token，維持既有 priority、available_at、id 順序與工作唯一鍵。禁止重建或清空既有佇列。
- 每封完成渲染、限速與最後一次寄送資格檢查後，在交付前以工作 ID、sending、claim_token、有效租期及 claimed 為條件，原子更新為 dispatching。只有更新正好一列才可呼叫 transport。舊執行器晚到、失鎖或寫入失敗都必須停止。網路呼叫期間不持有資料列交易鎖。
- 逐封保留寄送開關、排程時間、暫停、取消、退訂、抑制、地址變更與寄送範圍檢查。長時間執行時確認能看到另一請求剛寫入的狀態，尤其是 WordPress 物件快取。保留購物車授權邊界與自動化、序列原有重試語意。
- 正常結束前釋放未開始的工作，沿用 defer 的嘗試次數回補。過期回收與交付前更新必須互斥。回收時先核對取消、抑制及服務商回條。新版欄位有明確證據才可自動重排。

| 中斷位置或結果 | 處置 |
|---|---|
| claimed 且未開始交付 | 有效工作退回 queued，回補嘗試次數，清除舊認領及關聯。已取消或抑制者維持終態 |
| dispatching 後程序中止、wp_mail 回傳 false 或例外 | Campaign 記為 unknown，保留交付關聯，禁止自動重寄。標記後到真正呼叫前仍有極短不確定區間 |
| 舊版 sending 逾期且階段為 NULL | 沿用 unknown，不能推測尚未送出 |
| 服務商已回條或已有終態 | 不覆寫回條、不重排。測試回條早於本地結果寫入及重複回條 |
| 已確認交付前失敗 | 依既有安全重試資格、次數與退避處理，批次重試仍排除 unknown |

### 2. 改為 Fluent 式連續處理

修改 includes/Email/Queue.php、EmailJobRepository.php、includes/Campaign/Delivery.php、includes/Support/Settings.php。

1. 入口先檢查總開關並取得既有站台鎖。拿不到鎖直接退出，移除每次競爭都新增 20 秒排程的行為。建立單一執行期限，包含啟動與清理成本。
2. 背景輪次目標最多 50 秒，取主機可用剩餘時間、排程執行環境及租期中的安全上限。保留至少 5 秒清理時間及一次交付的預估時間。主機限制未知時先採 20 秒。記憶體達可用上限 70% 停止取批。不可假設能中斷已進行的 wp_mail。
3. 每輪先回收過期工作並推進到期 Campaign。批量以 20 為初始目標，既有 email_batch_size 作上限，再依剩餘時間、低速限制與近期單封耗時縮小。保留站長原設定。每批使用不同 token。
4. 同一輪內反覆取批、逐封檢查與交付、記錄結果、清除批次暫存。批間可短暫讓出 10 ms。限速時鐘放在批次外，接續時沿用下一可送時間。等待後重新檢查期限和資格。若下一封來不及，先釋放未交付列。
5. 每批重新評估優先序與取消狀態。無到期工作、無進展、資料庫錯誤、達上限或停用均有明確出口。全部延後或暫停時禁止空轉。只在必要時推進 Campaign 結案，避免每封或每小批掃描全站。
6. finally 釋放鎖後才喚醒下一輪。正常耗盡與查詢出錯要分開，錯誤不可更新成功心跳。CLI 與後台「處理一批」保留單批上限，共用相同實作。檢查 CLI --force，避免暫時打開全站寄送後帶起背景連鎖。

### 3. 首次喚醒、接續與排程保底

修改 Queue::schedule、ensure_scheduled、Delivery::confirm／transition、includes/Plugin.php 與 WorkerHealth.php。盤點自動化、購物車、手動重試與測試信的呼叫點，一律走共用喚醒入口。

- 立即寄送在交易成功提交後發出一次非阻塞站內 POST。排程、分散時段及延後重試依最早到期時間喚醒，禁止提早交付。更早工作加入時不能被較晚排程擋住。
- 背景入口只允許喚醒既有到期工作，使用短效一次性憑證、站台綁定及原子消耗。固定站內目的地、保留 TLS 驗證，不接受外部指定名單、郵件內容、寄送開關或強制參數。憑證不得出現在 URL 或日誌。
- 到時限且仍有到期工作才立即接續。每站最多一個待接續喚醒，使用可過期的原子標記。解鎖前後新增工作都要測試，不可遺失喚醒。失鎖、記憶體不足、無進展或反覆錯誤時退避。
- 保留 nowcrm_send_batch、nowcrm_email_worker 與既有 Action Scheduler 群組，無 Action Scheduler 時使用 WP-Cron。非阻塞請求送出不代表接收端已啟動，以實際心跳確認。站內連線失敗由排程接管，無流量且無系統 Cron 時明示延遲風險。移除原本每批固定重新排程的路徑。

### 4. 完成狀態與診斷

- 保留 sent 作為現行流程終態，另呈現「處理完成」「部分失敗」「有結果待確認」。分列 queued、sending、accepted、failed、unknown、suppressed、cancelled。accepted 只表示郵件系統接受，服務商送達與退信另列。保留既有報表和 API 相容性。
- WorkerHealth 與 CLI 顯示最近成功時間、最後進展、每分鐘交付量、單封交付耗時、批間和跨請求等待、接續方式及停止原因。區分沒有到期工作與有到期工作卻停滯。只留彙總，不記錄名單、正文或憑證。
- 更新 docs/operations.md、architecture.md、admin-map.md、testing.md。明確記載時間限制、排程備援、狀態語意、重試限制及停用方式。

## 驗收與發布

全部在隔離 WordPress、虛構收件人、capture 或可控制延遲與錯誤的假 transport 執行。封鎖對外寄信，無需正式站資料。先以相同環境保留舊版基準，再跑新版。另在獨立站啟用 FluentCRM 3.3.1，使用同一假 wp_mail、速率、Cron 頻率和名單規模對照，避免兩套同時消耗資源。

| 驗收情境 | 必須通過 |
|---|---|
| 0、1、20、21、50、51、7,500 筆 | 有預算時同請求跨批，沒有逐批等待 Cron。正常批次交付次數與合格唯一工作數一致，無重複、無遺失 |
| 7,500 筆、每封固定 100 ms、每秒上限 5 | 以第一封至最後一封計算，理論約 25 分鐘。正常接續環境目標至少 4.5 封／秒，三次中位數與相同有效速率的 Fluent 比較，落後超過 10% 需查明後再發布。另列確認至首封時間 |
| 每秒 1、3、15，慢速交付、時間不足、低記憶體 | 跨批與接續仍守上限，無緊密重試、無額外扣次、無超量領取 |
| 雙重喚醒、強制中止、鎖失效、回條亂序 | 用兩個獨立 PHP 程序驗證同一工作只會由一方交付。分別在領取後、交付標記後、服務商接受後寫回前中止，逐列核對復原表 |
| 回送被擋、沒有 Action Scheduler、重複事件、未來排程 | 在可用的下一輪排程恢復，不早寄，不堆疊任務。暫停後停止新交付，恢復時只處理剩餘工作 |
| 寄送中退訂、換信箱、取消、A/B、分時、定期、購物車與自動化混跑 | 保留凍結內容、收件人安全檢查與原優先序。已交付工作不再寄，未交付工作遵守最新資格 |
| 舊版升級及降級 | 既有工作 ID、排程、回條、退訂與統計均保留。舊 sending 不誤判為可安全重寄 |

補強 EmailQueueTest、EmailJobRepositoryTest、WorkerHealthTest、CampaignTest、RecurringCampaignTest、SesTest。新增跨程序及站內接續整合測試，不能只用單程序 mock。最後跑 classic 與 HPOS 全套、打包檢查及隔離站升級演練。效能測試記錄環境與每次結果，不以理論值替代驗收。

發布前暫停新領取，等待在途交付結束，先完成相容性欄位升級再開新版處理器。若發生重複交付、提前寄出、限速失效、未知量異常或無進展，立即停止新領取和接續，保留工作及回條，核對在途狀態後回退程式。不得重建整封電子報或把 unknown 全部改回 queued。

## 後續選配

若單執行器對照仍顯示交付延遲限制吞吐量，再獨立評估 FluentCRM MultiThreadHandler 的第二執行器。前置條件是跨程序共用速率、獨立執行鎖、原子領取、防止過期持有者交付、兩程序故障測試及一鍵退回單執行器。共用限速失效時降回單執行器或暫停。不得以移除全域鎖直接開啟並行。
