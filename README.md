# leungking/repair-form — 维修申请

Flarum 2.1 维修工单插件：`/repair` 申报、`/repairs` 公开维修进度、维修帖内状态（已受理/处理中/已完成）。

## 依赖

- PHP ^8.3（已按 8.4/8.5/8.6 避免弃用写法；本地仅以 PHP 8.3.6 验证）
- flarum/core ^2.1、flarum/tags ^2.1、leungking/residences ^1.1

## 配置（无硬编码 ID）

所有标签/用户组按 slug/名称解析，可在插件设置中改：

| 设置 | 默认 |
|---|---|
| `hooey-repair-form.parent_tag_slug` | `property`（管家处） |
| `hooey-repair-form.status_pending_slug` | `repair-pending`（已受理，旧状态标签 slug） |
| `hooey-repair-form.status_processing_slug` | `repair-processing`（处理中） |
| `hooey-repair-form.status_done_slug` | `repair-done`（已完成） |
| `hooey-repair-form.handler_group_name` | `物业服务`（部署时需先创建该组） |
| `hooey-repair-form.handler_group_id` | 空（填写后按 ID 覆盖名称解析） |
| `hooey-repair-form.require_verified` | `1`（仅认证住户可申报；关闭后租户等未认证用户也可申报） |
| `hooey-repair-form.public_progress` | `1`（公开维修进度：登录邻居可见全部维修单标题/类别/状态/时间线；关闭后非物业只看自己的） |
| `hooey-repair-form.public_guest` | `0`（游客也可打开进度列表；默认关） |

迁移会自动创建三个状态标签（管家处的子标签，幂等）、`hooey_repairs` 结构化记录表与 `hooey_repair_status_logs` 审计表。

管理员自检：`GET /api/hooey/admin/repairs/self-check`（解析到的 ID、缺失项、各状态计数）。

## 规则

- 创建走服务端 `POST /api/hooey/repairs`：校验标题/内容/类别/紧急程度/联系方式/预约时间；所选房屋必须是本人 active 认证房屋，否则 422。
- 隐私：帖内默认只显示栋/单元（可取消勾选不显示），精确房号、联系方式、预约时间只存结构化记录，仅作者与物业/管理员在接口可见（其他邻居拿到的是 null），永不进正文；公开进度不含作者姓名。
- 列表 `GET /api/hooey/repairs` 经 `Discussion::whereVisibleTo` 可见性范围；公开进度开启时登录邻居看全部结构化维修单（板块普通帖不混入），物业/管理员另见联系方式等私有字段；`?discussion_id=` 可取单帖状态供帖内侧栏（能看帖的游客也可取该帖状态）。响应含 `counts_by_status` 与每单 `history` 时间线（仅状态+时间）。
- 状态为 `已受理 → 处理中 → 已完成`，物业/管理员可在帖内或进度页任意切换（含直接完成、重开）；每次改状态写审计日志、在帖内回帖（公开进度轨迹）并通知作者；新单通知物业组全体成员（站内 + 邮件，可在个人通知设置关闭）。
- 已知限制：讨论由 core model 直接创建（同 election 插件），不经过 API resource 层，approval 类审核插件的拦截不生效；以认证住户门槛作为创建控制。

## 测试

`php tests/RepairStatusTest.php`（纯 PHP 状态机测试，无需论坛环境）。

维修状态为结构化数据（`hooey_repairs.status`），不再使用状态标签，避免状态标签出现在公开标签列表与侧边栏。旧版创建的 repair-pending/processing/done 标签由迁移 000025 删除。
