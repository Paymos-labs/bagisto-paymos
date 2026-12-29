# Paymos Bagisto 2 官方支付扩展包

[English](README.md) | **简体中文** | [Русский](README.ru.md) | [Español](README.es.md) | [Deutsch](README.de.md) | [Türkçe](README.tr.md)

基于 `paymos/php-sdk` 构建的 **Bagisto 2.x**（Laravel）官方 Paymos 支付网关扩展包。

支持在 **13 条主网**接收 **4 种稳定币（`USDT`、`USDC`、`USD1`、`DAI`）** 以及 **黄金锚定代币 `XAUT`**，并支持以 **45 种法币**或受支持的加密资产计价。链上入账确认后，扩展包会向 Paymos 执行实时反向核验，自动生成 Bagisto 发票并将订单状态更新为 `processing`。

## 环境要求

- Bagisto 2.x（Laravel 10 / 11 / 12）
- PHP 8.1–8.4，启用 `curl`、`hash`、`json`、`mbstring`、`openssl` 和 `pdo` 扩展
- 使用 **HTTPS** 的商店地址（`APP_URL`）——拒绝明文 HTTP 连接
- 已注册 Paymos 账户，并在 Paymos 控制台中选中目标项目

后台与结账提示内置 6 种语言：英文（`en`）、俄文（`ru`）、德文（`de`）、西班牙文（`es`）、土耳其文（`tr`）和简体中文（`zh-Hans`）。

## 安装步骤

1. 在 Bagisto 2.x 项目中通过 Composer 安装扩展包：

   ```bash
   composer require paymos/bagisto-paymos
   ```

2. 运行数据库迁移，创建 5 张独立的 Paymos 数据表（`paymos_bagisto_settings`、`paymos_bagisto_webhook_events`、`paymos_bagisto_invoice_snapshots`、`paymos_bagisto_refund_intents`、`paymos_bagisto_refund_observations`）：

   ```bash
   php artisan migrate
   ```

3. 清理 Laravel 缓存：

   ```bash
   php artisan optimize:clear
   ```

Laravel 包自动发现会自动注册 `Paymos\Bagisto\Providers\PaymosServiceProvider`、路由、数据库迁移以及每 10 分钟执行一次的对账计划任务。

## 一键连接

1. 在 Bagisto 后台进入 **Configure → Sales → Payment Methods → Paymos**，启用支付方式，选择**模式**（`Sandbox` 沙盒或 `Live` 正式模式）并保存。
2. 在 Paymos 控制台中打开目标项目。
3. 在 Bagisto 后台打开一键连接页面（`/admin/paymos/connect`），并在 Paymos 授权页中批准当前商店。

一次授权即可原子化配置**沙盒**（Sandbox）与**正式模式**（Live）两套凭证，并自动注册该 Bagisto 商店的签名 Webhook 端点：

```text
https://<your-bagisto-store>/paymos/webhook
```

Bagisto 后台配置项仅包含 `title`、`description`、`active`、`mode`（`sandbox` / `live`）和 `sort`，不提供任何手动填写 API 密钥、API Secret、项目 ID 或 Webhook 密钥的字段。

## 密钥存储与轮换

沙盒与正式环境凭证以及临时设备授权状态均通过 **AES-256-GCM**（`AesGcmEnvelope`）加密存储于 `paymos_bagisto_settings` 表中，密钥来自 Laravel 的 `config('app.key')`。当您使用 Laravel `APP_PREVIOUS_KEYS` 轮换 `APP_KEY` 时，`CredentialStore` 会自动使用旧密钥解密已有密文，并透明地以当前新 `app.key` 重新封装。密钥绝不会输出到 HTML、日志、调试信息或 API 响应中。

## 结账、Webhook 与自动对账

- **防崩溃账单创建：** `CheckoutService` 在调用 `POST /v1/invoices` 前先持久化 `creating` 记录；若响应丢失，重试时将严格复用相同的 `external_order_id`、金额、币种、`products[]`、项目和环境。
- **安全阻断式替换（Fail-closed）：** 当订单金额、币种、模式或项目发生变化，或旧 Paymos 账单过期时，`InvoiceReplacement::close()` 会先确认旧账单已关闭，再创建新账单；若旧账单已付款、仍可支付或不可达，则阻断替换并转入人工审核。
- **签名 Webhook（`/paymos/webhook`）：** 通过 `MultiEnvironmentWebhookVerifier` 同时校验沙盒与正式环境签名（恒定时间 HMAC-SHA256、双 `v1=` 密钥轮换、300 秒重放窗口），并在 `paymos_bagisto_webhook_events` 中执行归属围栏去重（已提交重复返回 `200`，并发处理中返回 `409`，无效或过期签名返回 `401`）。
- **跨环境隔离与反向核验：** 所有终态事件与 `invoice.paid_late` 均经过 `EnvironmentGuard`（严格校验 `is_test` 与当前模式匹配；非活动环境付款仅记录幂等人工审核备注并返回 `200`，绝不入账）、`InvoiceReverseVerifier`（`GET /v1/invoices/{id}`）及 `AmountGuard` 金额币种核验。`invoice.paid_late` 仅记备注，绝不重新打开已关闭订单。
- **定时对账：** `PaymosServiceProvider` 注册了每 10 分钟运行一次的 Laravel `Schedule` 任务（600 秒限频，30 秒抖动容差），扫描过去 24 小时内最多 50 笔未付账单并同步对账处理中的退款。

## 退款管理

服务端计算金额的 `full`（全额）与 `overpayment`（`paid_over` 多付部分）退款通过 `RefundCoordinator` 与 `RefundDiscovery` 在受管理员权限与 CSRF 保护的路由（`/admin/paymos/refunds/*`）上运行：

- 任意手动收款地址、网络和自定义部分金额在发起 API 请求前即被拒绝，资金仅原路退回首笔确认入款的 `first_sender` 地址。
- 本地订单更新严格保持异步安全：退款处于 `pending`、`processing` 或 `unknown` 时绝不提前关闭或扣减 Bagisto 订单；待 Paymos 确认 `completed` 后，`full` 退款精准写入一次，`overpayment` 退款记录备注并保持订单已付款状态。
- 通过 Paymos 控制台或 API 外部发起的全额退款在写入 Bagisto 前，必须通过全部四项跨环境隔离与本地交易一致性校验。

## 运行测试

使用 `paymos/php-sdk` 运行独立测试套件（PHP 8.1–8.4）：

```bash
PAYMOS_SDK_SRC=/path/to/php-sdk/src php tests/run.php
```

## 相关链接与许可证

- [开发文档](https://paymos.io/zh-hans/docs/overview)
- [源码与问题反馈](https://github.com/Paymos-labs/bagisto-paymos)
- [更新日志](CHANGELOG.md)
- [安全策略](SECURITY.md)
- [技术支持](mailto:support@paymos.io)
- 许可证：[MIT](LICENSE) — © 2026 Paymos Labs
