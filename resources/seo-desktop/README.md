# DS AXIS Desktop

A small Windows app (one `.exe`, for the .NET Framework 4.8 that Windows 10 and 11 have) that sits by the clock and fixes the websites by itself. SEO Manager > Settings > Desktop app has the download, the connection code and the days.

## What a run does

1. Every few minutes the app asks DS AXIS whether a run is due (`POST /api/seo-app/v1/hello`). It is when a planned day and time passed since the last run, so a day the computer was off runs later, or when somebody pressed **Fix now**.
2. `start` gives it, per website, the things still to do in the batches of the action plan that are switched **Ready to be fixed**, each with the admin's note for the AI.
3. Titles and descriptions that DS AXIS keeps itself (TouristGuide.ph, anee.io pages): Claude writes them, DS AXIS changes the page (`approve`).
4. Everything else is changed in the website's code:
   - in a separate working copy (`git worktree`) of the newest code on the git host, under `%LOCALAPPDATA%\DS AXIS Desktop\work`. The folder a person works in is only used for its git connection; no file in it changes;
   - 8 things at a time, one commit each time. Claude Code runs without a window, can read and edit files in that copy and nothing else (no commands, no web, no MCP servers);
   - the date of each changed page in the site's own `sitemap*.xml` is set to today. When the sitemap is made by code, Claude keeps it right.
5. Before a commit, `Guard` checks the change (`src/Rules.cs`): forbidden files are put back (`.env`, keys, package files, migrations, workflows, `vendor`, `CLAUDE.md`), sizes, deleted files, secrets, PHP / JSON / XML / Blade mistakes. Then a second Claude, which can only read, looks for harm. It gets two chances to correct; after that the change is thrown away.
6. Push, never forced. When somebody pushed meanwhile, the change is put after theirs.
7. For 10 minutes it opens the changed pages. Five server errors in a row on a page that opened before: the app reverts its commits, pushes that, and the things are to do again.
8. DS AXIS marks the things done, checks them on the live website, and sends the sitemap to Search Console.

What it cannot do it says on the thing in the action plan, in plain words. No internet, or Claude's limit reached: it tries again three hours later, four times at most.

## Files

| File | What is in it |
|------|---------------|
| `src/Core.cs` | folders, JSON, the log, the settings (the connection key is encrypted for the Windows user), running programs |
| `src/Outside.cs` | DS AXIS's API, git, Claude Code |
| `src/Runner.cs` | a run, from `start` to `finish` |
| `src/Rules.cs` | `Guard` (what a change may touch), `Sitemaps` (the dates), `Prompts` (what Claude is asked) |
| `src/Tray.cs` | the start, the icon by the clock, when a run begins, starting with Windows (a shortcut, only when the person asks) |
| `src/Window.cs` | the window: Status, Websites, Settings |
| `dist/DSAxisDesktop.exe` | what DS AXIS gives to download |

The server's side is in `app/Modules/SeoManager`: `Services/Desktop`, `Http/Controllers/Api/DesktopController.php`, `Http/Controllers/DesktopAppController.php`, `Support/SeoDesktop.php`.

## Build

```
powershell -ExecutionPolicy Bypass -File resources\seo-desktop\build.ps1
```

It needs the C# compiler of Visual Studio or its Build Tools. For a new version raise `version.txt` first, then build and commit the `.exe` too: the app compares the numbers and tells the admin to download it. Opening a newer `.exe` closes the older one and takes its place.

## Antivirus

The file is not signed, so an antivirus judges it by what it does. Version 1.0.0 copied itself to another folder and wrote itself into Windows' start-up as soon as it was connected; Kaspersky's System Watcher took that for malware (`PDM:Trojan.Win32.Generic`) and froze it: the icon was there, a click did nothing. So:

- the app never copies itself, and never puts itself into Windows' start-up by itself. "Start with Windows" is a shortcut in the person's Startup folder, made when they click it;
- before a new version goes out, run it on a computer with an antivirus, click its icon, and turn "Start with Windows" on and off;
- a code-signing certificate would let Windows and antivirus programs know who made it. There is none yet.

## Try it without touching the real one

```
dist\DSAxisDesktop.exe --run-once --data C:\some\empty\folder
```

`--data` keeps its settings in another folder and leaves Windows' start-up alone; `--run-once` does one run without a window (its log goes to the console, exit code 0 = done). Connect such a folder to a local DS AXIS only, and give it a clone whose `origin` is a local bare repository: a run pushes.
