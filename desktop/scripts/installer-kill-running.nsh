; Close the running app so install/uninstall can replace files.
;
; Execution order inside the install Section:
;   CHECK_APP_RUNNING  → customCheckAppRunning  (kill + park + move uninstaller + wipe registry)
;   uninstallOldVersion                          (registry already gone → returns immediately)
;   installApplicationFiles                      (Uninstall *.exe already gone → writes cleanly)
;   customInstall                                (clean up leftover .old files)
;
; Never taskkill the uninstaller: during upgrade it runs from PLUGINSDIR
; and killing Uninstall *.exe aborts that uninstall.

!include LogicLib.nsh

!define DFH_APP_EXE "${PRODUCT_FILENAME}.exe"
!define DFH_UNINSTALLER "Uninstall ${PRODUCT_FILENAME}.exe"

; ── Kill all app processes ────────────────────────────────────────────────────
!macro DFH_KILL_BODY
  nsExec::Exec 'taskkill /F /IM "${DFH_APP_EXE}" /T'
  Pop $0
  nsExec::Exec 'taskkill /F /IM "Dafuhao.exe" /T'
  Pop $0
  nsExec::Exec 'taskkill /F /IM "bridge_server.exe" /T'
  Pop $0
  nsExec::Exec 'taskkill /F /IM "chatbot_server.exe" /T'
  Pop $0
  nsExec::Exec 'taskkill /F /IM "injector.exe" /T'
  Pop $0
  nsExec::Exec 'taskkill /F /IM "redis-server.exe" /T'
  Pop $0
  Sleep 400
!macroend

; ── Move one uninstaller file out of the way immediately ─────────────────────
; Must be called BEFORE installApplicationFiles so the File instruction can
; write the new Uninstall *.exe without hitting a "cannot open for writing" error.
; Uses GetTickCount (already in $R9 at call site) for a unique rename suffix.
; Falls back through MoveFileExW then plain Delete; ignores all errors so the
; installer never stalls even when the file is somehow still locked.
!macro DFH_MOVE_UNINSTALLER _FILE _ID
  IfFileExists "$INSTDIR\${_FILE}" 0 dfh_move_${_ID}
    SetFileAttributes "$INSTDIR\${_FILE}" NORMAL
    ; 1. plain Rename into same dir (fastest; works when no handle is held)
    ClearErrors
    Rename "$INSTDIR\${_FILE}" "$INSTDIR\${_FILE}.$R9.old"
    IfErrors 0 dfh_move_${_ID}
    ; 2. Rename to PLUGINSDIR (different volume OK in same session)
    ClearErrors
    Rename "$INSTDIR\${_FILE}" "$PLUGINSDIR\${_FILE}.old"
    IfErrors 0 dfh_move_${_ID}
    ; 3. MoveFileExW MOVEFILE_REPLACE_EXISTING(1)|MOVEFILE_WRITE_THROUGH(8)
    ClearErrors
    System::Call 'kernel32::MoveFileExW(w "$INSTDIR\${_FILE}", w "$PLUGINSDIR\${_FILE}.old", i 9) i .r0'
    IfErrors 0 dfh_move_${_ID}
    ; 4. shell move via cmd /C
    ClearErrors
    nsExec::Exec `"$SYSDIR\cmd.exe" /C move /Y "$INSTDIR\${_FILE}" "$PLUGINSDIR\${_FILE}.old"`
    Pop $0
    IfFileExists "$INSTDIR\${_FILE}" 0 dfh_move_${_ID}
    ; 5. plain Delete — last resort; ignore errors
    ClearErrors
    Delete "$INSTDIR\${_FILE}"
    ClearErrors
  dfh_move_${_ID}:
!macroend

; ── Park body: retry loop calling DFH_MOVE_UNINSTALLER ───────────────────────
!macro DFH_PARK_BODY
  System::Call 'kernel32::GetTickCount() i .R9'
  !insertmacro DFH_MOVE_UNINSTALLER "${DFH_UNINSTALLER}" "park_cur"
  !insertmacro DFH_MOVE_UNINSTALLER "Uninstall Dafuhao.exe" "park_leg"
  ClearErrors
!macroend

!ifndef BUILD_UNINSTALLER
Function dfhKillRunning
  !insertmacro DFH_KILL_BODY
FunctionEnd

Function dfhParkOldUninstaller
  !insertmacro DFH_PARK_BODY
FunctionEnd

Function dfhAfterDirPage
  Call dfhKillRunning
  Call dfhParkOldUninstaller
  Abort
FunctionEnd
!else
Function un.dfhKillRunning
  !insertmacro DFH_KILL_BODY
FunctionEnd
!endif

; ── customCheckAppRunning: runs inside the install Section, before File writes ─
!macro customCheckAppRunning
  !ifdef BUILD_UNINSTALLER
    Call un.dfhKillRunning
  !else
    !insertmacro DFH_LOG "checkAppRunning:start"

    ; Step 1 — kill all app processes
    Call dfhKillRunning

    ; Step 2 — move old uninstaller out of the way RIGHT NOW, before
    ;           installApplicationFiles tries to write the new one.
    ;           This is the only place that matters: customInstall runs after
    ;           installApplicationFiles and is too late.
    Call dfhParkOldUninstaller
    !insertmacro DFH_LOG "checkAppRunning:parked"

    ; Step 3 — wipe registry so uninstallOldVersion (called next in
    ;           installSection.nsh) finds no UninstallString and returns
    ;           immediately without running the old uninstaller.
    ;           DO NOT RMDir here: deleting the directory before File writes
    ;           causes uninstallOldVersion's ExecWait to fail 5× and then
    ;           show the "appCannotBeClosed" dialog.
    DeleteRegKey HKCU "Software\Microsoft\Windows\CurrentVersion\Uninstall\feed7726-4aff-5f22-ada4-9e24192c357f"
    DeleteRegKey HKCU "Software\feed7726-4aff-5f22-ada4-9e24192c357f"
    ClearErrors

    !insertmacro DFH_LOG "checkAppRunning:end"
  !endif
!macroend

!macro customHeader
  ; No Var declarations needed.
!macroend

!macro DFH_LOG _MSG
  Push $R8
  Push $R9
  StrCpy $R9 "$EXEDIR\dfh-nsis.log"
  FileOpen $R8 "$R9" "a"
  FileSeek $R8 0 END
  FileWrite $R8 "${_MSG}$\r$\n"
  FileClose $R8
  Pop $R9
  Pop $R8
!macroend

!macro customInit
  !insertmacro DFH_LOG "customInit:start"
  ; Kill running app early so files are not locked when pages render.
  ; Registry wipe is NOT done here: .onInit fires before any UI page, so a
  ; user who cancels early would wipe the registry without the install Section
  ; ever rewriting it.  The wipe happens in customCheckAppRunning instead.
  Call dfhKillRunning
  !insertmacro DFH_LOG "customInit:end"
!macroend

!macro customPageAfterChangeDir
  Page custom dfhAfterDirPage
!macroend

!macro customInstall
  !insertmacro DFH_LOG "customInstall:start"
  ; Clean up renamed .old uninstaller files from this and previous runs.
  Delete "$INSTDIR\${DFH_UNINSTALLER}.*.old"
  Delete "$INSTDIR\Uninstall Dafuhao.exe.*.old"
  Delete "$INSTDIR\${DFH_UNINSTALLER}.old"
  Delete "$INSTDIR\Uninstall Dafuhao.exe.old"
  ClearErrors
  !insertmacro DFH_LOG "customInstall:end"
!macroend

!macro customUnInit
  Call un.dfhKillRunning
!macroend
