# 3.0.76 微信自动采集与项目对照（节选）

本页摘自 2026-12-15 的 `comparison-20261215.md`，并补充了两份静态分析摘要的范围。原文所说的“当前项目”是当天的本地工作区；对比的发布包为 **0.2.1**，不是 0.2.2，也不是本仓库当前代码的运行结果。

## 样本与分析范围

| 文件 | SHA-256 |
|---|---|
| 原安装包 | `3de5663cfd8f9107adf80e8cee6f1617de430146310a318aa7824c91116de6e3` |
| 原 `resources/app.asar` | `b7ce5f1a02ce2de388014946a8ab6ea973efb01d5e8d806e13b4323db39eb569` |
| 0.2.1 setup、portable 和 win-unpacked 的 `app.asar` | `ae08d4c86862fd1e0a4aaf516dd84985dfd81731093bd809fbda513a94239167` |

两个摘要均指向表中的原版 `app.asar`。2026-12-21 重新计算了本地原安装包与解包目录中 `app.asar` 的 SHA-256，与原记录相符。未启动原程序。

| 原始静态分析摘要 | 清单文件数 | 选取文件数 | 解析的 JS 数 | 静态发现数 |
|---|---:|---:|---:|---:|
| [桌面通信](rea-summary.json) | 7,620 | 7 | 6 | 127 |
| [扫码流程](flow-reanalysis-20261207/rea-flow-summary.json) | 7,620 | 8 | 7 | 204 |

分析范围有重叠，不能把两次结果直接相加。原版有多种消息入口，但静态分析不能证明它们会自动切换，也不能证明扫码后实际收到了群消息或成功生成订单。

## 消息来源（原表节选）

| 来源 | 当前源码 | 0.2.1 两个 EXE | 本地 API 群发现 |
|---|---|---|---|
| `callback` | 接收外部消息提供方传入的事件 | 有 | 200 |
| `sqlite` | 读取约定的 `wx_identity` 和 `wx_messages` 明文表，需要上游填充 | 有 | 200 |

表中的 200 是群发现请求的响应，不是消息入库或生成订单的回执。

## 收到消息后的处理（原文节选）

- [群匹配](../../backend/app/support/WechatWatch.php) 按有效业务员全名与群名唯一匹配，排除主账号。重名或归属变化会限制自动处理。桌面采集只投递匹配且处于监听中的群消息，过滤监听开始前的消息。
- [本地队列](../../desktop/lib/wechat-delivery-queue.cjs) 在事务内保存待发消息和进度。[投递](../../desktop/lib/wechat-manager.cjs) 取得相符回执后确认，失败可保留待处理。服务端按业务账号、微信账号、群 ID、消息 ID 去重。
- [收件服务](../../backend/app/support/WechatInboxService.php) 默认将合格文本留待审核。开启整群自动录单后，满足权限、时间、群配置版本及业务校验的消息才入队，工作进程成功后才有订单。已有撤回处理测试。发布包中的管理器比当前代码少了 `recallTarget` 传递，不能将源码的撤回测试结果套用到旧包。

## 历史测试记录（节选）

| 命令 | 结果 |
|---|---|
| `node --test desktop/tests/wechat-delivery-queue.test.cjs` | 7/7 |
| `node --test desktop/tests/gwpad-service.test.cjs desktop/tests/wxauto-service.test.cjs` | 12/12 |
| `php backend/scripts/wechat-inbox-smoke.php` | 46/46 |
| `php backend/scripts/wechat-recall-smoke.php` | 21/21 |

这里只保留原报告中与收件、队列和业务处理相关的记录。上传时未重跑这些测试，未验证真实微信登录、收件或生产环境。原始程序、个人数据及本机运行记录不随本页提交。
