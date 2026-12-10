# 自動化、序列、電子報範本優化計畫

這份計畫接在電子報列表改版之後。目的不是補齊 FluentCRM 全功能，而是讓日常營運流程
（歡迎信、挽回、分眾培育、重複使用的版型）在 NOW 內完成，且不破壞既有資料與寄送邊界。

## 1. 實作前基線

- NOW Mailer `1.2.2`（核對基線 `8bab696`）。電子報四步工作區（內容 → 主旨與設定 → 收件人 →
  檢查與寄送）、定期寄送、寄送前檢查、範本挑選、寄送紀錄、視覺化條件、執行取消／重試、
  共用進階篩選與訂單狀態觸發已可用。
- 對照版本：本機 FluentCRM Core + Pro `3.3.1`。以下對照來自唯讀原始碼；不是瀏覽器驗收。NOW 不引用其程式或資產。

| 區域 | NOW 現況 | FluentCRM 對照 | 主要落差 |
|---|---|---|---|
| 自動化 | 13 個觸發器（含 `order_status_changed`）、7 種步驟；14 個資料動作（含更新欄位、筆記、取消序列、HTTP、優惠券、訂單備註）；條件使用共用 `AdvancedFilters` 目錄；訂單 trigger 另有當次訂單商品／分類／from-to 狀態條件；執行紀錄可取消／重試 | 觸發器與動作以 filter 擴充；條件、A/B、benchmark 有視覺化步驟；訂閱者紀錄可強制推進、取消、篩選 | 條件難以建立、無法測試、執行紀錄不可操作 |
| 序列 | 只有「延遲＋Email」線性步驟，最多 20 步；延遲以秒輸入；受眾手動分批加入；完成後不可重入（可設定允許重入） | 每封 Email 有延遲單位、寄送視窗、逐封統計；可從自動化加入序列 | 單位不直覺、內容重複貼上、加入受眾仍偏手動 |
| 範本 | `nowcrm_template` CPT；Gutenberg／Raw HTML；已發佈範本可供新電子報套用；沒有分類、使用狀態或測試寄送 | 內建／遠端範本庫、預設電子報範本、全域樣式；範本可用於電子報 | 範本只服務電子報；自動化與序列各自貼內容 |

## 2. 固定原則

- 流程參考 FluentCRM，資料與權限用 NOW 契約；視覺依 [專案設計基準](design-system.md)（Contacts 列表與詳情基準），不依賴外部檔案。
- 所有變更走 admin-post＋capability＋nonce；寄送只建立 `email_jobs`，由 Queue 重驗
  `subscribed` 與 suppression。`wp_mail()` 成功不等於送達。
- 範本套用是**複製當下內容**，不是即時連動；已排入佇列或已送出的郵件不受範本修改影響。
- 一次只交付一個切片；先給可手動驗收的畫面與結果，再談下一個。
- 不在本計畫內：SMS／WhatsApp、Company UI、視覺化拖拉編輯器、遠端範本庫、MCP／Abilities。

## 3. 優先順序

先做共用內容，再做自動化的操作控制，最後補序列的營運效率。理由：範本共用可同時減少
三個編輯器的重複貼上；自動化條件是目前最大的操作障礙；序列現有線性模型已接近 Fluent
的 Email Sequence，不需要先加分支。

### 階段 A：電子報範本（P0）

| 切片 | 使用者結果 | 改動 | 主要 owner | 驗收 |
|---|---|---|---|---|
| A1 範本可套用到自動化與序列 | 在 Email 步驟選已發佈範本，主旨、Preheader、內容一次填入，仍可再編輯 | 兩個編輯器的步驟表單加範本選單與「套用」；沿用 `TemplateRepository::published()`；套用即複製，不存 live 參照 | `Admin/AutomationEditorPage.php`、`Admin/SequenceEditorPage.php`、`Templates/TemplateRepository.php` | 選範本後欄位變更、儲存後重載仍在；佇列使用當時內容 |
| A2 範本編輯器不離頁 | 在範本頁直接編輯 Gutenberg 正文，並可預覽 | 用同源 iframe 內嵌 `ContentEditorPage`（`embed=1`）；HTML 模式維持 textarea | `Admin/TemplatePage.php`、`Admin/ContentEditorPage.php` | 切換模式不遺失草稿；預覽顯示主旨與正文 |
| A3 範本寄送測試 | 把測試信排入佇列，確認版面 | `WorkflowEmail` 以當下內容建立 `test` job 快照，沿用 Queue；本機要求 `capture` | `Admin/WorkflowEmail.php`、`Email/Queue.php` | 測試信進寄送紀錄；未設定寄件者時顯示錯誤 |

範本刪除維持「已建立的電子報與步驟內容不受影響」，不新增使用次數查詢，避免把複製語義
誤導成參照。

### 階段 B：自動化（P0–P1）

| 切片 | 使用者結果 | 改動 | 主要 owner | 驗收 |
|---|---|---|---|---|
| B1 條件步驟表單化 | 用下拉與值輸入建立條件，不需要懂 JSON | 以 `AdvancedFilters` 欄位目錄渲染 provider／field／operator／value 列；觸發前條件與條件步驟共用同一個 builder；條件步驟保留「進階 JSON」檢視，觸發前條件只留隱藏序列化欄位；伺服器仍用同一驗證 | `Admin/AutomationEditorPage.php`、`Automation/ConditionEvaluator.php`、`Contacts/AdvancedFilters.php` | 建立「狀態＝已訂閱」條件後，符合與不符合各走正確分支；觸發前條件可視覺化編輯、回讀與儲存；非法組合有 inline 錯誤且保留草稿 |
| B2 Email 步驟預覽與測試 | 寄送前看到實際郵件，並可寄給自己 | 以範例聯絡人渲染 `EmailRenderer`；測試寄送建 `test` job | `AutomationEditorPage.php`、`Automation/ActionExecutor.php` | 預覽含主旨、Preheader、頁尾；測試不建立使用者執行紀錄 |
| B3 執行紀錄可操作 | 找出卡住的執行並取消或重試 | 篩選狀態／聯絡人；單筆取消；失敗步驟重試（沿用冪等鍵） | `Admin/AutomationRunsPage.php`、`Automation/Engine.php`、`Automation/RunRepository.php` | 取消後不再推進；重試不重複執行已完成步驟 |
| B4 列表搜尋與分頁 | 自動化變多後仍能定位 | 沿用電子報列表的狀態頁籤、標題搜尋與分頁 | `Admin/AutomationListPage.php` | 篩選、筆數與分頁一致；空狀態可清除 |
| B5 目標逾時 | 目標步驟不會永久停在等待 | 目標可設「必經／選用」與逾時後分支；引擎時間到續行 | `Automation/AutomationRepository.php`、`Automation/Engine.php` | 逾時後走指定分支；舊資料預設維持等待 |
| B6 A/B 結果摘要 | 看出哪個分支有效 | 分流步驟顯示各分支進入數與完成數，不新增自動選贏家 | `Admin/AutomationRunsPage.php`、`Automation/RunRepository.php` | 數字與步驟事件一致；未選贏家不改流程 |

B5、B6 屬於引擎與資料語義變更，放在 B1–B4 之後，避免與條件編輯同時改動。

### 階段 C：序列（P1）

| 切片 | 使用者結果 | 改動 | 主要 owner | 驗收 |
|---|---|---|---|---|
| C1 延遲單位 | 用「2 天後」「3 小時後」設定，不必換算秒數 | 表單加單位選單與累計時間預覽；仍存 `delay_seconds`，既有資料不變 | `Admin/SequenceEditorPage.php`、`Sequences/SequenceRepository.php` | 1 天存為 86400；排序與既有序列一致 |
| C2 步驟套用範本與測試 | 序列信件不必重貼內容，寄送前可預覽與測試 | 依賴 A1；步驟加預覽與測試寄送 | `Admin/SequenceEditorPage.php`、`Sequences/Engine.php` | 佇列內容為套用當下快照；測試不影響 tracker |
| C3 自動化加入序列 | 訂單完成或加入名單後自動進入培育序列 | 新增自動化動作 `add_to_sequence`；建立 tracker 時沿用既有的訂閱與抑制檢查 | `Automation/ActionRegistry.php`、`Automation/ActionExecutor.php`、`Sequences/Engine.php` | 重複加入不建立第二個 active tracker；未訂閱者略過 |
| C4 每步寄送統計 | 看出哪一封被打開、點擊 | 由 `email_jobs`／事件聚合到 tracker 步驟 | `Admin/SequenceRunsPage.php`、`Email/Tracking.php` | 數字與寄送紀錄一致；測試信不計入 |

C2 之後才考慮寄送視窗；寄送視窗會影響排程與時區，先不與內容改版混在一起。

## 4. 本輪任務卡

| 任務／入口 | FluentCRM 3.3.1 操作參照 | NOW 的成功、取消與失敗結果 |
|---|---|---|
| A：電子報範本及兩種 Email 步驟 | `EditTemplate.js` 的編輯、預覽、測試寄送流程；各 Email 編輯器的內容入口 | 用已發佈範本填入當前步驟，之後可再編輯。取消不覆寫；預覽不儲存，測試只寄給自己並沿用佇列與抑制規則。 |
| B：自動化編輯與執行紀錄 | `Funnels.js`、`FunnelController` 及 Pro `FunnelCondition` 的條件、紀錄與狀態操作；`FunnelEditor` 的摘要卡、右側抽屜與分類新增選單 | 詳情頁是摘要卡＋右側抽屜，新增步驟走分類 picker，儲存才寫入。用欄位、運算子和值建立條件，仍可切到 JSON。失敗的條件不儲存；取消或重試只作用於指定紀錄。目標未設定逾時時維持原行為。標頭啟用會先存目前編輯再轉 active；暫停不存未存編輯。 |
| C：序列編輯與追蹤 | `EditEmail.js`、`SequenceMailController` 的延遲單位與逐封郵件操作；Pro `AddEmailSequenceAction` | 延遲保留從加入時起算的語義；自動化只加入當前符合資格的聯絡人。預覽不加入受眾，測試信不計入每步統計。 |
| 側欄與四個列表 | `AdminMenu` 把序列、範本、寄送活動歸到 Emails；自動化獨立。`Campaigns.js`、`Templates.js`、`AllSequences.js`、`Funnels.js` 都在勾選後提供批次操作。 | 延續 Contacts 的密度、狀態提示及選取列。取消確認不變更資料；操作後保留有效的搜尋、狀態及分頁範圍。 |

### 批次功能對照

| 列表 | FluentCRM 實際提供的操作 | NOW 採用的範圍 |
|---|---|---|
| 電子報 | 對指定 ID 套用電子報標籤或永久刪除 | 批次只移動勾選項目到回收桶；逐筆與批次都不移除排程中、寄送中或已暫停的電子報。NOW 不把聯絡人標籤當成電子報標籤。 |
| 自動化 | 對指定 ID 切換草稿／發佈、套用自動化標籤、永久刪除 | 批次沿用 NOW 的草稿／啟用／暫停及刪除；不新增標籤分類。 |
| 序列 | 對指定 ID 確認刪除；後端清除關聯郵件與追蹤 | 只刪除勾選序列；清理由 NOW 現有序列生命週期負責，不加入受眾。 |
| 範本 | 刪除已選範本；全選本頁後可另選符合搜尋的範本 | 明確區分本頁與符合目前搜尋／狀態的範本；仍受每次上限及逐筆刪除權限限制。 |

驗收從四個本機列表進入，另核對取消套用、取消批次刪除、無結果及最後一頁被刪空。程式驗證使用
隔離資料庫和 `capture` transport，不開瀏覽器、不寄出真實信件，也不修改既有聯絡人。

## 5. 風險與已定決策

- **步驟快照**：佇列時冷凍內容。修改序列步驟只影響之後排入的郵件；已在佇列的照原內容寄出。
- **暫停語義**：暫停只停止排入新步驟，不撤回已排入佇列的信。若要做「暫停即停送」，需在
  Queue 增加序列層檢查，應獨立成切片。
- **目標逾時**：既有目標仍永久等待；必經目標可設定逾時分支，選用目標不阻擋流程。NOW 不從後續目標事件倒跳，也不另外啟動執行。
- **序列追蹤**：預設關閉。只有啟用後新排入且寄送時仍啟用的序列郵件會加上開信／點擊追蹤；
  舊佇列不補追蹤，測試信排除在統計外。
- **條件 JSON**：保留為「條件步驟」的進階檢視入口，不刪除既有資料格式；觸發前條件改用同一個視覺化 builder，只保留隱藏的序列化欄位。兩者都產生同一份計畫結構。
- **範本複製**：不建立 live 參照，因此不做「範本修改同步到既有郵件」。
- **自動化詳情工作區**：沿用 Fluent 的摘要卡＋抽屜＋分類 picker，但**明確儲存**，不做逐次
  自動存檔；步驟只在送出表單時重寫，避免日常編輯重排 ordinal 影響既有執行。抽屜移動同一個
  步驟 body（不 clone），分支與巢狀條件仍可序列化。等待與目標逾時只在畫面換算單位，資料仍是
  `delay_seconds`／`timeout_seconds`。不加 sticky note（automations 沒有 notes 欄位，本切片
  不加 migration）、不加自動化標籤、不做 Pro A/B 報告；A/B 只沿用執行紀錄的分支統計。
