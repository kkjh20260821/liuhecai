# 开奖管理手动维护与账户开盘：编码前契约

> 历史契约说明（2026-11-27）：本文件记录手动模块编码前的范围。自动来源采集/期次应用和组织统一开盘已在后续模块接通；结算、撤销、待复核和整期删除仍按[整期操作契约](./admin-lottery-settlement-contract.md)保持关闭。当前部署边界以 `admin-lottery-manual-implementation.md`、`admin-lottery-sync-implementation.md` 及功能覆盖矩阵为准。

2026-11-26。沿用 `docs/evidence/admin-lottery-static.json` 中现行AdminIssueView/确认/编辑组件与25个开奖请求包装器。已验证公开供应商结构不等于源后台写语义；原管理员身份仍不可用。静态依据：双市场页签、当前/最近开奖/来源卡、手动/自动设置、分页期次表、设本期确认、修改openAt/drawAt及全填/全空七球、开启下一期。其余结算/撤销/复核/删除任务仍属于完整目标，本轮不能用本地目录写入代替完成。

接口消费：GET `/api/admin/lottery/current`、`/issues`、`/issues/status`、`/settings/{market}`；PUT `/issues/{issue}/current`、`/issues/{issue}`、`/settings/{market}`；GET/POST `/next-opening`。源next-opening提交issueNumber/drawAt/expectedCurrentIssue，编辑提交openAt/drawAt/numbers。源成功DTO、并发/幂等和账号期次归属细节未取得，下述为本地明确实现。

实现目标：用Vue替换原后台只读表，恢复港澳切换、源样式卡/表、实际分页、当前确认、七球/时间编辑与下一期开期弹窗；读接口与业务当前期/历史共用同一目录。仅SUPER_ADMIN修改全平台目录，ADMIN_ISSUES管理员只读；财务访客无写权限。新增revision/expectedRevision/requestId作为本地防覆盖/丢回执重试扩展。已结算期及已存在结算订单的结果不可修改，保留历史单据/赔率/期号不变。未来开奖结果不可作为已经开奖写入；七球必须互异1–49，全空合法。

手动开期必须明确填写七位期号和带时区开奖时间，不假设香港下一期是次日，也不由当前日历猜期号。GET开期准备仅提供当前已知期次/可用供应商快照线索，不发网络、不写数据；没有证据的建议保持空，让操作者填写。新期在根事务中写目录与调度元数据，前一当前指针用于尚未到个人开盘时的回退；响应报告受影响账号数和实际时间。

调度只对本模块显式建立的managedIssues生效：时间窗内OPEN，未来/已开奖/到开奖时间CLOSED；SETTLED不由时间推导。个人开盘时刻按账户既有澳门设置（香港继承）确定，没有个人设置时使用管理员平台基准。若每日开盘时刻不早于开奖时刻，则取开奖前一个日历日的该时刻；这个跨日安排是本地政策，源服务规则待核验。数据读取与写入校验同用该投影，因worker停止/请求间隔不能在已关盘时间继续录单。普通GET不写目录；未managed的存档期次维持原行为。

存储：复用app_state.issueCatalog与新的lotteryManagement市场配置/managedIssues/revision/receipts；规范化issues/draw_results及021目录投影随根事务同步。新元数据不依靠SQL读回保留的临时row字段。修改结果清空时要验证SQL result_version回到0而历史draw_results仍保留，避免“清空后重启又恢复旧球”。所有测试用隔离JSON/MySQL/端口，日常28单/12业务员/2反馈不改，不自动开期或导入供应商数据。

本轮autoMode仍false；自动来源采集/应用尚未接入，不允许仅设置true后宣称运行。统一账户时间的组织范围/签名预览及自动模式留到后续实现。需验证：真实本地HTTP写入→业务当前期/历史回读、两市场隔离、个别账户开盘差异、准点拒单、改球/清空/版本、SQL故障整笔回滚/重启、权限和迟到响应、桌面及390px布局。
