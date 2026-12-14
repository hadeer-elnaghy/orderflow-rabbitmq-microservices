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
%%{init: {'flowchart': {'nodeSpacing': 65, 'rankSpacing': 75}}}%%
flowchart TB
    Client(["Client / API Request"]) -->|"POST /api/orders"| OrderAPI["Order Service API (:8101)\norder_db (TX: orders + outbox)"]
    OrderAPI -->|"Outbox Relay\n(order.created)"| RMQ["RabbitMQ Broker\nTopic Exchange: commerce.events"]

    subgraph Services ["Event-Driven Microservices (Database-per-Service)"]
        direction LR
        Inv["Inventory Service (:8102)\ninventory_db"]
        Pay["Payment Service (:8103)\npayment_db"]
        OrderSaga["Order Saga Worker\norder_db"]
        Notif["Notification Service (:8104)\nnotification_db"]
    end

    RMQ -->|"order.created\npayment.failed (rollback)"| Inv
    Inv -.->|"inventory.reserved\ninventory.failed"| RMQ

    RMQ -->|"inventory.reserved"| Pay
    Pay -.->|"payment.succeeded\npayment.failed"| RMQ

    RMQ -->|"payment.*\ninventory.failed"| OrderSaga
    OrderSaga -.->|"order.completed\norder.cancelled"| RMQ

    RMQ -->|"order.completed\norder.cancelled"| Notif

    subgraph Ops ["Resilience & Observability"]
        direction LR
        DLQ[("Service *.dlq\n+ artisan dlq:replay")]
        Prom["Prometheus (:9092)"] --> Graf["Grafana (:3003)"]
    end

    RMQ -->|"After 3 failed retries"| DLQ
    RMQ -->|"Metrics :15692"| Prom
```

## End-to-End Request & Saga Sequence

```mermaid
sequenceDiagram
    autonumber
    actor Client
    participant Order as Order Service (:8101)
    participant RMQ as RabbitMQ (commerce.events)
    participant Inv as Inventory Service (:8102)
    participant Pay as Payment Service (:8103)
    participant Notif as Notification Service (:8104)

    Client->>Order: POST /api/orders
    Note over Order: DB TX: save order (PENDING) + outbox row
    Order-->>Client: 201 Created (status: PENDING)
    Order->>RMQ: Publish order.created (Outbox Relay)

    RMQ->>Inv: Deliver order.created (inventory.q)
    Note over Inv: Inbox check + Reserve stock in inventory_db
    Inv->>RMQ: Publish inventory.reserved (Outbox Relay)

    RMQ->>Pay: Deliver inventory.reserved (payment.q)
    Note over Pay: Inbox check + Charge payment in payment_db

    alt Payment Succeeds (Happy Path)
        Pay->>RMQ: Publish payment.succeeded
        RMQ->>Order: Deliver payment.succeeded (order.saga.q)
        Note over Order: Mark order COMPLETED + outbox order.completed
        Order->>RMQ: Publish order.completed
        RMQ->>Notif: Deliver order.completed (notification.q)
        Note over Notif: Save confirmation notification
    else Payment Declined (Saga Rollback)
        Pay->>RMQ: Publish payment.failed
        par Compensate Inventory
            RMQ->>Inv: Deliver payment.failed (inventory.q)
            Note over Inv: Release reserved stock back to available
        and Cancel Order
            RMQ->>Order: Deliver payment.failed (order.saga.q)
            Note over Order: Mark order CANCELLED + outbox order.cancelled
            Order->>RMQ: Publish order.cancelled
            RMQ->>Notif: Deliver order.cancelled (notification.q)
            Note over Notif: Save cancellation notification
        end
    end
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

## Quick Start (2 Steps)

### 1. Generate Local Secrets (`.env` files — never committed to Git)
**Windows (PowerShell):**
```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\setup.ps1
```
**macOS / Linux:**
```bash
bash ./scripts/setup.sh
```
This creates gitignored `.env` files from `.env.example` with fresh random passwords for MySQL, RabbitMQ (non-default user), Grafana, and unique 32-byte Laravel `APP_KEY`s per service.

### 2. Build & Start the Stack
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
| RabbitMQ Management UI | `http://localhost:15673` | See generated `.env` (`RABBITMQ_USER` / `RABBITMQ_PASSWORD`) |
| Prometheus | `http://localhost:9092` | — |
| Grafana (Pre-Provisioned Dashboard) | `http://localhost:3003` | See generated `.env` (`GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD`) |

---

## Security & Secrets Hygiene
- **Zero secrets in Git**: Root `.env` and `services/*/.env` are excluded via `.gitignore`; only `.env.example` templates are committed.
- **No hardcoded credentials in Docker**: `docker-compose.yml` enforces required variables (`${VAR:?...}`) and initializes MySQL dynamically via `docker/mysql/init.sh`.
- **Non-default RabbitMQ user**: Replaces RabbitMQ's default `guest`/`guest` with a generated credential pair.
- **Production note**: In cloud deployments, replace `.env` files with a secrets manager (AWS Secrets Manager, HashiCorp Vault, or Kubernetes Secrets) and per-service least-privilege DB/RabbitMQ accounts.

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
