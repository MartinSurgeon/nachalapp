<#
    Sends what is committed on this branch to the release branch on GitHub ("production" unless named), with the
    built front end included, for cPanel to pull and deploy. Save as scripts\release.ps1 and run from the project folder:

        .\scripts\release.ps1
        .\scripts\release.ps1 staging      # a different release branch

    The release branch lives in its own folder next to this one (..\<this folder>-release, a git worktree), so this
    folder, and anything running from it, is never switched or disturbed.
#>
param([string]$Branch = 'production')

$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
Set-Location $root

if (git status --porcelain) { throw 'Commit your changes first: only committed work is released.' }
$source = git branch --show-current
$commit = git log -1 --format=%h
if ($source -eq $Branch) { throw "You are on $Branch itself: switch to the branch you develop on." }

Write-Host "Building the front end..."
npm run build
if ($LASTEXITCODE -ne 0) { throw 'The build failed, so nothing was released.' }

git fetch origin
if ($LASTEXITCODE -ne 0) { throw 'Could not reach GitHub.' }
$release = Join-Path (Split-Path $root -Parent) ((Split-Path $root -Leaf) + '-release')
$onGitHub = [bool](git ls-remote --heads origin $Branch)

if (-not (Test-Path $release)) {
    git worktree prune # forget a release folder that was deleted by hand
    if ($onGitHub) { git worktree add $release $Branch } else { git worktree add -b $Branch $release $source }
    if ($LASTEXITCODE -ne 0) { throw 'Could not prepare the release folder.' }
}

Push-Location $release
try {
    if ($onGitHub) { git pull --ff-only origin $Branch; if ($LASTEXITCODE -ne 0) { throw "$Branch on GitHub has changes this computer does not: sort that out first." } }

    git merge --no-edit $source
    if ($LASTEXITCODE -ne 0) {
        git merge --abort # leave the release folder clean for the next try
        throw "Could not merge $source into $Branch. Usually $source is missing commits that were released from elsewhere: pull $source from GitHub, then release again."
    }

    # The built front end: ignored on every other branch, kept on this one.
    robocopy (Join-Path $root 'public\build') (Join-Path $release 'public\build') /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw 'Could not copy the built front end.' }
    git add -f public/build
    git add -A

    if (git status --porcelain) { git commit -m "Release $commit from $source" | Out-Null }

    git push -u origin $Branch
    if ($LASTEXITCODE -ne 0) { throw 'Could not push to GitHub.' }
} finally {
    Pop-Location
}

Write-Host ""
Write-Host "Released $commit. Now in cPanel: Git Version Control > Manage > Pull or Deploy > Update from Remote, then Deploy HEAD Commit."
