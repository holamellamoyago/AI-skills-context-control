[CmdletBinding()]
param(
    [string]$Container = "glpi",
    [string]$PluginDir = "/var/www/glpi/plugins/skillsync",
    [string]$CacheDir = "/var/glpi/files/_cache"
)

$ErrorActionPreference = "Stop"

$repoRoot = Split-Path -Parent $PSScriptRoot
$staging = Join-Path ([System.IO.Path]::GetTempPath()) "skillsync_deploy"
$stagingPlugin = Join-Path $staging "skillsync"

if (Test-Path -LiteralPath $staging) {
    Remove-Item -LiteralPath $staging -Recurse -Force
}
New-Item -ItemType Directory -Path $stagingPlugin -Force | Out-Null

Write-Host "Staging plugin from $repoRoot ..."
$robocopyArgs = @(
    $repoRoot,
    $stagingPlugin,
    "/E", "/NFL", "/NDL", "/NJH", "/NJS", "/NP",
    "/XD", ".git", ".idea"
)
& robocopy @robocopyArgs | Out-Null
if ($LASTEXITCODE -ge 8) {
    throw "robocopy failed with exit code $LASTEXITCODE"
}

Write-Host "Copying plugin into ${Container}:${PluginDir} ..."
docker exec -u root $Container sh -c "rm -rf '$PluginDir'"
if ($LASTEXITCODE -ne 0) { throw "Failed to remove old plugin directory in container." }
docker cp "$stagingPlugin" "${Container}:/var/www/glpi/plugins/"
if ($LASTEXITCODE -ne 0) { throw "Failed to copy plugin into container." }
docker exec -u root $Container chown -R www-data:www-data "$PluginDir"
if ($LASTEXITCODE -ne 0) { throw "Failed to fix plugin ownership." }

Write-Host "Clearing GLPI cache ${Container}:${CacheDir} ..."
docker exec -u root $Container sh -c "rm -rf '$CacheDir'/*"
if ($LASTEXITCODE -ne 0) { throw "Failed to clear GLPI cache." }

Remove-Item -LiteralPath $staging -Recurse -Force
Write-Host "Deploy finished. Reload http://localhost:10012 to regenerate the cache."
