# LinkedIn Content Series — Launching Your OrderFlow RabbitMQ Project

Publish these **4 posts over 2 weeks** (e.g., Tuesday & Thursday) to maximize visibility with Senior Engineers, Tech Leads, and Recruiters. Link your GitHub repository in the first comment of each post.

---

## Post 1 — Architecture & Moving Beyond Laravel Queue Tutorials
**Visual:** Screenshot of the Mermaid architecture diagram from `README.md` (rendered cleanly in GitHub or Excalidraw).

**Draft:**
> Most Laravel + RabbitMQ tutorials teach `Job::dispatch()->onQueue('main_queue')`.
>
> That works great for background jobs inside one app — **but it breaks down fast in real microservices**:
> 1. Producers have to hardcode consumer queue names.
> 2. Payloads are PHP-serialized classes (`App\Jobs\ProductCreated`), locking every consumer to Laravel and identical namespaces.
>
> So I built **OrderFlow** — a 4-service Event-Driven E-Commerce platform (Order, Inventory, Payment, Notification) in **Laravel 12 + RabbitMQ** using production AMQP patterns:
>
> - Topic Exchange (`commerce.events`) with decoupled JSON Event Envelopes (`event_id`, `event_type`, `correlation_id`)
> - Strict database-per-service (4 isolated MySQL schemas)
> - Transactional Outbox + Inbox Idempotency
> - Choreography Saga with automatic stock rollback on payment failure
> - Service-isolated DLX 5s retries + `dlq:replay` CLI
> - Live Prometheus + Grafana RabbitMQ monitoring
>
> Full Dockerized source code (runs with 1 command) in the comments!
>
> #Laravel #PHP #RabbitMQ #Microservices #BackendEngineering #SystemDesign

---

## Post 2 — Solving the Dual-Write Problem & Duplicate Payments (Outbox + Inbox)
**Visual:** Side-by-side code screenshot of `OrderController::store()` (Outbox DB transaction) and `IdempotencyGuard::runOnce()` (Inbox deduplication).

**Draft:**
> Two silent bugs that break almost every first RabbitMQ microservices project:
>
> **Bug 1: The Dual-Write Problem**
> Your Order Service commits to MySQL, then RabbitMQ blips for 2 seconds. Result: the order exists in DB, the event is lost forever, and Inventory never hears about it.
>
> **Bug 2: Double Charging Under At-Least-Once Delivery**
> Payment Service charges the customer, commits to MySQL, and crashes 1ms before calling `basic_ack()`. RabbitMQ redelivers — and the customer gets charged twice.
>
> Here's how I solved both in **OrderFlow** with Laravel 12 + MySQL:
> - **Transactional Outbox**: Write the `orders` row + `outbox_messages` row in ONE MySQL transaction. A background relay publishes pending rows with Publisher Confirms and reuses the exact same `event_id`.
> - **Inbox / Idempotency Guard**: Every consumer checks & inserts `event_id` into `processed_events` inside the SAME DB transaction as its business logic. Redeliveries are safely skipped and ACKed.
>
> Have you implemented Outbox/Inbox in production, or do you use Debezium CDC? Let's discuss in the comments!
>
> #SystemDesign #DistributedSystems #Laravel #RabbitMQ #SoftwareArchitecture

---

## Post 3 — Live Chaos Demo (45-Second Screen Recording!)
**Visual:** Record a 45-second split-screen video running `.\scripts\demo-saga-rollback.ps1` and `.\scripts\demo-chaos-resilience.ps1` alongside your Grafana dashboard (`http://localhost:3003`).

**Draft:**
> How do you handle distributed rollbacks *without* 2-Phase Commit — and survive worker outages with zero lost orders?
>
> In this 45-second demo of my Laravel + RabbitMQ platform (**OrderFlow**):
>
> 1. **Saga Rollback**: I placed an order for 3 keyboards with a declined card. Inventory reserved the stock → Payment emitted `payment.failed` → Inventory automatically released all 3 keyboards back to `stock_available` and Order transitioned to `CANCELLED`.
> 2. **Chaos Resilience**: I killed the `notification-worker` container and placed 5 live orders. RabbitMQ safely buffered all 5 events (visible live in Grafana). The moment the worker restarted, all 5 emails drained with **0 lost messages**.
>
> Repo + one-command `docker compose up` in the comments!
>
> #Microservices #RabbitMQ #SagaPattern #DevOps #Docker #Laravel

---

## Post 4 — Non-Blocking DLX Retries, Prefetch Tuning & 3 AM Grafana Diagnostics
**Visual:** Screenshot of your pre-provisioned Grafana dashboard (`http://localhost:3003`) + terminal output of `php artisan dlq:replay payment.q`.

**Draft:**
> 3 RabbitMQ production lessons that save you at 3 AM:
>
> 1. **Never use `sleep()` or `basic_nack(requeue: true)` for retries.** Use a TTL Retry Queue + Dead Letter Exchange (`x-dead-letter-exchange`) that routes back **only** to that service's queue via the default exchange `""` — non-blocking retries without spamming other microservices!
> 2. **Never leave `prefetch = 0` (unlimited).** One slow worker hoards messages or OOM-crashes, triggering cascading crashes across your workers. Start with `prefetch = 1` for uneven I/O jobs.
> 3. **Read Grafana in 5 seconds:**
>    - `Ready` climbing + `Unacked = 0` → Your consumers are dead/disconnected.
>    - `Ready` climbing + `Unacked` high → Consumers are alive, but slow or stuck on locks/timeouts.
>
> All of this — including a `php artisan dlq:replay` CLI and pre-provisioned Grafana dashboard — is open-source in my **OrderFlow** repo (link in comments).
>
> #RabbitMQ #Observability #Grafana #Prometheus #BackendDevelopment #Laravel
