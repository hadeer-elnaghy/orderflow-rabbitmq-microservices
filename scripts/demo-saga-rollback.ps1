Write-Host "`n=== DEMO 2: SAGA COMPENSATION / ROLLBACK (Payment Declined -> Stock Released & Order Cancelled) ===" -ForegroundColor Cyan

$invBefore = (Invoke-RestMethod "http://localhost:8102/api/inventory").items | Where-Object sku -eq "SKU-KEYBOARD"
Write-Host "0. Keyboard stock BEFORE: available=$($invBefore.stock_available), reserved=$($invBefore.stock_reserved)" -ForegroundColor Yellow

$body = @{
    customer_email   = "declined@example.com"
    sku              = "SKU-KEYBOARD"
    quantity         = 3
    total_cents      = 19999
    simulate_failure = $true
} | ConvertTo-Json

$res = Invoke-RestMethod -Method Post -Uri "http://localhost:8101/api/orders" -ContentType "application/json" -Body $body
$orderId = $res.order.id
Write-Host "1. Order #$orderId created (simulating payment decline, corr=$($res.correlation_id))" -ForegroundColor Yellow

Start-Sleep -Seconds 6

$order    = Invoke-RestMethod "http://localhost:8101/api/orders/$orderId"
$invAfter = Invoke-RestMethod "http://localhost:8102/api/inventory"
$kbAfter  = $invAfter.items | Where-Object sku -eq "SKU-KEYBOARD"
$resRow   = ($invAfter.reservations | ForEach-Object { $_ } | Where-Object { $_.order_id -eq $orderId } | Select-Object -First 1)
$notifs   = (Invoke-WebRequest "http://localhost:8104/api/notifications" -UseBasicParsing).Content | ConvertFrom-Json
$notif    = ($notifs | ForEach-Object { $_ } | Where-Object { $_.order_id -eq $orderId } | Select-Object -First 1)

Write-Host "2. Final Order Status : $($order.status) (reason: $($order.failure_reason))" -ForegroundColor Magenta
Write-Host "3. Keyboard stock AFTER: available=$($kbAfter.stock_available), reserved=$($kbAfter.stock_reserved) | reservation=$($resRow.status)" -ForegroundColor Green
Write-Host "4. Cancellation Email : $($notif.message)" -ForegroundColor Green
