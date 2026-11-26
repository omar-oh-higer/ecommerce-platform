# المتطلب الرابع: المعالجة غير المتزامنة والتحديثات اللحظية

**Asynchronous Queues & Real-Time** — الهدف: ما لا يحتاج المستخدم انتظاره يحدث في الخلفية، وما يهمه يصل إلى شاشته فوراً.

---

## 1. الصورة الكاملة

```
 Flutter (زبون / مسؤول)
    │  POST /api/v1/orders
    ▼
 core-api (Laravel) ── معاملة واحدة في MySQL ──► orders + order_items + outbox_messages
    │  يرد 201 فوراً (لا ينتظر RabbitMQ ولا البريد)
    │
 outbox-relay ── يقرأ outbox_messages كل 300ms ──► RabbitMQ: exchange "shop.events" (topic)
                                                        │
                    routing key "order.placed"          │          routing key "order.*"
              ┌─────────────────────────────────────────┴──────────────────────────────┐
              ▼                                                                         ▼
   queue email.order-placed                                               queue realtime.broadcast
              │                                                                         │
       email-worker ── SMTP ──► Mailpit / Gmail / Mailtrap                      realtime-bridge
         │      │                                                                      │ HTTP
   فشل مؤقت   فشل نهائي                                                                ▼
         ▼      ▼                                                            reverb (WebSocket)
  .retry (10s)  .dlq                                                                   │
   ثم يعود                                                         ws://localhost:8000/app/shop-key
                                                                                       ▼
                                                     قناة private-orders.{id}  ← الزبون صاحب الطلب فقط
                                                     قناة private-admin.orders ← المسؤولون فقط
```

| الحاوية | الأمر | دورها |
|---|---|---|
| `rabbitmq` | — | وسيط الرسائل. واجهة الإدارة: http://localhost:15672 (`shop` / `secret`) |
| `outbox-relay` | `php artisan outbox:relay` | ينشر الأحداث من جدول `outbox_messages` إلى RabbitMQ |
| `email-worker` | `php artisan emails:work` | العامل المستقل: يرسل بريد تأكيد الطلب، مع إعادة المحاولة و DLQ |
| `realtime-bridge` | `php artisan realtime:bridge` | ينقل الأحداث من RabbitMQ إلى خادم WebSocket |
| `reverb` | `php artisan reverb:start` | خادم WebSocket (Laravel Reverb، بروتوكول Pusher) |
| `mailpit` | — | صندوق بريد محلي للتجربة: http://localhost:8025 |

---

## 2. لماذا كل جزء؟ (أسئلة متوقعة في المقابلة)

### لماذا لا يرسل التطبيق البريد مباشرة؟
إرسال البريد عبر SMTP قد يأخذ ثوانٍ، وقد تكون خدمة البريد متوقفة. لو أرسلناه داخل الطلب لانتظر الزبون، ولفشل الطلب كله بسبب البريد.
الآن الطلب يُحفظ ويُرد بـ `201` مباشرة، والبريد عمل في الخلفية.

### ما هو الـ Outbox ولماذا نحتاجه؟ (`app/Models/OutboxMessage.php`)
لو نشرنا الحدث إلى RabbitMQ مباشرة بعد حفظ الطلب، فهناك احتمالان سيئان:
- RabbitMQ متوقف ← الطلب محفوظ لكن الحدث ضاع (لا بريد، لا إشعار للمسؤول).
- نشرنا الحدث ثم فشل حفظ الطلب ← بريد عن طلب غير موجود.

الحل (**Transactional Outbox**): نكتب الحدث كسطر في جدول `outbox_messages` **داخل نفس المعاملة** التي تحفظ الطلب (`OrderService::place`). إما أن يُحفظ الاثنان أو لا شيء.
ثم عملية منفصلة (`outbox-relay`) تنشر الأسطر إلى RabbitMQ وتضع `published_at`. إذا كان RabbitMQ متوقفاً تبقى الأسطر تنتظر وتُنشر عند عودته.

### كيف نضمن أن الرسالة لا تضيع إذا تعطل العامل؟
ثلاثة أشياء معاً:
1. **Durable queue**: الطابور نفسه يبقى بعد إعادة تشغيل RabbitMQ.
2. **Persistent message** (`delivery_mode = 2`): الرسالة تُكتب على القرص.
3. **Manual ack**: العامل يقول "انتهيت" (`ack`) **بعد** إرسال البريد فعلاً. RabbitMQ لا يحذف الرسالة قبل ذلك. إذا مات العامل في المنتصف، تعود الرسالة إلى الطابور تلقائياً.

إضافة لذلك: الطوابير تُنشأ من قبل الـ relay أيضاً (`App\Messaging\Topology`)، لذلك حتى لو لم يعمل العامل أبداً تنتظر الرسائل في طابوره.

### إعادة المحاولة و DLQ (`WorkOrderEmails` و `RetryPolicy`)
| النتيجة | ماذا يحدث |
|---|---|
| نجح الإرسال | `ack` ← تُحذف الرسالة |
| فشل مؤقت (خادم البريد متوقف) والمحاولات لم تنتهِ | نسخة إلى `email.order-placed.retry` مع `expiration = 10000ms`، ثم `ack` للأصل. بعد 10 ثوانٍ يعيدها RabbitMQ تلقائياً إلى الطابور الرئيسي (`x-dead-letter-routing-key`) |
| فشلت كل المحاولات (5) أو الرسالة تالفة | نسخة إلى `email.order-placed.dlq` مع سبب الخطأ في الترويسة `x-last-error`، ثم `ack` |

- عدد المحاولات محفوظ في ترويسة الرسالة `x-attempt`.
- النسخة تُنشر **وتؤكدها RabbitMQ (publisher confirms)** قبل `ack` الأصل: لو مات العامل بينهما قد تتكرر الرسالة، لكنها لا تضيع أبداً.
- لمنع وصول البريد مرتين عند التكرار: كل حدث له `event_id`، والعامل يتذكر الأحداث التي أرسلها (`SendOrderConfirmationEmail`).
- بعد إصلاح سبب الفشل: `docker compose exec core-api-1 php artisan emails:requeue-dead` يعيد رسائل الـ DLQ إلى الطابور.

### لماذا Exchange من نوع topic؟
الحدث نفسه يحتاجه أكثر من مستهلك: `order.placed` يذهب إلى طابور البريد **و** طابور التحديثات اللحظية. الـ exchange ينسخ الرسالة لكل طابور يطابق الـ routing key. إضافة مستهلك جديد مستقبلاً = طابور جديد فقط، بدون تعديل core-api.

### التحديثات اللحظية: لماذا WebSocket و Reverb؟
الـ Polling (السؤال كل 30 ثانية) بطيء ويستهلك الخادم. WebSocket اتصال واحد مفتوح، والخادم يدفع الحدث لحظة حدوثه.
Laravel Reverb خادم WebSocket رسمي من Laravel يتكلم بروتوكول Pusher. nginx يمرر المسار `/app/` إليه، فيتصل التطبيق على نفس العنوان `localhost:8000`.

### الصلاحيات: كيف نمنع أحداً من متابعة طلب غيره؟ (`routes/channels.php`)
القناتان **خاصتان (private)**. Reverb يرفض الاشتراك إلا بتوقيع لا يستطيع صنعه إلا الخادم:
1. التطبيق يفتح WebSocket فيحصل على `socket_id`.
2. يطلب `POST /api/v1/broadcasting/auth` مع `socket_id` واسم القناة و **JWT**.
3. Laravel يتحقق من التوكن (`auth:api`، وإلا `401`) ثم من القاعدة:
   - `orders.{id}`: هل هذا المستخدم صاحب الطلب؟
   - `admin.orders`: هل هو مسؤول؟
   إن لم يكن ← `403` ولا توقيع.
4. التوقيع = `HMAC-SHA256(socket_id:channel, REVERB_APP_SECRET)`. السر لا يغادر الخادم، فلا يمكن تزويره.

حتى المسؤول لا يأخذ قناة طلب زبون (`orders.{id}`)، لأن النص يقول "لا يستطيع أحد غيره متابعة هذا الطلب"؛ المسؤول يتابع كل الطلبات عبر قناته.

### ماذا لو انقطع الاتصال؟
- التطبيق يعيد الاتصال وحده (1s, 2s, 4s ... حتى 30s) ويعيد الاشتراك (`RealtimeClient`).
- بعد العودة يعيد تحميل البيانات من الـ API، لأن أحداثاً ربما فاتته. الحدث اللحظي "تنبيه"، والمصدر الحقيقي للبيانات هو الـ API.
- لذلك `realtime-bridge` يهمل حدثاً عمره أكثر من 60 ثانية: لا فائدة منه.

---

## 3. الملفات

**Backend (`services/core-api`)**

| الملف | المحتوى |
|---|---|
| `config/rabbitmq.php` | كل الأسماء والإعدادات (الطوابير، عدد المحاولات، التأخير) |
| `app/Messaging/RabbitMQ.php` | الاتصال، النشر مع التأكيد، الرسالة الدائمة |
| `app/Messaging/Topology.php` | تعريف الـ exchange والطوابير والـ retry و DLQ |
| `app/Models/OutboxMessage.php` + migration | جدول الـ outbox |
| `app/Messaging/OrderEvents.php` | شكل حدثي `order.placed` و `order.status_changed` |
| `app/Services/OrderService.php` | يكتب الحدث داخل معاملة الطلب |
| `app/Messaging/OutboxRelay.php` + `Console/Commands/RelayOutbox.php` | الناشر |
| `app/Messaging/ConsumerCommand.php` | حلقة الاستهلاك المشتركة (prefetch 1، manual ack، إعادة الاتصال، الإيقاف الآمن) |
| `Console/Commands/WorkOrderEmails.php` + `Messaging/RetryPolicy.php` | العامل: نجاح / إعادة محاولة / DLQ |
| `app/Messaging/Handlers/SendOrderConfirmationEmail.php` + `app/Mail/OrderConfirmation.php` | إرسال البريد |
| `Console/Commands/RunRealtimeBridge.php` + `Messaging/Handlers/BroadcastOrderEvent.php` | الجسر إلى Reverb |
| `routes/channels.php` | من يحق له الاشتراك في أي قناة |
| `Console/Commands/RequeueDeadEmails.php` | إعادة رسائل الـ DLQ |

**Flutter**

| الملف | المحتوى |
|---|---|
| `packages/shop_core/lib/src/realtime/realtime_client.dart` | عميل WebSocket (بروتوكول Pusher): الاتصال، التوقيع، الاشتراك، إعادة الاتصال |
| `mobile/lib/features/orders/order_detail_page.dart` | صفحة متابعة الطلب: تتحدث لحظياً |
| `dashboard/lib/app.dart` | قناة المسؤول: الطلب الجديد يظهر فوراً مع تنبيه |

---

## 4. التشغيل

```bash
docker compose up -d --build
```

- RabbitMQ: http://localhost:15672 (`shop` / `secret`) ← تبويب **Queues** يعرض الطوابير وعدد الرسائل.
- البريد المحلي: http://localhost:8025

### بريد حقيقي عبر خدمة خارجية
انسخ `.env.example` (في جذر المشروع) إلى `.env` وفعّل Gmail أو Mailtrap، ثم:
```bash
docker compose up -d email-worker
```

---

## 5. الإثباتات المطلوبة

### إثبات 1: إيقاف العامل ثم تشغيله لا يضيّع أي بريد
```bash
docker compose stop email-worker
```
1. أنشئ 2-3 طلبات من التطبيق. الطلب ينجح فوراً (العامل غير مطلوب للرد).
2. في RabbitMQ ← Queues: `email.order-placed` فيه رسائل **Ready** تنتظر.
3. صندوق البريد لم يصله شيء.
```bash
docker compose start email-worker
docker compose logs -f email-worker      # Sent e-mail for ...
```
4. كل الرسائل أُرسلت، والطابور صار 0.

**تعطل أثناء المعالجة:** `docker compose kill email-worker` (قتل مفاجئ) ← الرسالة غير المؤكدة تظهر **Ready** مجدداً وتُرسل بعد التشغيل.

**RabbitMQ نفسه متوقف:** `docker compose stop rabbitmq` ← أنشئ طلباً، ينجح، والحدث ينتظر في جدول `outbox_messages` (`published_at = NULL`). `docker compose start rabbitmq` ← يُنشر ويُرسل البريد.

### إثبات إعادة المحاولة و DLQ
```bash
MAIL_PORT=9 docker compose up -d email-worker       # منفذ خاطئ = خادم بريد لا يعمل
```
أنشئ طلباً، وراقب `docker compose logs -f email-worker`:
`Attempt 1 failed → email.order-placed.retry` ... حتى `Attempt 5 ... → email.order-placed.dlq`.
في RabbitMQ افتح `email.order-placed.dlq` ← **Get messages** لترى الرسالة وترويسة `x-last-error`.
ثم أصلح وأعد:
```bash
docker compose up -d email-worker
docker compose exec core-api-1 php artisan emails:requeue-dead
```

### إثبات 2: الطلب الجديد يظهر فوراً في لوحة المسؤول
1. افتح الـ Dashboard كمسؤول على صفحة Orders (المؤشر **● Live** أخضر).
2. من تطبيق الموبايل أنشئ طلباً.
3. يظهر الطلب في الجدول فوراً، وتظهر رسالة "New order #.. from .." مع زر View، بدون تحديث الصفحة.

### إثبات 3: موافقة المسؤول تظهر فوراً في صفحة الزبون
1. افتح في الموبايل صفحة الطلب (My orders ← الطلب).
2. من الـ Dashboard اضغط **Confirm order**.
3. تتغير الحالة في صفحة الزبون فوراً مع رسالة "Order #.. is now confirmed".

### إثبات الصلاحيات (curl)
```bash
# توكن زبون لا يملك الطلب 1:
curl -s -X POST http://localhost:8000/api/v1/broadcasting/auth \
  -H "Authorization: Bearer $OTHER_CUSTOMER_TOKEN" -H "Content-Type: application/json" \
  -d '{"socket_id":"1.1","channel_name":"private-orders.1"}'
# → 403 {"error":{"code":"FORBIDDEN",...}}

# زبون على قناة المسؤول → 403.  بدون توكن → 401.
```
والاختبارات الآلية: `tests/Feature/RealtimeChannelTest.php`.

---

## 6. الاختبارات

```bash
docker compose exec core-api-1 php artisan test          # Backend
cd packages/shop_core && flutter test                  # عميل WebSocket
```
