## 旧等级整合版 v1.6.7（正式版）

**[下载安装包 idcsmart_client_level_v1.6.7_zjmf_v10_import.zip](https://github.com/006IDC/v10-client-level-public/releases/download/v1.6.7/idcsmart_client_level_v1.6.7_zjmf_v10_import.zip)** · [安装说明](https://github.com/006IDC/v10-client-level-public/blob/v1.6.7/docs/INSTALLATION.md) · [兼容范围](https://github.com/006IDC/v10-client-level-public/blob/v1.6.7/docs/COMPATIBILITY.md)

安装时检查已启用的同类等级插件。升级保留已有钩子开关和执行顺序。若误将两个自研版同时启用，由整合版计算等级折扣。

与独立等级二选一。使用提现功能时需启用官方提现插件并配置方式。

将安装 ZIP 的内容解压到 V10 根目录下的 `public/plugins/`，保留包内的 `addon/` 目录。进入后台「应用列表」安装并确认已启用。

入口文件应为 `public/plugins/addon/idcsmart_client_level/IdcsmartClientLevel.php`。

同一插件从 1.6.6 升级时，先备份原目录和数据库，按上面的目录覆盖本插件文件，在后台选择「本地升级」，核对版本和原配置。不要卸载重装或替换整个分类目录。

已在 V10 10.7.5 隔离环境验证新装、启停和从 v1.6.6 本地升级。用附件 `SHA256SUMS.txt` 核对安装 ZIP。GitHub 自动生成的 Source code 仅供查看源码。
