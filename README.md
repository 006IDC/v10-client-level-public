# V10 用户等级与推广权益插件（开源版）

**[下载安装包 idcsmart_client_level_v1.6.7_zjmf_v10_import.zip](https://github.com/006IDC/v10-client-level-public/releases/download/v1.6.7/idcsmart_client_level_v1.6.7_zjmf_v10_import.zip)** · [v1.6.7 正式版](https://github.com/006IDC/v10-client-level-public/releases/tag/v1.6.7) · [安装说明](docs/INSTALLATION.md) · [兼容范围](docs/COMPATIBILITY.md) · [版本说明](docs/RELEASE-1.6.7.md)

将安装 ZIP 的内容解压到 V10 根目录下的 `public/plugins/`，保留包内的 `addon/` 目录。进入后台「应用列表」安装并确认已启用。请跳过 GitHub 自动生成的 Source code。

入口文件应为 `public/plugins/addon/idcsmart_client_level/IdcsmartClientLevel.php`。与独立等级二选一。使用提现功能时需启用官方提现插件并配置方式。

安装时检查已启用的同类等级插件。升级保留已有钩子开关和执行顺序。若误将两个自研版同时启用，由整合版计算等级折扣。

支持指定10.7.5原包；官方默认 PC 主题同时提供响应式手机 H5。具体已验业务见兼容范围，10.4.6、独立 mobile 与第三方主题未验。同公开旧版走原生本地升级，不用卸载重装代替。


1.6.5补齐普通模块报价与真实下单的等级差额，以及单次排他券余件优惠；正常安装和配置即可使用，无需额外兼容工具或修改官方文件。

适用于 ZJMF-CBAP V10 的用户等级与推广权益 Addon，使用独立消费和推广贡献门槛，并衔接官方提现流程。

[使用文档](docs/repository-guide.md) · [部署说明](docs/DEPLOYMENT.md) · [版本下载](https://github.com/006IDC/v10-client-level-public/releases) · [更新记录](CHANGELOG.md)



## 主要功能

- 本人净消费与已锁定推广贡献双轴评定，门槛分别比较、不相加。
- 单上级邀请、防循环、商品返利快照与退款幂等冲正。
- 权益选择纳入贡献或提现，衔接官方 IdcsmartWithdraw 审核及汇款。
- 人工固定等级、到期恢复与推广数据汇总。

## 安装与升级

已验环境：指定V10 10.7.5、PHP7.4.34、MySQL5.7.44，需BCMath。

1. 从 [Releases](https://github.com/006IDC/v10-client-level-public/releases) 下载 `idcsmart_client_level_v1.6.7_zjmf_v10_import.zip`，核对 `SHA256SUMS.txt`，解压到 `public/plugins/` 后在后台「应用列表」安装并启用。
2. 保持 `IdcsmartClientLevel / idcsmart_client_level` 身份；仅使用提现功能时配置官方提现插件与收款方式。同公开旧版按[部署与升级](docs/INSTALLATION.md)原位升级，历史权益先只读核对，详细配置见[使用文档](docs/repository-guide.md)。

> 公开安装包直接使用V10原生安装/本地升级流程，不需要部署方签名工具。充值不计消费，退款按原生事实回算。

## 版本与兼容性

- 本候选已在指定 V10 10.7.5 原包的隔离实例完成运行时验收；其他 10.7.x 包与实际部署仍须按对应版本文档单独核对。
- 2026-10-22 维护了 GitHub Actions 依赖，仅更新工作流与说明，保留当前公开发行版本。完整变化见[更新记录](CHANGELOG.md)。

## 许可证与维护

由[零零陆云计算（006IDC）](https://github.com/006IDC)独立维护，采用 [MIT License](LICENSE)，作者与维护者为 006IDC。这是独立社区项目；第三方权利见 [NOTICE](NOTICE.md)，公开检查范围见[开源审计](docs/OPEN_SOURCE_AUDIT.md)。
