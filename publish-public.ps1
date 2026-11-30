# Publish a filtered snapshot of HEAD to the public repository (remote "public").
# Development history stays in origin; the public repo gets one commit per publish.
#   .git/public-exclude.txt    pathspecs left out of the snapshot (one per line, # comments)
#   .git/public-forbidden.txt  optional fixed strings that must not appear in the snapshot
# Both files live under .git, so neither is ever pushed.
param(
  [string]$Message = "Release $(Get-Date -Format 'yyyy-MM-dd HH:mm')",
  [switch]$DryRun
)

function Assert-Git([string]$what) {
  if ($LASTEXITCODE -ne 0) { throw "git failed: $what" }
}

function Read-List([string]$path) {
  if (-not (Test-Path $path)) { return @() }
  @(Get-Content $path -Encoding utf8 | ForEach-Object { $_.Trim() } | Where-Object { $_ -and -not $_.StartsWith('#') })
}

$gitDir = git rev-parse --git-dir; Assert-Git 'rev-parse'
$excludeFile = Join-Path $gitDir 'public-exclude.txt'
if (-not (Test-Path $excludeFile)) { throw "missing $excludeFile" }
$paths = Read-List $excludeFile
$forbidden = Join-Path $gitDir 'public-forbidden.txt'

# build the filtered tree in a throwaway index; working tree and real index stay untouched
$idx = Join-Path ([IO.Path]::GetTempPath()) "cits-public-$PID.idx"
$env:GIT_INDEX_FILE = $idx
try {
  git read-tree HEAD; Assert-Git 'read-tree'
  if ($paths.Count) { git rm --cached -r -q --ignore-unmatch -- @paths; Assert-Git 'rm --cached' }
  $tree = git write-tree; Assert-Git 'write-tree'
} finally {
  Remove-Item Env:GIT_INDEX_FILE
  Remove-Item $idx -ErrorAction SilentlyContinue
}

$patterns = Read-List $forbidden
if ($patterns.Count) {
  $grepArgs = @($patterns | ForEach-Object { '-e'; $_ })
  $hits = git grep -I -l -i -F @grepArgs $tree
  if ($hits) { throw "forbidden strings found, nothing published:`n$($hits -join "`n")" }
}

# parent = current public/master, so any machine can publish without local state
git fetch -q public master 2>&1 | Out-Null
$parent = if ($LASTEXITCODE -eq 0) { git rev-parse FETCH_HEAD } else { $null }

# public history never shares commits with development history; if it does, "public" points at
# the dev repo (e.g. a GitHub rename redirect) and pushing would add the snapshot there
if ($parent) {
  git merge-base --is-ancestor $parent HEAD
  if ($LASTEXITCODE -eq 0) { throw "remote 'public' resolves to the development history ($parent); nothing published" }
}

if ($parent -and (git rev-parse "$parent^{tree}") -eq $tree) {
  Write-Host 'public is up to date'
  return
}

$src = git rev-parse --short HEAD
if ($DryRun) {
  Write-Host "dry run: tree $tree from $src, $((git ls-tree -r --name-only $tree | Measure-Object).Count) files, parent $(if ($parent) { $parent } else { '(none)' })"
  return
}

$ctArgs = @($tree, '-m', $Message)
if ($parent) { $ctArgs += @('-p', $parent) }
$commit = git commit-tree @ctArgs; Assert-Git 'commit-tree'
git push public "${commit}:refs/heads/master"; Assert-Git 'push'
Write-Host "published $commit (source $src)"
