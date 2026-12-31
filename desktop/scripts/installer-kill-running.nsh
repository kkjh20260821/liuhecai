!ifndef DFH_CUSTOM_INCLUDE_PRESENT
!define DFH_CUSTOM_INCLUDE_PRESENT

; Stop app-owned helpers and keep durable diagnostics for failed upgrades.
; The built-in electron-builder upgrade/uninstall code remains authoritative.
; LogicLib is needed in both installer and uninstaller contexts (DFH_KILL_RESULT
; uses ${if}/${endif}), so include it unconditionally before any macro definitions.
!include "LogicLib.nsh"

!ifndef BUILD_UNINSTALLER
  !include "getProcessInfo.nsh"
  Var pid
  ; Declared before installUtil.nsh so the foreign-uninstall handler, which is
  ; parsed first, can name them. installUtil.nsh's own declarations are removed.
  Var /GLOBAL uninstallerFileName
  Var /GLOBAL installationDir
!endif

!define DFH_APP_EXE "${PRODUCT_FILENAME}.exe"
!define DFH_UNINSTALLER "Uninstall ${PRODUCT_FILENAME}.exe"
!macro DFH_LOG _MSG
  Push $R8
  Push $R9
  Push $R7
  System::Call 'kernel32::GetTickCount() i .R7'
  CreateDirectory "$LOCALAPPDATA\Dafuhao"
  StrCpy $R9 "$LOCALAPPDATA\Dafuhao\installer-diagnostic.log"
  FileOpen $R8 "$R9" "a"
  IfErrors +3
  FileSeek $R8 0 END
  FileWrite $R8 "$R7 ${_MSG}$\r$\n"
  FileClose $R8
  StrCpy $R9 "$EXEDIR\dfh-nsis.log"
  FileOpen $R8 "$R9" "a"
  IfErrors +3
  FileSeek $R8 0 END
  FileWrite $R8 "$R7 ${_MSG}$\r$\n"
  FileClose $R8
  Pop $R7
  Pop $R9
  Pop $R8
!macroend

; Probe the exact destination with write and delete access.  OPEN_ALWAYS (4)
; creates an empty placeholder when absent, proving the directory itself is
; writable even when the embedded File payload failed.  The Win32 error code
; is carried in $R6 because DFH_LOG uses $R7/$R8/$R9 as scratch registers and
; would otherwise overwrite the code with GetTickCount before logging it.
!macro DFH_UNINSTALL_FILE_PROBE _STAGE _ATTEMPT
  Push $R5
  Push $R6
  System::Call 'kernel32::CreateFileW(t "$INSTDIR\${DFH_UNINSTALLER}", i 0x40010000, i 7, p 0, i 4, i 0x80, p 0) p .R5'
  ${if} $R5 == -1
    System::Call 'kernel32::GetLastError() i .R6'
    !insertmacro DFH_LOG "uninstaller-file-probe stage=${_STAGE} attempt=${_ATTEMPT} result=failed win32=$R6"
  ${else}
    System::Call 'kernel32::CloseHandle(p $R5)'
    !insertmacro DFH_LOG "uninstaller-file-probe stage=${_STAGE} attempt=${_ATTEMPT} result=ok win32=0"
  ${endif}
  Pop $R6
  Pop $R5
!macroend

!macro DFH_KILL_RESULT _LABEL
  Pop $1
  ${if} $0 == 128
    !insertmacro DFH_LOG "kill ${_LABEL} not-running"
  ${else}
    !insertmacro DFH_LOG "kill ${_LABEL} exit=$0"
  ${endif}
!macroend

; DFH_KILL_BODY: issue kill signals only, no waiting.
; Caller must run IS_POWERSHELL_AVAILABLE before inserting this macro so that
; $PowerShellPath and $IsPowerShellAvailable are valid.
!macro DFH_KILL_BODY
  nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "${DFH_APP_EXE}" /T'
  Pop $0
  Pop $1
  !insertmacro DFH_KILL_RESULT app
  nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "大富豪.exe" /T'
  Pop $0
  Pop $1
  !insertmacro DFH_KILL_RESULT legacy-cn
  nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "bridge_server.exe" /T'
  Pop $0
  Pop $1
  !insertmacro DFH_KILL_RESULT bridge
  nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "chatbot_server.exe" /T'
  Pop $0
  Pop $1
  !insertmacro DFH_KILL_RESULT chatbot
  nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "injector.exe" /T'
  Pop $0
  Pop $1
  !insertmacro DFH_KILL_RESULT injector
  nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "redis-server.exe" /T'
  Pop $0
  Pop $1
  !insertmacro DFH_KILL_RESULT redis
  ; PowerShell Stop-Process by $INSTDIR path — catches elevated / other-user procs.
  !ifndef BUILD_UNINSTALLER
    System::Call 'kernel32::SetEnvironmentVariable(t "DFH_INSTDIR", t "$INSTDIR")i'
    nsExec::ExecToStack `"$PowerShellPath" -NoProfile -NonInteractive -C "$$d=$$env:DFH_INSTDIR; Get-CimInstance Win32_Process | Where-Object {$$_.Path -and $$_.Path.StartsWith($$d,'CurrentCultureIgnoreCase')} | ForEach-Object { Stop-Process -Id $$_.ProcessId -Force -ErrorAction SilentlyContinue }"`
    Pop $0
    Pop $1
    !insertmacro DFH_LOG "kill instdir-ps exit=$0"
  !endif
!macroend

!ifdef BUILD_UNINSTALLER
Function un.dfhKillRunning
  !insertmacro DFH_KILL_BODY
FunctionEnd
!endif

!macro customHeader
  ; No Var declarations needed.
!macroend

; customCheckAppRunning fully replaces _CHECK_APP_RUNNING so every decision
; point is logged.  Execution order:
;   1. IS_POWERSHELL_AVAILABLE  (~5 s, sets $PowerShellPath / $IsPowerShellAvailable)
;   2. DFH_KILL_BODY            (taskkill + PS Stop-Process)
;   3. wait-exit poll           (loop with re-kill, max 12 × 500 ms = 6 s)
;   4. pre-delete Uninstall.exe
;   5. AV-probe on Dafuhao.exe
;   6. Inline _CHECK_APP_RUNNING logic with full DFH_LOG at every step
!macro customCheckAppRunning
  !insertmacro DFH_LOG "customCheckAppRunning:start instdir=$INSTDIR"
  !ifdef BUILD_UNINSTALLER
    Call un.dfhKillRunning
  !else

    ; ---- Step 1: IS_POWERSHELL_AVAILABLE first so $PowerShellPath is valid ----
    !insertmacro IS_POWERSHELL_AVAILABLE
    !insertmacro DFH_LOG "customCheckAppRunning:ps-available=$IsPowerShellAvailable"

    ; ---- Step 2: kill all app processes ----
    !insertmacro DFH_KILL_BODY

    ; ---- Step 3: wait-exit poll — confirm all $INSTDIR procs gone ----
    ; Re-issues taskkill on each iteration where procs are still found.
    ; Uses same PS query as FIND_PROCESS so the result is comparable.
    Push $R5
    Push $R6
    StrCpy $R6 0
    dfh_wait_exit_loop:
      IntOp $R6 $R6 + 1
      ${if} $R6 > 12
        Goto dfh_wait_exit_done
      ${endif}
      nsExec::ExecToStack `"$PowerShellPath" -NoProfile -NonInteractive -C "$$d=$$env:DFH_INSTDIR; if ((Get-CimInstance Win32_Process | Where-Object {$$_.Path -and $$_.Path.StartsWith($$d,'CurrentCultureIgnoreCase')}).Count -gt 0) { exit 0 } else { exit 1 }"`
      Pop $0
      Pop $1
      ${if} $0 == 0
        nsExec::ExecToStack '"$SYSDIR\taskkill.exe" /F /IM "${DFH_APP_EXE}" /T'
        Pop $0
        Pop $1
        Sleep 500
        Goto dfh_wait_exit_loop
      ${endif}
    dfh_wait_exit_done:
    !insertmacro DFH_LOG "customCheckAppRunning:wait-exit-done loops=$R6"
    Pop $R6
    Pop $R5

    ; ---- Step 4: pre-delete old uninstaller and preserve the real outcome ----
    IfFileExists "$INSTDIR\${DFH_UNINSTALLER}" 0 dfh_old_uninstaller_absent
    !insertmacro DFH_UNINSTALL_FILE_PROBE "pre-delete" "0"
    ClearErrors
    Delete "$INSTDIR\${DFH_UNINSTALLER}"
    IfErrors dfh_old_uninstaller_delete_failed 0
    !insertmacro DFH_LOG "customCheckAppRunning:uninstaller-delete=success"
    Goto dfh_old_uninstaller_delete_done
    dfh_old_uninstaller_delete_failed:
      !insertmacro DFH_LOG "customCheckAppRunning:uninstaller-delete=failed path=$INSTDIR\${DFH_UNINSTALLER}"
      !insertmacro DFH_UNINSTALL_FILE_PROBE "pre-delete-failed" "0"
      ClearErrors
      Goto dfh_old_uninstaller_delete_done
    dfh_old_uninstaller_absent:
      !insertmacro DFH_LOG "customCheckAppRunning:uninstaller-delete=not-present"
    dfh_old_uninstaller_delete_done:

    ; ---- Step 5: AV probe — wait until Dafuhao.exe is not locked ----
    Push $R5
    Push $R6
    StrCpy $R6 0
    dfh_av_probe_loop:
      IntOp $R6 $R6 + 1
      ${if} $R6 > 10
        Goto dfh_av_probe_done
      ${endif}
      ${ifNot} ${FileExists} "$INSTDIR\${APP_EXECUTABLE_FILENAME}"
        Goto dfh_av_probe_done
      ${endif}
      ClearErrors
      FileOpen $R5 "$INSTDIR\${APP_EXECUTABLE_FILENAME}" "r"
      IfErrors 0 dfh_av_probe_open
        Sleep 500
        Goto dfh_av_probe_loop
      dfh_av_probe_open:
        FileClose $R5
        ClearErrors
    dfh_av_probe_done:
    !insertmacro DFH_LOG "customCheckAppRunning:av-probe-done loops=$R6"
    Pop $R6
    Pop $R5

    ; ---- Step 6: inline _CHECK_APP_RUNNING with full logging ----
    ; GetProcessInfo: check if the installer itself is Dafuhao.exe (self-update).
    ${GetProcessInfo} 0 $pid $1 $2 $3 $4
    !insertmacro DFH_LOG "customCheckAppRunning:self-exe=$3"
    ${if} $3 != "${APP_EXECUTABLE_FILENAME}"

      ; FIND_PROCESS — log the result.
      !insertmacro FIND_PROCESS "${APP_EXECUTABLE_FILENAME}" $R0
      !insertmacro DFH_LOG "customCheckAppRunning:find-process R0=$R0"

      ${if} $R0 == 0
        ; Process found — show "app is running" dialog (non-silent) or auto-OK (silent).
        MessageBox MB_OKCANCEL|MB_ICONEXCLAMATION "$(appRunning)" /SD IDOK IDOK dfh_do_stop
        !insertmacro DFH_LOG "customCheckAppRunning:user-quit-on-running"
        Quit

        dfh_do_stop:
        DetailPrint "$(appClosing)"

        !insertmacro KILL_PROCESS "${APP_EXECUTABLE_FILENAME}" 0
        !insertmacro DFH_LOG "customCheckAppRunning:kill-graceful-done"
        Sleep 300

        StrCpy $R1 0
        dfh_kill_loop:
          IntOp $R1 $R1 + 1
          !insertmacro FIND_PROCESS "${APP_EXECUTABLE_FILENAME}" $R0
          !insertmacro DFH_LOG "customCheckAppRunning:kill-loop R1=$R1 find=$R0"

          ${if} $R0 == 0
            Sleep 1000
            !insertmacro KILL_PROCESS "${APP_EXECUTABLE_FILENAME}" 1
            !insertmacro FIND_PROCESS "${APP_EXECUTABLE_FILENAME}" $R0
            !insertmacro DFH_LOG "customCheckAppRunning:kill-force-find R0=$R0"
            ${if} $R0 == 0
              DetailPrint `Waiting for "${PRODUCT_NAME}" to close.`
              Sleep 2000
            ${else}
              Goto dfh_kill_not_running
            ${endIf}
          ${else}
            Goto dfh_kill_not_running
          ${endIf}

          ${if} $R1 > 1
            !insertmacro DFH_LOG "customCheckAppRunning:cannot-close R1=$R1"
            MessageBox MB_RETRYCANCEL|MB_ICONEXCLAMATION "$(appCannotBeClosed)" /SD IDCANCEL IDRETRY dfh_kill_loop
            !insertmacro DFH_LOG "customCheckAppRunning:user-quit-cannot-close"
            Quit
          ${else}
            Goto dfh_kill_loop
          ${endIf}
        dfh_kill_not_running:
      ${endIf}
    ${endIf}

  !endif
  !insertmacro DFH_LOG "customCheckAppRunning:complete"
!macroend

!macro customInit
  !insertmacro DFH_LOG "customInit:start"
  ; Ensure the installation directory exists before electron-builder writes any files.
  ; Without this a clean install on a machine that never had the app fails with
  ; "cannot open file for writing" because the target directory does not exist yet.
  CreateDirectory "$INSTDIR"
  !insertmacro DFH_LOG "customInit:ensured-instdir"
!macroend

!macro customInstall
  !insertmacro DFH_LOG "customInstall:start instdir=$INSTDIR"
  ; Ensure installation directory exists before any file operations.
  ; On a clean install the directory may not yet exist at this point.
  CreateDirectory "$INSTDIR"
  !insertmacro DFH_LOG "customInstall:ensured-instdir"
  ; Wait until Uninstall Dafuhao.exe is not locked by Defender post-write scan.
  Push $R5
  Push $R6
  StrCpy $R6 0
  dfh_uninstaller_lock_loop:
    IntOp $R6 $R6 + 1
    ${if} $R6 > 10
      Goto dfh_uninstaller_lock_done
    ${endif}
    ClearErrors
    FileOpen $R5 "$INSTDIR\${DFH_UNINSTALLER}" "r"
    IfErrors 0 dfh_uninstaller_lock_open
    Sleep 500
    Goto dfh_uninstaller_lock_loop
  dfh_uninstaller_lock_open:
    FileClose $R5
    ClearErrors
  dfh_uninstaller_lock_done:
  !insertmacro DFH_LOG "customInstall:uninstaller-lock-wait loops=$R6"
  Pop $R6
  Pop $R5
  Delete "$INSTDIR\${DFH_UNINSTALLER}.*.old"
  Delete "$INSTDIR\Uninstall Dafuhao.exe.*.old"
  Delete "$INSTDIR\${DFH_UNINSTALLER}.old"
  Delete "$INSTDIR\Uninstall Dafuhao.exe.old"
  ClearErrors
  !insertmacro DFH_LOG "customInstall:complete"
!macroend

!ifndef BUILD_UNINSTALLER
Function dfhHandleForeignUninstall
  StrCpy $R3 $uninstallerFileName
  StrCpy $R4 $installationDir
  !insertmacro DFH_LOG "customUnInstallCheck:start R0=$R0"
  IfErrors dfh_uninstall_launch_failed
  ${if} $R0 == 0
    !insertmacro DFH_LOG "customUnInstallCheck:ok"
    Return
  ${endif}
  !insertmacro DFH_LOG "customUnInstallCheck:nonzero uninstaller=$R3 olddir=$R4"
  ${if} $R4 != ""
  ${andIf} $R4 == $INSTDIR
    !insertmacro DFH_LOG "customUnInstallCheck:abort same-directory"
    MessageBox MB_OK|MB_ICONEXCLAMATION "$(uninstallFailed): $R0"
    SetErrorLevel 2
    Quit
  ${endif}
  StrLen $R8 "${UNINSTALL_APP_KEY}"
  StrLen $R9 "$R3"
  IntOp $R7 $R9 - $R8
  StrCpy $R6 0
  ${if} $R7 >= 0
    dfh_guid_scan:
      StrCpy $R5 "$R3" $R8 $R6
      ${if} $R5 == "${UNINSTALL_APP_KEY}"
        !insertmacro DFH_LOG "customUnInstallCheck:abort same-guid"
        MessageBox MB_OK|MB_ICONEXCLAMATION "$(uninstallFailed): $R0"
        SetErrorLevel 2
        Quit
      ${endif}
      ${if} $R6 < $R7
        IntOp $R6 $R6 + 1
        Goto dfh_guid_scan
      ${endif}
  ${endif}
  !insertmacro DFH_LOG "customUnInstallCheck:continue foreign-uninstall code=$R0"
  StrCpy $R0 0
  ClearErrors
  Return
  dfh_uninstall_launch_failed:
    !insertmacro DFH_LOG "customUnInstallCheck:launch-failed continue"
    ClearErrors
    Return
FunctionEnd
!endif

!macro customUnInstallCheck
  Call dfhHandleForeignUninstall
!macroend

!macro customUnInit
  !insertmacro DFH_LOG "customUnInit:start"
  Call un.dfhKillRunning
  !insertmacro DFH_LOG "customUnInit:complete"
!macroend

!endif ; DFH_CUSTOM_INCLUDE_PRESENT
