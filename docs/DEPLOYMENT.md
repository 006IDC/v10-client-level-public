# 旧等级整合版：安装与使用

# 旧等级整合版 1.6.4：安装与功能范围

目标目录：`public/plugins/addon/idcsmart_client_level`。将安装ZIP解压到空目录，按顶层结构放置插件，再从原生插件管理安装、启用并分配权限；数字菜单ID使用本机原生导航。升级须先保存源码和数据库恢复物，再走原生本地升级，核旧业务，不用卸载重装代替升级。

本包提供等级入口，同功能等级提供者保持一套。提现需启用原生IdcsmartWithdraw、可加载其提现/方式模型并配置可用方式；本轮只验指定原包配套版本。真实出款未验。

本轮仅支持声明已验的指定10.7.5与PC链路。测试实例未启用ONLY_FULL_GROUP_BY，其他严格模式保留；包不会修改目标MySQL设置。目标站的依赖与原生设置须另核，不能把该原包结果外推其他构建或主题。

安装字节与对应原生验收制品一致；真实渠道结果与具体部署需单独核实。历史只读检查先按准确实例授权，不自动补账、补发、迁码或重放付款。原生补丁不在本插件ZIP内，也不会由安装时偷偷应用。

## 下载与升级

安装包：[idcsmart_client_level_v1.6.4_zjmf_v10_import.zip](https://github.com/006IDC/v10-client-level-public/releases/download/v1.6.4/idcsmart_client_level_v1.6.4_zjmf_v10_import.zip)。SHA256 `01ec60f41e61657c5fd48af1b3686cbb3512c54aca107088a19480beabc6c3e6`。

同一公开系列旧版使用原生本地升级并核旧业务，先备份，不用卸载重装代替升级；其他旧身份、整合版和不同账本不自动迁移，不能直接覆盖。

具体兼容范围见[COMPATIBILITY](COMPATIBILITY.md)。
