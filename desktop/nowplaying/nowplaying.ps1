$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Runtime.WindowsRuntime
$managerClass = [Windows.Media.Control.GlobalSystemMediaTransportControlsSessionManager, Windows.Media.Control, ContentType=WindowsRuntime]
$propertiesClass = [Windows.Media.Control.GlobalSystemMediaTransportControlsSessionMediaProperties, Windows.Media.Control, ContentType=WindowsRuntime]
$async = [System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
    $_.Name -eq 'AsTask' -and $_.IsGenericMethodDefinition -and $_.GetGenericArguments().Count -eq 1 -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1'
} | Select-Object -First 1
function Wait-MediaOperation($operation, $type) {
    $task = $async.MakeGenericMethod($type).Invoke($null, @($operation))
    if (!$task.Wait(6000)) { throw 'Media session timeout' }
    return $task.Result
}
$manager = Wait-MediaOperation ($managerClass::RequestAsync()) $managerClass
$dir = Join-Path ([Environment]::GetFolderPath('MyDocuments')) 'STREOPS'
[void][IO.Directory]::CreateDirectory($dir)
$file = Join-Path $dir 'now-playing.txt'
$utf = New-Object System.Text.UTF8Encoding($true)
[IO.File]::WriteAllText($file, '', $utf)
Write-Host "STREOPS  /  OBS  /  $file" -ForegroundColor Cyan
Write-Host 'Запустите песню в Яндекс Музыке или другом плеере.'
do {
    $sessions = @($manager.GetSessions() | ForEach-Object { $_ })
    if (!$sessions.Count) { Start-Sleep 2 }
} until ($sessions.Count)
for ($i=0; $i -lt $sessions.Count; $i++) {
    $name = $sessions[$i].SourceAppUserModelId
    try {
        $info = Wait-MediaOperation ($sessions[$i].TryGetMediaPropertiesAsync()) $propertiesClass
        $name += '   ' + $info.Artist + ' — ' + $info.Title
    } catch {}
    Write-Host "$($i+1). $name"
}
$index = 0
do {
    $answer = Read-Host 'Номер плеера (Enter для первого)'
    if (!$answer) { $answer = '1' }
} until ([int]::TryParse($answer,[ref]$index) -and $index -ge 1 -and $index -le $sessions.Count)
$source = $sessions[$index-1]
Write-Host 'Выбран один сеанс. Для смены приложения перезапустите STREOPS. Ctrl+C — выход.'
$previous = ''
try {
    while ($true) {
        $line = ''
        try {
            if ($source.GetPlaybackInfo().PlaybackStatus.ToString() -eq 'Playing') {
                $meta = Wait-MediaOperation ($source.TryGetMediaPropertiesAsync()) $propertiesClass
                if ($meta.Title) {
                    $line = (@($meta.Artist,$meta.Title) | Where-Object { $_ }) -join ' — '
                    $line = ($line -replace '[\r\n\t]+',' ').Trim()
                }
            }
        } catch { $line = '' }
        if ($line -cne $previous) {
            try {
                [IO.File]::WriteAllText($file, $line, $utf)
                $previous = $line
                if ($line) { Write-Host $line -ForegroundColor Green } else { Write-Host 'Пауза' }
            } catch { Write-Warning 'Не удалось обновить файл OBS.' }
        }
        Start-Sleep -Milliseconds 1500
    }
} finally { [IO.File]::WriteAllText($file, '', $utf) }
