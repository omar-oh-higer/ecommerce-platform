# Distributed Real-Time E-Commerce Platform

مشروع مادة تطبيقات الإنترنت، جامعة دمشق 2026.

| الخدمة | التقنية | المسار |
|---|---|---|
| التطبيق الأساسي | Laravel | `services/core-api` |
| خدمة المستودع | .NET (gRPC) | `services/inventory-service` |
| الواجهة | Flutter | `mobile` · `dashboard` |
| الرسائل غير المتزامنة | RabbitMQ + عامل بريد | `outbox-relay` · `email-worker` |
| التحديثات اللحظية | Laravel Reverb (WebSocket) | `reverb` · `realtime-bridge` |

## Quick start (Docker)

```bash
git clone https://github.com/omar-oh-higer/ecommerce-platform.git
cd ecommerce-platform
docker compose up -d --build
curl http://localhost:8000/api/v1
```

The first run takes 10–20 minutes (building the PHP image and installing dependencies).

- Interactive API docs: http://localhost:8000/docs/ · Swagger UI: http://localhost:8000/swagger/ ·
  Postman collection: http://localhost:8000/docs/collection.json · OpenAPI: http://localhost:8000/docs/openapi.yaml
- RabbitMQ management: http://localhost:15672 (shop / secret) · Local mail inbox: http://localhost:8025
- Async & real-time (requirement 4): [docs/frontend-guide/09-async-and-realtime.md](docs/frontend-guide/09-async-and-realtime.md)
- Full guide: [docs/frontend-guide/00-run-with-docker.md](docs/frontend-guide/00-run-with-docker.md)
- API guide with Postman-ready curl: [docs/frontend-guide](docs/frontend-guide/README.md)
- Architecture: [docs/architecture.md](docs/architecture.md)
