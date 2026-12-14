Write-Host "`n=== DEMO 1: SAGA HAPPY PATH (Order -> Inventory -> Payment -> Order Completed -> Notification) ===" -ForegroundColor Cyan

$body = @{
    customer_email = "hadeer@example.com"
    sku            = "SKU-LAPTOP"
    quantity       = 1
    total_cents    = 149900
} | ConvertTo-Json

$res = Invoke-RestMethod -Method Post -Uri "http://localhost:8101/api/orders" -ContentType "application/json" -Body $body
$orderId = $res.order.id
Write-Host "1. Order #$orderId created (initial status: $($res.order.status), corr=$($res.correlation_id))" -ForegroundColor Yellow

Start-Sleep -Seconds 5

$order = Invoke-RestMethod "http://localhost:8101/api/orders/$orderId"
$inv   = Invoke-RestMethod "http://localhost:8102/api/inventory"
$payments = (Invoke-WebRequest "http://localhost:8103/api/payments" -UseBasicParsing).Content | ConvertFrom-Json
$pay      = ($payments | ForEach-Object { $_ } | Where-Object { $_.order_id -eq $orderId } | Select-Object -First 1)
$notifs   = (Invoke-WebRequest "http://localhost:8104/api/notifications" -UseBasicParsing).Content | ConvertFrom-Json
$notif    = ($notifs | ForEach-Object { $_ } | Where-Object { $_.order_id -eq $orderId } | Select-Object -First 1)

Write-Host "2. Final Order Status : $($order.status)" -ForegroundColor Green
Write-Host "3. Inventory (Laptop) : available=$(($inv.items | Where-Object sku -eq 'SKU-LAPTOP').stock_available), reserved=$(($inv.items | Where-Object sku -eq 'SKU-LAPTOP').stock_reserved)" -ForegroundColor Green
Write-Host "4. Payment Record     : status=$($pay.status), amount_cents=$($pay.amount_cents)" -ForegroundColor Green
Write-Host "5. Notification Sent  : $($notif.message)" -ForegroundColor Green
