# 10.7.5 旧等级独立库 fixture

`tests/native_fixture_prepare.php` 只可在本任务隔离站执行。安装根必须是 `/dev/shm/006idc-public-v10-remediation-20261210/10.7.5`，HTTP 固定为 `127.0.0.1:18995`，MySQL 固定为 `127.0.0.1:18996/v10_public_legacy_fixture`，表前缀固定 `idcsmart_`。先将该安装实例的应用配置切到独立库、隔离缓存，安装启用本候选和官方提现插件，并通过官方入口创建一个**仅本任务使用**的客户及商品 ID 3。脚本不会连接生产、读取现有真实客户或打印 JWT、数据库密码、收款资料和密文。原生通知只走本任务专属队列与合成 SMTP。

执行端设置：

- `ROOT`：上述精确安装根。
- `LEGACY_TEST_DSN`：`mysql:host=127.0.0.1;port=18996;dbname=v10_public_legacy_fixture;charset=utf8mb4`。
- `LEGACY_TEST_DB_USER`、`LEGACY_TEST_DB_PASSWORD`：仅独立库账号。
- `LEGACY_TEST_CLIENT_ID`、`LEGACY_TEST_CLIENT_JWT`：同一个合成客户及其原生客户登录 JWT。
- `LEGACY_TEST_ADMIN_JWT`：隔离站管理员 JWT；可选 `LEGACY_TEST_ADMIN_PREFIX`，默认 `admin`。
- `LEGACY_TEST_RUN_TAG`：本次唯一 16 至 32 位英数、下划线或短横标记。用于本地提现请求键和合成账本流水；不要复用其他任务标记。
- 可选 `LEGACY_TEST_OFFICIAL_METHOD_ID`：已由官方后台创建、且从 `GET /{DIR_ADMIN}/v1/withdraw/method` 回读的准确 ID。已有官方方式时必须提供；官方方式表为空时脚本通过官方后台 `POST /withdraw/method` 创建一项，再由列表新增 ID 确认，不按名称或列表顺序猜。
- 可选 `LEGACY_TEST_LEVEL_ID`：已存在、启用且与该合成客户隔离的人工等级 ID；未设置时脚本通过本插件管理员 API 建立测试等级。

运行 `php tests/native_fixture_prepare.php --prepare`。脚本只在该客户没有权益流水、本地提现或本来源官方单时，向**插件自己的**账户和流水表写入一笔标明 fixture 的历史合成权益 430.00。它逐次核算账户 `withdrawable + withdraw_frozen` 与追加式流水累计相等。客户收款方式由本人 HTTP 调用插件保存，因此密文由插件实际使用的 `aes_password_encode` 生成。四笔本人 HTTP 提现分别为：到期待提交 100.00、待模拟未知结果 100.00、无官方候选且已等满 10 分钟的 110.00、尚未满 10 分钟的 120.00；仅在插件自己的提现表回填冻结期已到的历史时间。

未知结果样本先由本人 `POST /console/v1/client_level/withdrawal/:id/submit-official` 真正调用官方模型，脚本通过本人官方列表和独立库只读核对**唯一**新增官方单及其客户、来源、方式、金额、合成收款资料。随后只把该笔**插件自己的**提现行改回 `submitting/official_withdraw_id=0`，模拟原生事务已提交而插件绑定响应丢失；不改、不重建官方单，也不冒充官方 `POST /console/v1/withdraw`，因为该接口会强制使用余额 `credit` 来源。脚本同样在插件自有表准备一笔可解锁和一笔尚不可解锁的受控待核行。管理员 API 另设置已到期人工等级和商品 3 返利开关。

脚本输出客户、方式、等级、本地申请和原生单的**业务 ID** 与冻结金额，不输出收款资料。若中途失败，运行 `php tests/native_fixture_prepare.php --inspect` 只读查看本运行标记的本地状态和官方 ID；不要直接重复 `--prepare`，先核已有结果。财务 fixture 留在独立库供前后核对，不自动清理。

将输出映射给现有真实验收脚本：`testWithdrawId=pending_id`、`testUnknownWithdrawId=unknown_id`、`testUnknownOfficialId=unknown_official_id`、`testOfficialMethodId=official_method_id`；另设置 `testDSN` 为同一独立库、`testDBPrefix=idcsmart_`、`testBaseUrl=http://127.0.0.1:18995`、`testClientId`、`testClientJwt`、`testAdminJwt`、`testAdminPrefix`，运行 `php tests/native_1075_contract.php`。该脚本验证待提交单的本人原生新增与唯一关联、未知结果重试不重建以及管理员准确 ID 绑定。`unlock_id` 与 `early_unlock_id` 可再用管理员恢复 API 分别核成功解锁和十分钟门槛拒绝；冻结金额仍须按本地账户及流水回读。

2026-12-11 隔离站已完成以上本人提交、准确官方 ID 关联、未知结果锁、管理员准确绑定、无单解锁与十分钟门槛拒绝的真实 HTTP/MySQL 回归；原 430.00 元合成账户的金额守恒。另用独立客户运行 [真实队列夹具](../tests/native_queue_scan.md)，第 101/201 位扫描及重复调度均通过。该队列客户的官方审核通过单仍冻结 100.00 元，只有另一笔官方驳回单释放 100.00 元；未模拟出款。
