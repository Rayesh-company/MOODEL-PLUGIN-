param(
    [string]$MoodleDirectory = (Join-Path $PSScriptRoot '../../moodle-dev')
)
$ErrorActionPreference = 'Stop'
$directory = (Resolve-Path $MoodleDirectory).Path
docker compose --project-directory $directory up -d
if ($LASTEXITCODE) { throw 'Moodle did not start.' }
$worker = (Resolve-Path (Join-Path $PSScriptRoot 'prepare_media.py')).Path
$data = (Resolve-Path (Join-Path $directory 'moodledata')).Path
$existing = Get-CimInstance Win32_Process -Filter "Name='python.exe'" | Where-Object {
    $_.CommandLine -and $_.CommandLine.Contains($worker) -and $_.CommandLine.Contains($data)
}
if (!$existing) {
    $python = (Get-Command python).Source
    $arguments = ('"{0}" "{1}"' -f $worker, $data)
    $process = Start-Process $python -ArgumentList $arguments -WindowStyle Hidden -PassThru `
        -RedirectStandardError "$env:TEMP/rayesh-prepare-worker.err" -RedirectStandardOutput "$env:TEMP/rayesh-prepare-worker.out"
    Start-Sleep -Seconds 4
    if ($process.HasExited) { throw "Preparation worker exited. See $env:TEMP/rayesh-prepare-worker.err" }
}
Write-Output 'Moodle and the local preparation worker are running.'
