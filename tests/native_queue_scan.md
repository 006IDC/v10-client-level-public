# 10.7.5 真实队列扫描夹具

仅在本任务已安装最终旧等级候选包的独立 `v10_public_legacy_fixture` 库运行。准备一个**全新专用**的合成客户及其原生客户 JWT，不能复用先前 430 元提现样本客户。官方方式 ID 通过官方管理员方法列表确认；当前独立站已确认的 ID 为 4。脚本不会读取或回显 JWT、数据库口令、收款账号或姓名。

执行端提供：

```sh
export ROOT=/dev/shm/006idc-public-v10-remediation-20261210/10.7.5
export LEGACY_TEST_DSN='mysql:host=127.0.0.1;port=18996;dbname=v10_public_legacy_fixture;charset=utf8mb4'
export LEGACY_TEST_DB_USER='<隔离库用户>'
: "${LEGACY_TEST_DB_PASSWORD:?由受控执行端注入隔离口令}"
export LEGACY_QUEUE_CLIENT_ID='<全新合成客户ID>'
export LEGACY_QUEUE_CLIENT_JWT='<该客户原生JWT>'
export LEGACY_TEST_ADMIN_JWT='<隔离站管理员JWT>'
export LEGACY_TEST_ADMIN_PREFIX=admin
export LEGACY_TEST_OFFICIAL_METHOD_ID=4
export LEGACY_QUEUE_TAG='queue-20261211-unique01'
php tests/native_queue_scan.php --prepare
php tests/native_queue_scan.php --inspect
php tests/native_queue_scan.php --run
php tests/native_queue_scan.php --inspect
```

`--prepare` 只在专用客户没有本插件申请、权益流水、余额或同来源官方单时启动。它在本插件表加入 100 条未到期、未提交的零金额队列记录，以及 200 条官方 ID 不存在的零金额队列占位记录；占位记录不触账。两笔各 100 元的真实申请通过本人 HTTP 创建、冻结、到期。随后调用**已安装原类** `publishEligibleToOfficial(100, client_id)` 两次，必须都返回 2 笔可提交（第一笔是第 101 位）、零笔自动提交，账户仍为可提 0 元、冻结 200 元。

`--run` 只接受同一专用客户的 302 条记录与最后两笔待提交申请。第一笔通过本人 HTTP 提交给官方插件，核官方新单唯一归属、方式、金额和本地绑定；通过官方管理员原生 API 审核通过。官方审核会立即广播旧等级 Hook，本地本来会即时变为 `approved`。脚本先核此正常对照，再**仅在本插件自有申请行**把状态改回 `pending`，模拟本地漏接 Hook；官方单和冻结账本不变。随后调用已安装原类 `syncOfficialStatuses(200, client_id)`，必须跨越前 200 条无官方单的占位记录，把第 201 位本地申请补为 `approved`；重复调用不得改动账本。第二笔再通过本人 HTTP 提交、官方管理员原生 API 驳回；此操作的 Hook 应即时释放该笔 100 元。再重复扫描两次，账户须保持可提 100 元、冻结 100 元，释放流水只增加一次。全程不调用“确认已汇款”，不制造真实出款。

任一步 HTTP 返回未知或脚本失败时，先运行 `--inspect` 并核本地 ID 与官方状态；**不要盲目重复 `--run`**。此夹具不清理数据，以供隔离库取证。`--prepare` 只允许一次，不覆盖已有客户样本。
