# 历史到期人工等级只读核查

用仅有 SELECT 权限的数据库账号准备受控 INI 文件：

```ini
dsn="mysql:host=127.0.0.1;port=3306;dbname=YOUR_DB;charset=utf8mb4"
user="READ_ONLY_USER"
password=READ_ONLY_PASSWORD
prefix="YOUR_TABLE_PREFIX"
```

在隔离或授权的数据库副本执行：`php tools/historical_readonly_check.php --config /secure/read-only.ini`。脚本只发 SELECT，并把 MySQL 会话设为只读；输出计数及最多 100 个人工指定记录/等级关联业务 ID，不输出客户标识、姓名或原因文本。

`expired_active_override` 表示结束时间已过但策略仍标记生效；`locked_without_active_override` 表示用户等级仍锁定且不存在有效人工策略。两类均为待核对象，须按业务 ID 对照等级日志和当前报价事实。脚本不会自动调整等级、重算权益或追扣历史订单。运行账号需读取本插件的人工等级策略和用户等级关联表。
