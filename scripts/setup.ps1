param(
    [switch]$Force
)

function New-RandomHex([int]$Bytes = 16) {
    $buf = New-Object byte[] $Bytes
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $rng.GetBytes($buf)
    $rng.Dispose()
    return ($buf | ForEach-Object { $_.ToString("x2") }) -join ""
}

function New-LaravelAppKey {
    $buf = New-Object byte[] 32
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $rng.GetBytes($buf)
    $rng.Dispose()
    return "base64:" + [Convert]::ToBase64String($buf)
}

$rootDir = Split-Path -Parent $PSScriptRoot
$rootEnv = Join-Path $rootDir ".env"

if ((Test-Path $rootEnv) -and (-not $Force)) {
    Write-Host "[!] Root .env already exists. Pass -Force to regenerate secrets." -ForegroundColor Yellow
    exit 0
}

$mysqlRootPass = New-RandomHex 16
$mysqlAppPass  = New-RandomHex 16
$rmqPass       = New-RandomHex 16
$erlangCookie  = New-RandomHex 20
$grafanaPass   = New-RandomHex 12

$rootContent = (Get-Content (Join-Path $rootDir ".env.example") -Raw) `
    -replace "CHANGE_ME_MYSQL_ROOT_PASS", $mysqlRootPass `
    -replace "CHANGE_ME_MYSQL_APP_PASS",  $mysqlAppPass `
    -replace "CHANGE_ME_RABBITMQ_PASS",   $rmqPass `
    -replace "CHANGE_ME_ERLANG_COOKIE",   $erlangCookie `
    -replace "CHANGE_ME_GRAFANA_PASS",    $grafanaPass

[System.IO.File]::WriteAllText($rootEnv, ($rootContent -replace "`r`n", "`n"))
Write-Host "[+] Generated root .env with random secrets (gitignored)" -ForegroundColor Green

foreach ($svc in @("order-service", "inventory-service", "payment-service", "notification-service")) {
    $svcDir  = Join-Path $rootDir "services\$svc"
    $svcEnv  = Join-Path $svcDir ".env"
    $appKey  = New-LaravelAppKey
    $content = (Get-Content (Join-Path $svcDir ".env.example") -Raw) `
        -replace "APP_KEY=",                  "APP_KEY=$appKey" `
        -replace "CHANGE_ME_MYSQL_APP_PASS",  $mysqlAppPass `
        -replace "CHANGE_ME_RABBITMQ_PASS",   $rmqPass

    [System.IO.File]::WriteAllText($svcEnv, ($content -replace "`r`n", "`n"))
    Write-Host "[+] Generated services/$svc/.env with unique APP_KEY (gitignored)" -ForegroundColor Green
}

Write-Host "`nDone! Your local UI credentials (also saved in .env):" -ForegroundColor Cyan
Write-Host "  RabbitMQ UI (http://localhost:15673) : orderflow_mq / $rmqPass"
Write-Host "  Grafana UI  (http://localhost:3003)  : admin / $grafanaPass"
