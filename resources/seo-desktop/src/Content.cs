// DS AXIS Desktop: the page texts a website keeps in a database (anee.io). DS AXIS gives every live page as a file
// ({section}/{slug}.json); the local Claude looks up what it needs online and edits the files; what it changed is checked
// (the website's own check.py, DS AXIS, a second Claude) and DS AXIS saves each page: live at once, with Undo.
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text;
using System.Text.RegularExpressions;

namespace DsAxis.Desktop
{
    sealed partial class Runner
    {
        const int ContentChunk = 3, ContentMinutes = 45, MaxPages = 40, MaxNewPages = 5;
        const string FileTools = "Read,Edit,Write,Glob,Grep", Online = ",WebSearch,WebFetch";
        const string ContentSchema = "{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"things\"],\"properties\":{\"things\":{\"type\":\"array\",\"items\":{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"itemId\",\"state\",\"note\",\"files\",\"sources\"],\"properties\":{\"itemId\":{\"type\":\"integer\"},\"state\":{\"type\":\"string\",\"enum\":[\"fixed\",\"already\",\"code\",\"not_possible\"]},\"note\":{\"type\":\"string\"},\"files\":{\"type\":\"array\",\"items\":{\"type\":\"string\"}},\"sources\":{\"type\":\"array\",\"items\":{\"type\":\"string\"}}}}}}}";
        static readonly Regex PageFile = new Regex(@"^[a-z0-9-]+/[a-z0-9-]+\.json$");

        /// <summary>What DS AXIS said about a page: its id, address and version (saving over a newer one is refused).</summary>
        sealed class PageRow { public int Id; public string Url, V; }

        sealed class Pages
        {
            public string Dir, IndexFile, At = "";
            public Git Git;
            public Dictionary<string, PageRow> Rows = new Dictionary<string, PageRow>(StringComparer.Ordinal);   // by file

            public void Save()
            {
                File.WriteAllText(IndexFile, J.Write(J.Obj("at", At, "pages", Rows.Select(r => J.Obj("file", r.Key, "id", r.Value.Id, "url", r.Value.Url, "v", r.Value.V)).ToArray())), new UTF8Encoding(false));
            }
        }

        // ------------------------------------------------------------------ the pages as files

        /// <summary>The folder with every live page. It is kept between runs: later only what changed is asked for.</summary>
        Pages PageFolder(Dictionary<string, object> site)
        {
            var dir = Path.Combine(Dirs.Work, "pages-" + J.I(site, "id"));
            var had = Directory.Exists(dir);
            try { return OpenPages(site); }
            catch (Exception e) when (had && ((e is UserError && !(e is WaitError) && !(e is ApiError)) || e is ArgumentException || e is InvalidOperationException || e is IOException || e is KeyNotFoundException || e is NullReferenceException))
            {
                // the computer went off while the files were written: they can be there and hold nothing
                stop.ThrowIfCancellationRequested();
                Log.Line(J.S(site, "name") + ": the pages kept here are damaged (" + One(e.Message, 120) + "). Getting them all again.");
                DeleteFolder(dir);
                File.Delete(dir + ".index.json");
                return OpenPages(site);
            }
        }

        Pages OpenPages(Dictionary<string, object> site)
        {
            var name = J.S(site, "name");
            var id = J.I(site, "id");
            Say(name + ": getting its pages");
            var p = new Pages { Dir = Path.Combine(Dirs.Work, "pages-" + id), IndexFile = Path.Combine(Dirs.Work, "pages-" + id + ".index.json") };
            var known = Directory.Exists(Path.Combine(p.Dir, ".git")) && File.Exists(p.IndexFile);
            if (!known && Directory.Exists(p.Dir)) { DeleteFolder(p.Dir); }
            Directory.CreateDirectory(p.Dir);
            p.Git = new Git(p.Dir, stop);
            if (!known)
            {
                p.Git.Do("init", "--quiet");
                p.Git.Do("config", "user.name", "DS AXIS Desktop");
                p.Git.Do("config", "user.email", "desktop@ds-axis.invalid");
                p.Git.Do("config", "core.autocrlf", "false");
                p.Git.Do("config", "commit.gpgsign", "false");
            }
            else
            {
                if (p.Git.Try(30, "rev-parse", "HEAD").Ok) { Clean(p.Git, p.Dir); }   // what a run that was cut off left behind
                var d = J.Read(File.ReadAllText(p.IndexFile, Encoding.UTF8));
                if (d == null || J.L(d, "pages").Count == 0) { throw new UserError("their list is empty"); }
                p.At = J.S(d, "at") ?? "";
                foreach (var r in J.L(d, "pages")) { p.Rows[J.S(r, "file")] = new PageRow { Id = J.I(r, "id"), Url = J.S(r, "url"), V = J.S(r, "v") }; }
                var lost = p.Rows.Keys.FirstOrDefault(f => { var x = new FileInfo(Full(p, f)); return !x.Exists || x.Length < 3; });
                if (lost != null) { throw new UserError(lost + " is not there"); }
            }
            Rules(site, p);
            var since = p.At;
            var at = "";
            int after = 0, got = 0;
            while (true)
            {
                stop.ThrowIfCancellationRequested();
                var d = api.Sure("pages", J.Obj("siteId", id, "after", after, "since", since), stop);
                if (at == "") { at = J.S(d, "at") ?? ""; }
                var gone = new HashSet<int>(((J.Get(d, "gone") as object[]) ?? new object[0]).Select(Convert.ToInt32));
                foreach (var f in p.Rows.Where(r => gone.Contains(r.Value.Id)).Select(r => r.Key).ToList()) { File.Delete(Full(p, f)); p.Rows.Remove(f); }
                foreach (var x in J.L(d, "pages"))
                {
                    var file = J.S(x, "file") ?? "";
                    if (!PageFile.IsMatch(file)) { continue; }
                    var pid = J.I(x, "id");
                    foreach (var old in p.Rows.Where(r => r.Value.Id == pid && r.Key != file).Select(r => r.Key).ToList()) { File.Delete(Full(p, old)); p.Rows.Remove(old); }   // it moved
                    Directory.CreateDirectory(Path.GetDirectoryName(Full(p, file)));
                    File.WriteAllText(Full(p, file), (J.S(x, "json") ?? "").Replace("\r", "") + "\n", new UTF8Encoding(false));
                    p.Rows[file] = new PageRow { Id = pid, Url = J.S(x, "url"), V = J.S(x, "v") };
                    got++;
                }
                after = J.I(d, "next");
                if (after == 0) { break; }
                Say(name + ": getting its pages (" + got + ")");
            }
            p.At = at;
            p.Git.Do("add", "--all");
            if (p.Git.Do("status", "--porcelain") != "") { p.Git.Do("commit", "--quiet", "-m", "The live pages"); }
            p.Save();
            Log.Line(name + ": " + p.Rows.Count + " pages here to work on" + (since == "" ? "." : ", " + got + " of them new or changed since the last run."));
            return p;
        }

        static string Full(Pages p, string file) { return Path.Combine(p.Dir, file.Replace('/', '\\')); }

        static void DeleteFolder(string dir)
        {
            if (!Inside(dir)) { throw new InvalidOperationException("Not a folder of this app: " + dir); }
            foreach (var f in Directory.EnumerateFiles(dir, "*", SearchOption.AllDirectories)) { File.SetAttributes(f, FileAttributes.Normal); }   // git's own files are read-only
            Directory.Delete(dir, true);
        }

        /// <summary>The writing rules and the page checker from the website's own repository, when its folder is picked.</summary>
        void Rules(Dictionary<string, object> site, Pages p)
        {
            var f = config.Site(J.I(site, "id"));
            var folder = J.S(J.D(site, "store"), "folder");
            if (string.IsNullOrEmpty(folder) || f == null || !f.Ready || !Directory.Exists(f.Folder)) { return; }
            try
            {
                var repo = new Git(f.Folder, stop);
                var head = repo.Fetch(f.Branch);
                foreach (var line in repo.Do("ls-tree", "-l", head, folder.TrimEnd('/') + "/").Split('\n'))
                {
                    var m = Regex.Match(line.Trim(), @"^100\d{3} blob [0-9a-f]+\s+(\d+)\t(.+)$");
                    if (!m.Success || long.Parse(m.Groups[1].Value) > 5000000) { continue; }
                    var name = m.Groups[2].Value.Split('/').Last();
                    if (!Regex.IsMatch(name, @"^[A-Za-z0-9_.-]+\.(md|py|json)$")) { continue; }
                    File.WriteAllText(Path.Combine(p.Dir, name), repo.Try(60, "show", head + ":" + m.Groups[2].Value).Out, new UTF8Encoding(false));
                }
            }
            catch (UserError e) when (!(e is WaitError)) { Log.Line(f.Name + ": its writing rules could not be read (" + e.Message + ")"); }
        }

        // ------------------------------------------------------------------ writing

        /// <summary>Things about what the pages say. Gives back the ones that belong in the website's code.</summary>
        List<Dictionary<string, object>> Content(Dictionary<string, object> site, List<Dictionary<string, object>> things, bool mayHandOver)
        {
            var name = J.S(site, "name");
            var code = new List<Dictionary<string, object>>();
            Pages p;
            try { p = PageFolder(site); }
            catch (UserError e) when (!(e is WaitError))
            {
                Log.Line(name + ": " + e.Message);
                foreach (var t in things) { Tell(J.I(t, "itemId"), "held", "Its pages could not be read: " + e.Message); }
                return code;
            }
            for (int n = 0; n < things.Count; n += ContentChunk)
            {
                var part = things.Skip(n).Take(ContentChunk).ToList();
                Say(name + ": researching and writing " + (n + 1) + " to " + (n + part.Count) + " of " + things.Count);
                try { code.AddRange(ContentPart(site, p, part, mayHandOver)); }
                catch (Exception e) when ((e is UserError && !(e is WaitError) && !(e is ApiError)) || e is IOException || e is UnauthorizedAccessException)
                {
                    Clean(p.Git, p.Dir);
                    Log.Line(name + ": " + e.Message);
                    foreach (var t in part) { Tell(J.I(t, "itemId"), "failed", e.Message); }
                }
            }
            return code;
        }

        List<Dictionary<string, object>> ContentPart(Dictionary<string, object> site, Pages p, List<Dictionary<string, object>> things, bool mayHandOver)
        {
            var name = J.S(site, "name");
            var a = Claude.Ask(config, p.Dir, Prompts.Content(site, things), ContentSchema, FileTools + Online, ContentMinutes, stop);
            var answers = new Dictionary<int, Dictionary<string, object>>();
            foreach (var x in J.L(a, "things")) { answers[J.I(x, "itemId")] = x; }
            Func<string, List<Dictionary<string, object>>> of = state => things.Where(t => answers.ContainsKey(J.I(t, "itemId")) && J.S(answers[J.I(t, "itemId")], "state") == state).ToList();
            var notDone = new Dictionary<int, string>();
            var bad = new List<string>();
            var files = new List<string>();
            for (int round = 0; round < 3; round++)
            {
                files = ChangedPages(p);
                notDone.Clear();
                bad = files.Count == 0 ? new List<string>() : CheckPages(site, p, files, of("fixed"), answers);
                if (files.Count > 0 && bad.Count == 0)
                {
                    Say(name + ": checking the pages and their facts");
                    var r = Claude.Ask(config, p.Dir, Prompts.ContentReview(site, of("fixed"), answers, Guard.Diff(p.Git)), ReviewSchema, "Read,Glob,Grep" + Online, ReviewMinutes + 10, stop);
                    if (!J.B(r, "safe")) { bad = ((J.Get(r, "problems") as object[]) ?? new object[0]).Select(x => One(Convert.ToString(x), 700)).Where(x => x != "").ToList(); if (bad.Count == 0) { bad.Add("The review said it is not good to go, without a reason."); } }
                    foreach (var x in J.L(r, "notDone")) { notDone[J.I(x, "itemId")] = One(J.S(x, "why"), 600); }
                }
                if (bad.Count == 0 && notDone.Count == 0) { break; }
                if (round == 2 || (round > 0 && bad.Count == 0)) { break; }
                foreach (var b in bad.Take(12)) { Log.Line("  To correct: " + One(b, 300)); }
                foreach (var b in notDone) { Log.Line("  Not done yet: " + One(b.Value, 300)); }
                Say(name + ": correcting the pages");
                a = Claude.Ask(config, p.Dir, Prompts.ContentCorrect(site, things, answers, bad, notDone), ContentSchema, FileTools + Online, ContentMinutes, stop);
                foreach (var x in J.L(a, "things")) { answers[J.I(x, "itemId")] = x; }
            }
            files = ChangedPages(p);
            stop.ThrowIfCancellationRequested();
            p.Git = new Git(p.Dir);   // from here to the end also when Stop is pressed: what is saved must be told
            var fixedOnes = of("fixed").Where(t => !notDone.ContainsKey(J.I(t, "itemId"))).ToList();
            var changes = new Dictionary<int, List<int>>();
            var refused = new List<string>();
            if (bad.Count > 0) { refused = bad; Log.Line(name + ": the pages were not good enough to go live, so they were thrown away: " + One(bad[0], 300)); }
            else if (fixedOnes.Count > 0)
            {
                foreach (var file in files) { SavePage(site, p, file, For(file, fixedOnes, answers), answers, changes, refused); }
            }
            Clean(p.Git, p.Dir);   // what was not saved
            p.Save();
            p.Git = new Git(p.Dir, stop);

            foreach (var t in things)
            {
                var id = J.I(t, "itemId");
                Dictionary<string, object> x;
                if (!answers.TryGetValue(id, out x)) { Tell(id, "failed", "Claude gave no answer about this one."); continue; }
                var state = J.S(x, "state");
                var note = One(J.S(x, "note"), 1500);
                if (state == "not_possible" || (state == "code" && !mayHandOver)) { Not(t, x); }
                else if (state == "already") { Log.Line("  Already so: " + One(J.S(t, "title"))); Tell(id, "already", note); }
                else if (state == "fixed" && changes.ContainsKey(id)) { Log.Line("  Fixed: " + One(J.S(t, "title")) + ". " + One(note)); Tell(id, "fixed", note, null, changes[id]); }
                else if (state == "fixed") { Tell(id, "failed", notDone.ContainsKey(id) ? "Not done: " + notDone[id] : refused.Count > 0 ? "The pages Claude wrote could not go live: " + One(string.Join(" ", refused), 900) : "Claude said it was done, but changed no page."); }
            }
            return mayHandOver ? of("code") : new List<Dictionary<string, object>>();
        }

        /// <summary>The changed and new page files. Anything else that was touched is put back, and no page can be deleted.</summary>
        List<string> ChangedPages(Pages p)
        {
            var pages = new List<string>();
            foreach (var c in Guard.Changed(p.Git))
            {
                if (PageFile.IsMatch(c.Path) && !c.Deleted) { pages.Add(c.Path); }
                else if (c.State == "??") { File.Delete(Full(p, c.Path)); }
                else { p.Git.Do("checkout", "HEAD", "--", c.Path); }
            }
            return pages;
        }

        /// <summary>The things a page is for: the ones that named it, else all that say they are done.</summary>
        static List<int> For(string file, List<Dictionary<string, object>> things, Dictionary<int, Dictionary<string, object>> answers)
        {
            var named = things.Select(t => J.I(t, "itemId")).Where(id => ((J.Get(answers[id], "files") as object[]) ?? new object[0]).Any(f => (Convert.ToString(f) ?? "").Replace('\\', '/').EndsWith(file, StringComparison.OrdinalIgnoreCase))).ToList();
            return named.Count > 0 ? named : things.Select(t => J.I(t, "itemId")).ToList();
        }

        List<string> CheckPages(Dictionary<string, object> site, Pages p, List<string> files, List<Dictionary<string, object>> things, Dictionary<int, Dictionary<string, object>> answers)
        {
            var bad = new List<string>();
            if (files.Count > MaxPages) { bad.Add(files.Count + " pages changed: at most " + MaxPages + " in one go. Keep the ones that matter most and undo the rest."); return bad; }
            if (files.Count(f => !p.Rows.ContainsKey(f)) > MaxNewPages) { bad.Add("At most " + MaxNewPages + " new pages in one go."); return bad; }
            if (things.Count == 0) { bad.Add("Pages were changed, but no thing is answered with fixed. Answer fixed for what you did, or undo the pages."); return bad; }
            foreach (var f in files)
            {
                try { api.Post("page", PageCall(site, p, f, For(f, things, answers), answers, true)); }
                catch (ApiError e) when (!e.Passing && e.Status != 401)
                {
                    if (e.Kind == "same") { p.Git.Do("checkout", "HEAD", "--", f); }   // only spaces
                    else { bad.Add(e.Message); }
                }
            }
            bad.AddRange(OwnChecker(p, files));
            return bad;
        }

        Dictionary<string, object> PageCall(Dictionary<string, object> site, Pages p, string file, List<int> things, Dictionary<int, Dictionary<string, object>> answers, bool check)
        {
            PageRow row;
            p.Rows.TryGetValue(file, out row);
            var sources = things.SelectMany(id => ((J.Get(answers[id], "sources") as object[]) ?? new object[0]).Select(Convert.ToString)).Where(s => !string.IsNullOrWhiteSpace(s)).Distinct().Take(30).ToArray();
            return J.Obj("runId", runId, "siteId", J.I(site, "id"), "items", things.ToArray(), "file", file, "json", File.ReadAllText(Full(p, file), Encoding.UTF8), "id", row == null ? (object)null : row.Id, "v", row == null ? null : row.V, "sources", sources, "check", check);
        }

        void SavePage(Dictionary<string, object> site, Pages p, string file, List<int> things, Dictionary<int, Dictionary<string, object>> answers, Dictionary<int, List<int>> changes, List<string> refused)
        {
            Dictionary<string, object> r;
            try { r = api.Sure("page", PageCall(site, p, file, things, answers, false), stop); }
            catch (ApiError e) when (!e.Passing && e.Status != 401)
            {
                if (e.Kind == "same") { return; }
                refused.Add(e.Kind == "conflict" ? "Somebody changed /" + file.Replace(".json", "") + " at the same time. It is tried again on the next run." : e.Message);
                Log.Line("  " + One(refused.Last(), 300));
                return;
            }
            p.Rows[file] = new PageRow { Id = J.I(r, "id"), Url = J.S(r, "url"), V = J.S(r, "v") };
            p.Git.Do("add", "--", file);
            p.Git.Do("commit", "--quiet", "-m", file, "--", file);
            report.Pages++;
            Log.Line("  " + (J.B(r, "isNew") ? "New page: " : "Written: ") + J.S(r, "url"));
            foreach (var id in things) { List<int> l; if (!changes.TryGetValue(id, out l)) { changes[id] = l = new List<int>(); } l.Add(J.I(r, "changeId")); }
        }

        /// <summary>The website's own page checker (check.py from its repository): only what is wrong now and was not before.</summary>
        List<string> OwnChecker(Pages p, List<string> files)
        {
            var none = new List<string>();
            var script = Path.Combine(p.Dir, "check.py");
            var python = File.Exists(script) ? Python() : null;
            if (python == null) { return none; }
            Func<Dictionary<string, List<string>>> run = () =>
            {
                var r = Proc.Run(python, new[] { "-I", "-X", "utf8", "check.py" }.Concat(files).ToArray(), p.Dir, null, 300, new Dictionary<string, string> { { "PYTHONIOENCODING", "utf-8" }, { "PYTHONDONTWRITEBYTECODE", "1" } }, stop);
                var found = new Dictionary<string, List<string>>();
                var page = "";
                foreach (var line in r.Out.Split('\n'))
                {
                    var m = Regex.Match(line, @"^(?:FAIL|warn|ok)\s+(\S+\.json)\s*$");
                    if (m.Success) { page = m.Groups[1].Value; found[page] = new List<string>(); continue; }
                    m = Regex.Match(line, @"^\s+error:\s+(.+?)\s*$");
                    if (m.Success && page != "") { found[page].Add(m.Groups[1].Value); }
                }
                return r.TimedOut || found.Count == 0 ? null : found;
            };
            var now = run();
            if (now == null || now.All(x => x.Value.Count == 0)) { return none; }
            // the same pages as they were
            var mine = files.ToDictionary(f => f, f => File.ReadAllBytes(Full(p, f)));
            Dictionary<string, List<string>> before;
            try
            {
                foreach (var f in files) { if (p.Rows.ContainsKey(f)) { p.Git.Do("checkout", "HEAD", "--", f); } else { File.Delete(Full(p, f)); } }
                var was = files.Where(p.Rows.ContainsKey).ToList();
                before = was.Count == 0 ? new Dictionary<string, List<string>>() : run() ?? new Dictionary<string, List<string>>();
            }
            finally { foreach (var f in mine) { File.WriteAllBytes(Full(p, f.Key), f.Value); } }
            Func<string, string> kind = e => Regex.Replace(Regex.Replace(e, @":\s*\.\.\..*$", ""), @"\d+", "0");   // without the place and the numbers in it
            return now.SelectMany(x =>
            {
                List<string> old;
                var had = new HashSet<string>(before.TryGetValue(x.Key, out old) ? old.Select(kind) : new string[0]);
                return x.Value.Where(e => !had.Contains(kind(e))).Select(e => x.Key + ": " + e + " (check.py)");
            }).ToList();
        }

        static string python;
        static bool pythonLooked;

        static string Python()
        {
            if (!pythonLooked)
            {
                pythonLooked = true;
                // not the "python" Windows puts in WindowsApps: that one only opens the Store
                foreach (var dir in (Environment.GetEnvironmentVariable("PATH") ?? "").Split(';').Where(d => d.Trim() != "" && d.IndexOf("WindowsApps", StringComparison.OrdinalIgnoreCase) < 0))
                {
                    try { var f = Path.Combine(dir.Trim().Trim('"'), "python.exe"); if (File.Exists(f)) { python = f; break; } } catch (ArgumentException) { }
                }
                if (python == null)
                {
                    var programs = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs", "Python");
                    if (Directory.Exists(programs)) { python = Directory.GetDirectories(programs).OrderByDescending(d => d).Select(d => Path.Combine(d, "python.exe")).FirstOrDefault(File.Exists); }
                }
                if (python == null) { Log.Line("No Python on this computer: the website's own page checker (check.py) is not used, only DS AXIS's checks and the second Claude."); }
            }
            return python;
        }
    }
}
