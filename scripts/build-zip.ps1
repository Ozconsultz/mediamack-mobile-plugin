param(
  [string]$Version = '1.0.0'
)

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot
$stage = Join-Path $repoRoot 'build\mediamack-mobile'
$dist = Join-Path $repoRoot 'dist'
$zip = Join-Path $dist "mediamack-mobile-plugin-$Version.zip"

if (Test-Path $stage) {
  Remove-Item $stage -Recurse -Force
}
New-Item -ItemType Directory -Force $stage | Out-Null
New-Item -ItemType Directory -Force $dist | Out-Null

Copy-Item (Join-Path $repoRoot 'mediamack-mobile.php') $stage
Copy-Item (Join-Path $repoRoot 'uninstall.php') $stage
Copy-Item (Join-Path $repoRoot 'readme.txt') $stage
Copy-Item (Join-Path $repoRoot 'includes') (Join-Path $stage 'includes') -Recurse

if (Test-Path $zip) {
  Remove-Item $zip
}

# Use bsdtar so entry names use forward slashes, as required by WordPress.
& tar.exe -a -cf $zip -C (Split-Path -Parent $stage) (Split-Path -Leaf $stage)
if ($LASTEXITCODE -ne 0) {
  throw 'ZIP creation failed.'
}

Add-Type -AssemblyName System.IO.Compression.FileSystem
$entries = [System.IO.Compression.ZipFile]::OpenRead($zip).Entries.FullName
if ($entries -notcontains 'mediamack-mobile/mediamack-mobile.php') {
  throw "Invalid ZIP structure: $($entries -join ', ')"
}

Write-Host "Created $zip"
