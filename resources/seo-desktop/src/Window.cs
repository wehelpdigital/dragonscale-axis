// DS AXIS Desktop: its window (Status, Websites, Settings).
using System;
using System.Collections.Generic;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Threading;
using System.Windows.Forms;

namespace DsAxis.Desktop
{
    static class Look
    {
        public static readonly Color Blue = Color.FromArgb(68, 88, 184), Ink = Color.FromArgb(25, 25, 25), Soft = Color.FromArgb(85, 91, 109), Line = Color.FromArgb(222, 226, 236), Pale = Color.FromArgb(246, 248, 252),
            Good = Color.FromArgb(6, 117, 46), Bad = Color.FromArgb(180, 35, 24);

        public static Button Button(string text, bool primary, EventHandler click)
        {
            var b = new Button
            {
                Text = text, AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, FlatStyle = FlatStyle.Flat, Padding = new Padding(10, 4, 10, 4), Margin = new Padding(0, 0, 8, 0),
                BackColor = primary ? Blue : Color.White, ForeColor = primary ? Color.White : Ink, Cursor = Cursors.Hand, UseVisualStyleBackColor = false,
            };
            b.FlatAppearance.BorderColor = primary ? Blue : Color.FromArgb(200, 205, 218);
            b.EnabledChanged += (s, e) => { b.BackColor = !b.Enabled ? Color.FromArgb(232, 234, 240) : primary ? Blue : Color.White; b.FlatAppearance.BorderColor = b.Enabled && primary ? Blue : Color.FromArgb(200, 205, 218); };
            b.Click += click;
            return b;
        }

        public static Label Text(string text, Color? color = null, bool bold = false)
        {
            var l = new Label { Text = text, AutoSize = true, ForeColor = color ?? Ink, Margin = new Padding(0, 0, 0, 4), UseMnemonic = false };
            if (bold) { l.Font = new Font("Segoe UI Semibold", 9.75f); }
            return l;
        }

        public static FlowLayoutPanel Row(params Control[] c)
        {
            var p = new FlowLayoutPanel { AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, WrapContents = true, Margin = new Padding(0, 4, 0, 10), Dock = DockStyle.Top };
            p.Controls.AddRange(c);
            return p;
        }

        /// <summary>A column of things under each other; texts wrap to its width.</summary>
        public static TableLayoutPanel Column()
        {
            var t = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, AutoScroll = true, Padding = new Padding(18, 14, 18, 10), BackColor = Color.White };
            t.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            t.SizeChanged += (s, e) => Wrap(t);
            t.ControlAdded += (s, e) => Wrap(t);
            return t;
        }

        static void Wrap(TableLayoutPanel t)
        {
            var w = t.ClientSize.Width - t.Padding.Horizontal - SystemInformation.VerticalScrollBarWidth;
            if (w < 100) { return; }
            foreach (Control c in t.Controls) { if (c is Label || c is CheckBox) { c.MaximumSize = new Size(w, 0); } }
        }
    }

    sealed class MainForm : Form
    {
        readonly TrayApp app;
        readonly Config config;
        readonly TabControl tabs = new TabControl { Dock = DockStyle.Fill, Padding = new Point(16, 6) };
        readonly TabPage status = new TabPage("Status"), sites = new TabPage("Websites"), settings = new TabPage("Settings");

        readonly Label head = Look.Text("", null, true), sub = Look.Text("", Look.Soft);
        readonly Label next = Look.Text(""), ready = Look.Text(""), last = Look.Text(""), tools = Look.Text("", Look.Soft), update = Look.Text("", Look.Blue, true), boot = Look.Text("", Look.Blue);
        readonly TextBox log = new TextBox { Multiline = true, ReadOnly = true, ScrollBars = ScrollBars.Vertical, WordWrap = true, Dock = DockStyle.Fill, BackColor = Look.Pale, ForeColor = Look.Ink, BorderStyle = BorderStyle.FixedSingle, Font = new Font("Consolas", 9f), MinimumSize = new Size(0, 120) };
        readonly Button fix, halt;

        readonly TableLayoutPanel rows = Look.Column();
        string drawn;

        readonly TextBox code = new TextBox { Dock = DockStyle.Top, UseSystemPasswordChar = true, Margin = new Padding(0, 0, 0, 6) };
        readonly Label codeState = Look.Text("", Look.Soft), claudeState = Look.Text("", Look.Soft), autoState = Look.Text("", Look.Soft);
        readonly TextBox claude = new TextBox { Width = 420, Margin = new Padding(0, 3, 8, 0) };
        readonly ComboBox model = new ComboBox { DropDownStyle = ComboBoxStyle.DropDownList, Width = 330, Margin = new Padding(0, 0, 0, 10) };
        readonly CheckBox auto = new CheckBox { Text = "Start with Windows (it waits by the clock and fixes on the days set in DS AXIS)", UseMnemonic = false, AutoSize = true, Margin = new Padding(0, 4, 0, 10) };
        static readonly string[] Models = { "opus", "sonnet", "" };

        public MainForm(TrayApp a)
        {
            app = a;
            config = a.Config;
            Text = "DS AXIS Desktop";
            Icon = Art.Icon(new Size(32, 32));
            Font = new Font("Segoe UI", 9.75f);
            BackColor = Color.White;
            StartPosition = FormStartPosition.CenterScreen;
            ClientSize = new Size(760, 600);
            MinimumSize = new Size(620, 480);

            // ---- the top
            var top = new TableLayoutPanel { Dock = DockStyle.Top, AutoSize = true, ColumnCount = 2, Padding = new Padding(18, 14, 18, 10), BackColor = Color.White };
            top.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
            top.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            var pic = new PictureBox { Image = Art.Icon(new Size(48, 48)).ToBitmap(), SizeMode = PictureBoxSizeMode.Zoom, Size = new Size(40, 40), Margin = new Padding(0, 2, 12, 0) };
            head.Font = new Font("Segoe UI Semibold", 12f);
            var words = new FlowLayoutPanel { AutoSize = true, FlowDirection = FlowDirection.TopDown, WrapContents = false, Margin = new Padding(0) };
            head.Margin = sub.Margin = new Padding(0);
            words.Controls.AddRange(new Control[] { head, sub });
            top.Controls.Add(pic, 0, 0);
            top.Controls.Add(words, 1, 0);

            // ---- Status
            fix = Look.Button("Fix now", true, (s, e) => app.FixNow());
            halt = Look.Button("Stop this run", false, (s, e) => app.Halt());
            var col = Look.Column();
            col.AutoScroll = false;
            update.Cursor = Cursors.Hand;
            update.Click += (s, e) => app.Web("/seo-settings#app");
            boot.Cursor = Cursors.Hand;
            boot.Click += (s, e) => Boot(true);
            foreach (var c in new Control[] { update, next, ready, last, tools, boot }) { col.Controls.Add(c); }
            col.Controls.Add(Look.Row(fix, halt, Look.Button("Open the action plan", false, (s, e) => app.Web("/seo-plans")), Look.Button("Open the log", false, (s, e) => app.OpenLog())));
            col.Controls.Add(log);
            for (int i = 0; i < 7; i++) { col.RowStyles.Add(new RowStyle(SizeType.AutoSize)); }
            col.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
            status.Controls.Add(col);

            // ---- Websites
            sites.Controls.Add(rows);

            // ---- Settings
            var set = Look.Column();
            set.Controls.Add(Look.Text("Connection to DS AXIS", null, true));
            set.Controls.Add(Look.Text("In DS AXIS open SEO Manager > Settings > Desktop app, press \"Make a connection code\" and paste the code here.", Look.Soft));
            set.Controls.Add(code);
            set.Controls.Add(Look.Row(Look.Button("Connect", true, (s, e) => Connect())));
            set.Controls.Add(codeState);
            var second = Look.Text("Claude Code", null, true);
            second.Margin = new Padding(0, 16, 0, 4);
            set.Controls.Add(second);
            set.Controls.Add(Look.Text("The app uses the Claude Code of this computer, with the account you are signed in with. Leave the box empty and it finds it by itself.", Look.Soft));
            set.Controls.Add(Look.Row(claude, Look.Button("Find…", false, (s, e) => PickClaude()), Look.Button("Test", false, (s, e) => TestClaude((Button)s))));
            set.Controls.Add(claudeState);
            set.Controls.Add(Look.Text("Which Claude fixes the websites", Look.Soft));
            model.Items.AddRange(new object[] { "Claude Opus (best at code, uses more of your plan)", "Claude Sonnet (good, uses less)", "What Claude Code uses by itself" });
            set.Controls.Add(model);
            set.Controls.Add(auto);
            set.Controls.Add(autoState);
            set.Controls.Add(Look.Text("The days and times are in DS AXIS > SEO Manager > Settings > Desktop app. Version " + BuildInfo.Version + ".", Look.Soft));
            settings.Controls.Add(set);
            foreach (var t in new[] { status, sites, settings }) { t.BackColor = Color.White; t.UseVisualStyleBackColor = false; tabs.TabPages.Add(t); }

            claude.Text = config.ClaudePath;
            model.SelectedIndex = Math.Max(0, Array.IndexOf(Models, config.Model));
            auto.Checked = Startup.On;
            claude.Leave += (s, e) => { if (claude.Text.Trim() != config.ClaudePath) { config.ClaudePath = claude.Text.Trim(); config.Save(); Tools(); } };
            model.SelectedIndexChanged += (s, e) => { config.Model = Models[model.SelectedIndex]; config.Save(); };
            auto.Click += (s, e) => Boot(auto.Checked);

            Controls.Add(tabs);
            Controls.Add(top);
            AutoScaleDimensions = new SizeF(96, 96);
            AutoScaleMode = AutoScaleMode.Dpi;

            Tail();
            log.SizeChanged += (s, e) => End();   // the lines above it come and go
            Draw();
            app.Changed += Draw;
            Log.Added += Line;
            FormClosed += (s, e) => { app.Changed -= Draw; Log.Added -= Line; };
            Tools();
        }

        public void Go(string tab) { tabs.SelectedTab = tab == "sites" ? sites : tab == "settings" ? settings : status; }

        void Later(Action a) { if (!IsDisposed && IsHandleCreated) { try { BeginInvoke(a); } catch (InvalidOperationException) { } } }

        // ------------------------------------------------------------------ Status

        void Tail()
        {
            try
            {
                if (!File.Exists(Dirs.LogFile)) { return; }
                var l = File.ReadAllLines(Dirs.LogFile);
                log.Text = string.Join(Environment.NewLine, l.Skip(Math.Max(0, l.Length - 200)));
            }
            catch (IOException) { }
        }

        void Line(string line) { Later(() => { if (log.TextLength > 200000) { Tail(); } log.AppendText((log.TextLength > 0 ? Environment.NewLine : "") + line); }); }

        void End() { log.SelectionStart = log.TextLength; log.ScrollToCaret(); }

        protected override void OnShown(EventArgs e) { base.OnShown(e); End(); }

        /// <summary>Claude Code and git: found? (asked beside the window, it can take a second)</summary>
        void Tools()
        {
            ThreadPool.QueueUserWorkItem(x =>
            {
                string c = null, v = null, g = null;
                try { c = Claude.Find(config); v = c == null ? null : Claude.Version(c); g = Git.Exe(); } catch (UserError) { }
                Later(() =>
                {
                    tools.Text = (v != null ? "Claude Code " + v.Split(' ')[0] : "Claude Code was not found") + " · " + (g != null ? "Git found" : "Git was not found");
                    tools.ForeColor = v != null && g != null ? Look.Soft : Look.Bad;
                    claudeState.Text = c == null ? "Not found. Install Claude Code and sign in, or press Find." : (v == null ? "This does not start: " : "Uses ") + c;
                    claudeState.ForeColor = v == null ? Look.Bad : Look.Soft;
                });
            });
        }

        void Draw()
        {
            var h = app.Hello;
            var f = J.D(h, "fix");
            head.Text = app.Busy ? (app.Doing == "" ? "Fixing" : app.Doing) + "…" : app.Problem != "" ? "Something needs a look" : config.Paired ? "Waiting for the next fix" : "Not connected yet";
            head.ForeColor = !app.Busy && app.Problem != "" ? Look.Bad : Look.Ink;
            sub.Text = !config.Paired ? "Paste the connection code in Settings." : app.Problem != "" ? app.Problem : "Connected to " + new Uri(config.Server).Host + (config.Account == "" ? "" : " as " + config.Account);
            sub.MaximumSize = new Size(Math.Max(300, ClientSize.Width - 110), 0);
            next.Text = !config.Paired ? "" : h == null ? "Asking DS AXIS…" : J.B(f, "on") ? "Fixes on " + J.S(f, "label") + ". Next: " + J.S(f, "next") + ". A missed day runs as soon as the computer is on." : "Fixing by itself is off in DS AXIS: only Fix now runs it.";
            if (config.RetryAt.HasValue && !app.Busy) { next.Text += " The last run stopped: it tries again " + config.RetryAt.Value.ToString("ddd HH:mm") + "."; }
            var n = J.I(h, "ready");
            ready.Text = h == null ? "" : n == 0 ? "No batch is switched to \"Ready to be fixed\" in the action plan." : n + (n == 1 ? " thing is" : " things are") + " in batches that are ready to be fixed.";
            var r = J.D(f, "last");
            last.Text = app.LastRun != "" ? "Last run " + app.LastRun : J.S(r, "startedAt") != null ? "Last run " + J.S(r, "startedAt") + "." : "";
            var latest = J.S(h, "latest");
            update.Text = Program.Newer(latest, BuildInfo.Version) ? "Version " + latest + " is out: click to download it in DS AXIS, then open it." : "";
            foreach (var l in new[] { update, next, ready, last }) { l.Visible = l.Text != ""; }
            var starts = Startup.On;
            boot.Text = config.Paired && !starts ? "It does not start with Windows yet, so it only fixes while you have it open. Click here to start it with Windows." : "";
            boot.Visible = boot.Text != "";
            if (auto.Checked != starts) { auto.Checked = starts; }
            if (autoState.ForeColor != Look.Bad) { autoState.Text = starts ? "It starts from " + Application.ExecutablePath + ". Keep the file there; after moving it, open it once." : "Put the app's file in a folder where it can stay (not Downloads) and open it there first."; }
            fix.Enabled = config.Paired && !app.Busy;
            halt.Visible = app.Busy;
            codeState.Text = config.Paired ? "Connected to " + config.Server + ". Paste a new code to change it." : "No code yet.";
            codeState.ForeColor = config.Paired ? Look.Good : Look.Soft;
            Rows();
        }

        // ------------------------------------------------------------------ Websites

        void Rows()
        {
            var sig = config.Paired + string.Join("\n", config.Sites.Select(s => s.Id + s.Name + s.Url + s.Folder + s.Branch));
            if (sig == drawn) { return; }
            drawn = sig;
            rows.SuspendLayout();
            foreach (var c in rows.Controls.Cast<Control>().ToList()) { rows.Controls.Remove(c); c.Dispose(); }
            rows.Controls.Add(Look.Text(!config.Paired ? "Connect the app in Settings first: then your websites are listed here." : config.Sites.Count == 0 ? "DS AXIS has no websites in SEO Manager > Sites yet."
                : "Pick each website's folder on this computer: the git clone of its GitHub. The app works in a copy of the newest code there, so your own open files are never touched, and pushes to the branch you see here. Websites without a folder are left alone.", Look.Soft));
            foreach (var s in config.Sites) { rows.Controls.Add(Card(s)); }
            rows.ResumeLayout();
        }

        Control Card(SiteFolder s)
        {
            var p = new TableLayoutPanel { AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, Dock = DockStyle.Top, ColumnCount = 2, Padding = new Padding(12, 10, 12, 8), Margin = new Padding(0, 6, 0, 4), BackColor = Look.Pale };
            p.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            p.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
            var words = new FlowLayoutPanel { AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, FlowDirection = FlowDirection.TopDown, WrapContents = false, Margin = new Padding(0) };
            words.Controls.Add(Look.Text(s.Name, null, true));
            var where = Look.Text(s.Ready ? s.Folder + "\n" + s.Remote : s.Url + (s.Business == "" ? "" : ", " + s.Business) + "\nNo folder picked", s.Ready ? Look.Ink : Look.Soft);
            words.Controls.Add(where);
            var state = Look.Text("", Look.Soft);
            state.Visible = false;
            words.Controls.Add(state);
            var side = new FlowLayoutPanel { AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, WrapContents = false, Margin = new Padding(8, 2, 0, 0) };
            var branch = new TextBox { Text = s.Branch, Width = 110, Margin = new Padding(0, 4, 8, 0), AccessibleName = "Branch the changes are pushed to" };
            if (s.Ready)
            {
                side.Controls.Add(new Label { Text = "Branch", AutoSize = true, ForeColor = Look.Soft, Margin = new Padding(0, 8, 4, 0) });
                side.Controls.Add(branch);
                branch.KeyDown += (o, e) => { if (e.KeyCode == Keys.Enter) { e.SuppressKeyPress = true; Pick(s, s.Folder, branch.Text, state, side); } };
                branch.Leave += (o, e) => { if (branch.Text.Trim() != s.Branch && side.Enabled) { Pick(s, s.Folder, branch.Text, state, side); } };
            }
            side.Controls.Add(Look.Button(s.Ready ? "Change…" : "Pick the folder…", !s.Ready, (o, e) =>
            {
                using (var d = new FolderBrowserDialog { Description = "The folder of " + s.Name + " (the git clone of its GitHub)", ShowNewFolderButton = false, SelectedPath = s.Folder != "" ? s.Folder : Near() })
                {
                    if (d.ShowDialog(this) == DialogResult.OK) { Pick(s, d.SelectedPath, "", state, side); }
                }
            }));
            if (s.Ready) { side.Controls.Add(Look.Button("Remove", false, (o, e) => { s.Folder = s.Branch = s.Remote = ""; config.Save(); Draw(); app.Look(); })); }
            p.Controls.Add(words, 0, 0);
            p.Controls.Add(side, 1, 0);
            p.SizeChanged += (o, e) => { foreach (Control c in words.Controls) { c.MaximumSize = new Size(Math.Max(160, p.ClientSize.Width - side.Width - 40), 0); } };
            return p;
        }

        /// <summary>Where the other websites' folders are.</summary>
        string Near()
        {
            var f = config.Sites.Where(x => x.Ready).Select(x => Path.GetDirectoryName(x.Folder)).FirstOrDefault(Directory.Exists);
            return f ?? (Directory.Exists(@"C:\xampp\htdocs") ? @"C:\xampp\htdocs" : "");
        }

        void Pick(SiteFolder s, string folder, string branch, Label state, Control side)
        {
            side.Enabled = false;
            state.Visible = true;
            state.ForeColor = Look.Soft;
            state.Text = "Looking at the folder and its git host…";
            ThreadPool.QueueUserWorkItem(x =>
            {
                var found = new SiteFolder { Id = s.Id };
                string error = null;
                var mentions = true;
                try { Git.Look(found, folder, branch); mentions = Git.Mentions(found.Folder, s.Url); }
                catch (UserError e) { error = e.Message; }
                catch (Exception e) { error = e.Message; Log.Line(e.ToString()); }
                Later(() =>
                {
                    side.Enabled = true;
                    if (error != null) { state.ForeColor = Look.Bad; state.Text = error; return; }
                    if (!mentions && MessageBox.Show(this, "The code in " + found.Folder + " never mentions " + new Uri(s.Url).Host + ". Is it really the code of " + s.Name + "?", "DS AXIS Desktop", MessageBoxButtons.YesNo, MessageBoxIcon.Question, MessageBoxDefaultButton.Button2) != DialogResult.Yes)
                    {
                        state.Visible = false;
                        return;
                    }
                    var now = config.Site(s.Id);   // the list may have been read again meanwhile
                    if (now == null) { return; }
                    now.Folder = found.Folder; now.Branch = found.Branch; now.Remote = found.Remote;
                    config.Save();
                    Log.Line(now.Name + ": fixes go to " + now.Remote + ", branch " + now.Branch + ".");
                    Draw();
                    app.Look();
                });
            });
        }

        // ------------------------------------------------------------------ Settings

        /// <summary>Start with Windows, or not: only ever because the person clicked it.</summary>
        void Boot(bool on)
        {
            var error = Startup.Set(on);
            autoState.ForeColor = error == null ? Look.Soft : Look.Bad;
            if (error != null) { autoState.Text = "Windows did not allow it: " + error; Go("settings"); }
            else { Log.Line(on ? "It starts with Windows now." : "It does not start with Windows any more."); }
            Draw();
        }

        void Connect()
        {
            try { config.Connect(code.Text); }
            catch (UserError e) { codeState.ForeColor = Look.Bad; codeState.Text = e.Message; return; }
            code.Text = "";
            config.Save();
            app.Hello = null;
            app.Problem = "";
            Log.Line("Connected to " + config.Server + ".");
            Draw();
            app.Look();
            Go(config.Sites.Any(s => s.Ready) ? "status" : "sites");
        }

        void PickClaude()
        {
            using (var d = new OpenFileDialog { Title = "Claude Code", Filter = "claude.exe|claude.exe|Programs|*.exe", CheckFileExists = true })
            {
                if (d.ShowDialog(this) != DialogResult.OK) { return; }
                claude.Text = config.ClaudePath = d.FileName;
                config.Save();
                Tools();
            }
        }

        void TestClaude(Button b)
        {
            config.ClaudePath = claude.Text.Trim();
            config.Save();
            b.Enabled = false;
            claudeState.ForeColor = Look.Soft;
            claudeState.Text = "Asking Claude something small…";
            ThreadPool.QueueUserWorkItem(x =>
            {
                string error = null;
                try
                {
                    var dir = Path.Combine(Dirs.Work, "empty");
                    Directory.CreateDirectory(dir);
                    Claude.Ask(config, dir, "This is a test of the connection. Answer with ok = true.", "{\"type\":\"object\",\"required\":[\"ok\"],\"properties\":{\"ok\":{\"type\":\"boolean\"}}}", "", 3, CancellationToken.None);
                }
                catch (Exception e) { error = e.Message; }
                Later(() => { b.Enabled = true; claudeState.ForeColor = error == null ? Look.Good : Look.Bad; claudeState.Text = error ?? "Claude answers: it can fix the websites."; });
            });
        }
    }
}
