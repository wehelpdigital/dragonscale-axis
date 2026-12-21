// DS AXIS Desktop: the start, the icon by the clock, and when a run begins.
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

namespace DsAxis.Desktop
{
    static class Program
    {
        /// <summary>Lines of the log also go to the console (--run-once).</summary>
        public static bool Console;
        /// <summary>--data: another folder for the settings (tests). It then leaves Windows' start-up alone.</summary>
        public static bool Portable;

        [STAThread]
        static int Main(string[] args)
        {
            ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
            ServicePointManager.DefaultConnectionLimit = 8;
            var once = args.Contains("--run-once");
            var at = Array.IndexOf(args, "--data");
            if (at >= 0 && at + 1 < args.Length) { Dirs.Data = Path.GetFullPath(args[at + 1]); Portable = true; }
            AppDomain.CurrentDomain.UnhandledException += (s, e) => Log.Line("Error: " + e.ExceptionObject);

            string id;
            using (var h = SHA256.Create()) { id = BitConverter.ToString(h.ComputeHash(Encoding.UTF8.GetBytes(Dirs.Data.ToLowerInvariant())), 0, 6).Replace("-", ""); }
            bool first;
            using (var mutex = new Mutex(true, @"Local\DSAXISDesktop-" + id, out first))
            using (var show = new EventWaitHandle(false, EventResetMode.AutoReset, @"Local\DSAXISDesktop-show-" + id))
            using (var quit = new EventWaitHandle(false, EventResetMode.AutoReset, @"Local\DSAXISDesktop-quit-" + id))
            {
                if (!first)
                {
                    if (once) { return 3; }
                    if (!Newer(BuildInfo.Version, Config.Load().RunningVersion)) { show.Set(); return 0; }
                    // a newer version was opened: the old one makes room
                    quit.Set();
                    var got = false;
                    try { got = mutex.WaitOne(TimeSpan.FromSeconds(15)); } catch (AbandonedMutexException) { got = true; }
                    if (!got)
                    {
                        quit.Reset();
                        MessageBox.Show("The app is fixing websites right now. Open this new version again when it is finished.", "DS AXIS Desktop", MessageBoxButtons.OK, MessageBoxIcon.Information);
                        return 1;
                    }
                }
                try
                {
                    if (once) { return Once(); }
                    Application.EnableVisualStyles();
                    Application.SetCompatibleTextRenderingDefault(false);
                    Application.ThreadException += (s, e) => Log.Line("Error: " + e.Exception);
                    Application.Run(new TrayApp(show, quit, args.Contains("--background")));
                    return 0;
                }
                finally { mutex.ReleaseMutex(); }
            }
        }

        /// <summary>One run now, without a window. 0 = done, 1 = it stopped.</summary>
        static int Once()
        {
            Console = true;
            var c = Config.Load();
            try
            {
                var d = new Api(c).Post("hello", J.Obj("folders", c.Sites.Where(s => s.Ready).Select(s => s.Id).ToArray()));
                if (c.Merge(J.L(d, "sites"))) { c.Save(); }
            }
            catch (UserError e) { Log.Line(e.Message); return 1; }
            var r = new Runner(c, CancellationToken.None, null).Run("now");
            return r.Status == "done" ? 0 : 1;
        }

        /// <summary>Is version a newer than b?</summary>
        public static bool Newer(string a, string b)
        {
            Version x, y;
            return Version.TryParse(a, out x) && (!Version.TryParse(b, out y) || x > y);
        }

        public static void Open(string what)
        {
            try { Process.Start(new ProcessStartInfo(what) { UseShellExecute = true }); }
            catch (Exception e) when (e is System.ComponentModel.Win32Exception || e is FileNotFoundException) { Log.Line("Could not open " + what + ": " + e.Message); }
        }
    }

    /// <summary>Starting with Windows, from the app's own folder (the download can then be deleted).</summary>
    static class Startup
    {
        const string Run = @"Software\Microsoft\Windows\CurrentVersion\Run", Name = "DS AXIS Desktop";

        public static void Set(bool on)
        {
            if (Program.Portable) { return; }
            try
            {
                using (var k = Registry.CurrentUser.CreateSubKey(Run))
                {
                    if (!on) { k.DeleteValue(Name, false); return; }
                    var me = Application.ExecutablePath;
                    if (!string.Equals(me, Dirs.Installed, StringComparison.OrdinalIgnoreCase))
                    {
                        Directory.CreateDirectory(Path.GetDirectoryName(Dirs.Installed));
                        File.Copy(me, Dirs.Installed, true);
                    }
                    k.SetValue(Name, "\"" + Dirs.Installed + "\" --background");
                }
            }
            catch (Exception e) when (e is IOException || e is UnauthorizedAccessException || e is System.Security.SecurityException) { Log.Line("Starting with Windows could not be set: " + e.Message); }
        }
    }

    sealed class TrayApp : ApplicationContext
    {
        public readonly Config Config = Config.Load();
        public Dictionary<string, object> Hello;          // what DS AXIS said last
        public string Problem = "", Doing = "", LastRun = "";
        public bool Busy, Asking;
        public DateTime? AskedAt;
        public event Action Changed;

        readonly NotifyIcon icon;
        readonly ToolStripMenuItem state, fix, halt;
        readonly System.Windows.Forms.Timer clock = new System.Windows.Forms.Timer { Interval = 15000 };
        readonly Control ui = new Control();
        readonly RegisteredWaitHandle showWait, quitWait;
        CancellationTokenSource stop;
        Thread worker;
        MainForm window;
        DateTime lookAt = DateTime.MinValue;
        string toldVersion = "", toldProblem = "";
        bool leaving, toldTray;

        public TrayApp(EventWaitHandle show, EventWaitHandle quit, bool background)
        {
            ui.CreateControl();
            var force = ui.Handle;   // so BeginInvoke works before any window is shown
            state = new ToolStripMenuItem("DS AXIS Desktop") { Enabled = false };
            fix = new ToolStripMenuItem("Fix now", null, (s, e) => FixNow());
            halt = new ToolStripMenuItem("Stop this run", null, (s, e) => Halt()) { Visible = false };
            var menu = new ContextMenuStrip();
            menu.Items.AddRange(new ToolStripItem[]
            {
                state, new ToolStripSeparator(), fix, halt,
                new ToolStripMenuItem("Status and settings", null, (s, e) => Window("status")) { Font = new Font(menu.Font, FontStyle.Bold) },
                new ToolStripMenuItem("Websites", null, (s, e) => Window("sites")),
                new ToolStripSeparator(),
                new ToolStripMenuItem("Open DS AXIS", null, (s, e) => Web("/seo-plans")),
                new ToolStripMenuItem("Open the log", null, (s, e) => OpenLog()),
                new ToolStripSeparator(),
                new ToolStripMenuItem("Quit", null, (s, e) => Quit(true)),
            });
            icon = new NotifyIcon { Icon = Art.Icon(SystemInformation.SmallIconSize), Text = "DS AXIS Desktop", ContextMenuStrip = menu, Visible = true };
            icon.MouseClick += (s, e) => { if (e.Button == MouseButtons.Left) { Window(null); } };
            icon.BalloonTipClicked += (s, e) => Window("status");
            showWait = ThreadPool.RegisterWaitForSingleObject(show, (o, t) => Post(() => Window(null)), null, -1, false);
            quitWait = ThreadPool.RegisterWaitForSingleObject(quit, (o, t) => Post(() => { if (!Busy) { Quit(false); } }), null, -1, false);
            SystemEvents.PowerModeChanged += Power;
            SystemEvents.SessionEnding += Ending;

            Config.RunningVersion = BuildInfo.Version;
            Config.Save();
            Log.Line("DS AXIS Desktop " + BuildInfo.Version + " started.");
            if (Config.Paired) { Startup.Set(Config.AutoStart); }
            clock.Tick += (s, e) => Tick();
            clock.Start();
            if (!Config.Paired) { Window("settings"); } else { Look(); if (!background) { Window(null); } }
        }

        void Post(Action a)
        {
            if (leaving) { return; }
            try { ui.BeginInvoke(a); } catch (InvalidOperationException) { }
        }

        void Power(object s, PowerModeChangedEventArgs e) { if (e.Mode == PowerModes.Resume) { Post(() => lookAt = DateTime.Now.AddSeconds(25)); } }
        void Ending(object s, SessionEndingEventArgs e) { if (stop != null) { stop.Cancel(); } }

        void Tell()
        {
            var t = Busy ? (Doing == "" ? "Fixing" : Doing) : Problem != "" ? Problem : !Config.Paired ? "Not connected yet" : NextText();
            state.Text = t.Length > 80 ? t.Substring(0, 79) + "…" : t;
            t = "DS AXIS: " + t;
            icon.Text = t.Length > 63 ? t.Substring(0, 62) + "…" : t;
            fix.Enabled = Config.Paired && !Busy;
            halt.Visible = Busy;
            var c = Changed;
            if (c != null) { c(); }
        }

        public string NextText()
        {
            var f = J.D(Hello, "fix");
            if (Hello == null) { return "Asking DS AXIS…"; }
            return J.B(f, "on") ? "Next fix " + J.S(f, "next") : "Fixing by itself is off";
        }

        public void Balloon(string title, string text, ToolTipIcon kind = ToolTipIcon.Info) { icon.ShowBalloonTip(10000, title, text.Length > 250 ? text.Substring(0, 249) + "…" : text, kind); }

        // ------------------------------------------------------------------ asking DS AXIS

        void Tick() { if (Config.Paired && !Asking && DateTime.Now >= lookAt) { Look(); } }

        /// <summary>Asks DS AXIS whether a run is due. Every five minutes; at once after a change here.</summary>
        public void Look()
        {
            if (Asking || !Config.Paired) { return; }
            Asking = true;
            lookAt = DateTime.Now.AddMinutes(Math.Max(1, Config.LookMinutes));
            var folders = Config.Sites.Where(s => s.Ready).Select(s => s.Id).ToArray();
            ThreadPool.QueueUserWorkItem(x =>
            {
                Dictionary<string, object> d = null;
                string error = "";
                try { d = new Api(Config).Post("hello", J.Obj("folders", folders)); }
                catch (UserError e) { error = e.Message; }
                catch (Exception e) { error = e.Message; Log.Line(e.ToString()); }
                Post(() => Looked(d, error));
            });
        }

        void Looked(Dictionary<string, object> d, string error)
        {
            Asking = false;
            AskedAt = DateTime.Now;
            if (error != Problem && error != "") { Log.Line(error); }
            Problem = error;
            if (d != null)
            {
                Hello = d;
                var changed = Config.Merge(J.L(d, "sites"));
                if (Config.Account != (J.S(d, "account") ?? "")) { Config.Account = J.S(d, "account") ?? ""; changed = true; }
                if (changed) { Config.Save(); }
                var latest = J.S(d, "latest");
                if (Program.Newer(latest, BuildInfo.Version) && toldVersion != latest)
                {
                    toldVersion = latest;
                    Balloon("A new version is out", "DS AXIS Desktop " + latest + ": download it in DS AXIS > SEO Manager > Settings and open it.");
                }
                var f = J.D(d, "fix");
                var again = Config.RetryAt.HasValue && Config.RetryAt.Value <= DateTime.Now;
                if (!Busy && (J.B(f, "now") || J.B(f, "due") || again)) { Start(J.B(f, "now") ? "now" : "schedule"); }
            }
            Tell();
        }

        // ------------------------------------------------------------------ a run

        public void FixNow()
        {
            if (!Config.Paired) { Window("settings"); return; }
            if (!Busy) { Start("now"); }
            Tell();
        }

        void Start(string trigger)
        {
            // what is missing on this computer is said once; the run waits for it
            var missing = Git.Exe() == null ? "Git is not on this computer. Install it from git-scm.com." : Claude.Find(Config) == null ? "Claude Code is not on this computer. Install it, or give its place in Settings." : "";
            if (missing != "")
            {
                Problem = missing;
                if (toldProblem != missing || trigger == "now") { toldProblem = missing; Log.Line(missing); Balloon("The websites could not be fixed", missing, ToolTipIcon.Warning); }
                return;
            }
            Busy = true;
            Doing = "Starting";
            Config.RetryAt = null;
            stop = new CancellationTokenSource();
            var token = stop.Token;
            worker = new Thread(() =>
            {
                RunReport r;
                try { r = new Runner(Config, token, s => Post(() => { Doing = s; Tell(); })).Run(trigger); }
                catch (Exception e) { Log.Line(e.ToString()); r = new RunReport { Status = "failed", Error = e.Message }; }
                Post(() => Ended(r));
            }) { IsBackground = true, Name = "run" };
            worker.Start();
        }

        void Ended(RunReport r)
        {
            Busy = false;
            Doing = "";
            stop = null;
            LastRun = DateTime.Now.ToString("ddd d MMM, HH:mm") + ": " + (r.Status == "failed" ? r.Error + " " : "") + r.Words();
            if (r.Wait && Config.Retries < 4) { Config.Retries++; Config.RetryAt = DateTime.Now.AddHours(3); Log.Line("Trying again at " + Config.RetryAt.Value.ToString("ddd HH:mm") + "."); }
            else { Config.Retries = 0; }
            Config.Save();
            if (r.TakenBack != "") { Balloon("A change was taken back", r.TakenBack, ToolTipIcon.Warning); }
            else if (r.Status == "failed") { Balloon("The run stopped", r.Error + (Config.RetryAt.HasValue ? " It tries again in 3 hours." : ""), ToolTipIcon.Warning); }
            else if (r.Status == "done") { Balloon("The run is done", r.Words()); }
            Tell();
            Look();
        }

        public void Halt() { if (stop != null) { Doing = "Stopping"; stop.Cancel(); Tell(); } }

        // ------------------------------------------------------------------ the window, and leaving

        public void Window(string tab)
        {
            if (window == null || window.IsDisposed)
            {
                window = new MainForm(this);
                window.FormClosed += (s, e) =>
                {
                    window = null;
                    if (!toldTray && !leaving) { toldTray = true; Balloon("DS AXIS Desktop keeps running", "It is here by the clock. Right-click it to quit."); }
                };
            }
            if (tab != null) { window.Go(tab); }
            window.Show();
            if (window.WindowState == FormWindowState.Minimized) { window.WindowState = FormWindowState.Normal; }
            window.Activate();
            Tell();
        }

        public void Web(string path) { if (Config.Server != "") { Program.Open(Config.Server + path); } else { Window("settings"); } }

        public void OpenLog() { if (File.Exists(Dirs.LogFile)) { Program.Open(Dirs.LogFile); } }

        void Quit(bool ask)
        {
            if (Busy && ask && MessageBox.Show("A run is going on. What it finished is kept, the rest waits for the next run. Quit?", "DS AXIS Desktop", MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes) { return; }
            leaving = true;
            clock.Stop();
            icon.Visible = false;
            if (window != null) { window.Close(); }
            if (stop != null) { stop.Cancel(); }
            if (worker != null && worker.IsAlive) { worker.Join(TimeSpan.FromSeconds(20)); }   // so DS AXIS is told
            SystemEvents.PowerModeChanged -= Power;
            SystemEvents.SessionEnding -= Ending;
            showWait.Unregister(null);
            quitWait.Unregister(null);
            Log.Line("DS AXIS Desktop closed.");
            icon.Dispose();
            ExitThread();
        }
    }

    static class Art
    {
        public static Icon Icon(Size size)
        {
            using (var s = typeof(Art).Assembly.GetManifestResourceStream("app.ico")) { return new Icon(s, size); }
        }
    }
}
