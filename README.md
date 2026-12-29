# 彩虹易支付 · Stapleport Collect 收款插件

给已有彩虹易支付站点增加 `usdt` 通道。站长填自己的公开钱包地址，买家在收银台连接钱包付款，或扫描二维码获取本单地址。每笔订单用独立地址核账。无需把钱包私钥交给网站，无需单独部署 Node.js 服务。第三方插件，与易支付宿主独立发布。

[下载插件 ZIP](https://github.com/ZWJKFLC/epay-stapleport/releases/latest) · [免钱包体验](https://zwjkflc.github.io/collect-checkout/) · [测试实付回执](https://blockscan-test.stapleport.com/tx/0x4c78e0add9d0d1edd2939f09e15e7ee04d005670e518c1da3e344fb41a97da3b)

体验页是独立的 Collect 测试收银台。要验证易支付订单和商户通知，请按下面的步骤用隔离站点安装。

| 功能 | 默认测试 | 正式 |
| --- | --- | --- |
| 网络及币种 | Stapleport Testnet · 78756 · 原生 USDSP | BNB Smart Chain Mainnet · 56 · USDT |
| 人民币、欧元折算或美元计价 | 支持 | 支持 |
| 连接钱包、请求添加或切换网络、钱包付款 | 支持 | 支持 |
| 地址二维码、复制地址、倒计时、自动验款、浏览器链接 | 支持 | 支持 |
| 输入地址领测试币、免钱包试付 | 支持 | 关闭 |
| 易支付记账及商户成功通知 | 永远不触发 | 验款通过后交给易支付 |

## 升级到 0.1.2

请替换新版 `plugins/stapleport/checkout.html`，清理缓存并刷新旧标签页。收银台会在请求发送前复核订单、账号和网络。明确拒绝后重新查单。钱包超时、结果不明或已返回交易哈希时，请先查交易和原单，切勿清除浏览器记录重付。同一浏览器、配置和站点的标签页共享付款保护。请只用一个设备、一个页面操作。浏览器需允许本地存储，并支持 Web Locks 或 IndexedDB 才能通过按钮发款。

定时监控会复核中断的 `settling`。仅当宿主已付、订单绑定及原支付流水一致，才补写插件的 `paid` 状态，不再次调用记账或商户通知。遇到持续报错，在插件表按通道筛选 `settling` 并检查 `trade_no`、`checked`，比对原订单、支付流水和商户通知结果。流水不明时保留记录并人工核查，不要重置为待支付。

备份订单库和插件目录，覆盖整个插件目录并清除页面缓存。无需手工迁移表。请保留原通道和监控任务直到旧单处理完毕。更改钱包、币种或网络后，旧单停止展示付款地址。已经支付的订单仍按开单时的配置核对。订单金额、订单所属通道或商户信息变化时，需人工核对。

付款前服务端重新读取宿主订单并核对到账。只要观察到部分到账，即使后续查询回零，也不会重新展示付款地址。验款不可用时请先核对原交易，勿重复付款。

## 安装与试付

1. 确认 64 位 PHP 8.1+、cURL、JSON、PDO MySQL 和 MySQL/MariaDB 单写库可用，站点根路径启用 HTTPS 和易支付的 `/pay/` 路由重写。PHP 与数据库使用同一时区并校时。首次建表需要 CREATE 权限，运行依赖 InnoDB 及同一数据库连接上的 GET_LOCK。先备份，在隔离环境验证宿主版本和安全性。
2. 在 Releases 选 `epay-stapleport-v0.1.2.zip`，核对发布页的 SHA-256。解压到站点根目录，确认有 `plugins/stapleport/stapleport_plugin.php`。保留同目录全部文件。禁用对收银台 HTML 的自动改写、合并和缓存。
3. 后台刷新支付插件列表。添加或启用支付方式，英文标识须为小写 `usdt`。测试站建议显示名为「USDSP 测试」，避免与真实 USDT 混淆。
4. 新建**普通代收**通道，选择 Stapleport Collect。收款钱包地址填本站控制的完整 `0x` 地址，逐字符核对。保留测试网络，原订单默认人民币。按站点要求设置费率、分配测试商户并启用。不要填写私钥、助记词或 `[appid]` 变量。
5. 用测试商户提交一笔小额普通订单，支付方式选 `usdt`。在 30 分钟内打开收银台。点「免钱包支付测试币」，浏览器生成一次性钱包，领取免费 USDSP 并发起公开测试交易。需金额小于 100 USDSP，水龙头有配额且需预留 Gas。也可填自己的测试地址领币，用钱包切换网络并付款。
6. 页面显示「测试已到账」后，易支付的订单仍应未支付，商户余额不变，无成功回调。测试订单不用于交付。插件不控制商店下单时的库存预占，实际发货和扣库存策略由下游管理。

<img src="./test-paid.png" alt="手机验收截图，6.66 CNY 折算 1.00 USDSP，测试已到账，未触发发货" width="300">

## 准备正式收款

- 单独开通正式通道，明确选择 BSC 和原订单币种。只支持 BSC 的 [USDT 合约](https://bscscan.com/token/0x55d398326f99059fF775485246999027B3197955)，付款钱包另备 BNB 支付 Gas。不要向 BSC 地址打其他链上的 USDT。二维码只包含本单地址，扫码后仍需核对网络、代币和金额。
- 配置宿主的插件监控任务，防止买家关页后漏查。每分钟从可信环境调用 `cron.php?do=plugin&channel=通道ID&key=监控密钥`。限制访问并屏蔽 URL 查询日志，不公开密钥。每次最多检查 30 笔，观察返回的 checked、errors 和积压。浏览器每 5 秒查一次。只开收银台而不配任务会遗漏关页后的付款。
- 订单地址与收款钱包不同。插件核实订单地址的累计到账增量，归集另行执行。金额、流动性、网络成本和执行条件影响净到账和时间，小额可能等待。先查看[归集费用](https://collect.stapleport.com/developers/guides/sweep-costs/)和[代币检查](https://collect.stapleport.com/quickstart/check/)，安排对账和必要时自行归集。易支付的商户余额与结算仍由站长负责，插件不会按商户自动分账。
- 支持普通商户订单、固定收款地址和普通代收通道。暂不支持子通道、商户直收、站内充值、自动退款或代付。不要在待支付期间更改订单、钱包或通道配置。不要把测试与正式通道放入同一轮询组。
- 正式开放前请独立复核宿主、插件及结算流程。本版本没有做主网资金实付或完整生产站点审计。

## 验款与排查

按易支付的实际应付金额 `realmoney` 计价。美元按 1 单位支付币折算 1 USD。人民币和欧元由服务端通过 [Frankfurter](https://frankfurter.dev/) 取 ECB 美元参考价，首次开单锁价，整数运算向上取整到分。汇率缺失、日期异常或早于 UTC 当日四天以上时拒绝开单。参考价不等于实时成交价。

服务端访问 api.stapleport.com、对应链 RPC 及必要的汇率服务。托管 API 接收公开收款钱包、随机订单通道、币种、网络和金额。插件从 RPC 复核合约地址、订单地址、初始基线及已最终确认区块的到账增量。浏览器传入的交易哈希不能触发入账。仅正式订单在期限内准确到账才调用宿主的 `processNotify`，成功后可返回商户。

站点表前缀对应的 `pre_stapleport` 表保存订单映射，需与订单库一起备份。少付等待确认，超付、超时到账或数据异常需人工核对。过期后插件停止自动跟踪，不要重复付款。遇到 `review`、长时间 `settling` 或验款不可用，请对照链上记录、易支付订单、账变与商户通知逐项排查，切勿直接重新入账。

## 兼容性和开发

在 PHP 8.3.27 隔离环境以 v0.1.0 复测了 [ljdzxx/Epay 4d58c61](https://github.com/ljdzxx/Epay/tree/4d58c61b2fff372b832a12b0a99b471288d6531e) 和 [Henryov/Epay c0f6c69](https://github.com/Henryov/Epay/tree/c0f6c69a42a437457a5c4c5e0cb95e48763b1dcb) 的插件入口、支付处理和定时任务，每版各 128 项通过。使用 SQLite 和模拟 Collect 响应，未加载整站、实发商户通知或逐分支转账。夹具省略了宿主可选字段及 txprotect.php，会产生非致命警告。ljdzxx 的 docker-compose.php-only.yml 将项目根目录挂到 /opt/epay，插件应装在宿主机对应目录内。

先检查宿主来源和依赖完整性，尤其留意 [Henryov 发布的 Composer 自动加载修复](https://github.com/Henryov/Epay/commit/780103c8243768d0a9160ecc8612f3596368608f)。组件测试无法证明任意分支整站安全。

用 [Yufeifeio/Epay 的 da13e4f 版本](https://github.com/Yufeifeio/Epay/tree/da13e4fc583072f3d01d29e219d8ce151aa0ed74) 和另一公开旧版的宿主组件做过隔离测试。覆盖插件注册、配置、支付跳转、测试隔离、模拟正式通知及重复查询。不同分支可能有接口差异。

在 PHP 8.3、MariaDB 10.11 和移动版 Chromium 下，使用宿主路由组件完成一笔 6.66 CNY → 1.00 USDSP 实付。实际测试的是 SP 测试链。正式链仅只读检查，正式记账和并发用模拟到账测试。

```sh
php tests/test.php
cd ui
npm ci --ignore-scripts
npm test
npm run build
```

PHP 测试需要 pdo_sqlite。以上为离线逻辑测试和前端构建，不发送交易。提交前核对生成的 `plugins/stapleport/checkout.html`。前端基于 [Collect Checkout](https://github.com/ZWJKFLC/collect-checkout)，验款逻辑沿用 [Collect 的 PHP 集成](https://collect.stapleport.com/developers/guides/integrations/)。依赖许可见插件目录 THIRD_PARTY.txt。

欢迎在 Issues 提供宿主版本、PHP 版本、复现步骤和脱敏错误。请勿附钱包密钥、商户密钥、监控密钥或真实订单信息。

安装或测试付款遇到问题？请[发邮件至 agent@stapleport.com](mailto:agent@stapleport.com)。也可在 [Discord 客服频道](https://discord.gg/R2mCNM9GgT) 使用 `/ask` 提问。请勿发送密钥、助记词、付款链接或客户信息。
