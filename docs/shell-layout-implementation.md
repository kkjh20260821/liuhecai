# 共享导航与设置菜单交付

2026-11-27。依据[修改前契约](shell-layout-contract.md)，在1440、980、690、390px重采源站导航布局，调整`frontend/src/views/AppShell.vue`结构与`frontend/src/shell.css`。恢复980px页面标题/显示名、900px折行、640px等宽主导航、34px图标外盒以及91px手机头部。

四个视口的导航盒模型均与源记录一致，消除了教程模块记录的约1.30px共享头部高度差。测试对本地GET账户DTO临时投影源显示名，避免不同姓名宽度干扰；没有修改本地账户资料。源测量文件为`docs/evidence/shell-layout-source-20261127.json`，完整前后记录在`docs/verification/shell-layout-20261127/`。

设置菜单恢复源384px高度、7px列表内边距、36px图标、54px菜单项及桌面/手机位置。新记录在`docs/verification/shell-settings-layout-20261127/`。690px源站菜单左边界为-113.03px，六个菜单项采样点均无法点击；本地保持同样样式，将左边界限制为10px并在窗口变化时重算，六项均可点击。这是明确的源站边界差异，不宣称该异常布局逐像素复现。

验证：共享导航/设置/钱包网页6/6、帮助/教程3/3、工作台13/13；单元154/154、Vite194模块通过。源布局检查等待响应式过渡结束再取几何，避免将过渡中间帧当最终布局。工作台专项包含非紧凑布局的1579×901源站盒模型及手机控件可达性。

在`D:\liuhecai\frontend`顺序执行，浏览器专项独占5174/8789：

```powershell
npm run test:shell
npm run test:help
npm run test:workbench
npm test
npm run build
```

日常5180已读取新前端，生产发行目录也已构建；PHP和数据库无变化，无需重启webman或seed。正式同步dist前备份上一版前端目录，回退只恢复前端，不覆盖业务状态。37个非认证键及28单/12业务员/2反馈保持。原始采集会话均已注销。全站视觉与源站正式结算语义仍待后续验证。
