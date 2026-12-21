# Builds dist\DSAxisDesktop.exe (one file, for the .NET Framework 4.8 every Windows 10 / 11 has) with the C# compiler of
# Visual Studio or its Build Tools. Raise version.txt first: the app and DS AXIS compare it to say that a new version is out.
#   powershell -ExecutionPolicy Bypass -File resources\seo-desktop\build.ps1
# -Out: another place for the .exe. -Extra: more source files, -Main: the class that starts (both for tests).
param([string]$Out = '', [string[]]$Extra = @(), [string]$Main = 'DsAxis.Desktop.Program', [string]$Target = 'winexe')
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
if (-not $Out) { $Out = Join-Path $here 'dist\DSAxisDesktop.exe' }
$version = (Get-Content (Join-Path $here 'version.txt') -Raw).Trim()
if ($version -notmatch '^\d+\.\d+\.\d+$') { throw "version.txt: write it like 1.0.0, not '$version'." }

$csc = Get-ChildItem -Path "${env:ProgramFiles(x86)}\Microsoft Visual Studio\*\*\MSBuild\*\Bin\Roslyn\csc.exe", "$env:ProgramFiles\Microsoft Visual Studio\*\*\MSBuild\*\Bin\Roslyn\csc.exe" -ErrorAction SilentlyContinue |
    Sort-Object { [version]($_.VersionInfo.FileVersion -replace '[^\d.].*$', '') } | Select-Object -Last 1 -ExpandProperty FullName
if (-not $csc) { throw 'No C# compiler: install Visual Studio Build Tools (the ".NET desktop build tools" part).' }
$net = "$env:windir\Microsoft.NET\Framework64\v4.0.30319"

$info = Join-Path ([IO.Path]::GetTempPath()) ("dsaxis-info-" + [guid]::NewGuid().ToString('N') + '.cs')
$text = @"
[assembly: System.Reflection.AssemblyTitle("DS AXIS Desktop")]
[assembly: System.Reflection.AssemblyProduct("DS AXIS Desktop")]
[assembly: System.Reflection.AssemblyCompany("Dragon Scale Web Company")]
[assembly: System.Reflection.AssemblyCopyright("Dragon Scale Web Company")]
[assembly: System.Reflection.AssemblyVersion("$version.0")]
[assembly: System.Reflection.AssemblyFileVersion("$version.0")]
[assembly: System.Reflection.AssemblyInformationalVersion("$version")]
[assembly: System.Runtime.Versioning.TargetFramework(".NETFramework,Version=v4.8", FrameworkDisplayName = ".NET Framework 4.8")]
namespace DsAxis.Desktop { static class BuildInfo { public const string Version = "$version"; } }
"@
try {
    [IO.File]::WriteAllText($info, $text)
    New-Item -ItemType Directory -Force (Split-Path -Parent $Out) | Out-Null
    $refs = 'System', 'System.Core', 'System.Drawing', 'System.Windows.Forms', 'System.Net.Http', 'System.Security', 'System.Web.Extensions', 'System.Xml' | ForEach-Object { "/reference:$net\$_.dll" }
    $files = @(Get-ChildItem (Join-Path $here 'src\*.cs') | ForEach-Object FullName) + $Extra + $info
    & $csc /nologo /noconfig /nostdlib "/reference:$net\mscorlib.dll" $refs "/target:$Target" /platform:anycpu /optimize+ /deterministic+ /debug- /langversion:7.3 /warn:4 /warnaserror+ /utf8output "/main:$Main" "/win32icon:$here\app.ico" "/win32manifest:$here\app.manifest" "/resource:$here\app.ico,app.ico" "/out:$Out" $files
    if ($LASTEXITCODE -ne 0) { throw 'The build failed.' }
    Write-Output ("Built {0} {1} ({2:N0} KB)" -f $Out, $version, ((Get-Item $Out).Length / 1KB))
}
finally { Remove-Item $info -ErrorAction SilentlyContinue }
