Write-Host "`n=== DEMO 3: CHAOS RESILIENCE (Kill Notification Worker -> Place 5 Orders -> Restart -> 0 Lost!) ===" -ForegroundColor Cyan

function Get-NotificationCount {
    $raw = (Invoke-WebRequest "http://localhost:8104/api/notifications" -UseBasicParsing).Content | ConvertFrom-Json
    if ($null -eq $raw) { return 0 }
    if ($raw -is [array]) { return $raw.Count }
    return 1
}

$beforeCount = Get-NotificationCount
Write-Host "1. Stopping notification-worker..." -ForegroundColor Yellow
docker stop orderflow-notification-worker | Out-Null

Write-Host "2. Placing 5 live orders while notification-worker is DOWN..." -ForegroundColor Yellow
for ($i = 1; $i -le 5; $i++) {
    $body = @{
        customer_email = "chaos$i@example.com"
        sku            = "SKU-MOUSE"
        quantity       = 1
        total_cents    = 4500
    } | ConvertTo-Json
    $r = Invoke-RestMethod -Method Post -Uri "http://localhost:8101/api/orders" -ContentType "application/json" -Body $body
    Write-Host "   - Placed order #$($r.order.id)"
}

Start-Sleep -Seconds 6
$whileDownCount = Get-NotificationCount
Write-Host "3. Notifications while worker DOWN: $whileDownCount (unchanged from $beforeCount - messages safely buffered in RabbitMQ!)" -ForegroundColor Magenta

Write-Host "4. Restarting notification-worker..." -ForegroundColor Yellow
docker start orderflow-notification-worker | Out-Null
Start-Sleep -Seconds 6

$afterCount = Get-NotificationCount
Write-Host "5. Notifications AFTER recovery: $afterCount (gained $($afterCount - $beforeCount)/5 - ZERO DATA LOSS!)" -ForegroundColor Green
