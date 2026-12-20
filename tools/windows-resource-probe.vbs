Option Explicit

' Run the fixed resource probe hidden from creation, without cmd.exe or shell redirection.
If WScript.Arguments.Count <> 4 Then WScript.Quit 2

Dim shell, powershell, command, targetPid, result
Set shell = CreateObject("WScript.Shell")
powershell = shell.ExpandEnvironmentStrings("%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe")
targetPid = WScript.Arguments(1)
If Not IsNumeric(targetPid) Then WScript.Quit 2
If CLng(targetPid) < 1 Then WScript.Quit 2

command = Quote(powershell) & " -NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File " _
    & Quote(WScript.Arguments(0)) & " -TargetPid " & CStr(CLng(targetPid)) _
    & " -OutputPath " & Quote(WScript.Arguments(2)) & " -ErrorPath " & Quote(WScript.Arguments(3))
result = shell.Run(command, 0, True)
WScript.Quit result

Function Quote(value)
    If InStr(value, Chr(34)) > 0 Or InStr(value, vbCr) > 0 Or InStr(value, vbLf) > 0 Then WScript.Quit 2
    Quote = Chr(34) & value & Chr(34)
End Function
