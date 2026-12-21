// DS AXIS Desktop: one run. It gets the batches switched "Ready to be fixed" from DS AXIS and, per website:
//   texts  the local Claude writes the titles / descriptions, DS AXIS changes the pages;
//   content  what the pages say, on a website that keeps it in a database (Content.cs);
//   code   the local Claude changes the site's code in a separate working copy (git worktree) of the newest
//          code on the git host, so the folder a person works in is never touched. What it changed is checked
//          (Guard), read by a second Claude, committed, pushed (never forced) and reported;
//   watch  for some minutes after the push the site is opened again and again. When it stops opening, the app
//          takes its own commits back (git revert) and the things are to do again.
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net.Http;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace DsAxis.Desktop
{
    sealed class RunReport
    {
        public string Status = "done", Error = "";
        public int Texts, Pages, Fixed, NotPossible, Failed, Held, Person, Pushed;
        public bool Wait;      // try again in some hours
        public string TakenBack = "", Why = "";

        public string Words()
        {
            var l = new List<string>();
            if (Fixed > 0) { l.Add(Fixed + (Fixed == 1 ? " thing fixed" : " things fixed")); }
            if (Pages > 0) { l.Add(Pages + (Pages == 1 ? " page written" : " pages written")); }
            if (Pushed > 0) { l.Add(Pushed + (Pushed == 1 ? " push" : " pushes")); }
            if (NotPossible > 0) { l.Add(NotPossible + " not possible"); }
            if (Failed > 0) { l.Add(Failed + " did not work"); }
            if (Held > 0) { l.Add(Held + " waiting"); }
            if (Person > 0) { l.Add(Person + (Person == 1 ? " needs you" : " need you")); }
            return l.Count == 0 ? (Why != "" ? Why : "Nothing was ready to be fixed.") : string.Join(", ", l) + ".";
        }
    }

    sealed partial class Runner
    {
        const int Chunk = 8, TextChunk = 12, CodeMinutes = 40, ReviewMinutes = 15, TextMinutes = 10;

        readonly Config config;
        readonly Api api;
        readonly CancellationToken stop;
        readonly Action<string> now;
        readonly RunReport report = new RunReport();
        readonly List<Live> live = new List<Live>();
        int runId;

        public Runner(Config c, CancellationToken s, Action<string> say)
        {
            config = c;
            api = new Api(c);
            stop = s;
            now = say ?? (x => { });
        }

        void Say(string s) { now(s); }

        // ------------------------------------------------------------------ the run

        public RunReport Run(string trigger)
        {
            Log.Share(true);
            Timer beat = null;
            Awake.Keep(true);
            try
            {
                Say("Asking DS AXIS what to fix");
                var d = api.Post("start", J.Obj("trigger", trigger));
                runId = J.I(d, "runId");
                report.Person = J.I(d, "person");
                Log.Line("Run " + runId + " began (" + (trigger == "now" ? "Fix now" : "on its days") + ").");
                if (J.S(d, "status") != "running")
                {
                    report.Why = J.S(d, "why") ?? "Nothing to fix. Switch a batch of the action plan to \"Ready to be fixed\".";
                    Log.Line(report.Why);
                    return report;
                }
                beat = new Timer(x => Beat(), null, 45000, 45000);
                Clear();
                foreach (var site in J.L(d, "sites"))
                {
                    stop.ThrowIfCancellationRequested();
                    Site(site);
                }
                Watch();
            }
            catch (WaitError e) { report.Status = "failed"; report.Error = e.Message; report.Wait = true; }
            catch (OperationCanceledException) { report.Status = "failed"; report.Error = "Stopped by you."; }
            catch (ApiError e)
            {
                if (e.Kind == "busy") { Log.Line(e.Message); report.Status = "busy"; report.Error = e.Message; return report; }
                report.Status = "failed"; report.Error = e.Message; report.Wait = e.Passing;
            }
            catch (UserError e) { report.Status = "failed"; report.Error = e.Message; }
            catch (Exception e) { report.Status = "failed"; report.Error = "An error in the app: " + e.Message; Log.Line(e.ToString()); }
            finally
            {
                if (beat != null) { beat.Dispose(); }
                foreach (var l in live) { Drop(l.Repo, l.Work); }
                if (runId > 0 && report.Status != "busy") { Finish(); }
                Log.Share(false);
                Awake.Keep(false);
                Say("");
            }
            return report;
        }

        void Finish()
        {
            Log.Line(report.Status == "failed" ? "The run stopped: " + report.Error + " Until then: " + report.Words() : "The run is done: " + report.Words());
            try { api.Sure("finish", J.Obj("runId", runId, "status", report.Status, "error", report.Error == "" ? null : report.Error, "lines", Log.Take()), CancellationToken.None); }
            catch (UserError e) { Log.Line("DS AXIS could not be told: " + e.Message); }
        }

        int beating;

        void Beat()
        {
            if (Interlocked.Exchange(ref beating, 1) == 1) { return; }
            var lines = Log.Take();
            try { api.Post("beat", J.Obj("runId", runId, "lines", lines)); }
            catch (UserError) { Log.Back(lines); }
            catch (Exception e) { Log.Back(lines); System.Diagnostics.Debug.WriteLine(e); }
            finally { Interlocked.Exchange(ref beating, 0); }
        }

        void Tell(int item, string state, string note, string commit = null, List<int> changes = null)
        {
            switch (state)
            {
                case "already":
                case "fixed": report.Fixed++; break;
                case "not_possible": report.NotPossible++; break;
                case "failed": report.Failed++; break;
                default: report.Held++; break;
            }
            try { api.Sure("result", J.Obj("runId", runId, "itemId", item, "state", state, "note", note, "commit", commit, "changes", (changes ?? new List<int>()).ToArray()), late ? CancellationToken.None : stop); }
            catch (ApiError e) when (!e.Passing && e.Status != 401) { Log.Line("DS AXIS did not take the result of a thing: " + e.Message); }   // deleted meanwhile
        }

        static string One(string s, int max = 160)
        {
            s = Regex.Replace(s ?? "", @"\s+", " ").Trim();
            return s.Length > max ? s.Substring(0, max) + "…" : s;
        }

        void Site(Dictionary<string, object> site)
        {
            var name = J.S(site, "name");
            var texts = J.L(site, "texts");
            var code = J.L(site, "code");
            var content = J.L(site, "content");
            var stored = J.S(J.D(site, "store"), "key") != null;   // its page texts are in a database DS AXIS writes to
            Log.Line(name + ": " + string.Join(", ", new[] { texts.Count > 0 ? texts.Count + " with a title or description to write" : "", content.Count > 0 ? content.Count + " in its page texts" : "", code.Count > 0 ? code.Count + " in its code" : "" }.Where(x => x != "")) + ".");
            for (int n = 0; n < texts.Count; )
            {
                // whole things together, about TextChunk problems at a time
                var part = new List<Dictionary<string, object>>();
                var size = 0;
                while (n < texts.Count && (part.Count == 0 || size + J.L(texts[n], "issues").Count <= TextChunk)) { size += J.L(texts[n], "issues").Count; part.Add(texts[n++]); }
                Say(name + ": writing titles and descriptions");
                try { Texts(site, part); }
                catch (UserError e) when (!(e is WaitError) && !(e is ApiError))
                {
                    Log.Line(name + ": " + e.Message);
                    foreach (var t in part) { Tell(J.I(t, "itemId"), "failed", e.Message); }
                }
            }
            // a thing goes to the other side once, when the Claude that got it says it belongs there
            var over = content.Count > 0 ? Content(site, content, true) : new List<Dictionary<string, object>>();
            var back = code.Count + over.Count > 0 ? Code(site, code.Concat(over).ToList(), stored ? code : new List<Dictionary<string, object>>()) : new List<Dictionary<string, object>>();
            if (back.Count > 0) { Content(site, back, false); }
        }

        // ------------------------------------------------------------------ texts DS AXIS changes itself

        const string TextSchema = "{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"texts\"],\"properties\":{\"texts\":{\"type\":\"array\",\"items\":{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"id\",\"value\"],\"properties\":{\"id\":{\"type\":\"integer\"},\"value\":{\"type\":\"string\"}}}}}}";

        void Texts(Dictionary<string, object> site, List<Dictionary<string, object>> things)
        {
            var issues = things.SelectMany(t => J.L(t, "issues")).ToDictionary(x => J.I(x, "id"));
            var values = new Dictionary<int, string>();
            string problem = null;
            for (int round = 0; round < 2; round++)
            {
                var left = issues.Keys.Where(id => !values.ContainsKey(id)).ToList();
                if (left.Count == 0) { break; }
                var ask = Prompts.Texts(site, things, left, problem);
                var a = Claude.Ask(config, EmptyFolder(), ask, TextSchema, "", TextMinutes, stop);
                var wrong = new List<string>();
                foreach (var x in J.L(a, "texts"))
                {
                    var id = J.I(x, "id");
                    if (!issues.ContainsKey(id) || values.ContainsKey(id)) { continue; }
                    var v = One(J.S(x, "value"), 1000);
                    var max = J.I(issues[id], "max");
                    if (v == "") { wrong.Add(id + " is empty"); }
                    else if (max > 0 && v.Length > max) { wrong.Add(id + " has " + v.Length + " characters, at most " + max + " fit: \"" + v + "\""); }
                    else { values[id] = v; }
                }
                problem = wrong.Count > 0 ? string.Join("\n", wrong) : null;
            }
            foreach (var t in things)
            {
                var why = new List<string>();
                foreach (var x in J.L(t, "issues"))
                {
                    var id = J.I(x, "id");
                    string v;
                    if (!values.TryGetValue(id, out v)) { why.Add("no usable text for " + J.S(x, "page")); continue; }
                    try
                    {
                        var r = api.Sure("approve", J.Obj("runId", runId, "issueId", id, "value", v), stop);
                        if (J.B(r, "applied")) { report.Texts++; Log.Line("  " + J.S(x, "field") + " of " + J.S(x, "page") + " is now \"" + v + "\""); }
                        else { why.Add(J.S(r, "message") ?? "DS AXIS could not change " + J.S(x, "page")); }
                    }
                    catch (ApiError e) when (!e.Passing && e.Status != 401) { why.Add(e.Message); }
                }
                if (why.Count == 0) { report.Fixed++; } else { Log.Line("  " + One(J.S(t, "title")) + ": " + why[0]); Tell(J.I(t, "itemId"), "failed", string.Join(" ", why.Take(3))); }
            }
        }

        static string EmptyFolder()
        {
            var d = Path.Combine(Dirs.Work, "empty");
            Directory.CreateDirectory(d);
            return d;
        }

        // ------------------------------------------------------------------ the site's code

        const string CodeSchema = "{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"wrongRepository\",\"things\"],\"properties\":{\"wrongRepository\":{\"type\":\"boolean\"},\"things\":{\"type\":\"array\",\"items\":{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"itemId\",\"state\",\"note\"],\"properties\":{\"itemId\":{\"type\":\"integer\"},\"state\":{\"type\":\"string\",\"enum\":[\"fixed\",\"already\",\"content\",\"not_possible\"]},\"note\":{\"type\":\"string\"}}}}}}";
        const string ReviewSchema = "{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"safe\",\"problems\",\"notDone\"],\"properties\":{\"safe\":{\"type\":\"boolean\"},\"problems\":{\"type\":\"array\",\"items\":{\"type\":\"string\"}},\"notDone\":{\"type\":\"array\",\"items\":{\"type\":\"object\",\"additionalProperties\":false,\"required\":[\"itemId\",\"why\"],\"properties\":{\"itemId\":{\"type\":\"integer\"},\"why\":{\"type\":\"string\"}}}}}}";

        /// <summary>A pushed website: what to look at, and what to take back when it stops opening.</summary>
        sealed class Live
        {
            public int Id;
            public string Name, Repo, Work, Branch;
            public List<KeyValuePair<string, string>> Ranges = new List<KeyValuePair<string, string>>();   // this app's commits, a range per push
            public Git Git;
            public List<string> Pages = new List<string>();
            public List<int> Items = new List<int>();
            public int Down;
        }

        /// <summary>Gives back the ones of mayHandOver that are about a page's text in the database.</summary>
        List<Dictionary<string, object>> Code(Dictionary<string, object> site, List<Dictionary<string, object>> things, List<Dictionary<string, object>> mayHandOver)
        {
            var name = J.S(site, "name");
            var over = new List<Dictionary<string, object>>();
            var f = config.Site(J.I(site, "id"));
            if (f == null || !f.Ready || !Directory.Exists(f.Folder))
            {
                var why = f != null && f.Ready ? "Its folder is not there any more: " + f.Folder + ". Pick it again in the desktop app > Websites." : "Pick this website's folder in the desktop app > Websites first.";
                Log.Line(name + ": " + why);
                foreach (var t in things) { Tell(J.I(t, "itemId"), "held", why); }
                return over;
            }
            var work = Path.Combine(Dirs.Work, J.I(site, "id") + "-" + runId);
            var repo = new Git(f.Folder, stop);
            string head;
            try
            {
                Say(name + ": getting the newest code");
                head = repo.Fetch(f.Branch);
                Directory.CreateDirectory(Dirs.Work);
                repo.Do("worktree", "add", "--detach", "--force", work, head);
            }
            catch (UserError e) when (!(e is WaitError))
            {
                Log.Line(name + ": " + e.Message);
                foreach (var t in things) { Tell(J.I(t, "itemId"), "held", e.Message); }
                return over;
            }
            var kept = false;
            try
            {
                var git = new Git(work, stop);
                var from = head;
                var done = new List<KeyValuePair<int, string>>();   // committed here, not pushed yet
                WaitError wait = null;
                var stopped = false;
                for (int n = 0; n < things.Count; n += Chunk)
                {
                    var part = things.Skip(n).Take(Chunk).ToList();
                    try
                    {
                        if (!StillOpens(f.Id))
                        {
                            foreach (var t in things.Skip(n)) { Tell(J.I(t, "itemId"), "held", "The website did not open after the last change, which was taken back. It goes on with the next run."); }
                            break;
                        }
                        Say(name + ": fixing " + (n + 1) + " to " + (n + part.Count) + " of " + things.Count);
                        if (!Part(site, f, git, work, part, done, mayHandOver, over))
                        {
                            foreach (var t in things.Skip(n + part.Count)) { Tell(J.I(t, "itemId"), "held", Wrong(f)); }
                            break;
                        }
                    }
                    catch (WaitError e) { wait = e; Clean(git, work); break; }   // what is committed is still pushed
                    catch (OperationCanceledException) { stopped = true; break; }   // Stop: the same
                    catch (Exception e) when ((e is UserError && !(e is ApiError)) || e is IOException || e is UnauthorizedAccessException)
                    {
                        Clean(git, work);
                        Log.Line(name + ": " + e.Message);
                        foreach (var t in part) { Tell(J.I(t, "itemId"), "failed", e.Message); }
                    }
                    // each group goes online, and is marked done in DS AXIS, as soon as it is finished
                    if (done.Count > 0)
                    {
                        var sent = Push(site, f, git, work, from, done, things);
                        done.Clear();
                        if (!sent)
                        {
                            foreach (var t in things.Skip(n + part.Count)) { Tell(J.I(t, "itemId"), "held", "The change before it could not be pushed. It goes on with the next run."); }
                            break;
                        }
                        kept = true;
                        from = git.Do("rev-parse", "HEAD");
                    }
                }
                late = stopped;
                if (stopped) { git = new Git(work); if (done.Count > 0) { Clean(git, work); Log.Line(name + ": stopped by you. What was finished goes online first."); } }
                if (done.Count > 0) { kept |= Push(site, f, git, work, from, done, things); }
                if (stopped) { throw new OperationCanceledException(); }
                if (wait != null) { throw wait; }
            }
            finally { if (!kept) { Drop(f.Folder, work); } }
            return over;
        }

        bool late;   // Stop was pressed: what is finished is still told

        static string Wrong(SiteFolder f) { return "The folder picked for this website (" + f.Folder + ") does not look like its code. Pick the right one in the desktop app > Websites."; }

        /// <summary>Some things in one go, as one commit. False: this is not the website's code.</summary>
        bool Part(Dictionary<string, object> site, SiteFolder f, Git git, string work, List<Dictionary<string, object>> things, List<KeyValuePair<int, string>> done, List<Dictionary<string, object>> mayHandOver, List<Dictionary<string, object>> over)
        {
            var before = git.Do("rev-parse", "HEAD");
            var a = Claude.Ask(config, work, Prompts.Code(site, things), CodeSchema, FileTools + ",WebSearch", CodeMinutes, stop);
            if (J.B(a, "wrongRepository"))
            {
                Clean(git, work);
                Log.Line(f.Name + ": " + Wrong(f));
                foreach (var t in things) { Tell(J.I(t, "itemId"), "held", Wrong(f)); }
                return false;
            }
            var answers = new Dictionary<int, Dictionary<string, object>>();
            foreach (var x in J.L(a, "things")) { answers[J.I(x, "itemId")] = x; }
            var claimed = things.Where(t => answers.ContainsKey(J.I(t, "itemId")) && J.S(answers[J.I(t, "itemId")], "state") == "fixed").ToList();

            var notDone = new Dictionary<int, string>();
            var changed = Guard.Changed(git);
            if (changed.Count > 0)
            {
                List<string> bad = null;
                for (int round = 0; round < 3; round++)
                {
                    bad = Guard.Check(git, work, changed);
                    notDone.Clear();
                    if (bad.Count == 0)
                    {
                        Say(f.Name + ": reading the change again");
                        var r = Claude.Ask(config, work, Prompts.Review(site, claimed, answers, Guard.Diff(git)), ReviewSchema, "Read,Glob,Grep", ReviewMinutes, stop);
                        if (!J.B(r, "safe")) { bad = ((J.Get(r, "problems") as object[]) ?? new object[0]).Select(x => One(Convert.ToString(x), 600)).Where(x => x != "").ToList(); if (bad.Count == 0) { bad.Add("The review said it is not safe, without a reason."); } }
                        foreach (var x in J.L(r, "notDone")) { notDone[J.I(x, "itemId")] = One(J.S(x, "why"), 600); }
                        if (Guard.Changed(git).Count != changed.Count) { throw new UserError("The change was different after it was read again. Nothing was kept."); }
                    }
                    if (bad.Count == 0 && notDone.Count == 0) { break; }
                    if (round == 2 || (round > 0 && bad.Count == 0)) { break; }
                    foreach (var b in bad) { Log.Line("  To correct: " + One(b, 300)); }
                    foreach (var b in notDone) { Log.Line("  Not done yet: " + One(b.Value, 300)); }
                    Say(f.Name + ": correcting the change");
                    a = Claude.Ask(config, work, Prompts.Correct(site, things, answers, bad, notDone), CodeSchema, FileTools + ",WebSearch", CodeMinutes, stop);
                    foreach (var x in J.L(a, "things")) { answers[J.I(x, "itemId")] = x; }
                    claimed = things.Where(t => answers.ContainsKey(J.I(t, "itemId")) && J.S(answers[J.I(t, "itemId")], "state") == "fixed").ToList();
                    changed = Guard.Changed(git);
                    if (changed.Count == 0) { bad.Clear(); break; }
                }
                if (bad.Count > 0)
                {
                    Clean(git, work);
                    Log.Line(f.Name + ": the change was not safe to put online, so it was thrown away: " + One(bad[0], 300));
                    foreach (var t in things)
                    {
                        var id = J.I(t, "itemId");
                        var x = answers.ContainsKey(id) ? answers[id] : null;
                        if (J.S(x, "state") == "content" && mayHandOver.Contains(t)) { over.Add(t); } else if (J.S(x, "state") == "not_possible" || J.S(x, "state") == "content") { Not(t, x); } else { Tell(id, "failed", "Claude's change was not safe to put online, so nothing was changed: " + One(string.Join(" ", bad), 900)); }
                    }
                    return true;
                }
            }
            var good = changed.Count == 0 ? new List<Dictionary<string, object>>() : claimed.Where(t => !notDone.ContainsKey(J.I(t, "itemId"))).ToList();
            if (changed.Count > 0 && good.Count == 0) { Clean(git, work); changed.Clear(); }   // changes that belong to nothing are not kept
            if (changed.Count > 0)
            {
                var dated = Sitemaps.Stamp(git, work, good.SelectMany(PagesOf).Where(u => SameHost(u, J.S(site, "url"))), DateTimeOffset.Now);
                git.Do("add", "--all");
                var title = "SEO: " + (good.Count == 1 ? One(J.S(good[0], "title"), 60) : good.Count + " fixes from the action plan");
                var body = "From DS AXIS, " + string.Join(", ", good.Select(t => J.S(t, "batch")).Distinct()) + ":\n" + string.Join("\n", good.Select(t => "- " + One(J.S(t, "title"), 200)))
                    + "\n\nMade and pushed by the DS AXIS desktop app.\n\nCo-Authored-By: Claude <noreply@anthropic.com>";
                git.Do("commit", "-m", title, "-m", body);
                Log.Line(f.Name + ": " + changed.Count + (changed.Count == 1 ? " file" : " files") + " changed for " + good.Count + (good.Count == 1 ? " thing" : " things") + "." + (dated > 0 ? " Their date in the sitemap is today's (" + dated + (dated == 1 ? " page)." : " pages).") : ""));
            }
            foreach (var t in things)
            {
                var id = J.I(t, "itemId");
                Dictionary<string, object> x;
                if (!answers.TryGetValue(id, out x)) { Tell(id, "failed", "Claude gave no answer about this one."); continue; }
                var state = J.S(x, "state");
                var note = One(J.S(x, "note"), 1500);
                if (state == "content" && mayHandOver.Contains(t)) { over.Add(t); }
                else if (state == "not_possible" || state == "content") { Not(t, x); }
                else if (state == "already") { Log.Line("  Already so: " + One(J.S(t, "title"))); Tell(id, "fixed", "It was in the code already. " + note, before); }
                else if (good.Contains(t)) { Log.Line("  Fixed: " + One(J.S(t, "title")) + ". " + One(note)); done.Add(new KeyValuePair<int, string>(id, note)); }
                else { Tell(id, "failed", notDone.ContainsKey(id) ? "Not done: " + notDone[id] : "Claude said it was fixed, but changed nothing."); }
            }
            return true;
        }

        /// <summary>The pages a thing is about: its own, and those of its problems.</summary>
        static IEnumerable<string> PagesOf(Dictionary<string, object> thing)
        {
            return new[] { J.S(thing, "page") }.Concat(J.L(thing, "problems").Select(p => J.S(p, "page"))).Where(u => !string.IsNullOrEmpty(u)).Distinct();
        }

        void Not(Dictionary<string, object> thing, Dictionary<string, object> answer)
        {
            Log.Line("  Not possible: " + One(J.S(thing, "title")) + ". " + One(J.S(answer, "note")));
            Tell(J.I(thing, "itemId"), "not_possible", One(J.S(answer, "note"), 1500));
        }

        /// <summary>True: pushed, and its working copy is kept to look at the site and, if need be, to take it back.</summary>
        bool Push(Dictionary<string, object> site, SiteFolder f, Git git, string work, string from, List<KeyValuePair<int, string>> done, List<Dictionary<string, object>> things)
        {
            // how the pages answer now, to know afterwards whether the push broke something
            var pages = new[] { J.S(site, "url") }.Concat(things.Where(t => done.Any(x => x.Key == J.I(t, "itemId"))).Select(t => J.S(t, "page"))).Where(u => !string.IsNullOrEmpty(u) && SameHost(u, J.S(site, "url"))).Distinct().Take(7).ToList();
            pages = pages.Where(u => { var s = Web.Status(u); return s > 0 && s < 400; }).ToList();
            Say(f.Name + ": pushing");
            string to;
            try { git.Push(f.Branch, ref from); to = git.Do("rev-parse", "HEAD"); }
            catch (UserError e)
            {
                Log.Line(f.Name + ": " + e.Message);
                foreach (var x in done) { Tell(x.Key, "failed", e.Message); }
                return false;
            }
            report.Pushed++;
            Log.Line(f.Name + ": pushed to " + f.Branch + " (" + to.Substring(0, 10) + "). Its git host puts it online.");
            foreach (var x in done) { Tell(x.Key, "fixed", x.Value, to); }
            api.Sure("pushed", J.Obj("runId", runId, "siteId", f.Id, "commit", to), late ? CancellationToken.None : stop);
            var l = live.FirstOrDefault(x => x.Id == f.Id && x.Work == work);
            if (l == null) { live.Add(l = new Live { Id = f.Id, Name = f.Name, Repo = f.Folder, Work = work, Branch = f.Branch, Git = git }); }
            l.Ranges.Add(new KeyValuePair<string, string>(from, to));
            l.Pages = l.Pages.Union(pages).Take(12).ToList();
            l.Items.AddRange(done.Select(x => x.Key));
            return true;
        }

        static bool SameHost(string a, string b)
        {
            Uri x, y;
            return Uri.TryCreate(a, UriKind.Absolute, out x) && Uri.TryCreate(b, UriKind.Absolute, out y) && Regex.Replace(x.Host, @"^www\.", "") == Regex.Replace(y.Host, @"^www\.", "");
        }

        // ------------------------------------------------------------------ after the push

        void Watch()
        {
            var watched = live.Where(l => l.Pages.Count > 0).ToList();
            if (watched.Count == 0 || config.WatchMinutes < 1) { return; }
            Say("Looking if the websites still open");
            Log.Line("Looking for " + config.WatchMinutes + (config.WatchMinutes == 1 ? " minute if " : " minutes if ") + string.Join(", ", watched.Select(l => l.Name)) + " still " + (watched.Count == 1 ? "opens." : "open."));
            var until = DateTime.UtcNow.AddMinutes(config.WatchMinutes);
            var every = TimeSpan.FromSeconds(Math.Min(45, config.WatchMinutes * 60 / 8));
            while (watched.Count > 0 && (DateTime.UtcNow < until || watched.Any(l => l.Down > 0)))
            {
                if (stop.WaitHandle.WaitOne(every)) { stop.ThrowIfCancellationRequested(); }
                foreach (var l in watched.ToList())
                {
                    // a server error, five times in a row (a site going live may answer 503 for a moment). No answer at all may be this computer's internet.
                    var down = l.Pages.FirstOrDefault(u => Web.Status(u) >= 500);
                    l.Down = down == null ? 0 : l.Down + 1;
                    if (l.Down == 5) { watched.Remove(l); TakeBack(l, down); }
                }
            }
            foreach (var l in watched) { Log.Line(l.Name + " opens as before."); }
        }

        /// <summary>Before the next group: did the last push break the website? Then it is taken back now, not at the end.</summary>
        bool StillOpens(int siteId)
        {
            var l = live.FirstOrDefault(x => x.Id == siteId);
            if (l == null || config.WatchMinutes < 1) { return true; }
            string down = null;
            for (int n = 0; n < 5; n++)
            {
                down = l.Pages.FirstOrDefault(u => Web.Status(u) >= 500);
                if (down == null) { return true; }
                if (stop.WaitHandle.WaitOne(TimeSpan.FromSeconds(12))) { stop.ThrowIfCancellationRequested(); }
            }
            live.Remove(l);
            TakeBack(l, down);
            Drop(l.Repo, l.Work);
            return false;
        }

        void TakeBack(Live l, string page)
        {
            Say(l.Name + ": taking the change back");
            Log.Line(l.Name + ": " + page + " answers with an error since the push. Taking the change back.");
            var note = "Taken back: " + page + " answered with an error after it went online.";
            try
            {
                // the newest push first, and only this app's own commits: somebody else's between them stay
                foreach (var r in l.Ranges.AsEnumerable().Reverse()) { l.Git.Do("revert", "--no-edit", r.Key + ".." + r.Value); }
                var from = l.Ranges.Last().Value;
                l.Git.Push(l.Branch, ref from);
                Log.Line(l.Name + ": the change was taken back (" + l.Git.Do("rev-parse", "HEAD").Substring(0, 10) + ").");
                report.TakenBack = l.Name + " did not open after the change, so the app took the change back.";
            }
            catch (UserError e)
            {
                l.Git.Try(60, "revert", "--abort");
                note = page + " answers with an error after this change, and the app could not take it back: " + e.Message;
                Log.Line(l.Name + ": NEEDS YOU. " + note);
                report.TakenBack = l.Name + " does not open after the change and the app could not take it back. Look at it now.";
            }
            foreach (var id in l.Items) { report.Fixed--; Tell(id, "failed", note); }
        }

        // ------------------------------------------------------------------ the working copies

        /// <summary>Back to the last commit. Only ever in a working copy this app made.</summary>
        static void Clean(Git git, string work)
        {
            if (!Inside(work)) { throw new InvalidOperationException("Not a working copy of this app: " + work); }
            git.Do("reset", "--hard", "--quiet", "HEAD");
            git.Do("clean", "-fd", "--quiet");
        }

        static bool Inside(string dir)
        {
            var root = Path.GetFullPath(Dirs.Work).TrimEnd('\\') + "\\";
            var d = Path.GetFullPath(dir);
            return d.Length > root.Length && d.StartsWith(root, StringComparison.OrdinalIgnoreCase) && Regex.IsMatch(d.Substring(root.Length), @"^(\d+-\d+|pages-\d+)$");
        }

        static void Drop(string repo, string work)
        {
            if (!Inside(work) || !Directory.Exists(work)) { return; }
            try { new Git(repo).Try(120, "worktree", "remove", "--force", work); }
            catch (UserError e) { Log.Line("The working copy " + work + " could not be removed: " + e.Message); }
        }

        /// <summary>Working copies a run left behind when the computer was turned off.</summary>
        void Clear()
        {
            if (!Directory.Exists(Dirs.Work)) { return; }
            foreach (var d in Directory.GetDirectories(Dirs.Work).Where(x => Inside(x) && Regex.IsMatch(Path.GetFileName(x), @"^\d")))
            {
                var id = Regex.Match(Path.GetFileName(d), @"^\d+");
                var f = config.Site(int.Parse(id.Value));
                if (f != null && f.Ready && Directory.Exists(f.Folder)) { Drop(f.Folder, d); }
            }
        }
    }

    static class Web
    {
        static readonly HttpClient Http = new HttpClient { Timeout = TimeSpan.FromSeconds(30) };

        /// <summary>The status a page answers with, 0 = no answer.</summary>
        public static int Status(string url)
        {
            try
            {
                using (var m = new HttpRequestMessage(HttpMethod.Get, url))
                {
                    m.Headers.TryAddWithoutValidation("User-Agent", "DS-AXIS-Desktop/" + BuildInfo.Version);
                    m.Headers.TryAddWithoutValidation("Cache-Control", "no-cache");
                    using (var r = Http.SendAsync(m, HttpCompletionOption.ResponseHeadersRead).GetAwaiter().GetResult()) { return (int)r.StatusCode; }
                }
            }
            catch (Exception e) when (e is HttpRequestException || e is OperationCanceledException || e is InvalidOperationException || e is UriFormatException) { return 0; }
        }
    }
}
