// DS AXIS Desktop: the small things everything else uses (folders, log, settings, JSON, processes).
using System;
using System.Collections;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

namespace DsAxis.Desktop
{
    static class Dirs
    {
        public static string Data = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "DS AXIS Desktop");
        public static string Work { get { return Path.Combine(Data, "work"); } }
        public static string LogFile { get { return Path.Combine(Data, "log.txt"); } }
        public static string ConfigFile { get { return Path.Combine(Data, "config.json"); } }

        /// <summary>Where 1.0.0 copied itself to. Later versions stay where the person put them, and delete it.</summary>
        public static string OldCopy
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs", "DS AXIS Desktop", "DSAxisDesktop.exe"); }
        }
    }

    /// <summary>JSON as dictionaries and lists.</summary>
    static class J
    {
        static JavaScriptSerializer Make() { return new JavaScriptSerializer { MaxJsonLength = int.MaxValue, RecursionLimit = 200 }; }
        public static string Write(object o) { return Make().Serialize(o); }
        public static Dictionary<string, object> Read(string s) { return Make().DeserializeObject(s) as Dictionary<string, object>; }

        public static object Get(object d, string k)
        {
            var m = d as Dictionary<string, object>;
            object v;
            return m != null && m.TryGetValue(k, out v) ? v : null;
        }
        public static string S(object d, string k) { var v = Get(d, k); return v == null ? null : Convert.ToString(v, System.Globalization.CultureInfo.InvariantCulture); }
        public static int I(object d, string k)
        {
            int n;
            return int.TryParse(S(d, k), out n) ? n : 0;
        }
        public static bool B(object d, string k) { var v = Get(d, k); return v is bool && (bool)v; }
        public static Dictionary<string, object> D(object d, string k) { return Get(d, k) as Dictionary<string, object> ?? new Dictionary<string, object>(); }
        public static List<Dictionary<string, object>> L(object d, string k)
        {
            var v = Get(d, k) as IEnumerable;
            return v == null || v is string ? new List<Dictionary<string, object>>() : v.OfType<Dictionary<string, object>>().ToList();
        }
        public static Dictionary<string, object> Obj(params object[] pairs)
        {
            var o = new Dictionary<string, object>();
            for (int i = 0; i + 1 < pairs.Length; i += 2) { o[(string)pairs[i]] = pairs[i + 1]; }
            return o;
        }
    }

    /// <summary>log.txt in the app's folder. During a run its lines also go to DS AXIS (Settings > its last runs > Log).</summary>
    static class Log
    {
        static readonly object Lock = new object();
        static List<string> forServer;
        public static event Action<string> Added;

        public static void Line(string text)
        {
            text = (text ?? "").Replace("\r", "").TrimEnd();
            var line = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + text;
            lock (Lock)
            {
                try
                {
                    Directory.CreateDirectory(Dirs.Data);
                    var f = new FileInfo(Dirs.LogFile);
                    if (f.Exists && f.Length > 2000000)
                    {
                        var old = Path.Combine(Dirs.Data, "log.old.txt");
                        File.Copy(f.FullName, old, true);
                        File.WriteAllText(f.FullName, "");
                    }
                    File.AppendAllText(Dirs.LogFile, line + Environment.NewLine, new UTF8Encoding(false));
                }
                catch (IOException) { }
                catch (UnauthorizedAccessException) { }
                if (forServer != null) { forServer.Add(line.Substring(11)); }
            }
            if (Program.Console) { Console.WriteLine(line); }
            var a = Added;
            if (a != null) { a(line); }
        }

        public static void Share(bool on) { lock (Lock) { forServer = on ? new List<string>() : null; } }

        /// <summary>The lines DS AXIS has not got yet.</summary>
        public static List<string> Take()
        {
            lock (Lock)
            {
                if (forServer == null) { return new List<string>(); }
                var l = forServer.Take(400).ToList();
                forServer.RemoveRange(0, l.Count);
                return l;
            }
        }

        public static void Back(List<string> lines) { lock (Lock) { if (forServer != null) { forServer.InsertRange(0, lines); } } }
    }

    sealed class SiteFolder
    {
        public int Id;
        public string Name = "", Url = "", Business = "", Folder = "", Branch = "", Remote = "";
        public bool Ready { get { return Folder != "" && Branch != ""; } }
    }

    /// <summary>config.json. The key is kept encrypted for this Windows user (DPAPI).</summary>
    sealed class Config
    {
        public string Server = "", Account = "", ClaudePath = "", Model = "opus", RunningVersion = "";
        public DateTime? RetryAt;
        public int Retries;
        public int WatchMinutes = 10, LookMinutes = 5;
        public List<SiteFolder> Sites = new List<SiteFolder>();
        string keyEnc = "";

        public bool Paired { get { return Server != "" && keyEnc != ""; } }

        public string Key
        {
            get
            {
                if (keyEnc == "") { return ""; }
                try { return Encoding.UTF8.GetString(ProtectedData.Unprotect(Convert.FromBase64String(keyEnc), null, DataProtectionScope.CurrentUser)); }
                catch (CryptographicException) { return ""; }
                catch (FormatException) { return ""; }
            }
            set { keyEnc = string.IsNullOrEmpty(value) ? "" : Convert.ToBase64String(ProtectedData.Protect(Encoding.UTF8.GetBytes(value), null, DataProtectionScope.CurrentUser)); }
        }

        /// <summary>The connection code of DS AXIS > SEO Manager > Settings: DSAXIS1-(base64url of {"u": server, "k": key}).</summary>
        public void Connect(string code)
        {
            code = new string((code ?? "").Where(c => !char.IsWhiteSpace(c)).ToArray());
            const string prefix = "DSAXIS1-";
            Dictionary<string, object> d = null;
            if (code.StartsWith(prefix, StringComparison.Ordinal))
            {
                var b = code.Substring(prefix.Length).Replace('-', '+').Replace('_', '/');
                b += new string('=', (4 - b.Length % 4) % 4);
                try { d = J.Read(Encoding.UTF8.GetString(Convert.FromBase64String(b))); }
                catch (FormatException) { }
                catch (ArgumentException) { }
            }
            Uri u;
            var key = J.S(d, "k") ?? "";
            if (d == null || !key.StartsWith("seoapp_", StringComparison.Ordinal) || !Uri.TryCreate(J.S(d, "u"), UriKind.Absolute, out u) || (u.Scheme != "https" && u.Scheme != "http"))
            {
                throw new UserError("This is not a connection code. Copy the whole line from DS AXIS > SEO Manager > Settings > Desktop app.");
            }
            var local = u.IsLoopback || u.Host.EndsWith(".test", StringComparison.OrdinalIgnoreCase);
            // the key goes with every request: never over plain http, except to this computer itself
            Server = (u.Scheme == "http" && !local ? "https://" + u.Host : u.GetLeftPart(UriPartial.Authority)) + u.AbsolutePath.TrimEnd('/');
            Key = key;
        }

        public SiteFolder Site(int id) { return Sites.FirstOrDefault(s => s.Id == id); }

        public static Config Load()
        {
            var c = new Config();
            Dictionary<string, object> d = null;
            // the one before is kept: a computer that goes off while a file is written can leave it there with nothing in it
            foreach (var file in new[] { Dirs.ConfigFile, Dirs.ConfigFile + ".old" })
            {
                try { if (File.Exists(file)) { d = J.Read(File.ReadAllText(file, Encoding.UTF8)); } }
                catch (Exception e) when (e is IOException || e is ArgumentException || e is InvalidOperationException) { Log.Line(Path.GetFileName(file) + " could not be read: " + e.Message); }
                if (d != null) { break; }
            }
            if (d == null) { return c; }
            c.Server = J.S(d, "server") ?? "";
            c.keyEnc = J.S(d, "key") ?? "";
            c.Account = J.S(d, "account") ?? "";
            c.ClaudePath = J.S(d, "claude") ?? "";
            c.Model = J.S(d, "model") ?? "opus";
            c.RunningVersion = J.S(d, "version") ?? "";
            DateTime at;
            if (DateTime.TryParse(J.S(d, "retryAt"), null, System.Globalization.DateTimeStyles.RoundtripKind, out at)) { c.RetryAt = at; }
            c.Retries = J.I(d, "retries");
            if (J.Get(d, "watchMinutes") != null) { c.WatchMinutes = J.I(d, "watchMinutes"); }
            foreach (var s in J.L(d, "sites"))
            {
                c.Sites.Add(new SiteFolder
                {
                    Id = J.I(s, "id"), Name = J.S(s, "name") ?? "", Url = J.S(s, "url") ?? "", Business = J.S(s, "business") ?? "",
                    Folder = J.S(s, "folder") ?? "", Branch = J.S(s, "branch") ?? "", Remote = J.S(s, "remote") ?? "",
                });
            }
            return c;
        }

        static readonly object SaveLock = new object();

        public void Save()
        {
            lock (SaveLock)
            {
                Directory.CreateDirectory(Dirs.Data);
                var d = J.Obj("server", Server, "key", keyEnc, "account", Account, "claude", ClaudePath, "model", Model, "version", RunningVersion,
                    "retryAt", RetryAt.HasValue ? RetryAt.Value.ToString("o") : null, "retries", Retries, "watchMinutes", WatchMinutes,
                    "sites", Sites.Select(s => J.Obj("id", s.Id, "name", s.Name, "url", s.Url, "business", s.Business, "folder", s.Folder, "branch", s.Branch, "remote", s.Remote)).ToArray());
                var tmp = Dirs.ConfigFile + ".new";
                var bytes = new UTF8Encoding(false).GetBytes(J.Write(d));
                using (var f = new FileStream(tmp, FileMode.Create, FileAccess.Write)) { f.Write(bytes, 0, bytes.Length); f.Flush(true); }   // on the disk, not only in memory
                if (File.Exists(Dirs.ConfigFile)) { File.Replace(tmp, Dirs.ConfigFile, Dirs.ConfigFile + ".old"); } else { File.Move(tmp, Dirs.ConfigFile); }
            }
        }

        /// <summary>The websites DS AXIS has now; the folders picked here are kept.</summary>
        public bool Merge(List<Dictionary<string, object>> sites)
        {
            var now = sites.Select(s =>
            {
                var old = Site(J.I(s, "id"));
                return new SiteFolder
                {
                    Id = J.I(s, "id"), Name = J.S(s, "name") ?? "", Url = J.S(s, "url") ?? "", Business = J.S(s, "business") ?? "",
                    Folder = old == null ? "" : old.Folder, Branch = old == null ? "" : old.Branch, Remote = old == null ? "" : old.Remote,
                };
            }).ToList();
            Func<List<SiteFolder>, string> sig = l => string.Join("\n", l.Select(s => s.Id + "|" + s.Name + "|" + s.Url + "|" + s.Business));
            if (sig(now) == sig(Sites)) { return false; }
            Sites = now;
            return true;
        }
    }

    /// <summary>Something to tell the person as it is.</summary>
    class UserError : Exception { public UserError(string m) : base(m) { } }

    /// <summary>Not this run's fault, and gone later (Claude's limit, no internet, signed out): the run is tried again in some hours.</summary>
    sealed class WaitError : UserError { public WaitError(string m) : base(m) { } }

    sealed class ProcResult
    {
        public int Code = -1;
        public string Out = "", Err = "";
        public bool TimedOut;
        public bool Ok { get { return Code == 0 && !TimedOut; } }
        public string Said { get { var s = (Err.Trim() + "\n" + Out.Trim()).Trim(); return s.Length > 700 ? s.Substring(0, 700) + "…" : s; } }
    }

    static class Proc
    {
        /// <summary>
        /// Runs a program without a window and gives back what it wrote. Everything it started ends with it: on time-out,
        /// on Quit, and when this app itself is ended (a Windows job object).
        /// </summary>
        public static ProcResult Run(string file, string[] args, string cwd, string stdin = null, int seconds = 120, Dictionary<string, string> env = null, CancellationToken stop = default(CancellationToken))
        {
            stop.ThrowIfCancellationRequested();
            var r = new ProcResult();
            var si = new ProcessStartInfo(file, string.Join(" ", args.Select(Quote)))
            {
                WorkingDirectory = cwd ?? "", UseShellExecute = false, CreateNoWindow = true,
                RedirectStandardInput = true, RedirectStandardOutput = true, RedirectStandardError = true,
                StandardOutputEncoding = new UTF8Encoding(false), StandardErrorEncoding = new UTF8Encoding(false),
            };
            foreach (var k in si.EnvironmentVariables.Keys.Cast<string>().Where(k => k.StartsWith("CLAUDE", StringComparison.OrdinalIgnoreCase) && !k.Equals("CLAUDE_CONFIG_DIR", StringComparison.OrdinalIgnoreCase)).ToList())
            {
                si.EnvironmentVariables.Remove(k);   // opened from inside a Claude Code session: its variables are not ours
            }
            foreach (var kv in env ?? new Dictionary<string, string>()) { si.EnvironmentVariables[kv.Key] = kv.Value; }
            using (var job = new Job())
            using (var p = new Process { StartInfo = si })
            {
                var o = new StringBuilder();
                var e = new StringBuilder();
                p.OutputDataReceived += (s, a) => { if (a.Data != null) { lock (o) { o.Append(a.Data).Append('\n'); } } };
                p.ErrorDataReceived += (s, a) => { if (a.Data != null) { lock (e) { e.Append(a.Data).Append('\n'); } } };
                try { p.Start(); }
                catch (Win32Exception x) { throw new UserError(Path.GetFileName(file) + " could not be started: " + x.Message); }
                job.Add(p);
                p.BeginOutputReadLine();
                p.BeginErrorReadLine();
                try
                {
                    if (stdin != null)
                    {
                        var b = new UTF8Encoding(false).GetBytes(stdin);
                        p.StandardInput.BaseStream.Write(b, 0, b.Length);
                        p.StandardInput.BaseStream.Flush();
                    }
                    p.StandardInput.Close();
                }
                catch (IOException) { }   // it ended before it read everything
                var until = DateTime.UtcNow.AddSeconds(seconds);
                while (!p.WaitForExit(250))
                {
                    if (stop.IsCancellationRequested) { job.End(); p.WaitForExit(3000); throw new OperationCanceledException(stop); }
                    if (DateTime.UtcNow > until) { r.TimedOut = true; job.End(); p.WaitForExit(3000); break; }
                }
                if (!r.TimedOut) { if (!p.WaitForExit(5000)) { } p.WaitForExit(); r.Code = p.ExitCode; }
                lock (o) { r.Out = o.ToString(); }
                lock (e) { r.Err = e.ToString(); }
            }
            return r;
        }

        /// <summary>One argument the way Windows programs read their command line back.</summary>
        public static string Quote(string a)
        {
            if (a != "" && a.IndexOfAny(new[] { ' ', '\t', '\n', '\v', '"' }) < 0) { return a; }
            var s = new StringBuilder("\"");
            for (int i = 0; ; i++)
            {
                int back = 0;
                while (i < a.Length && a[i] == '\\') { i++; back++; }
                if (i == a.Length) { s.Append('\\', back * 2); break; }
                if (a[i] == '"') { s.Append('\\', back * 2 + 1); } else { s.Append('\\', back); }
                s.Append(a[i]);
            }
            return s.Append('"').ToString();
        }

        /// <summary>A program on the PATH, or null.</summary>
        public static string Which(string exe)
        {
            foreach (var dir in (Environment.GetEnvironmentVariable("PATH") ?? "").Split(';'))
            {
                try { var f = Path.Combine(dir.Trim().Trim('"'), exe); if (dir.Trim() != "" && File.Exists(f)) { return f; } }
                catch (ArgumentException) { }
            }
            return null;
        }
    }

    /// <summary>A Windows job object: closing it ends every process in it.</summary>
    sealed class Job : IDisposable
    {
        IntPtr h;

        public Job()
        {
            h = CreateJobObject(IntPtr.Zero, null);
            var info = new JOBOBJECT_EXTENDED_LIMIT_INFORMATION();
            info.BasicLimitInformation.LimitFlags = 0x2000;   // JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE
            int n = Marshal.SizeOf(info);
            var p = Marshal.AllocHGlobal(n);
            try { Marshal.StructureToPtr(info, p, false); SetInformationJobObject(h, 9, p, (uint)n); }
            finally { Marshal.FreeHGlobal(p); }
        }

        public void Add(Process p) { try { AssignProcessToJobObject(h, p.Handle); } catch (InvalidOperationException) { } }
        public void End() { if (h != IntPtr.Zero) { TerminateJobObject(h, 1); } }
        public void Dispose() { if (h != IntPtr.Zero) { CloseHandle(h); h = IntPtr.Zero; } }

        [StructLayout(LayoutKind.Sequential)]
        struct JOBOBJECT_BASIC_LIMIT_INFORMATION
        {
            public long PerProcessUserTimeLimit, PerJobUserTimeLimit;
            public uint LimitFlags;
            public UIntPtr MinimumWorkingSetSize, MaximumWorkingSetSize;
            public uint ActiveProcessLimit;
            public UIntPtr Affinity;
            public uint PriorityClass, SchedulingClass;
        }

        [StructLayout(LayoutKind.Sequential)]
        struct IO_COUNTERS { public ulong A, B, C, D, E, F; }

        [StructLayout(LayoutKind.Sequential)]
        struct JOBOBJECT_EXTENDED_LIMIT_INFORMATION
        {
            public JOBOBJECT_BASIC_LIMIT_INFORMATION BasicLimitInformation;
            public IO_COUNTERS IoInfo;
            public UIntPtr ProcessMemoryLimit, JobMemoryLimit, PeakProcessMemoryUsed, PeakJobMemoryUsed;
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] static extern IntPtr CreateJobObject(IntPtr a, string name);
        [DllImport("kernel32.dll")] static extern bool SetInformationJobObject(IntPtr h, int type, IntPtr info, uint n);
        [DllImport("kernel32.dll")] static extern bool AssignProcessToJobObject(IntPtr h, IntPtr process);
        [DllImport("kernel32.dll")] static extern bool TerminateJobObject(IntPtr h, uint code);
        [DllImport("kernel32.dll")] static extern bool CloseHandle(IntPtr h);
    }

    static class Awake
    {
        [DllImport("kernel32.dll")] static extern uint SetThreadExecutionState(uint flags);

        /// <summary>The computer does not go to sleep by itself while websites are being fixed (the screen may).</summary>
        public static void Keep(bool on) { SetThreadExecutionState(on ? 0x80000001 : 0x80000000); }
    }
}
