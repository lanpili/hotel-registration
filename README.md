# Hotel Registration · 3.5.0

PHP + SQLite 多房源入住登记。包含手机后台、简中 / 繁中 / 日 / 英 / 韩住客表单、订单核对、住宿月报、管理员操作日志和可选 Webhook。可在已有 3.1.8 管理后台直接升级，不需要依次安装中间版本。

**升级前**：短暂停止登记与后台写入，先在站外保存并验证完整备份。首次启动自动迁移至数据库结构 3；仅恢复旧程序无法使用新版数据库。见 [迁移与验收](hotel-v3/README.md) 和 [订单接入](hotel-v3/ORDERS.md)。本项目不包含真实订单、外部系统凭据或自动给客人发送消息的程序。

## 使用说明

[Hotel Registration V3](hotel-v3/README.md) · [API / Webhook / GitHub 更新](hotel-v3/INTEGRATION.md)

**Webhook 设置指南**：登录网站管理后台 → 外部系统对接 → 展开对应步骤。教程由 [webhook_guide.php](hotel-v3/webhook_guide.php) 渲染，不需要单独下载文档。
