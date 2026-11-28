param(
    [string] $MosquittoDir = "C:\Program Files\Mosquitto",
    [string] $Username = "gym_relay",
    # Leave empty to get a new random password. There is no built-in default: the broker
    # listens on the gym's LAN, and a password shared by every gym would let anyone on
    # that network open the turnstile straight through the relay board.
    [string] $Password = "",
    [int] $Port = 1883,
    [string] $BindAddress = "0.0.0.0"
)

$ErrorActionPreference = "Stop"

# The password this script used to ship with. It is in every old copy of the script, so
# it is refused rather than accepted when someone passes it on purpose.
$retiredPassword = "TKJ3SVFcAPvslUrEzXaMht75N0f1IkmY"

function New-BrokerPassword {
    $alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789".ToCharArray()
    $bytes = New-Object byte[] 32
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
    } finally {
        $rng.Dispose()
    }
    return -join ($bytes | ForEach-Object { $alphabet[$_ % $alphabet.Length] })
}

$generatedPassword = $false
if ([string]::IsNullOrWhiteSpace($Password)) {
    $Password = New-BrokerPassword
    $generatedPassword = $true
} elseif ($Password -ceq $retiredPassword) {
    throw "That password was shipped with this script and is the same in every gym. Run the script again without -Password to get a new one."
}

$config = Join-Path $MosquittoDir "mosquitto.conf"
$passwd = Join-Path $MosquittoDir "gym_relay.passwd"
$passwdExe = Join-Path $MosquittoDir "mosquitto_passwd.exe"
$backup = Join-Path $MosquittoDir ("mosquitto.conf.backup-" + (Get-Date -Format "yyyyMMdd-HHmmss"))

if (-not (Test-Path -LiteralPath $config)) {
    throw "Mosquitto config was not found at $config"
}

if (-not (Test-Path -LiteralPath $passwdExe)) {
    throw "mosquitto_passwd.exe was not found at $passwdExe"
}

Copy-Item -LiteralPath $config -Destination $backup
Write-Host "Backed up config to $backup"

& $passwdExe -b -c $passwd $Username $Password
Write-Host "Created password file at $passwd"

if ($generatedPassword) {
    Write-Host ""
    Write-Host "New broker password for ${Username}: $Password"
    Write-Host "Put it in kiosk-service .env as MQTT_PASSWORD and in the relay board's MQTT settings."
    Write-Host "It is not saved anywhere else, so copy it now."
    Write-Host ""
}

$configText = Get-Content -LiteralPath $config -Raw
$marker = "# Gyms Software local relay MQTT listener"

if ($configText -notmatch [regex]::Escape($marker)) {
    $block = @"

$marker
# Added for Dingtian dry-contact turnstile relay board access from LAN.
listener $Port $BindAddress
socket_domain ipv4
allow_anonymous false
password_file C:\Program Files\Mosquitto\gym_relay.passwd
persistence true
log_dest file C:\Program Files\Mosquitto\mosquitto.log
log_type error
log_type warning
log_type notice
log_type information
connection_messages true
"@

    Add-Content -LiteralPath $config -Value $block
    Write-Host "Added LAN listener to $config"
} else {
    Write-Host "Gyms Software listener block already exists in $config"
}

Write-Host "Testing Mosquitto configuration..."
& (Join-Path $MosquittoDir "mosquitto.exe") -c $config --test-config

if ($LASTEXITCODE -ne 0) {
    throw "Mosquitto config test failed. Fix the config before starting the service."
}

$ruleName = "Mosquitto MQTT $Port"
$rule = Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue

if ($null -eq $rule) {
    New-NetFirewallRule -DisplayName $ruleName -Direction Inbound -Protocol TCP -LocalPort $Port -Action Allow | Out-Null
    Write-Host "Created inbound firewall rule '$ruleName'"
} else {
    Write-Host "Firewall rule '$ruleName' already exists"
}

$service = Get-Service mosquitto -ErrorAction Stop

if ($service.Status -eq "Running") {
    Restart-Service mosquitto -ErrorAction Stop
} else {
    Start-Service mosquitto -ErrorAction Stop
}

Start-Sleep -Seconds 2

Write-Host ""
Write-Host "Mosquitto listeners:"
$listeners = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue

if ($listeners) {
    $listeners | Select-Object LocalAddress, LocalPort, OwningProcess | Format-Table -AutoSize
} else {
    Write-Warning "No listener found on port $Port. The service may not have started correctly."
    Get-Service mosquitto | Select-Object Name, Status, StartType | Format-Table -AutoSize
}

Write-Host ""
Write-Host "LAN port check:"
$lanAddress = (Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -like "192.168.1.*" } | Select-Object -First 1 -ExpandProperty IPAddress)

if ($lanAddress) {
    Test-NetConnection -ComputerName $lanAddress -Port $Port | Select-Object ComputerName, RemoteAddress, RemotePort, TcpTestSucceeded | Format-Table -AutoSize
} else {
    Write-Warning "No 192.168.1.x IPv4 address found. Check the listener output above."
}
