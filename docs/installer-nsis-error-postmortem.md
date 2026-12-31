# 安装器故障复盘：NSIS Error / 无法写入文件

**记录日期**：2026-12-29  
**影响版本**：0.2.2 及之前所有构建  

---

## 故障现象

运行 `Dafuhao-0.2.2-x64-setup.exe` 时出现两类错误：

**类型 A — NSIS Error（写临时文件失败）**
```
Error writing temporary file. Make sure your temp folder is valid.
```

**类型 B — 无法打开要写入的文件（卸载程序写入失败）**
```
不能打开要写入的文件:
"D:\dfh-install-test2\Dafuhao\Uninstall Dafuhao.exe"
单击 [Abort] 停止安装，[Retry] 重新尝试写入文件，或 [Ignore] 忽略这个文件。
```

---

## 根本原因

### 类型 A：NSIS Error（写临时文件失败）

**原因链**：

1. `dist` 脚本里缺少 `node scripts/wrap-installer.cjs` 步骤。
2. `wrap-installer.cjs` 的作用是在原始 NSIS `setup.exe` 外面套一层 .NET Bootstrap（`DFH_NSIS_BOOT_V1`），该 bootstrap 在运行时把 NSIS 的 `%TEMP%` 重定向到 `C:\ProgramData\Temp\dfhXXXX\t`（隔离干净目录），从而绕开用户 TEMP 目录的所有问题。
3. 没有 bootstrap 时，NSIS 直接使用用户 `%TEMP%`（`C:\Users\<user>\AppData\Local\Temp`）。
4. 历次 `npm test` 中断后，`tests/source-lifecycle.test.cjs` 的 `t.after()` 清理钩子未执行，在 TEMP 下积累了大量 `dfh-dec-exit-XXXXXX` 空目录（实测累积到 589 个）。
5. NSIS 在 TEMP 目录条目数过多时，内部调用 `GetTempFileName` 遍历目录失败，报 "Error writing temporary file"。

**修复**：在 `package.json` 的 `dist` 脚本中，`electron-builder` 完成后、`verify-package` 之前，插入 `node scripts/wrap-installer.cjs`。

```json
"dist": "npm run build:renderer && electron-builder --win nsis portable --x64 && node scripts/wrap-installer.cjs && node tests/verify-package.cjs setup && ..."
```

**验证方式**：`verify-package.cjs` 输出的 `installerBootstrapIncluded` 字段必须为 `true`。

---

### 类型 B：无法写入卸载程序

**原因**：安装目标目录（如 `D:\dfh-install-test2\Dafuhao\`）已存在，且目录内遗留了上一次测试安装的文件，其中 `Uninstall Dafuhao.exe` 被系统或进程占用（或目录设置了只读属性）。

**具体场景**：开发过程中用以下方式测试安装后遗忘清理：

```powershell
# 以前的测试命令，会残留在 D:\dfh-install-test2\
Start-Process setup.exe -ArgumentList "/S /D=D:\dfh-install-test2" -Wait
```

NSIS 在写入 `Uninstall Dafuhao.exe` 时碰到已存在且无法覆盖的文件，报错。

**修复**：删除残留的测试目录：

```powershell
Remove-Item "D:\dfh-install-test2" -Recurse -Force
```

---

## 预防措施

### 防止类型 A 再次发生

1. **`dist` 脚本已包含 `wrap-installer.cjs`**，每次打包自动嵌入 bootstrap，`verify-package` 会校验。

2. **`dist` 脚本末尾自动清理 TEMP**：每次打包完成后自动删除 `dfh-dec-exit-*` 临时目录：
   ```
   node -e "const os=require('os'),p=require('path'),fs=require('fs');
   try{fs.readdirSync(os.tmpdir()).filter(n=>n.startsWith('dfh-dec-exit-'))
   .forEach(n=>{try{fs.rmSync(p.join(os.tmpdir(),n),{recursive:true,force:true})}catch{}});}catch{}"
   ```

3. **手动清理命令**（TEMP 积累过多时）：
   ```powershell
   Get-ChildItem $env:TEMP -Filter "dfh-dec-exit-*" -Force | Remove-Item -Recurse -Force
   ```

4. **诊断命令**（确认 bootstrap 已嵌入）：
   ```powershell
   node -e "
   const fs=require('fs'),data=fs.readFileSync('./release/0.2.2/Dafuhao-0.2.2-x64-setup.exe');
   console.log('Bootstrap:', data.subarray(-16).equals(Buffer.from('DFH_NSIS_BOOT_V1')));
   "
   ```

### 防止类型 B 再次发生

1. **测试安装后立即清理**：
   ```powershell
   # 测试完毕后执行
   Remove-Item "D:\dfh-install-test*" -Recurse -Force -ErrorAction SilentlyContinue
   ```

2. **不要在开发机的正式路径做测试安装**，使用专用测试目录并在脚本里加 cleanup。

3. **安装器设置了 `deleteAppDataOnUninstall: false`**，意味着旧安装不会被自动清除，重装前手动删除安装目录：
   ```powershell
   # 默认安装位置
   Remove-Item "$env:LOCALAPPDATA\Programs\大富豪" -Recurse -Force -ErrorAction SilentlyContinue
   ```

---

## Bootstrap 工作原理（备忘）

```
用户双击 setup.exe
  └─ .NET Bootstrap (wrap-installer.cjs 嵌入)
      ├─ 创建工作目录: C:\ProgramData\Temp\dfhXXXX\
      ├─ 解压内嵌的原始 NSIS setup.exe
      ├─ 创建隔离 NSIS TEMP: C:\ProgramData\Temp\dfhXXXX\t\
      └─ 运行: set TEMP=...t && original_setup.exe /NCRC [用户参数]
          └─ NSIS 在隔离 TEMP 下解压，不受用户 TEMP 目录状态影响
```

bootstrap 未嵌入时（`installerBootstrapIncluded: false`），NSIS 直接使用 `%TEMP%`，受用户环境影响。

---

## 相关文件

| 文件 | 作用 |
|------|------|
| `desktop/scripts/wrap-installer.cjs` | 编译 .NET bootstrap 并嵌入 setup.exe |
| `desktop/scripts/installer-bootstrap.cs` | bootstrap C# 源码（临时目录隔离逻辑） |
| `desktop/tests/verify-package.cjs` | 打包验证，检查 `installerBootstrapIncluded` |
| `desktop/package.json` `dist` 脚本 | 打包流程，必须包含 `wrap-installer.cjs` |
