# NOW Mailer

NOW Mailer 是 WordPress 的自架式電子報與 CRM 外掛。你可以在自己的網站管理訂閱名單、寄送電子報，並安排後續信件。聯絡人與活動紀錄會儲存在自己的 WordPress 資料庫。

## 可以用 NOW Mailer 做什麼

- **整理聯絡人**：用名單、標籤和分眾找出適合寄送的對象。可匯入 CSV，也能記錄備註、自訂欄位和訂閱狀態。
- **寄送電子報**：用區塊編輯器或自訂 HTML 編寫郵件。可以預覽、寄測試信、設定排程與定期寄送。
- **安排後續信件**：建立訂閱表單、設定雙重確認，或依聯絡人與訂單事件啟動自動化流程。
- **接上 WooCommerce**：同步訂單與聯絡人。啟用購物車提醒後，可讓顧客從有期限的連結還原購物車。
- **串接其他工具**：用 Webhook 交換資料、接收 Amazon SES 寄送通知，或透過 MCP 連接 AI 工具。

## 安裝與開始使用

1. 在 WordPress 後台的 **外掛 → 安裝外掛** 搜尋 **NOW Mailer**，安裝後啟用。也可從官方外掛頁下載。 [NOW Mailer 外掛頁](https://wordpress.org/plugins/now-mailer/)
2. 從 **NOW Mailer → 聯絡人** 新增聯絡人，或匯入現有的 CSV 名單。
3. 到 **電子報** 建立草稿、選擇收件人並預覽。先設定站台的郵件服務，再開啟實際寄送。

需要 WordPress 6.7、PHP 8.3 或更新版本。訂單與購物車功能需要 WooCommerce 8.0 或更新版本。

首次啟用時，實際寄送、訂單同步、新顧客自動訂閱、購物車擷取、郵件追蹤和 MCP 都是關閉的。想先確認流程，可以在寄送設定選擇 **本機測試**，只留下寄送紀錄。

## 連接 AI 工具

前往 **NOW Mailer → AI 工具連線**。站台須支援 WordPress Abilities API，並安裝 MCP Adapter 0.5.0 或更新版本。啟用後可沿用現有的 WordPress MCP 連線，也可使用畫面上的 NOW Mailer 專用網址。預設為唯讀。 [連線方式與工具說明](docs/mcp.md)

## 資料與隱私

停用或移除外掛會保留 CRM 資料。NOW Mailer 不向開發者回傳聯絡人或使用統計。郵件服務、Webhook、Amazon SES 和 AI 工具都由站台管理者設定。啟用購物車擷取後，可能在顧客送出訂單前記錄結帳信箱和購物車內容。 [資料與外部服務說明](readme.txt)

## 開發、建置與支援

- 從原始碼建置時，依序執行 `npm ci`、`npm run build `和 `bash bin/build-zip.sh`。安裝用 ZIP 會放在 `dist/`。
- 從 FluentCRM 搬移資料，或補同步舊訂單，請見 [維運與匯入手冊](docs/operations.md)。測試環境與建置檢查請見 [測試指南](docs/testing.md)。
- 回報問題時請附上外掛和站台版本、重現步驟與預期結果。 [支援論壇](https://wordpress.org/support/plugin/now-mailer/) · [GitHub Issues](https://github.com/bboyfan/now-mailer-plugin/issues) · [私密漏洞回報](https://github.com/bboyfan/now-mailer-plugin/security/advisories/new)

NOW Mailer 採 GPL-2.0-or-later 授權。 [授權條款](LICENSE)
