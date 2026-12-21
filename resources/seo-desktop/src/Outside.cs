// DS AXIS Desktop: what it talks to (DS AXIS, git, Claude Code).
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Threading.Tasks;

namespace DsAxis.Desktop
{
    sealed class ApiError : UserError
    {
        public readonly int Status;
        public readonly string Kind;
        public ApiError(int status, string kind, string message) : base(message) { Status = status; Kind = kind; }
        /// <summary>No answer, or the server is busy or being updated: worth asking again.</summary>
        public bool Passing { get { return Status == 0 || Status == 429 || Status >= 500; } }
    }

    /// <summary>/api/seo-app/v1/* of DS AXIS (Http\Controllers\Api\DesktopController there).</summary>
    sealed class Api
    {
        readonly Config config;
        static readonly HttpClient Http = new HttpClient(new HttpClientHandler { AllowAutoRedirect = false }) { Timeout = TimeSpan.FromSeconds(60) };

        public Api(Config c) { config = c; }

        public Dictionary<string, object> Post(string what, object data)
        {
            if (!config.Paired) { throw new UserError("Paste the connection code first (Settings)."); }
            var key = config.Key;
            if (key == "") { throw new UserError("The saved key cannot be read on this Windows account. Make a new connection code and paste it in Settings."); }
            using (var m = new HttpRequestMessage(HttpMethod.Post, config.Server + "/api/seo-app/v1/" + what))
            {
                m.Headers.Authorization = new AuthenticationHeaderValue("Bearer", key);
                m.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
                m.Headers.TryAddWithoutValidation("X-App-Version", BuildInfo.Version);
                m.Headers.TryAddWithoutValidation("X-App-Machine", new string(Environment.MachineName.Where(c => c > 31 && c < 127).ToArray()));
                m.Content = new StringContent(J.Write(data), new UTF8Encoding(false), "application/json");
                int status;
                string body;
                try
                {
                    using (var r = Http.SendAsync(m).GetAwaiter().GetResult())
                    {
                        status = (int)r.StatusCode;
                        body = r.Content.ReadAsStringAsync().GetAwaiter().GetResult();
                    }
                }
                catch (HttpRequestException e) { throw new ApiError(0, "offline", "DS AXIS does not answer: " + (e.InnerException ?? e).Message); }
                catch (TaskCanceledException) { throw new ApiError(0, "offline", "DS AXIS did not answer in a minute."); }
                Dictionary<string, object> d = null;
                try { d = J.Read(body); } catch (ArgumentException) { } catch (InvalidOperationException) { }
                if (status >= 200 && status < 300 && J.B(d, "success")) { return J.D(d, "data"); }
                var error = J.D(d, "error");
                var msg = J.S(error, "message") ?? J.S(d, "message") ?? "DS AXIS answered with an error (HTTP " + status + ").";
                if (status == 401) { msg = "DS AXIS does not know this connection any more. Make a new connection code there and paste it in Settings."; }
                throw new ApiError(status, J.S(error, "code") ?? "", msg);
            }
        }

        /// <summary>For what must arrive (a change is live already): asks again when there is no answer.</summary>
        public Dictionary<string, object> Sure(string what, object data, CancellationToken stop)
        {
            for (int n = 0; ; n++)
            {
                try { return Post(what, data); }
                catch (ApiError e) when (e.Passing && n < 5)
                {
                    if (stop.WaitHandle.WaitOne(TimeSpan.FromSeconds(new[] { 5, 15, 30, 60, 120 }[n]))) { stop.ThrowIfCancellationRequested(); }
                }
            }
        }
    }

    /// <summary>git, in one folder. It never asks anything (no window waits for a password at night) unless a person is there.</summary>
    sealed class Git
    {
        readonly string dir;
        readonly CancellationToken stop;
        public bool Ask;   // a person is at the window: git may open its sign-in

        public Git(string folder, CancellationToken s = default(CancellationToken)) { dir = folder; stop = s; }

        public static string Exe()
        {
            var f = Proc.Which("git.exe");
            if (f != null) { return f; }
            foreach (var root in new[] { Environment.GetEnvironmentVariable("ProgramW6432"), Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs") })
            {
                if (string.IsNullOrEmpty(root)) { continue; }
                f = Path.Combine(root, "Git", "cmd", "git.exe");
                if (File.Exists(f)) { return f; }
            }
            return null;
        }

        public ProcResult Try(int seconds, params string[] args)
        {
            var exe = Exe();
            if (exe == null) { throw new UserError("Git is not on this computer. Install it from git-scm.com, then try again."); }
            var env = new Dictionary<string, string> { { "GIT_OPTIONAL_LOCKS", "0" }, { "LC_ALL", "C" }, { "GIT_EDITOR", "true" } };
            if (!Ask) { env["GIT_TERMINAL_PROMPT"] = "0"; env["GCM_INTERACTIVE"] = "never"; }
            return Proc.Run(exe, new[] { "-c", "core.longpaths=true", "-c", "core.quotepath=off" }.Concat(args).ToArray(), dir, null, seconds, env, stop);
        }

        public string Do(params string[] args)
        {
            var r = Try(300, args);
            if (r.Ok) { return r.Out.TrimEnd('\n', '\r'); }
            throw new UserError("git " + args[0] + (r.TimedOut ? " took too long." : ": " + Clean(r.Said)));
        }

        /// <summary>An address without a name and password in it.</summary>
        public static string Clean(string s) { return Regex.Replace(s ?? "", @"(https?://)[^/\s@]+@", "$1"); }

        /// <summary>The branch as it is on the git host now; its commit.</summary>
        public string Fetch(string branch)
        {
            var r = Try(300, "fetch", "--no-tags", "origin", "refs/heads/" + branch);
            if (!r.Ok) { throw new UserError("The newest code could not be read from the git host: " + (r.TimedOut ? "it took too long." : Clean(r.Said))); }
            return Do("rev-parse", "FETCH_HEAD^{commit}");
        }

        /// <summary>HEAD goes to the branch. Never forced: when somebody pushed meanwhile, our commits are put after theirs once.</summary>
        public void Push(string branch, ref string from)
        {
            for (int n = 0; ; n++)
            {
                var r = Try(300, "push", "origin", "HEAD:refs/heads/" + branch);
                if (r.Ok) { return; }
                var moved = Regex.IsMatch(r.Said, "rejected|non-fast-forward|fetch first", RegexOptions.IgnoreCase) && !Regex.IsMatch(r.Said, "protected branch|pre-receive|declined", RegexOptions.IgnoreCase);
                if (!moved || n >= 2) { throw new UserError("The change could not be pushed: " + (r.TimedOut ? "it took too long." : Clean(r.Said))); }
                Log.Line("Somebody pushed to " + branch + " meanwhile: putting the change after theirs.");
                var theirs = Fetch(branch);
                if (!Try(300, "rebase", theirs).Ok)
                {
                    Try(60, "rebase", "--abort");
                    throw new UserError("Somebody changed the same lines on " + branch + " meanwhile. Nothing was pushed; the next run starts from their code.");
                }
                from = theirs;
            }
        }

        // ---- the folder a person picks

        /// <summary>Is it a git clone this computer can push to? Fills in its remote and branch.</summary>
        public static void Look(SiteFolder s, string folder, string branch)
        {
            var g = new Git(folder) { Ask = true };
            var top = g.Try(30, "rev-parse", "--show-toplevel");
            if (!top.Ok) { throw new UserError("This folder is not a git clone. Pick the website's folder that is linked to its GitHub."); }
            var root = Path.GetFullPath(top.Out.Trim());
            g = new Git(root) { Ask = true };
            var url = g.Try(30, "remote", "get-url", "origin");
            if (!url.Ok) { throw new UserError("This folder has no \"origin\" on a git host to push to."); }
            if (string.IsNullOrWhiteSpace(branch))
            {
                var h = g.Try(60, "ls-remote", "--symref", "origin", "HEAD");
                var m = Regex.Match(h.Out, @"ref: refs/heads/(\S+)\s+HEAD");
                if (!h.Ok) { throw new UserError("The git host does not let this computer in: " + Clean(h.Said)); }
                branch = m.Success ? m.Groups[1].Value : g.Do("branch", "--show-current");
            }
            branch = branch.Trim();
            if (!Regex.IsMatch(branch, @"^[A-Za-z0-9][A-Za-z0-9._/-]*$") || branch.Contains("..")) { throw new UserError("That is not a branch name."); }
            var sha = g.Fetch(branch);
            var push = g.Try(120, "push", "--dry-run", "origin", sha + ":refs/heads/" + branch);
            if (!push.Ok) { throw new UserError("This computer may read that repository, but not push to it: " + Clean(push.Said)); }
            s.Folder = root;
            s.Branch = branch;
            s.Remote = Regex.Replace(Clean(url.Out.Trim()), @"\.git$", "");
        }

        /// <summary>Does the code mention the website's address anywhere? No = perhaps the wrong folder.</summary>
        public static bool Mentions(string folder, string siteUrl)
        {
            Uri u;
            if (!Uri.TryCreate(siteUrl, UriKind.Absolute, out u)) { return true; }
            var host = Regex.Replace(u.Host, @"^www\.", "", RegexOptions.IgnoreCase);
            var r = new Git(folder).Try(60, "grep", "-q", "-i", "-F", "-e", host);
            return r.Code != 1;
        }
    }

    /// <summary>Claude Code on this computer, without a window: one question, one answer in a fixed shape.</summary>
    static class Claude
    {
        public static string Find(Config c)
        {
            var user = Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);
            var npm = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), "npm", "node_modules", "@anthropic-ai", "claude-code");
            var list = new List<string>();
            if (!string.IsNullOrWhiteSpace(c.ClaudePath)) { list.Add(c.ClaudePath.Trim().Trim('"')); }
            list.Add(Proc.Which("claude.exe"));
            list.Add(Path.Combine(user, ".local", "bin", "claude.exe"));
            list.Add(Path.Combine(npm, "bin", "claude.exe"));
            foreach (var editor in new[] { ".vscode", ".vscode-insiders", ".cursor", ".windsurf" })
            {
                var ext = Path.Combine(user, editor, "extensions");
                if (!Directory.Exists(ext)) { continue; }
                try
                {
                    list.AddRange(Directory.GetDirectories(ext, "anthropic.claude-code-*")
                        .OrderByDescending(d => { var m = Regex.Match(d, @"claude-code-(\d+)\.(\d+)\.(\d+)"); return m.Success ? new Version(m.Groups[1].Value + "." + m.Groups[2].Value + "." + m.Groups[3].Value) : new Version(0, 0); })
                        .Select(d => Path.Combine(d, "resources", "native-binary", "claude.exe")));
                }
                catch (IOException) { }
                catch (UnauthorizedAccessException) { }
            }
            return list.FirstOrDefault(f => !string.IsNullOrEmpty(f) && File.Exists(f));
        }

        public static string Version(string exe)
        {
            var r = Proc.Run(exe, new[] { "--version" }, Path.GetTempPath(), null, 30);
            return r.Ok ? r.Out.Trim() : null;
        }

        static readonly Regex Wait = new Regex(@"usage limit|limit reached|hit your .{0,20}limit|out of .{0,12}usage|rate.?limit|too many requests|overloaded|credit balance|/login|log ?in again|not logged in|sign in|oauth|authentication|invalid api key|unable to connect|connection error|fetch failed|ENOTFOUND|ECONN|ETIMEDOUT|\b(401|429|500|502|503|529)\b", RegexOptions.IgnoreCase);

        /// <summary>
        /// tools: "" = none, else the file tools it may use, and WebSearch / WebFetch to look things up. It has no command line
        /// and no settings of its own (--restricted), it stays inside cwd, and what would need a person's OK is refused.
        /// </summary>
        public static Dictionary<string, object> Ask(Config c, string cwd, string prompt, string schema, string tools, int minutes, CancellationToken stop)
        {
            var exe = Find(c);
            if (exe == null) { throw new WaitError("Claude Code was not found on this computer. Install it (claude.com/claude-code) and sign in, or give its place in Settings."); }
            var args = new List<string> { "-p", "--output-format", "json", "--tools", tools, "--permission-mode", tools.Contains("Edit") ? "acceptEdits" : "dontAsk", "--permission-prompts", "none",
                "--restricted", "--strict-mcp-config", "--no-session-persistence", "--json-schema", schema };
            var web = tools.Split(',').Where(t => t.StartsWith("Web", StringComparison.Ordinal)).ToArray();
            if (web.Length > 0) { args.Add("--allowedTools"); args.AddRange(web); }   // nobody is there to say yes to each page
            if (!string.IsNullOrWhiteSpace(c.Model)) { args.Add("--model"); args.Add(c.Model); }
            var r = Proc.Run(exe, args.ToArray(), cwd, prompt, minutes * 60, null, stop);
            if (r.TimedOut) { throw new UserError("Claude did not finish in " + minutes + " minutes."); }
            Dictionary<string, object> d = null;
            foreach (var line in r.Out.Split('\n').Reverse())
            {
                if (!line.TrimStart().StartsWith("{", StringComparison.Ordinal)) { continue; }
                try { d = J.Read(line); } catch (ArgumentException) { } catch (InvalidOperationException) { }
                if (d != null) { break; }
            }
            var answer = J.Get(d, "structured_output") as Dictionary<string, object>;
            if (d != null && !J.B(d, "is_error") && answer != null) { return answer; }
            var said = ((d == null ? r.Said : J.S(d, "result") ?? J.S(d, "subtype")) ?? "").Trim();
            if (said.Length > 400) { said = said.Substring(0, 400) + "…"; }
            if (Wait.IsMatch(said)) { throw new WaitError("Claude Code cannot work now: " + said); }
            throw new UserError("Claude gave no usable answer" + (said == "" ? "." : ": " + said));
        }
    }
}
