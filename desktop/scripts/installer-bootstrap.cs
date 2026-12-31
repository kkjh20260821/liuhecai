using System;
using System.Diagnostics;
using System.IO;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Windows.Forms;

[assembly: AssemblyTitle("大富豪 安装程序")]
[assembly: AssemblyProduct("大富豪")]
[assembly: AssemblyVersion("__VERSION__")]

internal static class InstallerBootstrap
{
    private const string PayloadMarker = "DFH_NSIS_BOOT_V1";
    private const int TrailerLength = 56;

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetTempFileName(string directory, string prefix, uint unique, StringBuilder name);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetShortPathName(string path, StringBuilder buffer, uint bufferLength);

    [STAThread]
    private static int Main(string[] args)
    {
        string workDirectory = null;
        try
        {
            string tempDirectory;
            workDirectory = CreateWorkDirectory(out tempDirectory);
            Log(tempDirectory, "work=" + workDirectory);
            KillLegacyProcesses(tempDirectory);
            string installer = Path.Combine(workDirectory, "setup.exe");
            ExtractInstaller(installer);
            TryDeleteZoneIdentifier(installer);
            Log(tempDirectory, "extracted=" + installer + " size=" + new FileInfo(installer).Length);

            string nsisTemp = ResolveNsisTemp(tempDirectory);
            Log(tempDirectory, "nsis-temp=" + nsisTemp);
            string arguments = WithNcrc(OriginalArguments());
            // Do not touch ProcessStartInfo.EnvironmentVariables: .NET Framework throws
            // ArgumentException when the parent env has both NO_PROXY and no_proxy.
            string command = "set \"TEMP=" + nsisTemp + "\" && set \"TMP=" + nsisTemp + "\" && \"" + installer + "\"";
            if (arguments.Length > 0) command += " " + arguments;
            Log(tempDirectory, "cmd=" + command);
            var start = new ProcessStartInfo("cmd.exe", "/C " + command);
            start.UseShellExecute = false;
            start.WorkingDirectory = workDirectory;
            start.CreateNoWindow = true;
            using (var process = Process.Start(start))
            {
                process.WaitForExit();
                Log(tempDirectory, "nsis-exit=" + process.ExitCode);
                PersistNsisLog(workDirectory, tempDirectory);
                if (process.ExitCode != 0)
                {
                    // Keep the NSIS log and temp contents for failed runs, but
                    // remove the large extracted installer payload.
                    try { File.Delete(installer); }
                    catch (Exception error) { Log(tempDirectory, "failed-payload-cleanup-error=" + error.Message); }
                    Log(tempDirectory, "nsis-failure-work=" + workDirectory);
                }
                else
                {
                    RemoveWorkDirectory(workDirectory);
                }
                workDirectory = null;
                return process.ExitCode;
            }
        }
        catch (Exception error)
        {
            try { File.AppendAllText(Path.Combine(Path.GetTempPath(), "dfh-installer.log"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + " " + error + Environment.NewLine); }
            catch { }
            if (!Array.Exists(args, argument => argument == "/S"))
            {
                MessageBox.Show("安装程序无法准备安装文件。请将安装包复制到当前用户可写的文件夹后重试。\r\n\r\n" + error.Message,
                    "大富豪 安装程序", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
            return 1603;
        }
        finally
        {
            RemoveWorkDirectory(workDirectory);
        }
    }

    private static string CreateWorkDirectory(out string tempDirectory)
    {
        string selfDir = null;
        try { selfDir = Path.GetDirectoryName(SelfPath()); }
        catch { }

        string localAppData = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);
        string windowsDir = Environment.GetEnvironmentVariable("SystemRoot") ?? @"C:\Windows";
        string drive = Environment.GetEnvironmentVariable("SystemDrive") ?? "C:";
        string[] roots = {
            Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "Temp"),
            Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonDocuments), "Temp"),
            drive + @"\Users\Public\Temp",
            drive + @"\Temp",
            drive + @"\dfhtmp",
            Path.GetTempPath(),
            Environment.GetEnvironmentVariable("TMP"),
            Environment.GetEnvironmentVariable("TEMP"),
            String.IsNullOrEmpty(localAppData) ? null : Path.Combine(localAppData, "Temp"),
            Path.Combine(windowsDir, "Temp"),
            selfDir,
            AppDomain.CurrentDomain.BaseDirectory
        };

        // NSIS can fail to create its plugin files when TEMP contains a Unicode
        // or unusually long path. Search every candidate for a short ASCII path
        // before falling back to any path that merely happens to be writable.
        for (int pass = 0; pass < 2; pass++)
        {
            bool asciiOnly = pass == 0;
            foreach (string root in roots)
            {
                string directory = TryCreateWorkDirectory(root, asciiOnly, out tempDirectory);
                if (directory != null) return directory;
            }
        }
        throw new IOException("找不到可写的安装临时目录。");
    }

    private static string TryCreateWorkDirectory(string root, bool asciiOnly, out string tempDirectory)
    {
        tempDirectory = null;
        if (String.IsNullOrWhiteSpace(root)) return null;
        string directory = null;
        try
        {
            Directory.CreateDirectory(root);
            string shortRoot = ToShortPath(Path.GetFullPath(root));
            if (asciiOnly && !IsAscii(shortRoot)) return null;
            if (shortRoot.Length > 150) return null;

            string id = Guid.NewGuid().ToString("N").Substring(0, 5);
            directory = Path.Combine(shortRoot, "dfh" + id);
            Directory.CreateDirectory(directory);
            tempDirectory = Path.Combine(directory, "t");
            Directory.CreateDirectory(tempDirectory);
            directory = ToShortPath(directory);
            tempDirectory = ToShortPath(tempDirectory);
            if (asciiOnly && (!IsAscii(directory) || !IsAscii(tempDirectory)))
                throw new IOException("临时路径包含非 ASCII 字符。");
            ProbeTempDirectory(tempDirectory);
            if (tempDirectory.Length > 120) throw new IOException("临时路径过长。");
            return directory;
        }
        catch (IOException) { RemoveWorkDirectory(directory); }
        catch (UnauthorizedAccessException) { RemoveWorkDirectory(directory); }
        catch (ArgumentException) { }
        catch (NotSupportedException) { }
        catch (System.Security.SecurityException) { RemoveWorkDirectory(directory); }
        tempDirectory = null;
        return null;
    }

    private static void ProbeTempDirectory(string directory)
    {
        var probe = new StringBuilder(1024);
        string tempPath = directory.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar) + Path.DirectorySeparatorChar;
        if (GetTempFileName(tempPath, "nst", 0, probe) == 0)
            throw new IOException("无法写入临时目录。");
        try { File.Delete(probe.ToString()); }
        catch { }
    }

    // Return a TEMP path that NSIS can write to.
    // The bootstrap work directory is preferred because it is already probed, but
    // it may be on a path where short-path names are disabled (NtfsDisable8dot3NameCreation)
    // or on a volume that NSIS's GetTempFileName rejects.  Fall back through several
    // candidates until one succeeds the same GetTempFileName probe NSIS uses.
    private static string ResolveNsisTemp(string workTempDirectory)
    {
        string[] candidates = {
            workTempDirectory.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar),
            Path.GetTempPath().TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar),
            (Environment.GetEnvironmentVariable("TEMP") ?? "").TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar),
            (Environment.GetEnvironmentVariable("TMP") ?? "").TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar),
        };
        foreach (string candidate in candidates)
        {
            if (String.IsNullOrEmpty(candidate)) continue;
            try
            {
                string resolved = Path.GetFullPath(candidate);
                Directory.CreateDirectory(resolved);
                resolved = ToShortPath(resolved).TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
                if (resolved.Length > 120 || !IsAscii(resolved)) continue;
                var probe = new StringBuilder(1024);
                string probeDir = resolved + Path.DirectorySeparatorChar;
                if (GetTempFileName(probeDir, "nst", 0, probe) != 0)
                {
                    try { File.Delete(probe.ToString()); } catch { }
                    return resolved;
                }
            }
            catch { }
        }
        throw new IOException("找不到可写的短 ASCII 安装临时目录。请检查 TEMP/TMP 权限，或恢复 Windows 默认临时目录后重试。");
    }

    private static string ToShortPath(string path)
    {
        if (String.IsNullOrEmpty(path)) return path;
        var buffer = new StringBuilder(260);
        uint length = GetShortPathName(path, buffer, (uint)buffer.Capacity);
        if (length == 0 || length >= buffer.Capacity) return path;
        string shortened = buffer.ToString();
        return String.IsNullOrEmpty(shortened) ? path : shortened;
    }

    private static bool IsAscii(string value)
    {
        if (String.IsNullOrEmpty(value)) return false;
        for (int i = 0; i < value.Length; i++)
            if (value[i] > 127) return false;
        return true;
    }

    private static string SelfPath()
    {
        try
        {
            string p = Process.GetCurrentProcess().MainModule.FileName;
            if (!String.IsNullOrEmpty(p) && File.Exists(p)) return p;
        }
        catch { }
        try
        {
            string p = Assembly.GetExecutingAssembly().Location;
            if (!String.IsNullOrEmpty(p) && File.Exists(p)) return p;
        }
        catch { }
        string arg0 = Environment.GetCommandLineArgs()[0];
        if (File.Exists(arg0)) return arg0;
        throw new InvalidOperationException("无法确定安装程序自身路径。");
    }

    private static void ExtractInstaller(string destination)
    {
        using (var source = File.OpenRead(SelfPath()))
        using (var reader = new BinaryReader(source, Encoding.UTF8, true))
        {
            source.Seek(-TrailerLength, SeekOrigin.End);
            long length = reader.ReadInt64();
            byte[] expectedHash = reader.ReadBytes(32);
            string marker = Encoding.ASCII.GetString(reader.ReadBytes(16));
            if (marker != PayloadMarker || length <= 0 || length > source.Length - TrailerLength)
                throw new InvalidDataException("安装包不完整，请重新获取安装包。");

            source.Position = source.Length - TrailerLength - length;
            using (var output = new FileStream(destination, FileMode.CreateNew, FileAccess.ReadWrite, FileShare.None))
            {
                var buffer = new byte[81920];
                long remaining = length;
                while (remaining > 0)
                {
                    int count = source.Read(buffer, 0, (int)Math.Min(buffer.Length, remaining));
                    if (count == 0) throw new EndOfStreamException("安装包不完整。");
                    output.Write(buffer, 0, count);
                    remaining -= count;
                }
                output.Position = 0;
                using (var sha = SHA256.Create())
                {
                    if (Convert.ToBase64String(sha.ComputeHash(output)) != Convert.ToBase64String(expectedHash))
                        throw new InvalidDataException("安装包校验失败，请重新获取安装包。");
                }
            }
        }
    }

    private static string OriginalArguments()
    {
        string commandLine = Environment.CommandLine;
        string executable = SelfPath();
        int end;
        if (commandLine.Length > 0 && commandLine[0] == '"') end = commandLine.IndexOf('"', 1) + 1;
        else if (commandLine.StartsWith(executable, StringComparison.OrdinalIgnoreCase)) end = executable.Length;
        else
        {
            int space = commandLine.IndexOf(' ');
            end = space < 0 ? commandLine.Length : space;
        }
        if (end < 0 || end > commandLine.Length) return "";
        return commandLine.Substring(end).TrimStart();
    }

    private static string WithNcrc(string arguments)
    {
        if (arguments.IndexOf("/NCRC", StringComparison.OrdinalIgnoreCase) >= 0) return arguments;
        if (arguments.Length == 0) return "/NCRC";
        return "/NCRC " + arguments;
    }

    private static void TryDeleteZoneIdentifier(string path)
    {
        try { File.Delete(path + ":Zone.Identifier"); }
        catch { }
    }

    private static void Log(string directory, string message)
    {
        try
        {
            string line = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + " " + message + Environment.NewLine;
            File.AppendAllText(Path.Combine(directory, "dfh-boot.log"), line);
            File.AppendAllText(Path.Combine(Path.GetTempPath(), "dfh-installer.log"), line);
        }
        catch { }
    }

    private static void PersistNsisLog(string workDirectory, string nsisTemp)
    {
        string source = Path.Combine(workDirectory, "dfh-nsis.log");
        string localAppData = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);
        string destination = Path.Combine(localAppData, "Dafuhao", "installer-diagnostic.log");
        bool exists = File.Exists(source);
        string header = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") +
            " nsis-log-capture source=" + source + " exists=" + exists + Environment.NewLine;

        // The work directory is the only location guaranteed to stay writable,
        // so keep the durable copy of the captured log there first.
        string workCopy = Path.Combine(workDirectory, "installer-diagnostic.log");
        try { File.AppendAllText(workCopy, header); }
        catch (Exception error) { Log(nsisTemp, "diagnostic-log-work-error=" + Sanitize(error.Message)); }
        if (!exists)
        {
            Log(nsisTemp, "nsis-log=not-found");
            return;
        }

        try
        {
            string content = File.ReadAllText(source);
            File.AppendAllText(workCopy, content + Environment.NewLine);
            bool persistedLocally = false;
            try
            {
                Directory.CreateDirectory(Path.GetDirectoryName(destination));
                File.AppendAllText(destination, header + content + Environment.NewLine);
                persistedLocally = true;
            }
            catch (Exception error)
            {
                Log(nsisTemp, "diagnostic-log-local-error=" + Sanitize(error.Message));
            }
            try
            {
                File.AppendAllText(Path.Combine(Path.GetTempPath(), "dfh-nsis.log"), header + content + Environment.NewLine);
            }
            catch { }
            Log(nsisTemp, persistedLocally ? "nsis-log=persisted" : "nsis-log=persisted-work-only");
        }
        catch (Exception error)
        {
            Log(nsisTemp, "diagnostic-log-copy-error=" + Sanitize(error.Message));
        }
    }

    private static void KillLegacyProcesses(string logDirectory)
    {
        string taskkill = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "taskkill.exe");
        string[] images = { "Dafuhao.exe", "大富豪.exe", "bridge_server.exe", "chatbot_server.exe", "injector.exe", "redis-server.exe" };
        foreach (string image in images)
        {
            string label = LogLabel(image);
            bool running = true;
            try
            {
                running = Process.GetProcessesByName(Path.GetFileNameWithoutExtension(image)).Length > 0;
            }
            catch { }
            if (!running)
            {
                // taskkill exits 128 with a localized "process not found"
                // error in this case; skipping keeps the log free of noise.
                Log(logDirectory, "bootstrap-taskkill image=" + label + " skip=not-running");
                continue;
            }
            try
            {
                var start = new ProcessStartInfo(taskkill, "/F /T /IM \"" + image + "\"");
                start.UseShellExecute = false;
                start.CreateNoWindow = true;
                using (var process = Process.Start(start))
                {
                    process.WaitForExit();
                    Log(logDirectory, "bootstrap-taskkill image=" + label + " exit=" + process.ExitCode);
                }
            }
            catch (Exception error)
            {
                Log(logDirectory, "bootstrap-taskkill image=" + label + " error=" + Sanitize(error.Message));
            }
        }
    }

    private static string LogLabel(string image)
    {
        foreach (char c in image)
            if (c > 127) return "legacy-cn";
        return image;
    }

    private static string Sanitize(string message)
    {
        if (String.IsNullOrEmpty(message)) return message;
        var builder = new StringBuilder(message.Length);
        foreach (char c in message)
            builder.Append(c <= 127 ? c : '?');
        return builder.ToString();
    }

    private static void RemoveWorkDirectory(string directory)
    {
        if (directory == null) return;
        try { Directory.Delete(directory, true); }
        catch (IOException) { }
        catch (UnauthorizedAccessException) { }
    }
}
