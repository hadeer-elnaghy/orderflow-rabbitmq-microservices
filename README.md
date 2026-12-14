# OrderFlow — Event-Driven E-Commerce Microservices Platform (Laravel 12 + RabbitMQ)

A production-grade, event-driven microservices platform built with **Laravel 12 (PHP 8.3)**, **RabbitMQ (AMQP 0-9-1)**, **MySQL 8**, **Docker Compose**, **Prometheus**, and **Grafana**.

Designed to demonstrate senior distributed-systems patterns beyond basic CRUD queues:
- **Decoupled JSON Event Contracts** over a `topic` exchange (zero PHP-serialized Job coupling)
- **Transactional Outbox Pattern** (solves the Dual-Write problem — zero lost events even if RabbitMQ is down)
- **Inbox / Idempotent Consumers** (`processed_events` with row locking — prevents duplicate side effects under at-least-once delivery)
- **Choreography Saga with Compensating Rollbacks** (declined payments automatically release reserved inventory and cancel orders)
- **Service-Isolated Non-Blocking DLX Retries** (5s TTL retry queues + `x-death` tracking + permanent `*.dlq` + `dlq:replay` CLI)
- **Publisher Confirms + Manual ACKs + Fair Dispatch (`prefetch=1`) + Graceful `SIGTERM` Shutdowns**
- **Real-Time Observability** with Prometheus scraping RabbitMQ metrics (`:15692`) and a pre-provisioned Grafana dashboard

---

## Architecture

```mermaid
flowchart LR
    Client([Client / Demo Scripts]) -->|POST /api/orders| OrderAPI[Order Service :8101<br/>Laravel 12 + order_db]
    OrderAPI -->|TX: orders + outbox| OrderOutbox[Order Outbox Relay]
    OrderOutbox -->|Publisher Confirms| RMQ{RabbitMQ<br/>Topic Exchange:<br/>commerce.events}

    RMQ -->|order.created| InvWorker[Inventory Service :8102<br/>inventory_db]
    InvWorker -->|inventory.reserved /<br/>inventory.failed| RMQ

    RMQ -->|inventory.reserved| PayWorker[Payment Service :8103<br/>payment_db]
    PayWorker -->|payment.succeeded /<br/>payment.failed| RMQ

    RMQ -->|payment.failed<br/>Saga Rollback| InvWorker
    RMQ -->|payment.* /<br/>inventory.failed| OrderSaga[Order Saga Worker]
    OrderSaga -->|order.completed /<br/>order.cancelled| RMQ

    RMQ -->|order.completed /<br/>order.cancelled| NotifWorker[Notification Service :8104<br/>notification_db]

    RMQ -->|Failed after 3 retries| DLQ[(Service *.dlq<br/>+ artisan dlq:replay)]
    RMQ -->|Metrics :15692| Prom[Prometheus :9092] --> Graf[Grafana :3003]
```

---

## RabbitMQ Exchange & Queue Topology

| Exchange | Type | Routing Key(s) | Queue | Consumer / Behavior |
|---|---|---|---|---|
| `commerce.events` | `topic` | `order.created`, `payment.failed` | `inventory.q` | Reserves stock on create; **releases stock** on payment failure |
| `commerce.events` | `topic` | `inventory.reserved` | `payment.q` | Charges customer; emits `payment.succeeded` or `payment.failed` |
| `commerce.events` | `topic` | `payment.succeeded`, `payment.failed`, `inventory.failed` | `order.saga.q` | Transitions order to `COMPLETED` or `CANCELLED` |
| `commerce.events` | `topic` | `order.completed`, `order.cancelled` | `notification.q` | Sends idempotent customer confirmation / cancellation |
| `{queue}.retry.ex` | `direct` | `retry` | `{queue}.retry` | 5s `x-message-ttl`; dead-letters **only** back to `{queue}` via default exchange `""` |
| `{queue}.dlq.ex` | `direct` | `dead` | `{queue}.dlq` | Permanent DLQ after 3 retries; replay via `php artisan dlq:replay {queue}` |

---

## Quick Start (One Command)

```bash
docker compose build order-api
docker compose up -d --no-build
```

All databases (`order_db`, `inventory_db`, `payment_db`, `notification_db`) auto-migrate and seed on startup.

### Endpoints & Dashboards
| Service | URL | Credentials |
|---|---|---|
| Order Service API | `http://localhost:8101/api/orders` | — |
| Inventory Service API | `http://localhost:8102/api/inventory` | — |
| Payment Service API | `http://localhost:8103/api/payments` | — |
| Notification Service API | `http://localhost:8104/api/notifications` | — |
| RabbitMQ Management UI | `http://localhost:15673` | `guest` / `guest` |
| Prometheus | `http://localhost:9092` | — |
| Grafana (Pre-Provisioned Dashboard) | `http://localhost:3003` | `admin` / `admin` |

---

## Live Demo Scenarios

### 1. Happy Path Saga
```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\demo-happy-path.ps1
```
Places an order for `SKU-LAPTOP` → Inventory reserves 1 unit → Payment succeeds → Order transitions `PENDING` → `COMPLETED` → Notification records confirmation email.

### 2. Saga Compensation / Rollback (Declined Payment)
```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\demo-saga-rollback.ps1
```
Places an order with `"simulate_failure": true` (or any `total_cents` ending in `99`, e.g. `19999`):
1. Inventory reserves 3× `SKU-KEYBOARD`.
2. Payment declines the card and emits `payment.failed`.
3. Inventory consumes `payment.failed` and **automatically releases** the 3 keyboards back to `stock_available` (`RELEASED`).
4. Order transitions to `CANCELLED` and Notification sends a cancellation email.

### 3. Chaos Resilience Demo (Zero Data Loss)
```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\demo-chaos-resilience.ps1
```
Stops `orderflow-notification-worker`, places 5 live orders while it is down (watch `notification.q` buffer them in RabbitMQ/Grafana), restarts the worker, and verifies all 5 notifications are delivered with zero data loss.

### 4. DLX Non-Blocking Retries & DLQ Replay
Send an order with `"customer_email": "poison@example.com"` to simulate a payment gateway `503` crash:
- Watch `docker logs -f orderflow-payment-worker` retry 3 times with 5-second non-blocking delays (`payment.q.retry`), then route permanently to `payment.q.dlq`.
- Replay dead-lettered messages anytime with:
```bash
docker exec orderflow-order-api php artisan dlq:replay payment.q
```

---

## Project Structure

```text
orderflow-platform/
├── docker/
│   ├── php/            # Shared PHP 8.3 Alpine + pcntl/sockets/pdo_mysql + Composer 2
│   ├── mysql/          # Creates 4 isolated databases (strict DB-per-service)
│   ├── prometheus/     # Scrapes RabbitMQ built-in Prometheus exporter (:15692)
│   └── grafana/        # Auto-provisioned datasource + OrderFlow RabbitMQ dashboard
├── shared/messaging/   # Reusable EventEnvelope, Publisher, Consumer, Outbox, Inbox, DLQ Replayer
├── services/
│   ├── order-service/
│   ├── inventory-service/
│   ├── payment-service/
│   └── notification-service/
├── scripts/            # One-click Happy Path, Saga Rollback, and Chaos Resilience demos
└── docker-compose.yml
```
