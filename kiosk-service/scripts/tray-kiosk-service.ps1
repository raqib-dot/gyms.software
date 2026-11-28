# Gym Kiosk Service tray controller.
#
# Shows whether the Windows service and its components (fingerprint scanner,
# turnstile relay) are running and lets the operator start, stop or restart
# the service. Reads only <install dir>\tray-config.json and <install dir>\images.
# It never reads .env and does not need the installer to be present.
#
# Windows PowerShell 5.1, WinForms. Started by start-kiosk-tray.bat.

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# 1. WinForms needs a single-threaded apartment. Relaunch when started without -STA.
if ([System.Threading.Thread]::CurrentThread.ApartmentState -ne [System.Threading.ApartmentState]::STA) {
  $relaunchArgs = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-WindowStyle', 'Hidden', '-File', ('"{0}"' -f $PSCommandPath))
  Start-Process -FilePath 'powershell.exe' -ArgumentList $relaunchArgs -WindowStyle Hidden | Out-Null
  exit 0
}

# 2. One tray controller per user session.
$script:TrayMutex = $null
$script:OwnsTrayMutex = $false
$createdNew = $false
$script:TrayMutex = [System.Threading.Mutex]::new($true, 'Local\GymKioskServiceTraySingleton', [ref]$createdNew)
if (-not $createdNew) {
  $script:TrayMutex.Dispose()
  exit 0
}
$script:OwnsTrayMutex = $true

function Close-TrayMutex {
  if ($script:TrayMutex) {
    if ($script:OwnsTrayMutex) {
      try { $script:TrayMutex.ReleaseMutex() } catch { }
      $script:OwnsTrayMutex = $false
    }
    $script:TrayMutex.Dispose()
    $script:TrayMutex = $null
  }
}

# 3. WinForms, GDI+ and the DestroyIcon P/Invoke used when turning a PNG into an icon.
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;

public static class NativeIconMethods {
  [DllImport("user32.dll", CharSet = CharSet.Auto)]
  public static extern bool DestroyIcon(IntPtr handle);
}
"@

# 4. Paths and settings. The scripts folder sits directly under the install folder.
$script:AppTitle = 'Gym Kiosk Service'
$script:AppRoot = Split-Path -Parent $PSScriptRoot
$script:ImagesDir = Join-Path $script:AppRoot 'images'
$script:TrayConfigPath = Join-Path $script:AppRoot 'tray-config.json'
$script:TrayLauncherPath = Join-Path $PSScriptRoot 'start-kiosk-tray.bat'
$script:ProbeTimeoutMs = 1500
$script:ServiceNamePattern = '^[A-Za-z][A-Za-z0-9_-]{0,63}$'
$script:Config = $null
$script:LastStatus = $null
$script:UpdateInProgress = $false

function Show-StartupProblemAndExit {
  param([Parameter(Mandatory = $true)][string]$Message)

  # No icons are loaded yet, so use the system warning icon for the balloon.
  $problemIcon = New-Object System.Windows.Forms.NotifyIcon
  try {
    $problemIcon.Icon = [System.Drawing.SystemIcons]::Warning
    $problemIcon.Text = ('{0} - not available' -f $script:AppTitle)
    $problemIcon.Visible = $true
    $problemIcon.ShowBalloonTip(6000, $script:AppTitle, $Message, [System.Windows.Forms.ToolTipIcon]::Warning)
    $deadline = (Get-Date).AddMilliseconds(6000)
    while ((Get-Date) -lt $deadline) {
      [System.Windows.Forms.Application]::DoEvents()
      Start-Sleep -Milliseconds 100
    }
  }
  catch { }
  finally {
    $problemIcon.Visible = $false
    $problemIcon.Dispose()
  }

  Close-TrayMutex
  exit 1
}

function Get-JsonValue {
  # Safe property read for ConvertFrom-Json output under strict mode.
  param($Object, [Parameter(Mandatory = $true)][string]$Name, $Default = $null)

  if ($null -eq $Object) {
    return $Default
  }
  $property = $Object.PSObject.Properties[$Name]
  if ($null -eq $property) {
    return $Default
  }
  if ($null -eq $property.Value) {
    return $Default
  }
  return $property.Value
}

function ConvertTo-Flag {
  param($Value, [bool]$Default)

  if ($null -eq $Value) {
    return $Default
  }
  if ($Value -is [bool]) {
    return $Value
  }
  try {
    return [System.Convert]::ToBoolean($Value)
  }
  catch {
    return $Default
  }
}

function Read-TrayConfig {
  param([Parameter(Mandatory = $true)][string]$Path)

  $raw = [System.IO.File]::ReadAllText($Path)
  $json = ConvertFrom-Json -InputObject $raw

  $serviceName = [string](Get-JsonValue -Object $json -Name 'service_name' -Default '')
  if ($serviceName -notmatch $script:ServiceNamePattern) {
    throw 'service_name is missing or not a valid Windows service name'
  }

  $installPath = [string](Get-JsonValue -Object $json -Name 'install_path' -Default $script:AppRoot)
  $logDir = [string](Get-JsonValue -Object $json -Name 'log_dir' -Default '')
  if (-not $logDir) {
    $logDir = Join-Path $script:AppRoot 'logs'
  }

  $components = @()
  $componentsNode = Get-JsonValue -Object $json -Name 'components' -Default $null
  if ($null -ne $componentsNode) {
    foreach ($property in $componentsNode.PSObject.Properties) {
      $node = $property.Value
      $components += [pscustomobject]@{
        Key         = [string]$property.Name
        Enabled     = (ConvertTo-Flag -Value (Get-JsonValue -Object $node -Name 'enabled' -Default $null) -Default $true)
        Label       = [string](Get-JsonValue -Object $node -Name 'label' -Default $property.Name)
        StatusUrl   = [string](Get-JsonValue -Object $node -Name 'status_url' -Default '')
        DetailField = [string](Get-JsonValue -Object $node -Name 'detail_field' -Default '')
        DetailTrue  = [string](Get-JsonValue -Object $node -Name 'detail_true' -Default 'ready')
        DetailFalse = [string](Get-JsonValue -Object $node -Name 'detail_false' -Default 'not ready')
      }
    }
  }

  return [pscustomobject]@{
    ServiceName = $serviceName
    InstallPath = $installPath
    LogDir      = $logDir
    Components  = @($components)
  }
}

if (-not (Test-Path -LiteralPath $script:TrayConfigPath)) {
  Show-StartupProblemAndExit -Message 'tray-config.json is missing. Re-run the installer.'
}

try {
  $script:Config = Read-TrayConfig -Path $script:TrayConfigPath
}
catch {
  Show-StartupProblemAndExit -Message ('tray-config.json could not be read ({0}). Re-run the installer.' -f $_.Exception.Message)
}

# 5. Icons: one file per state, all from <install dir>\images.
function New-NotifyIconImage {
  param([Parameter(Mandatory = $true)][string]$Path)

  $ext = [System.IO.Path]::GetExtension($Path).ToLowerInvariant()
  if ($ext -eq '.ico') {
    return [System.Drawing.Icon]::new($Path)
  }

  $bitmap = [System.Drawing.Bitmap]::new($Path)
  try {
    $hIcon = $bitmap.GetHicon()
    try {
      $iconClone = [System.Drawing.Icon]::FromHandle($hIcon).Clone()
      return [System.Drawing.Icon]$iconClone
    }
    finally {
      [NativeIconMethods]::DestroyIcon($hIcon) | Out-Null
    }
  }
  finally {
    $bitmap.Dispose()
  }
}

function Get-TrayImagePath {
  param([Parameter(Mandatory = $true)][string]$FileName)

  $candidate = Join-Path $script:ImagesDir $FileName
  if (-not (Test-Path -LiteralPath $candidate)) {
    throw ("Tray icon image not found: {0}" -f $candidate)
  }
  return $candidate
}

$runningIcon = $null
$degradedIcon = $null
$stoppedIcon = $null
try {
  $runningIcon = New-NotifyIconImage -Path (Get-TrayImagePath -FileName 'favicon.ico')
  $degradedIcon = New-NotifyIconImage -Path (Get-TrayImagePath -FileName 'favicon-32x32.png')
  $stoppedIcon = New-NotifyIconImage -Path (Get-TrayImagePath -FileName 'favicon-16x16.png')
}
catch {
  foreach ($icon in @($runningIcon, $degradedIcon, $stoppedIcon)) {
    if ($icon) { $icon.Dispose() }
  }
  Show-StartupProblemAndExit -Message ('{0}. Re-run the installer.' -f $_.Exception.Message)
}

# 6. Windows service state.
function Get-KioskService {
  return Get-Service -Name $script:Config.ServiceName -ErrorAction SilentlyContinue
}

function Get-ServiceState {
  $service = Get-KioskService
  if (-not $service) {
    return 'Not installed'
  }
  if ($service.Status -eq [System.ServiceProcess.ServiceControllerStatus]::Running) {
    return 'Running'
  }
  return 'Stopped'
}

# 7. Component status probes.
function Read-FirstWebSocketMessage {
  # Connects and returns the first complete text frame. The fingerprint bridge
  # sends {type:'connected', scannerReady, ...} as soon as a client connects.
  param([Parameter(Mandatory = $true)][string]$Url, [Parameter(Mandatory = $true)][int]$TimeoutMs)

  $client = [System.Net.WebSockets.ClientWebSocket]::new()
  $cancelSource = [System.Threading.CancellationTokenSource]::new($TimeoutMs)
  $messageBytes = [System.IO.MemoryStream]::new()
  try {
    $deadline = [DateTime]::UtcNow.AddMilliseconds($TimeoutMs)
    $connectTask = $client.ConnectAsync([Uri]$Url, $cancelSource.Token)
    if (-not $connectTask.Wait($TimeoutMs)) {
      throw 'connect timed out'
    }

    $chunk = [byte[]]::new(8192)
    $segment = [System.ArraySegment[byte]]::new($chunk)
    do {
      $remaining = [int][Math]::Max(1, ($deadline - [DateTime]::UtcNow).TotalMilliseconds)
      $receiveTask = $client.ReceiveAsync($segment, $cancelSource.Token)
      if (-not $receiveTask.Wait($remaining)) {
        throw 'receive timed out'
      }
      $result = $receiveTask.Result
      if ($result.MessageType -eq [System.Net.WebSockets.WebSocketMessageType]::Close) {
        throw 'closed before sending a message'
      }
      $messageBytes.Write($chunk, 0, $result.Count)
    } while (-not $result.EndOfMessage)

    try {
      $closeTask = $client.CloseOutputAsync([System.Net.WebSockets.WebSocketCloseStatus]::NormalClosure, 'tray status check', [System.Threading.CancellationToken]::None)
      $closeTask.Wait(500) | Out-Null
    }
    catch { }

    return [System.Text.Encoding]::UTF8.GetString($messageBytes.ToArray())
  }
  finally {
    $messageBytes.Dispose()
    $cancelSource.Dispose()
    $client.Dispose()
  }
}

function Invoke-HealthRequest {
  # GET with a millisecond timeout; returns the response body as text.
  param([Parameter(Mandatory = $true)][string]$Url, [Parameter(Mandatory = $true)][int]$TimeoutMs)

  $request = [System.Net.WebRequest]::Create($Url)
  $request.Method = 'GET'
  $request.Timeout = $TimeoutMs
  $request.ReadWriteTimeout = $TimeoutMs
  $request.Accept = 'application/json'
  $request.KeepAlive = $false
  $response = $request.GetResponse()
  try {
    $reader = [System.IO.StreamReader]::new($response.GetResponseStream(), [System.Text.Encoding]::UTF8)
    try {
      return $reader.ReadToEnd()
    }
    finally {
      $reader.Dispose()
    }
  }
  finally {
    $response.Dispose()
  }
}

function New-ComponentResult {
  param([string]$Key, [bool]$Responding, [bool]$Healthy, [string]$Text)

  return [pscustomobject]@{
    Key        = $Key
    Responding = $Responding
    Healthy    = $Healthy
    Text       = $Text
  }
}

function Test-ComponentStatus {
  param([Parameter(Mandatory = $true)]$Component)

  $label = $Component.Label
  if (-not $Component.Enabled) {
    return New-ComponentResult -Key $Component.Key -Responding $false -Healthy $true -Text ('{0}: off' -f $label)
  }

  $message = $null
  try {
    if (-not $Component.StatusUrl) {
      throw 'no status URL'
    }
    $uri = [Uri]$Component.StatusUrl
    $scheme = $uri.Scheme.ToLowerInvariant()
    if ($scheme -eq 'ws' -or $scheme -eq 'wss') {
      $text = Read-FirstWebSocketMessage -Url $Component.StatusUrl -TimeoutMs $script:ProbeTimeoutMs
      $message = ConvertFrom-Json -InputObject $text
    }
    elseif ($scheme -eq 'http' -or $scheme -eq 'https') {
      $body = Invoke-HealthRequest -Url $Component.StatusUrl -TimeoutMs $script:ProbeTimeoutMs
      $parsed = ConvertFrom-Json -InputObject $body
      if ([string](Get-JsonValue -Object $parsed -Name 'status' -Default '') -ne 'ok') {
        throw 'status is not ok'
      }
      $message = $parsed
    }
    else {
      throw ('unsupported status URL scheme {0}' -f $uri.Scheme)
    }
  }
  catch {
    $message = $null
  }

  if ($null -eq $message) {
    return New-ComponentResult -Key $Component.Key -Responding $false -Healthy $false -Text ('{0}: not responding' -f $label)
  }

  if (-not $Component.DetailField) {
    return New-ComponentResult -Key $Component.Key -Responding $true -Healthy $true -Text ('{0}: OK' -f $label)
  }

  $detailOk = ConvertTo-Flag -Value (Get-JsonValue -Object $message -Name $Component.DetailField -Default $null) -Default $false
  $detailText = if ($detailOk) { $Component.DetailTrue } else { $Component.DetailFalse }
  return New-ComponentResult -Key $Component.Key -Responding $true -Healthy $detailOk -Text ('{0}: OK, {1}' -f $label, $detailText)
}

# 8. Overall state: Running, Degraded, Stopped or Not installed.
# With -ReuseComponentProbes the previous component results are kept while the service state is unchanged:
# every probe opens a WebSocket / HTTP connection the service logs, so the timer only re-probes every
# $script:ProbeEveryTicks ticks (see 12.), while menu actions always probe.
function Get-TrayStatus {
  param([switch]$ReuseComponentProbes)

  $serviceState = Get-ServiceState
  $componentResults = @()
  $allHealthy = $true
  $previous = $script:LastStatus
  $canReuse = $ReuseComponentProbes -and $previous -and $previous.ServiceState -eq $serviceState

  foreach ($component in $script:Config.Components) {
    if (-not $component.Enabled) {
      $componentResults += New-ComponentResult -Key $component.Key -Responding $false -Healthy $true -Text ('{0}: off' -f $component.Label)
      continue
    }
    if ($serviceState -ne 'Running') {
      $componentResults += New-ComponentResult -Key $component.Key -Responding $false -Healthy $false -Text ('{0}: not responding' -f $component.Label)
      $allHealthy = $false
      continue
    }
    if ($canReuse) {
      $kept = @($previous.Components | Where-Object { $_.Key -eq $component.Key }) | Select-Object -First 1
      if ($kept) {
        $componentResults += $kept
        if (-not $kept.Healthy) {
          $allHealthy = $false
        }
        continue
      }
    }
    $result = Test-ComponentStatus -Component $component
    $componentResults += $result
    if (-not $result.Healthy) {
      $allHealthy = $false
    }
  }

  $overall = 'Stopped'
  if ($serviceState -eq 'Running') {
    $overall = if ($allHealthy) { 'Running' } else { 'Degraded' }
  }
  elseif ($serviceState -eq 'Not installed') {
    $overall = 'Not installed'
  }

  return [pscustomobject]@{
    ServiceState = $serviceState
    Overall      = $overall
    Components   = @($componentResults)
  }
}

function Format-StatusText {
  param($Status)

  if ($null -eq $Status) {
    return ('{0}: status unknown' -f $script:AppTitle)
  }
  $lines = @(('{0}: {1}' -f $script:AppTitle, $Status.Overall))
  foreach ($component in $Status.Components) {
    $lines += $component.Text
  }
  return ($lines -join [Environment]::NewLine)
}

# 9. Service control. sc.exe needs administrator rights, so every action runs in an
#    elevated PowerShell and the UAC prompt appears even for a standard user.
function Get-ServiceControlScript {
  param([Parameter(Mandatory = $true)][ValidateSet('start', 'stop', 'restart')][string]$Action, [Parameter(Mandatory = $true)][string]$ServiceName)

  # $ServiceName matched $script:ServiceNamePattern, so it is safe inside single quotes.
  $lines = @(("`$name = '{0}'" -f $ServiceName))
  switch ($Action) {
    'start' {
      $lines += '& sc.exe start $name | Out-Null'
    }
    'stop' {
      $lines += '& sc.exe stop $name | Out-Null'
    }
    'restart' {
      $lines += '$svc = Get-Service -Name $name -ErrorAction SilentlyContinue'
      $lines += 'if ($svc -and $svc.Status -ne ''Stopped'') {'
      $lines += '  & sc.exe stop $name | Out-Null'
      $lines += '  $deadline = (Get-Date).AddSeconds(20)'
      $lines += '  while ((Get-Date) -lt $deadline) {'
      $lines += '    $svc = Get-Service -Name $name -ErrorAction SilentlyContinue'
      $lines += '    if (-not $svc -or $svc.Status -eq ''Stopped'') { break }'
      $lines += '    Start-Sleep -Milliseconds 300'
      $lines += '  }'
      $lines += '}'
      $lines += 'Start-Sleep -Milliseconds 900'
      $lines += '& sc.exe start $name | Out-Null'
    }
  }
  $lines += 'exit $LASTEXITCODE'
  return ($lines -join "`r`n")
}

function Invoke-ElevatedServiceControl {
  param([Parameter(Mandatory = $true)][ValidateSet('start', 'stop', 'restart')][string]$Action)

  $inner = Get-ServiceControlScript -Action $Action -ServiceName $script:Config.ServiceName
  $encoded = [Convert]::ToBase64String([System.Text.Encoding]::Unicode.GetBytes($inner))
  $process = Start-Process -FilePath 'powershell.exe' -ArgumentList @(
    '-NoProfile', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden',
    '-EncodedCommand', $encoded
  ) -Verb RunAs -Wait -PassThru -WindowStyle Hidden

  if ($process.ExitCode -ne 0) {
    throw ('Windows returned error {0}.' -f $process.ExitCode)
  }
}

function Start-KioskService {
  $service = Get-KioskService
  if (-not $service) {
    throw 'The Windows service is not installed.'
  }
  if ($service.Status -eq [System.ServiceProcess.ServiceControllerStatus]::Running) {
    return
  }
  Invoke-ElevatedServiceControl -Action 'start'
}

function Stop-KioskService {
  $service = Get-KioskService
  if (-not $service) {
    throw 'The Windows service is not installed.'
  }
  if ($service.Status -eq [System.ServiceProcess.ServiceControllerStatus]::Stopped) {
    return
  }
  Invoke-ElevatedServiceControl -Action 'stop'
}

function Restart-KioskService {
  $service = Get-KioskService
  if (-not $service) {
    throw 'The Windows service is not installed.'
  }
  # One elevated run: stop, wait for Stopped, 900 ms pause, start.
  Invoke-ElevatedServiceControl -Action 'restart'
}

# 10. Tray icon and menu.
$notifyIcon = New-Object System.Windows.Forms.NotifyIcon
$notifyIcon.Icon = $stoppedIcon
$notifyIcon.Text = ('{0} - checking' -f $script:AppTitle)
$notifyIcon.Visible = $true

$menu = New-Object System.Windows.Forms.ContextMenuStrip
$statusItem = New-Object System.Windows.Forms.ToolStripMenuItem -ArgumentList ('{0}: checking' -f $script:AppTitle)
$statusItem.Enabled = $false
$menu.Items.Add($statusItem) | Out-Null

$componentItems = @{}
foreach ($component in $script:Config.Components) {
  $componentItem = New-Object System.Windows.Forms.ToolStripMenuItem -ArgumentList ('{0}: checking' -f $component.Label)
  $componentItem.Enabled = $false
  $menu.Items.Add($componentItem) | Out-Null
  $componentItems[$component.Key] = $componentItem
}

$startItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Start service'
$restartItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Restart service'
$stopItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Stop service'
$openFolderItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Open install folder'
$openLogsItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Open logs folder'
$copyStatusItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Copy status to clipboard'
$exitItem = New-Object System.Windows.Forms.ToolStripMenuItem 'Exit tray'

$startItem.Enabled = $false
$restartItem.Enabled = $false
$stopItem.Enabled = $false

$menu.Items.Add((New-Object System.Windows.Forms.ToolStripSeparator)) | Out-Null
$menu.Items.Add($startItem) | Out-Null
$menu.Items.Add($restartItem) | Out-Null
$menu.Items.Add($stopItem) | Out-Null
$menu.Items.Add((New-Object System.Windows.Forms.ToolStripSeparator)) | Out-Null
$menu.Items.Add($openFolderItem) | Out-Null
$menu.Items.Add($openLogsItem) | Out-Null
$menu.Items.Add($copyStatusItem) | Out-Null
$menu.Items.Add((New-Object System.Windows.Forms.ToolStripSeparator)) | Out-Null
$menu.Items.Add($exitItem) | Out-Null

$notifyIcon.ContextMenuStrip = $menu

function Show-TrayBalloon {
  param([Parameter(Mandatory = $true)][string]$Message, [int]$Milliseconds = 2000, [System.Windows.Forms.ToolTipIcon]$Kind = [System.Windows.Forms.ToolTipIcon]::Info)

  $notifyIcon.ShowBalloonTip($Milliseconds, $script:AppTitle, $Message, $Kind)
}

function Update-TrayState {
  param([switch]$FromTimer)

  if ($script:UpdateInProgress) {
    return
  }
  $script:UpdateInProgress = $true
  try {
    $reuse = $false
    if ($FromTimer) {
      $script:TimerTicks++
      $reuse = ($script:TimerTicks % $script:ProbeEveryTicks) -ne 0
    }
    $status = Get-TrayStatus -ReuseComponentProbes:$reuse
    $script:LastStatus = $status

    switch ($status.Overall) {
      'Running' { $notifyIcon.Icon = $runningIcon }
      'Degraded' { $notifyIcon.Icon = $degradedIcon }
      default { $notifyIcon.Icon = $stoppedIcon }
    }
    $notifyIcon.Text = ('{0} - {1}' -f $script:AppTitle, $status.Overall)
    $statusItem.Text = ('{0}: {1}' -f $script:AppTitle, $status.Overall)

    foreach ($component in $status.Components) {
      if ($componentItems.ContainsKey($component.Key)) {
        $componentItems[$component.Key].Text = $component.Text
      }
    }

    $installed = $status.ServiceState -ne 'Not installed'
    $running = $status.ServiceState -eq 'Running'
    $startItem.Enabled = $installed -and (-not $running)
    $restartItem.Enabled = $installed -and $running
    $stopItem.Enabled = $installed -and $running
  }
  catch {
    $statusItem.Text = ('{0}: status check failed' -f $script:AppTitle)
  }
  finally {
    $script:UpdateInProgress = $false
  }
}

$startItem.Add_Click({
  try {
    Start-KioskService
    Start-Sleep -Milliseconds 750
    Update-TrayState
    Show-TrayBalloon -Message 'Start requested.'
  }
  catch {
    Update-TrayState
    Show-TrayBalloon -Message ('Start failed: {0}' -f $_.Exception.Message) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Error)
  }
})

$restartItem.Add_Click({
  try {
    Restart-KioskService
    Start-Sleep -Milliseconds 750
    Update-TrayState
    Show-TrayBalloon -Message 'Restarted.'
  }
  catch {
    Update-TrayState
    Show-TrayBalloon -Message ('Restart failed: {0}' -f $_.Exception.Message) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Error)
  }
})

$stopItem.Add_Click({
  try {
    Stop-KioskService
    Start-Sleep -Milliseconds 500
    Update-TrayState
    Show-TrayBalloon -Message 'Stopped.'
  }
  catch {
    Update-TrayState
    Show-TrayBalloon -Message ('Stop failed: {0}' -f $_.Exception.Message) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Error)
  }
})

$openFolderItem.Add_Click({
  try {
    Start-Process -FilePath 'explorer.exe' -ArgumentList ('"{0}"' -f $script:AppRoot) | Out-Null
  }
  catch {
    Show-TrayBalloon -Message ('Could not open the install folder: {0}' -f $_.Exception.Message) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Warning)
  }
})

$openLogsItem.Add_Click({
  $target = $script:Config.LogDir
  if (Test-Path -LiteralPath $target) {
    try {
      Start-Process -FilePath 'explorer.exe' -ArgumentList ('"{0}"' -f $target) | Out-Null
    }
    catch {
      Show-TrayBalloon -Message ('Could not open the logs folder: {0}' -f $_.Exception.Message) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Warning)
    }
  }
  else {
    Show-TrayBalloon -Message ('Logs folder not found: {0}' -f $target) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Warning)
  }
})

$copyStatusItem.Add_Click({
  try {
    Update-TrayState
    $text = Format-StatusText -Status $script:LastStatus
    [System.Windows.Forms.Clipboard]::SetText($text)
    Show-TrayBalloon -Message 'Status copied.' -Milliseconds 1500
  }
  catch {
    Show-TrayBalloon -Message ('Copy failed: {0}' -f $_.Exception.Message) -Milliseconds 3000 -Kind ([System.Windows.Forms.ToolTipIcon]::Warning)
  }
})

$notifyIcon.Add_DoubleClick({
  Update-TrayState
  Show-TrayBalloon -Message (Format-StatusText -Status $script:LastStatus) -Milliseconds 2500
})

# 11. Desktop shortcut, created once. Failures are ignored on purpose.
try {
  $desktopPath = [System.Environment]::GetFolderPath('Desktop')
  $shortcutPath = Join-Path $desktopPath ('{0}.lnk' -f $script:AppTitle)
  if ($desktopPath -and (Test-Path -LiteralPath $script:TrayLauncherPath) -and -not (Test-Path -LiteralPath $shortcutPath)) {
    $shell = New-Object -ComObject WScript.Shell
    $shortcut = $shell.CreateShortcut($shortcutPath)
    $shortcut.TargetPath = $script:TrayLauncherPath
    $shortcut.WorkingDirectory = $PSScriptRoot
    $icoPath = Join-Path $script:ImagesDir 'favicon.ico'
    if (Test-Path -LiteralPath $icoPath) { $shortcut.IconLocation = $icoPath }
    $shortcut.Description = ('{0} Tray Controller' -f $script:AppTitle)
    $shortcut.Save()
    [System.Runtime.InteropServices.Marshal]::ReleaseComObject($shell) | Out-Null
  }
}
catch { }

# 12. Refresh the service state every 2.5 seconds, re-probe the components every 15 seconds, and run the message loop.
$script:TimerTicks = 0
$script:ProbeEveryTicks = 6
$appContext = New-Object System.Windows.Forms.ApplicationContext
$timer = New-Object System.Windows.Forms.Timer
$timer.Interval = 2500
$timer.Add_Tick({ Update-TrayState -FromTimer })

$exitItem.Add_Click({
  $timer.Stop()
  $notifyIcon.Visible = $false
  $appContext.ExitThread()
})

try {
  Update-TrayState
  Show-TrayBalloon -Message 'Tray controller is active.'
  $timer.Start()
  [System.Windows.Forms.Application]::Run($appContext)
}
finally {
  $timer.Stop()
  $timer.Dispose()
  $menu.Dispose()
  $notifyIcon.Visible = $false
  $notifyIcon.Dispose()
  $runningIcon.Dispose()
  $degradedIcon.Dispose()
  $stoppedIcon.Dispose()
  Close-TrayMutex
}
