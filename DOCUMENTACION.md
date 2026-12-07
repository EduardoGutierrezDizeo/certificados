# CertiCheck — Documentación Completa del Proyecto y Guía de Despliegue

> Documento de referencia integral de la plataforma **CertiCheck** (código fuente en este repositorio).
> Cubre: qué es, qué hace, arquitectura, tecnologías, estructura, base de datos, comunicaciones
> Laravel↔Python, almacenamiento de PDFs, seguridad, pagos, y una guía paso a paso para desplegar
> la aplicación en producción (VPS + Coolify + Docker Swarm).
>
> **Estado: actualizado tras los commits `7355844` (configuración de deploy), `90ef386` (timeout
> RNMC), `054ce79` (Procuraduría), `1689055` (pagos ePayco 3DS), `d8b76e9` (fix 403 /storage) y
> `7dea1dd` (sección Contáctanos).**

---

## Tabla de Contenidos

1. [Visión General](#1-visión-general)
2. [Qué Hace el Proyecto](#2-qué-hace-el-proyecto)
3. [Funcionalidades (Qué se Puede Hacer)](#3-funcionalidades-qué-se-puede-hacer)
4. [Arquitectura del Sistema](#4-arquitectura-del-sistema)
5. [Stack Tecnológico y Cómo se Aplica](#5-stack-tecnológico-y-cómo-se-aplica)
6. [Estructura de Carpetas](#6-estructura-de-carpetas)
7. [Base de Datos](#7-base-de-datos)
8. [Flujo Principal de Trabajo](#8-flujo-principal-de-trabajo)
9. [Comunicación Laravel ↔ Python](#9-comunicación-laravel--python)
10. [Sistema de Cola Redis](#10-sistema-de-cola-redis)
11. [Almacenamiento de PDFs](#11-almacenamiento-de-pdfs)
12. [Autenticación, Roles y Seguridad](#12-autenticación-roles-y-seguridad)
13. [Sesión Única (Single Session)](#13-sesión-única-single-session)
14. [Sistema de Suscripciones y Pagos](#14-sistema-de-suscripciones-y-pagos)
15. [Scrapers de Sitios Gubernamentales](#15-scrapers-de-sitios-gubernamentales)
16. [Resolución de CAPTCHA y Anti-Detección](#16-resolución-de-captcha-y-anti-detección)
17. [Semáforo Distribuido y Concurrencia](#17-semáforo-distribuido-y-concurrencia)
18. [Autoescalado (Docker Swarm)](#18-autoescalado-docker-swarm)
19. [Comandos Artisan, Schedule y Monitoreo](#19-comandos-artisan-schedule-y-monitoreo)
20. [Dockerización (Imágenes y Contenedores)](#20-dockerización-imágenes-y-contenedores)
21. [Frontend y UI](#21-frontend-y-ui)
22. [Testing](#22-testing)
23. [Guía de Despliegue en la Nube (VPS + Coolify)](#23-guía-de-despliegue-en-la-nube-vps--coolify)
24. [Comandos de Desarrollo (Referencia Rápida)](#24-comandos-de-desarrollo-referencia-rápida)
25. [Checklist de Producción](#25-checklist-de-producción)

---

## 1. Visión General

**CertiCheck** es una plataforma web para **abogados colombianos** que automatiza por completo la
obtención de **certificados de antecedentes judiciales y disciplinarios** desde los portales
gubernamentales oficiales.

El abogado registra a su cliente (datos personales), selecciona qué certificados necesita y el
sistema se encarga de todo lo demás: ir a cada portal oficial, llenar los formularios, resolver
los CAPTCHA, descargar el PDF original y entregárselo listo para descargar / comprimir en ZIP.

La plataforma es un sistema **híbrido en dos partes**:

1. **Backend Laravel (PHP 8.5 / Laravel 13)** — aplicación web completa: autenticación, roles,
   suscripciones, pagos (ePayco con manejo de 3DS), gestión de consultas, almacenamiento de PDFs y
   panel de administración. Corre en un contenedor con PHP-FPM + nginx + supervisord + scheduler.
2. **Worker Python (Playwright/Chromium)** — motor de automatización que consume una cola Redis y
   navega los portales del gobierno con un navegador real, resolviendo CAPTCHAs y descargando los
   certificados PDF originales.

La comunicación entre ambos lados no usa `shell_exec` ni procesos del sistema: se hace mediante
**Redis** (cola de trabajos) y una **API HTTP interna** con clave secreta.

---

## 2. Qué Hace el Proyecto

- Acepta datos de una persona natural (cédula CC, extranjería CE o pasaporte PA) o jurídica (NIT).
- Crea una "consulta" con los certificados de antecedentes solicitables según el tipo de persona:
  persona natural → los 4 sitios históricos; persona jurídica → solo `comptroller_legal` y `attorney_general`.
  | Sitio (`site`) | Entidad | Certificado | Método de obtención |
  |---|---|---|---|
  | `rnmc` | RNMC / Policía Nacional | Antecedentes judiciales | `page.pdf()` (captura del navegador) |
  | `judicial_police` | Policía Judicial (DIJIN) | Antecedentes judiciales | `page.pdf()` + reCAPTCHA v2 |
  | `comptroller` | Contraloría General | Antecedentes fiscales | Descarga nativa del PDF + reCAPTCHA v2 |
  | `comptroller_legal` | Contraloría General (persona jurídica, NIT) | Antecedentes fiscales | Descarga nativa del PDF + reCAPTCHA v2 |
  | `attorney_general` | Procuraduría General | Antecedentes disciplinarios | Descarga nativa + preguntas de verificación |
- Encola automáticamente un trabajo por certificado en Redis.
- Los workers Python los procesan en paralelo (con límite de concurrencia global por portal).
- Suben el PDF resultante de vuelta a Laravel, donde queda almacenado (disco local o S3-compatible).
- El abogado descarga cada PDF o todos en un ZIP.
- Gestiona el ciclo de vida completo: crear, cancelar, regenerar, eliminar consultas y certificados.
- Controla un límite de almacenamiento por abogado con liberación automática del más antiguo.
- Cobra mediante **suscripciones** con pago por **ePayco** (PSE), incluyendo pagos pendientes de
  verificación de seguridad (3DS).
- Provee un **panel de administración**: abogados, pagos, reportes de errores, planes de suscripción.

---

## 3. Funcionalidades (Qué se Puede Hacer)

### Como abogado (`role: abogado`)
- Registro con verificación de email, aceptación de términos y condiciones.
- Elegir el tipo de persona antes de cargar los datos: **Persona natural** (por defecto) o **Persona jurídica**.
- En persona jurídica el documento es un **NIT** de 10 dígitos (9 del NIT + dígito de verificación; se
  acepta escribirlo con puntos o guiones y se normaliza), la **razón social** es obligatoria y solo se
  ofrecen los sitios `comptroller_legal` (Antecedentes fiscales) y `attorney_general`
  (Antecedentes disciplinarios); "Seleccionar todos" aplica solo a esos dos.
- Al cambiar de tipo se limpian los certificados seleccionados y los campos ocultos, y el número se
  conserva solo si sigue siendo razonable para el nuevo tipo (jurídica: 10 dígitos; natural: numérico no vacío).
- Crear consultas de certificados para una persona (1 persona → hasta 4 certificados por consulta en
  persona natural, hasta 2 en persona jurídica).
- Ver el progreso en tiempo real (polling cada 3 s con estados `pending → processing → success/failed`).
- Cancelar consultas en curso.
- Regenerar una consulta completa o un certificado individual fallido.
- Descargar cada certificado PDF (`Storage::download`) o todos en un ZIP.
- Administrar el almacenamiento propio: liberar certificados o consultas, borrado masivo.
- Gestionar su suscripción (ePayco): pagar, revisar estado de un pago en proceso (3DS), cancelarla.
- Reportar problemas (categorías `pago`, `certificado`, `otro`) y recibir notificación al resolverse.

### Como administrador (`role: admin`)
- Dashboard con KPIs: abogados, suscripciones activas, consultas, certificados exitosos,
  ingresos (total/mensual), desglose por sitio y ranking de abogados.
- CRUD de abogados: crear (con clave temporal y obligación de cambio), suspender, reactivar,
  cancelar suscripción, ver pagos.
- CRUD de planes de suscripción (precio, duración, estado).
- Gestión de reportes de errores: marcar resueltos, comentar, reenviar notificación.
- Monitoreo de la cola y estadísticas de duración por portal (comandos artisan).

### Automatización (parte Python)
- Consumir la cola `certificate_jobs`.
- Resolver cada portal, incluyendo CAPTCHA (CapSolver → 2Captcha de respaldo) y preguntas de
  verificación de la Procuraduría.
- Reportar resultados (PDF o error con mensaje) de vuelta a Laravel.
- Autoescalar el número de workers según la profundidad de la cola (Docker Swarm).

---

## 4. Arquitectura del Sistema

```
                 ┌─────────────────────────────────────────────────────┐
                 │                   USUARIO (Browser)                 │
                 │        Blade + Alpine.js + Tailwind CSS             │
                 └──────┬───────────────────────────────┬──────────────┘
                        │  HTTP / AJAX (fetch)          │  ePayco (PSE)
                        ▼                               ▼
      ┌──────────────────────────────┐     ┌───────────────────────────┐
      │          LARAVEL APP (PHP)   │     │      ePayco               │
      │  Auth, roles, suscripciones  │     │   (checkout / webhook)    │
      │  Consultas y certificados    │     └─────────────┬─────────────┘
      │  API interna (reportes)      │                   │ webhook HTTP
      │  Panel admin                 │◄──────────────────┘
      │  Contenedor: php-fpm+nginx   │
      │  +supervisord+scheduler      │
      └──────────┬────────┬──────────┘
                 │        │
     ‑- - - - - -│────────│- - - - - - - - - - - - - - - - - - - - - -
                rpush     │ HTTP POST (X-Internal-Api-Key)
                 │        ▼
      ┌──────────┴───────────────┐        ┌───────────────────────────┐
      │        REDIS             │        │   Python Worker(s)        │
      │ (Coolify-managed o own)  │ BLPOP  │  Playwright + Chromium    │
      │  list "certificate_jobs" │═══════▶│  capas por portal         │
      └──────────────────────────┘        │  semáforo distribuido     │
                                           └──────────┬────────────────┘
                                                      │ navega portales del gobierno
                                                      ▼
                                    ┌─────────────────────────────────┐
                                    │  RNMC / DIJIN / Contraloría /   │
                                    │  Procuraduría (portales reales) │
                                    └─────────────────────────────────┘
```

**Resumen del contrato entre Laravel y Python:**

- **Envío de trabajo**: `Redis::rpush('certificate_jobs', JSON)` desde PHP.
- **Consumo**: `BLPOP` desde Python (Loop con pool de hilos).
- **Resultado**: `POST /api/internal/certificate-requests/{id}/complete` con cabecera
  `X-Internal-Api-Key`. En éxito envía el PDF como multipart; en fallo envía `error_message`.
- **Concurrencia**: semáforo distribuido en Redis por sitio (límites globales entre réplicas).
- **Almacenamiento**: Laravel guarda el PDF en el **disco por defecto** (`FILESYSTEM_DISK`), que puede
  ser local o S3-compatible.

---

## 5. Stack Tecnológico y Cómo se Aplica

### Backend (Laravel/PHP)
| Tecnología | Versión | Uso |
|---|---|---|
| PHP | 8.5 (imagen `php:8.5-fpm-alpine`) | Runtime del backend |
| laravel/framework | 13.8 (Laravel 13) | Framework completo MVC |
| laravel/sanctum | 4.0 | Autenticación API (rutas `api/*`) |
| spatie/laravel-permission | 8.1 | Roles (`admin`, `abogado`) y middleware `role:` |
| predis/predis | 3.5 | Cliente Redis para Laravel (soporta `phpredis` y `predis`; ver nota de `REDIS_CLIENT`) |
| league/flysystem-aws-s3-v3 | 3.35 | Driver S3-compatible para PDFs (disco `s3`) |
| laravel/breeze | 2.4 | Scaffolding de autenticación (login, registro, reset) |
| pestphp/pest | 4.7 | Framework de tests |

### Autenticación
- Guard **web** con sesión en base de datos (`sessions`), verificación de email (`MustVerifyEmail`),
  Breeze para vistas/controladores.
- **Sesión única** para abogados con `current_session_id` + token `force_token` cifrado (TTL 3 min).

### Frontend
| Tecnología | Uso |
|---|---|
| Blade | Plantillas server-side (65+ vistas) |
| Alpine.js 3 | Interactividad por "islas" (componentes inline en Blade) |
| Tailwind CSS 3 | Utilidades y paleta personalizada |
| Vite 8 | Bundling de JS/CSS (`resources/js/app.js`, `resources/css/app.css`) |
| SweetAlert2 (CDN) | Modales, confirmaciones y avisos |
| ePayco checkout.js (CDN) | Checkout de pagos |

No hay SPA, Livewire, Vue ni React. La comunicación con el servidor es **polling** AJAX
(`fetch`) sobre rutas web que responden JSON.

### Automatización (Python)
| Tecnología | Versión | Uso |
|---|---|---|
| Python | 3.12+ (imagen noble) | Runtime del worker |
| playwright | 1.53.0 | Navegación headless (Chromium) para scraping |
| playwright-stealth | 2.0.3 | Evadir detección de automatización |
| redis-py | 8.0.1 | Consumo de cola y semáforo distribuido |
| requests | — | Reporte HTTP a la API interna de Laravel |
| capsolver / 2captcha-python | 1.0.7 / 2.1.0 | Resolución de reCAPTCHA v2 |
| docker SDK + redis | — | Autoescalador (imagen liviana python:3.13-alpine) |
| pytest | 9.1.1 | Tests del worker (solo dev) |

### Infraestructura
- **Redis 7** como cola y fuente de verdad de trabajos. En local: contenedor `certicheck-redis`.
  En producción: **administrado por Coolify** (los workers del stack Swarm apuntan a él por
  `REDIS_HOST`/`REDIS_PORT`).
- **MySQL** como base de datos principal de Laravel (administrado por Coolify o en la VM).
- **Docker Compose** para desarrollo local (`docker-compose.yml` + override de pruebas).
- **Docker Swarm** para producción: `docker-stack.prod.yml` (solo worker + autoescalador).
- **Almacenamiento de PDFs** en el disco default `FILESYSTEM_DISK`: local o **S3-compatible**
  (MinIO / DigitalOcean Spaces / R2 / AWS S3).

---

## 6. Estructura de Carpetas

```
certificados/
├── app/
│   ├── Console/Commands/              # Comandos artisan personalizados
│   │   ├── AdminCreateCommand.php         → admin:create
│   │   ├── CertificatesQueueStatus.php    → certificates:queue-status
│   │   ├── CertificatesStats.php          → certificates:stats
│   │   ├── ExpirePendingPayments.php      → payments:expire-pending
│   │   └── NotifyExpiringSubscriptions.php→ subscriptions:notify-expiring
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Admin/                  # Dashboard, Lawyers, Plans, ErrorReports (admin)
│   │   │   ├── Auth/                   # Breeze + registro + force-password + login/force
│   │   │   ├── Internal/               # CertificateRequestController (API del worker)
│   │   │   └── ...                     # Consultas, Suscripción, Storage, ePayco, Legal, Errores
│   │   ├── Middleware/                 # internal.api, single.session, subscription.active,
│   │   │                               # terms.accepted, force.password.change
│   │   └── Requests/                   # Form Requests (Login, Profile, StoreConsultationRequest)
│   ├── Models/                         # User, Subject, ConsultationRequest, CertificateRequest,
│   │   │                               # Subscription, SubscriptionPlan, Payment, ErrorReport
│   │   ├── Concerns/BelongsToLawyer.php    # trait: scoping por abogado
│   │   └── Scopes/LawyerScope.php          # scope global abogado
│   ├── Notifications/                  # ResetPassword, VerifyEmail, PaymentConfirmed,
│   │                                   # SubscriptionExpiringSoon, ErrorReportResolved
│   ├── Providers/AppServiceProvider.php
│   ├── Services/                       # Lógica de negocio
│   │   ├── CertificateJobDispatcher.php    # encola a Redis
│   │   ├── CertificateSitePriorityService.php  # orden de despacho por duración
│   │   ├── EpaycoSignatureService.php      # verifica firma webhook
│   │   └── LawyerStorageService.php        # cuota de almacenamiento por abogado
│   └── View/
│       ├── Components/                 # layout components (AppLayout, GuestLayout, LegalLayout)
│       └── Composers/SidebarStorageComposer.php  # barra de progreso de almacenamiento
├── automation/                         # ★ WORKER PYTHON (imagen independiente)
│   ├── worker.py                       # consumidor de la cola (BLPOP + pool de hilos)
│   ├── config.py                       # configuración por variables de entorno
│   ├── redis_semaphore.py              # semáforo distribuido (set + leases + Lua)
│   ├── autoscaler.py                   # autoescalador Docker Swarm por longitud de cola
│   ├── captcha_solver.py               # CapSolver → 2Captcha
│   ├── sites/
│   │   ├── __init__.py                 # contexto stealth + fix de Sec-CH-UA
│   │   ├── rnmc.py                     # Policía Nacional (page.pdf, timeout 60s)
│   │   ├── contraloria.py              # Contraloría (download nativo + captcha)
│   │   ├── policia_judicial.py         # DIJIN (page.pdf + captcha + términos)
│   │   ├── procuraduria.py             # Procuraduría (iframes + poll activo + preguntas)
│   │   └── pgn_resolver.py             # resuelve preguntas de verificación
│   ├── Dockerfile / Dockerfile.autoscaler
│   ├── .env.example                    # plantilla de variables del worker
│   ├── requirements*.txt
│   └── test_*.py, *_prototype.py, smoke_test.py
├── config/                             # certificados.php, legal.php, services.php, etc.
├── database/
│   ├── migrations/                     # 22 migraciones
│   ├── factories/                      # 5 factories
│   └── seeders/                        # DatabaseSeeder → RoleSeeder (admin, abogado)
├── docker/                             # ★ Config de la imagen Laravel de producción
│   ├── entrypoint.sh                   # config:cache, route:cache, storage:link, migraciones
│   ├── nginx.conf                      # front controller, 20M, fix 403 /storage
│   ├── php.ini                         # memory 256M, upload 20M, opcache
│   ├── php-fpm-pool.conf               # pool en 127.0.0.1:9000, clear_env=no
│   ├── schedule.sh                     # loop de php artisan schedule:run
│   └── supervisord.conf                # php-fpm + nginx + scheduler
├── Dockerfile                          # ★ Multi-stage Laravel (vendor/assets/runtime)
├── .dockerignore                       # contexto mínimo para el build de Laravel
├── lang/                               # es/en
├── public/                             # index.php, build/, favicon, etc.
├── resources/
│   ├── css/app.css                     # solo @tailwind
│   ├── js/app.js                       # Alpine + helpers globales
│   └── views/                          # 65+ plantillas Blade (ver §21)
├── routes/
│   ├── web.php                         # rutas web + grupos por middleware
│   ├── api.php                         # /api/user, webhook epayco, API interna
│   ├── auth.php                        # Breeze
│   └── console.php                     # schedule: notify-expiring 08:00, expire-pending 10min
├── storage/app/private/certificates/   # PDFs (disco local) o S3 según FILESYSTEM_DISK
├── tests/                              # Pest 4 (Feature + Unit + Concerns)
├── docker-compose.yml                  # redis + worker (desarrollo local)
├── docker-compose.override.yml         # DRY_RUN para pruebas (NUNCA producción)
├── docker-stack.yml                    # Swarm de PRUEBA: redis + worker + autoscaler
├── docker-stack.prod.yml               # ★ Swarm de PRODUCCIÓN: solo worker + autoscaler
├── .env.example / .env                 # configuración
├── DOCS.md                             # documentación técnica previa
├── DOCUMENTACION.md                    # este documento
└── COMANDOS.txt                        # cheat-sheet de desarrollo
```

---

## 7. Base de Datos

Motor: **MySQL** (default `certificados`), utf8mb4. 22 migraciones crean las tablas principales:

| Tabla | Propósito y columnas clave |
|---|---|
| `users` | `name, email, password, must_change_password, current_session_id, terms_accepted_at, terms_version_accepted` |
| `password_reset_tokens`, `sessions` | framework |
| `cache`, `cache_locks` | driver de caché (database) |
| `jobs`, `job_batches`, `failed_jobs` | cola de Laravel (presente pero **no usada** para certificados) |
| `roles`, `permissions`, `model_has_roles`, etc. | Spatie Permission |
| `subscriptions` | `user_id, subscription_plan_id, plan, status (active/suspended/cancelled/expired), starts_at, ends_at, expiry_notified_at` |
| `subjects` | `lawyer_id, document_type (CC/CE/PA/NIT), document_number, full_name, company_name, issuance_date` — unique `[lawyer_id, document_type, document_number]` |
| `consultation_requests` | `lawyer_id, subject_id, status (pending/success/failed/partial)` |
| `certificate_requests` | `consultation_request_id, site (enum: comptroller/judicial_police/rnmc/attorney_general/comptroller_legal), status (pending/processing/success/failed), error_message, pdf_path, pdf_generated_at, duration_seconds` — unique `[consultation_request_id, site]` |
| `personal_access_tokens` | Sanctum |
| `payments` | `user_id, subscription_plan_id, reference (unique), amount_in_cents, payment_provider, gateway_transaction_id, wompi_transaction_id, status (pending/approved/declined/error/voided), raw_payload` |
| `error_reports` | `lawyer_id, subject, description, category (pago/certificado/otro), status (pending/resolved), admin_comment, resolved_by, resolved_at` |
| `subscription_plans` | `name, price_in_cents, duration_months, description, is_active` |

> El valor `comptroller_legal` del enum `certificate_requests.site` se agregó con la migración
> `2026_12_06_000000_add_comptroller_legal_to_certificate_requests_site_enum.php` (aditiva: conserva
> los valores previos y solo añade la variante de Contraloría para persona jurídica).

### Estados de una consulta agregada
`ConsultationRequest::refreshStatus()` agrega el estado de sus certificados hijos:
- cualquier hijo `pending/processing` → `pending`
- todos `success` → `success`
- todos `failed` → `failed`
- cualquier combinación → `partial`

### Scoping por abogado
El trait `BelongsToLawyer` + scope global `LawyerScope` filtran automáticamente las consultas,
sujetos y pagos por `lawyer_id = Auth::id()` salvo para el rol `admin`. Los controladores usan
`withoutGlobalScopes()` cuando necesitan validar propiedad o ver todo como admin.

---

## 8. Flujo Principal de Trabajo

1. **Autenticación** — El abogado inicia sesión (sesión única), acepta términos, verifica email,
   tiene suscripción activa (middleware `subscription.active`).
2. **Crear consulta** — `POST /consultation-requests` (FormRequest validado):
   - Verifica cuota de almacenamiento (`LawyerStorageService`). Si excede el límite responde
     **409** `{needs_confirmation, to_delete:[...]}` y el front muestra un modal de confirmación
     para liberar los certificados más antiguos.
   - Transacción: `firstOrCreate` de `Subject` → crea `ConsultationRequest` → crea un
     `CertificateRequest` por cada sitio seleccionado → despacha.
3. **Despacho** — `CertificateJobDispatcher::dispatchMultiple()` ordena los trabajos del más
   lento al más rápido (`CertificateSitePriorityService`, promedios reales cacheados 1 h) y hace
   `Redis::rpush('certificate_jobs', payload)` por cada uno, marcándolos `processing`.
   Payload: `{certificate_request_id, site, document_type, document_number, full_name, issuance_date}`.
4. **Scraping** — Uno de los workers Python hace `BLPOP`, toma el slot del semáforo distribuido
   de su sitio, navega el portal (con CAPTCHA si aplica), obtiene el PDF y reporta.
5. **Reporte** — `POST /api/internal/certificate-requests/{id}/complete`:
   - éxito → guarda el PDF en `certificates/{consultation_id}/` del disco por defecto, fija
     `status=success, pdf_path, pdf_generated_at, error_message=null`.
   - fallo → `status=failed, error_message, pdf_path=null`.
   - Registra `duration_seconds` y llama `refreshStatus()` de la consulta.
6. **Progreso en vivo** — El front hace polling cada 3 s a `GET /consultation-requests/{id}/status`.
7. **Descarga** — `GET /certificate-requests/{cert}/download` (PDF individual con nombre
   `"{doc} - {site}.pdf"`) o `GET /consultation-requests/{cr}/download-zip` (todos en un ZIP).
8. **Almacenamiento** — El abogado puede liberar certificados/consultas o eliminarlos en bloque.
9. **Regeneración** — Reintenta la consulta completa o un certificado individual fallido (con el
   mismo flujo de confirmación de cuota si corresponde).

---

## 9. Comunicación Laravel ↔ Python

El sistema **no usa procesos de shell ni integra Python en PHP**. La integración es desacoplada en
dos canales que hacen al sistema escalable e independiente:

### Canal 1 — Cola (Laravel → Python)
```
PHP:  Redis::rpush('certificate_jobs', json_encode($payload))
Python: value = redis.blpop('certificate_jobs', timeout=...)
```
- El `payload` contiene `certificate_request_id`, `site`, datos del sujeto y fecha de expedición.
- El worker marca el hijo como `processing` en Laravel a la hora de despacharlo (antes del rpush).
- `priority`: el despacho ordena por duración promedio histórica (fila primero, para que los
  certificados lentos empiecen antes).
- **Ambos lados deben apuntar al mismo Redis**: Laravel usa `REDIS_HOST/PORT/PASSWORD` del `.env`;
  el worker usa `REDIS_HOST/REDIS_PORT` de su entorno. Ni la URL ni la clave están hardcodeadas.

### Canal 2 — API interna (Python → Laravel)
```
POST {LARAVEL_BASE_URL}/api/internal/certificate-requests/{id}/complete
Headers: X-Internal-Api-Key: <INTERNAL_API_KEY>
Content-Type: multipart/form-data  (campo "pdf")   # solo en éxito
```
- El middleware `internal.api` compara la cabecera con `config('services.internal_api.key')` usando
  `hash_equals`.
- Respuesta `{ok: true}`.
- **Desarrollo local**: en `docker-compose.yml` el worker usa
  `LARAVEL_BASE_URL=http://host.docker.internal:8000` + `extra_hosts: host.docker.internal:host-gateway`.
- **Producción**: `docker-stack.prod.yml` exige `LARAVEL_BASE_URL` (URL pública/interna de Laravel
  vía Coolify, p. ej. `https://api.tudominio.com`). `host.docker.internal` NO existe en el VPS.

### Seguridad de la API interna
- Clave compartida entre `.env` (Laravel) y el entorno del worker.
- No autentica sesión: solo la clave interna. **No exponerla**: la ruta `/api/internal/*` está detrás
  de autenticación por cabecera, pero la URL conviene no publicarla para el público general
  (puede quedar detrás de un reverse proxy con lista de IPs o un túnel privado si se prefiere).
- `INTERNAL_API_KEY` debe ser idéntica en Laravel y en los workers (generada con `openssl rand -hex 32`).

---

## 10. Sistema de Cola Redis

- **Redis 7**. En local: contenedor `certicheck-redis` (puerto 6379, volumen `redis-data`).
  En producción con Coolify: **Redis administrado por Coolify**, alcanzado por `REDIS_HOST`/
  `REDIS_PORT` desde Laravel y desde el stack Swarm.
- **Lista `certificate_jobs`** = fuente de verdad del trabajo pendiente.
  - Comandos útiles: `php artisan certificates:queue-status` (muestra `LLEN`), o
    `redis-cli llen certificate_jobs`.
- **Driver de caché** por defecto `database`; hay una conexión Redis "cache" en `config/database.php`
  (db 1) disponible si se cambia `CACHE_STORE=redis`.
- El **queue nativo de Laravel** (tablas `jobs/failed_jobs`) NO se usa para certificados; se queda
  únicamente como scaffolding.

### Configuración importante de Redis (Laravel ↔ worker)

- **Cliente (`REDIS_CLIENT`)**: el proyecto soporta `phpredis` y `predis` (`predis/predis` está en `composer.json`).
  - Usa `phpredis` solo si la extensión PHP `ext-redis` está instalada/cargada en el PHP que ejecuta Laravel.
  - En local en Windows (Laragon/XAMPP, etc.) si ves `Class "Redis" not found`, cambia a `REDIS_CLIENT=predis`.
- **Prefijo (`REDIS_PREFIX`)**: debe quedar **vacío** (`REDIS_PREFIX=`). Laravel, por defecto, antepone
  `Str::slug(APP_NAME).'-database-'` a las keys (ej. `certicheck-database-certificate_jobs`), pero el worker
  Python escucha la cola literal `certificate_jobs` (`QUEUE_NAME`). Si se deja prefijo, Laravel encola en una
  key y el worker escucha otra (los jobs “no llegan” al worker aunque sí estén en Redis).
- **Mismo Redis en ambos lados**: Laravel (`REDIS_HOST/PORT/PASSWORD/CLIENT`) y el worker (`REDIS_HOST/REDIS_PORT/QUEUE_NAME`)
  deben apuntar al mismo Redis y a la misma cola. Reinicia `php artisan serve` después de cambiar el `.env`.

### Comportamiento del worker
- `worker.py`: un proceso con `ThreadPoolExecutor(WORKER_POOL_SIZE)` de hilos; `BLPOP` con timeout;
  `BoundedSemaphore` local de slots en vuelo por réplica.
- Cada hilo procesa un job; la concurrencia **por sitio** se limita con el semáforo distribuido.
- **Reintentos**: si el scraping falla, el mensaje se **reencaola** hasta `MAX_REQUEUE_ATTEMPTS=3`
  (contador en el payload). Al agotarse, se reporta `failed` a Laravel.
- **Apagado ordenado**: al recibir `SIGTERM`, deja de tomar jobs, espera a los en curso hasta
  `SHUTDOWN_WAIT_SECONDS=60` y reencola los que quedaban para no perderlos; si se pasa el límite,
  `os._exit(1)`.

---

## 11. Almacenamiento de PDFs

- Los PDFs se guardan en el **disco por defecto** `config('filesystems.default')` (variable
  `FILESYSTEM_DISK`), que puede ser:
  - `local` → `storage/app/private/certificates/{consultation_request_id}/{archivo}.pdf`
    (la ruta real la devuelve `Storage`, nunca se hardcodea un path absoluto).
  - `s3` → bucket S3-compatible (MinIO, DigitalOcean Spaces, R2, AWS S3) con el driver
    `league/flysystem-aws-s3-v3`.
- **Nada de `Storage::disk('local')` hardcodeado**: tras el commit `7355844` todos los puntos usan
  `config('filesystems.default')`:
  - `Internal\CertificateRequestController@complete` → `$request->file('pdf')->store("certificates/{id}", config('filesystems.default'))`.
  - `LawyerStorageService::freeCertificates()` → borra con `Storage::disk(config('filesystems.default'))`.
  - `StorageController::fileSize()` → `Storage::disk(config('filesystems.default'))->size(...)`.
  - `ConsultationRequestController::downloadZip()` → lee el contenido con `$disk->get($pdf_path)`
    (funciona en S3; antes usaba `Storage::path()`, que solo existe en disco local).
- La descarga individual se hace con `Storage::download(...)` (compatible S3; los PDFs no son
  públicos, solo autenticados y autorizados).
- **Cuota por abogado** (`CERTIFICATE_STORAGE_LIMIT`, por defecto 500): `LawyerStorageService`
  cuenta certificados `success` con `pdf_path`, impide superar el límite y ofrece liberar los más
  antiguos (ordenados por `pdf_generated_at`) con confirmación previa en la UI.
  - `freeCertificates()` borra el archivo físico y nulifica `pdf_path/pdf_generated_at`.
  - `freeConsultation()` borra el directorio de la consulta.
- Los PDFs NO se generan en PHP: el worker genera/temporalmente los guarda en `automation/temp_certs/`
  y los **borra localmente tras subirlos** a Laravel.

> **Para usar S3 en la nube basta configuración**: `FILESYSTEM_DISK=s3` + `AWS_ACCESS_KEY_ID`,
> `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT` (para proveedores
> compatibles) y `AWS_USE_PATH_STYLE_ENDPOINT=true` (para MinIO/Spaces). El código ya es agnóstico
> al disco y hay tests que cubren `local` y `s3` (`CertificateStorageFlowTest`).

---

## 12. Autenticación, Roles y Seguridad

### Autenticación
- Breeze sobre guard `web`, sesión en DB (`sessions`), verificación de email obligatoria.
- Middlewares (alias en `bootstrap/app.php`):
  | Alias | Función |
  |---|---|
  | `role` | Spatie `RoleMiddleware` (`admin`, `abogado`) |
  | `single.session` | sesión única para abogados |
  | `terms.accepted` | obliga aceptar la versión vigente de términos |
  | `subscription.active` | obliga suscripción activa |
  | `force.password.change` | obliga cambio de clave inicial |
  | `internal.api` | valida `X-Internal-Api-Key` para el worker |

### Roles y permisos
- Spatie `roles`: `admin` y `abogado`. Seed en `RoleSeeder`.
- No hay "permissions" individuales ni Policies: la autorización es por rol + `abort_unless` inline +
  scope global `LawyerScope`.

### Otras medidas de seguridad
- Contraseñas hasheadas (bycrpt rounds 12), `hash_equals` para firmas/claves.
- Firma de webhook ePayco verificada con SHA-256.
- `Forbidden` para rutas no autorizadas; vista 419/403/500 personalizadas.
- `trustProxies(at: '*')` — requiere reverse proxy que entregue cabeceras `X-Forwarded-*`.
- En el contenedor: `expose_php=Off`, `server_tokens off`, bloqueo de dotfiles en nginx,
  `APP_DEBUG=false` en producción.

---

## 13. Sesión Única (Single Session)

Los abogados solo pueden tener **una sesión activa a la vez**:
- `users.current_session_id` se regenerea al iniciar sesión (`session()->getId()`).
- Si un segundo inició de sesión detecta una sesión existente (`current_session_id` + tabla `sessions`
  + `SESSION_LIFETIME`), el login normal devuelve un **`force_token` cifrado (TTL 3 min)** y la UI
  muestra un SweetAlert "Ya tienes una sesión activa" para aceptar el cambio de dispositivo.
- `AuthenticatedSessionController@forceLogin` valida el token, inicia sesión y actualiza
  `current_session_id`.
- `EnsureSingleSession` valida en cada request; si el id de sesión cambió, cierra la sesión y devuelve
  **401** (JSON) o aviso `session_closed_elsewhere`.
- El front hace **heartbeat** cada 5 s a `GET /session/heartbeat` y redirige a login si recibe 401.

---

## 14. Sistema de Suscripciones y Pagos

### Suscripciones
- Modelos `SubscriptionPlan` (período en meses, precio en **centavos de COP**), `Subscription`
  (vinculada al usuario y al plan).
- `User::hasActiveSubscription()`: `status=active` y `ends_at >= now`.
- Comando `subscriptions:notify-expiring` (diario 08:00) avisa por correo a quien termina en 3 días.
- Admin puede suspender, reactivar o cancelar suscripciones de abogados.

### Pagos (ePayco) con manejo de pagos pendientes / 3DS
Flujo completo para evitar doble cobro y cubrir la verificación de seguridad del banco (3DS):

1. **`checkout(plan)`** — Si el usuario ya tiene un pago **pendiente vigente** (scope
   `Payment::pendingVigente()`: `status=pending` y `created_at < 30 min`), **bloquea un nuevo pago**:
   responde `409` (JSON) o `back()->withErrors(...)` con el mensaje *"Ya tienes un pago en proceso.
   Te avisaremos por correo en cuanto se confirme."* Solo si no hay pendiente crea el `Payment`
   (`reference = CERTICHECK-{id}-{random}`, `status=pending`, `payment_provider=epayco`) y muestra
   el checkout de ePayco (`x_amount`, `x_currency_code=COP`).
2. **`return()`** — Al volver del checkout clasifica el estado inicial por query-params:
   - `Pendiente`/`Iniciada` → estado `pendingConfirmation` (3DS en curso: muestra aviso de que se
     avisará por correo y no hay que pagar de nuevo).
   - estados fallidos (`Rechazada`, `Fallida`, `Cancelada`, `Declined`, `Failed`) → `failed`.
   - resto → `checking` (sondeo).
3. **`status()`** — Devuelve `{active, payment_status}` si se pasa `?reference=...` (o solo
   `{active}`). El front (`paymentReturn`) sondea cada 3 s hasta 20 intentos y muestra
   `checking / confirmed / pendingConfirmation / failed / timedOut` en `subscription/return`.
4. **Webhook** `POST /api/webhooks/epayco` — Verifica firma (`EpaycoSignatureService`, SHA-256 de
   `cust_id_cliente^p_key^x_ref_payco^x_transaction_id^x_amount^x_currency_code` con `hash_equals`),
   mapea `x_transaction_state` (`Aceptada→approved`, `Pendiente/Iniciada→pending`,
   `Rechazada→declined`, `Fallida/Retenida→error`, `Reversada→voided`), actualiza el `Payment` y
   **solo en la transición `no-approved → approved`** activa/extiende la suscripción
   (`ends_at += duration_months` o crea una nueva) y envía la notificación **`PaymentConfirmed`**
   (correo "¡Pago confirmado!"). Evita doble cobro: si el pago ya estaba `approved`, no reactiva.
5. **`payments:expire-pending`** (nuevo, `app/Console/Commands/ExpirePendingPayments.php`) — Marca
   como `declined` los pagos `pending` con más de 30 minutos sin confirmar, registrando en
   `raw_payload` `expired_automatically_at` y `expired_automatically_reason`. Se programa
   **cada 10 minutos**.
6. **`subscription/show`** — Si hay `pendingPayment`, muestra un banner ("Ya tienes un pago en
   proceso desde ... — te avisaremos por correo") con botón **"Comprobar estado"** (consume
   `subscription.status?reference=`) y **deshabilita los botones de pago** de los planes.

> Nota: existe la columna `wompi_transaction_id` y documentación vieja de Wompi, pero el código
> activo de pago es **ePayco**. `payment_provider` queda en `epayco`.

---

## 15. Scrapers de Sitios Gubernamentales

Cada portal tiene su propio módulo en `automation/sites/` con estrategia específica:

| Archivo | Portal | Estrategia |
|---|---|---|
| `rnmc.py` | RNMC / Policía Nacional | Sin CAPTCHA; formulario → `page.pdf(path, format="A4", print_background=True)`; espera de resolución con **timeout de 60 s** (aumentado por lentitud real del portal) |
| `policia_judicial.py` | Policía Judicial (DIJIN) | Acepta términos y condiciones + reCAPTCHA v2 → `page.pdf()` |
| `contraloria.py` | Contraloría General | reCAPTCHA v2 → `page.expect_download()` + `download.save_as(pdf)` |
| `contraloria_juridica.py` | Contraloría General (persona jurídica / NIT) | Normaliza el NIT a 10 dígitos → reCAPTCHA v2 → `page.expect_download()` + `download.save_as(pdf)` |
| `procuraduria.py` | Procuraduría | Formulario en iframes + **preguntas de verificación** (hasta 8) + descarga multi-estrategia (evento de descarga, o respuesta con `content-type: application/pdf` escrita a disco) |

### Procuraduría — poll activo post-export (commit `054ce79`)
En vez de un único timeout ciego sobre el overlay "Consultando...", tras pulsar `#btnExportar`
se llama a `_esperar_resultado_post_export(frame, page, timeout_total=90)` que **pollea cada ~700 ms**
hasta 90 s buscando dos posibles resoluciones:
1. El frame `verpdf` con su botón de descarga (`#btnDescargar` / enlace 'aquí') → éxito.
2. Un mensaje de validación en `#ValidationSummary1` → **error explícito** (`status=failed` con el
   texto del portal).
Si se agota el tiempo sin ninguna resolución (portal lento o caído), guarda un
`screenshot de debug` (`pgn_debug_{doc}_{ts}.png`) en `temp_certs` y devuelve `failed` con mensaje
descriptivo. Además la navegación inicial usa `goto(timeout=60000, wait_until="domcontentloaded")`
y `networkidle(timeout=60000)`.

### `pgn_resolver.py` (Procuraduría)
Resuelve las preguntas de verificación de forma programática:
- operaciones aritméticas;
- capital de departamento (mapa propio);
- primera letra del nombre;
- N-dígitos del documento (regex + mapa conocido).

### RNMC
El dato `issuance_date` (fecha de expedición) solo se solicita para cédula de ciudadanía **CC** y es
necesario en RNMC. El timeout de espera de resultado ("MEDIDAS CORRECTIVAS" / "NO TIENE") pasó de
**25 s a 60 s** (commit `90ef386`).

---

## 16. Resolución de CAPTCHA y Anti-Detección

- **`captcha_solver.py`**: reCAPTCHA **v2** con **CapSolver** como proveedor primario y
  **2Captcha** como respaldo. Claves en `automation/.env` (o variables de entorno del stack Swarm:
  `CAPSOLVER_API_KEY`, `TWOCAPTCHA_API_KEY`; vacías = proveedor omitido).
- **`sites/__init__.py` (`crear_context_stealthed`)**: contexto Playwright con `playwright-stealth`,
  cabeceras realistas y **fix del leak `Sec-CH-UA: "HeadlessChrome"`** mediante intercepción de
  rutas (el portal detectaría el headless por esa cabecera).
- Estas medidas hacen que el scraping funcione contra portales con protección anti-bot.

---

## 17. Semáforo Distribuido y Concurrencia

- **Problema**: N réplicas de workers compiten por scrapear el mismo portal; hay que limitar la
  concurrencia **global** para no saturar/que te bloqueen.
- **Solución**: `automation/redis_semaphore.py` implementa un semáforo distribuido con Redis:
  - `SET` de claves de permiso por sitio + **lease** (caducidad 180 s) para tolerar caídas;
  - scripts **Lua atómicos** para adquirir/liberar sin carreras;
  - hilo de **heartbeat** que renueva leases (crash-safe: si un worker muere, el permiso expira).
- **Límites por sitio** (env):
  | Sitio | Default |
  |---|---|
  | `rnmc` | 4 |
  | `contraloria` | 2 |
  | `comptroller_legal` | 2 |
  | `judicial_police` | 2 |
  | `attorney_general` | 1 |
- **`WORKER_POOL_SIZE`** limita jobs simultáneos por réplica (10). Los semáforos `MAX_CONCURRENCY_*`
  son GLOBALES entre réplicas en el stack Swarm (en `docker-compose` local con `--scale` son por
  réplica). Adquirir permiso expira a los 600 s.
- En Swarm, con semáforo distribuido, se puede escalar réplicas con seguridad (el límite agregado
  por sitio se mantiene).
- Tests: `test_redis_semaphore.py`, `test_worker.py` (pytest).

---

## 18. Autoescalado (Docker Swarm)

Hay **dos stacks** distintos (no confundir):

### `docker-stack.yml` — entorno de prueba
- Incluye servicio `redis` **dentro** del stack (red overlay), `worker` y `autoscaler`.
- `DRY_RUN=true`: no toca portales reales. `MAX_REPLICAS=8`, recursos por réplica 2 CPU / 4 GB.
- Sirve para validar colas/semáforos/límites. **No es producción.**

### `docker-stack.prod.yml` — PRODUCCIÓN (commit `7355844`)
- **Solo `worker` + `autoscaler`**. **Ya NO define Redis**: lo administra Coolify y ambos servicios
  lo alcanzan por `REDIS_HOST`/`REDIS_PORT` (obligatorios: `"${REDIS_HOST:?Debe definirse ...}"`,
  falla el deploy si faltan → *fail fast*).
- **`LARAVEL_BASE_URL` e `INTERNAL_API_KEY` también obligatorios** (URL por la que el worker alcanza
  Laravel vía Coolify — jamás `host.docker.internal`).
- **`CAPSOLVER_API_KEY`/`TWOCAPTCHA_API_KEY`** opcionales (vacías = omitir ese solucionador).
- **`DRY_RUN` va FIJADO en `"false"` como literal** (no interpolado): el worker de producción
  SIEMPRE toca los portales; ningún `.env` ni secret puede volver a activar DRY_RUN por accidente.
- **Recursos acotados al VPS compartido** (p. ej. Hetzner CPX31: 4 vCPU / 8 GB RAM que comparte con
  Laravel + MySQL vía Coolify): por réplica **límite 2G / 1.0 CPU**, reserva 512M / 0.25 CPU,
  `replicas: 2`, `stop_grace_period: 120s`, `update_config start-first`.
- **Autoescalador**: mismo Redis de Coolify; **`MAX_REPLICAS: 2`** (alineado con presupuesto de RAM,
  no subir sin recalcular); `MIN_REPLICAS: 1`; `WORKER_SERVICE_NAME: "certicheck_worker"`.

Política de escalado (ambos stacks):
| Umbral | Acción |
|---|---|
| cola > `SCALE_UP_THRESHOLD` (10) por `SCALE_UP_STABLE_CYCLES` (2) ciclos | subir `REPLICAS_STEP_UP` (1) |
| cola < `SCALE_DOWN_THRESHOLD` (1) por `SCALE_DOWN_STABLE_CYCLES` (4) ciclos | bajar `REPLICAS_STEP_DOWN` (1), min 1 |
| tras una acción | cooldown `SCALE_COOLDOWN_SECONDS` (60 s) |

> **Seguridad**: el autoescalador monta `/var/run/docker.sock:ro` → acceso equivalente a root sobre
> el engine. Tratar como credencial privilegiada. Solo desplegarlo en el Swarm que se quiere escalar
> y jamás exponerlo a redes externas. El `docker-compose.override.yml` (DRY_RUN) es SOLO desarrollo y
> `docker stack deploy` lo ignora por diseño.

---

## 19. Comandos Artisan, Schedule y Monitoreo

| Comando | Descripción |
|---|---|
| `admin:create` | Crea admin con clave temporal (14 chars, `must_change_password=true`) |
| `certificates:queue-status` | Muestra `LLEN certificate_jobs` en Redis |
| `certificates:stats` | Tabla CLI con count/avg/min/max de `duration_seconds` por sitio |
| `subscriptions:notify-expiring` | Notifica suscripciones que expiran en 3 días (programado 08:00) |
| `payments:expire-pending` | Declina pagos `pending` de más de 30 min sin confirmar (programado c/10 min) |

Schedule (`routes/console.php`):
```php
Schedule::command('subscriptions:notify-expiring')->dailyAt('08:00');
Schedule::command('payments:expire-pending')->everyTenMinutes();
```

> En producción el schedule lo ejecuta el **loop de `schedule.sh` dentro del contenedor** de Laravel
> (supervisord) cada 60 s (`php artisan schedule:run`). También puede correr vía cron
> `* * * * * php artisan schedule:run` (ver §23).

Rutas internas útiles: `GET /up` (healthcheck Laravel → lo usa Coolify), `GET /api/user` (sanctum).

---

## 20. Dockerización (Imágenes y Contenedores)

### Imagen Laravel (`Dockerfile` raíz, multi-stage)
| Stage | Imagen base | Qué hace |
|---|---|---|
| `vendor` | `composer:2` | `composer install --no-dev --no-scripts` + `composer dump-autoload --classmap-authoritative` |
| `assets` | `node:22-alpine` | `npm ci` + `npm run build` → `public/build` |
| `runtime` | `php:8.5-fpm-alpine` | `nginx`, `supervisor`, `libzip/zlib`, extensiones **`pdo_mysql`** y **`zip`** (opcache ya compilada); copia vendor + build; copia configs de `docker/`; crea dirs de storage con permisos `www-data`; `php artisan package:discover`; `EXPOSE 80`; `ENTRYPOINT entrypoint.sh`; `STOPSIGNAL SIGTERM` |

**`docker/entrypoint.sh`** (en orden, `set -eu`):
1. `php artisan config:cache`
2. `php artisan route:cache`
3. `php artisan storage:link`
4. `php artisan migrate --force` **solo si `RUN_MIGRATIONS=true`** (default `false`: el deploy
   controla las migraciones explícitamente)
5. `exec supervisord -c /etc/supervisord.conf -n`

**`docker/supervisord.conf`** — proceso principal; árbol con tres programas (logs a stdout):
- `php-fpm` (`php-fpm -F`)
- `nginx` (`nginx -g "daemon off;"`)
- `scheduler` (`schedule.sh` como `www-data`: loop de `php artisan schedule:run` cada 60 s)

**`docker/nginx.conf`** — `client_max_body_size 20M` (subida multipart del worker); bloque
`location / { try_files $uri /index.php?$query_string; }` — **omite intencionalmente `$uri/`** para
que nginx no intente servir el índice de directorios/symlinks: este era el origen del
**403 en `/storage`** (fix del commit `d8b76e9`, colisión con el symlink de `storage:link`).
PHP vía fastcgi a `127.0.0.1:9000`; bloquea dotfiles (excepto `/.well-known`).

**`docker/php.ini`** — `memory_limit=256M`, `max_execution_time=120`, `expose_php=Off`,
`upload_max_filesize=20M`, `post_max_size=21M`, OPcache activado (`validate_timestamps=0`).

**`docker/php-fpm-pool.conf`** — pool `www` escuchando en TCP `127.0.0.1:9000`,
**`clear_env=no`** (php-fpm conserva las env del contenedor para que Laravel lea `config(...)`
al hacer `config:cache`), `pm=dynamic` (`max_children=20`), logs a stdout.

**`.dockerignore`** raíz — excluye `.env`, `vendor`, `node_modules`, `public/build`, `tests`,
`automation`, `storage/*` (de runtime), docs y los compose/stacks; **`!.env.example`** se mantiene.

### Imagen worker (`automation/Dockerfile`)
- Base `mcr.microsoft.com/playwright/python:v1.53.0-noble` (Chromium + dependencias incluidas).
- `pip install -r requirements.txt`; `ENV WORKER_POOL_SIZE=10`; `STOPSIGNAL SIGTERM`;
  `CMD ["python", "worker.py"]`.
- `automation/.dockerignore` excluye `venv/`, `temp_certs/`, `.env`, cachés.

### Imagen autoscaler (`automation/Dockerfile.autoscaler`)
- Base `python:3.13-alpine`; solo `redis` + `docker` SDK; `CMD ["python", "autoscaler.py"]`.

### Imagen Redis
- `redis:7-alpine` (local en `docker-compose.yml`; en Swarm de pruebas dentro del stack).

---

## 21. Frontend y UI

### Vistas (resumen)
| Grupo | Vistas |
|---|---|
| Login/registro | Breeze + SweetAlert de sesión activa, fuerza de cambio de clave, reset, verificación |
| Dashboard abogado | `dashboard` → en realidad la ruta `/dashboard` apunta a `consultation-requests.create` |
| Consultas | `create` (form + conflictos de almacenamiento 409), `show` (progreso 3 s), `index` (historial + polling 5 s) |
| Almacenamiento | `index` (vista agrupada/individual, borrado masivo) + modal `manage-modal` reutilizable |
| Suscripción | `show` (planes + banner de pago en proceso + "Comprobar estado"), `checkout` (ePayco), `return` (estados checking/confirmed/pendingConfirmation/failed/timedOut), `manage` |
| Reportes | `create` (abogado), `index/show` (admin con resolución) |
| Admin | dashboard KPIs + gráfico CSS por sitio, abogados, planes, pagos |
| Landing | `landing` (hero animado + **sección Contáctanos** con teléfono `+57 3135997282` y correo `certicheck@certicheck.site`), términos, política de datos |
| Errores | 403/404/419/500 |

### JS y componentes Alpine
- `resources/js/app.js`: arranca Alpine y define `Alpine.data('manageStorageModal')` + helpers globales
  `swalConfirm`, `swalSuccess`, `certicheckSiteLabel`, `certicheckStorageConflict`, `certicheckConfirmFree`.
- Componentes inline en Blade: `consultationForm`, `consultationProgress`, `historyPoller`,
  `storageBulk`, `paymentReturn`, `pendingPaymentStatus`, `sessionWatcher`,
  `Alpine.store('confirm')` (confirm-modal).
- **Patrón clave**: conflictos de cuota de almacenamiento se devuelven como **409 JSON**
  `{needs_confirmation, to_delete:[...]}` y se resuelven con el modal de gestión de almacenamiento.
- **Pagos 3DS**: `paymentReturn` sondea `subscription.status?reference=...` cada 3 s (20 intentos);
  `pendingPaymentStatus` (en `subscription/show`) consulta el estado bajo demanda.

### Identidad visual
- Paleta Tailwind personalizada: `ink #16324F`, `brass #B08D57`, `surface #F7F8FA`,
  `carbon #1F2429`, `rust #B54B3F`.
- Tipografías: Inter (sans), Source Serif 4 (serif), IBM Plex Mono (mono), vía fonts.bunny.net.
- SweetAlert2 y ePayco checkout vía CDN (el bundle de Vite solo incluye Alpine).

---

## 22. Testing

### Laravel (Pest 4)
```
php artisan test --compact
php artisan test --compact --filter=NombredelTest
```
- `tests/Feature/`: Admin (3), Auth (7), Console (2+**1 ExpirePendingPayments**) +
  ConsultationRequests (2) + 13 tests sueltos + **nuevos**:
  - `CertificateStorageFlowTest.php` — flujo completo (reporte interno → download → ZIP → borrado)
    **parametrizado por disco** con dataset `['local', 's3']` (usa `Storage::fake`).
  - `LandingPageTest.php` — sección Contáctanos (teléfono/correo y enlaces `tel:`/`mailto:`).
  - `Console/ExpirePendingPaymentsTest.php` — expiración de pagos > 30 min (preserva payload).
  - `PendingPaymentFlowTest.php` — flujo de pago pendiente/3DS, bloqueo de doble pago y activación.
  - `ConsultationRequests/PersonaJuridicaTest.php` — persona jurídica/NIT: payload encolado,
    validación (NIT de 10 dígitos, razón social, sitios permitidos), descarga/ZIP, vistas y error 422 JSON.
- `tests/Unit/`: Example, LawyerStorageService.
- `tests/Concerns/RefreshDatabaseWithRoles.php`: helper que refresca DB y siembra roles.
- `phpunit.xml`: SQLite en memoria, `QUEUE_CONNECTION=sync`, mail array, caché array.

### Python (pytest, requiere `requirements-dev.txt`)
```
python -m pytest test_worker.py -v
python -m pytest test_redis_semaphore.py -v
python -m pytest test_autoscaler.py -v
python -m pytest test_pgn_resolver.py -v
python -m pytest test_comptroller_legal.py -v
```

### Validación de la imagen worker
```
docker run --rm certificados-worker python smoke_test.py   # confirma Chromium en el contenedor
```

---

## 23. Guía de Despliegue en la Nube (VPS + Coolify)

### 23.1 Arquitectura objetivo

```
                       Internet
                          │ 443/TLS
                  ┌───────▼────────┐
                  │  Coolify (panel│
                  │  self-hosted)  │  deploy de Laravel + MySQL + Redis
                  └───────┬────────┘
                          │
        ┌─────────────────┼──────────────────────────────┐
        │                 │                              │
  ┌─────▼──────┐   ┌──────▼───────┐            ┌─────────▼──────────┐
  │ Laravel    │   │ MySQL        │            │ REDIS (adm. por    │
  │ contenedor │   │ (adm. o VM)  │            │ Coolify o Docker)  │
  │ php+nginx+ │   └──────────────┘            └─────────┬──────────┘
  │ supervisord│                                       │ certificate_jobs
  └─────┬──────┘                                       │
        └──────────► rpush certs ◄─────────── cola ─────┘
                           │ BLPOP
                       ┌───▼───────────────┐
                       │  Docker Swarm      │  docker-stack.prod.yml
                       │  worker (×N)       │  + autoscaler
                       │  autoscaler        │  (solo estas dos piezas)
                       └───────────────────┘
                        (mismo VPS que Coolify)
```

- **Coolify** construye y despliega **Laravel desde el `Dockerfile` raíz** (sin buildpack Nixpacks):
  el contenedor ya trae PHP-FPM + nginx + supervisord + scheduler.
- **MySQL y Redis** los administra Coolify (recursos del mismo proyecto); Laravel se conecta por sus
  hostnames internos.
- El **stack Swarm** (`docker-stack.prod.yml`) solo aporta **worker + autoescalador** sobre el
  **mismo VPS**, usando el **mismo Redis de Coolify** y reportando a la **URL de Laravel vía Coolify**.
- El **VPS recomendado** en el repo: **Hetzner CPX31 ≈ 4 vCPU / 8 GB RAM** (Laravel + MySQL + worker
  conviven; por eso `MAX_REPLICAS=2` con 2G/1 CPU por réplica).

### 23.2 Paso 1 — Preparar el VPS (como root)

```bash
# Ubuntu/Debian (o el SO de tu proveedor)
apt update && apt upgrade -y
apt install -y curl git docker.io docker-compose-plugin
systemctl enable --now docker

# Inicializar Docker Swarm (necesario para docker-stack.prod.yml)
docker swarm init
```

Instala **Coolify** (panel self-hosted) siguiendo la documentación oficial; se despliega como un
contenedor en el mismo host.

### 23.3 Paso 2 — Crear los recursos en Coolify

1. **Nueva aplicación → Dockerfile**: apunta al repo `https://github.com/EduardoGutierrezDizeo/certificados.git`,
   base directory `/`, build pack **Dockerfile**. Coolify construye la imagen multi-stage y publica
   el puerto 80 con TLS/HTTPS y dominio (p. ej. `certicheck.tudominio.com`).
   - Variables de entorno: las del §23.6.
   - `RUN_MIGRATIONS=true` en el **primer** despliegue (o ejecuta `migrate` manual); luego ponlo en
     `false` para que el arranque solo haga `config:cache` + `route:cache` + `storage:link`.
2. **Recurso MySQL** (o externo): anota host/port/db/user/pass para el `.env`.
3. **Recurso Redis**: anota su **hostname interno** (p. ej. `redis`) y puerto para pasárselos al
   stack Swarm. Laravel usa el mismo para `Redis::rpush`.

### 23.4 Paso 3 — Construir las imágenes del worker y del autoescalador

```bash
cd certificados
docker build -t certificados-worker:latest automation/
docker build -t certificados-autoscaler:latest -f automation/Dockerfile.autoscaler automation/
# Opcional: validar Chromium dentro del contenedor
docker run --rm certificados-worker python smoke_test.py
```

### 23.5 Paso 4 — Desplegar el stack Swarm de producción

`docker-stack.prod.yml` NO depende de `host.docker.internal`, NO define Redis propio y fija
`DRY_RUN=false`. Las variables obligatorias fallan el deploy si faltan.

```bash
export REDIS_HOST="<hostname-interno-redis-coolify>"   # p. ej. redis
export REDIS_PORT="6379"
export LARAVEL_BASE_URL="https://certicheck.tudominio.com"
export INTERNAL_API_KEY="$(openssl rand -hex 32)"       # mismo valor que en Laravel (.env)
export CAPSOLVER_API_KEY="..."
export TWOCAPTCHA_API_KEY="..."

docker stack deploy -c docker-stack.prod.yml certicheck

# Verificar
docker service ls
docker service logs -f certicheck_worker
docker service logs -f certicheck_autoscaler
```

El autoescalador ajusta él mismo `certicheck_worker` entre 1 y 2 réplicas según `LLEN certificate_jobs`;
**no lo escales a mano.**

### 23.6 Paso 5 — Variables de entorno de producción (Laravel `.env`)

```ini
APP_NAME="CertiCheck"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://certicheck.tudominio.com        # con TLS (lo termina Coolify)

APP_LOCALE=es
APP_FALLBACK_LOCALE=es
APP_FAKER_LOCALE=es_CO
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=<hostname-mysql-coolify>                # interno de Coolify
DB_PORT=3306
DB_DATABASE=certificados
DB_USERNAME=certificados
DB_PASSWORD=<secreto>

SESSION_DRIVER=database
SESSION_LIFETIME=120

# Storage de PDFs: local o S3-compatible
FILESYSTEM_DISK=local                           # o "s3"
CERTIFICATE_STORAGE_LIMIT=500

QUEUE_CONNECTION=database                       # (los certificados usan Redis, no la cola nativa)
CACHE_STORE=database

# Redis: usa "phpredis" si la extensión ext-redis está instalada; si no, "predis".
REDIS_CLIENT=phpredis
REDIS_HOST=<hostname-interno-redis-coolify>
REDIS_PASSWORD=<si aplica>
REDIS_PORT=6379
# Debe quedar vacío para que Laravel y el worker usen la misma key "certificate_jobs".
REDIS_PREFIX=

MAIL_MAILER=smtp                                # o ses/resend/postmark
MAIL_HOST=smtp.tu-proveedor.com
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=certicheck@tudominio.com
MAIL_FROM_NAME="${APP_NAME}"

# S3-compatible (solo si FILESYSTEM_DISK=s3)
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=certificados
AWS_ENDPOINT=https://<endpoint.minio|spaces|r2>   # para proveedores S3-compatibles
AWS_USE_PATH_STYLE_ENDPOINT=true                   # típico en MinIO/Spaces
# AWS_URL=

# --- Pagos ePayco ---
EPAYCO_PUBLIC_KEY=...
EPAYCO_PRIVATE_KEY=...
EPAYCO_CUST_ID_CLIENTE=...
EPAYCO_P_KEY=...
EPAYCO_TEST_MODE=false                             # ← apagar modo test en producción

# --- Comunicación con el worker (DEBE coincidir con el stack Swarm) ---
INTERNAL_API_KEY=<misma clave: openssl rand -hex 32>
```

> El `entrypoint.sh` hace `config:cache`, así que los cambios de `.env` en Coolify requieren
> **redeploy** para refrescar config. Las migraciones corren con `RUN_MIGRATIONS=true` (primer
> deploy) o manualmente con `php artisan migrate --force`.

### 23.7 Paso 6 — Migraciones, roles y primer admin

```bash
# Dentro del contenedor de Laravel (o con RUN_MIGRATIONS=true en primer deploy):
php artisan migrate --force
php artisan db:seed --force       # DatabaseSeeder → RoleSeeder (roles admin/abogado)
php artisan admin:create          # crea el primer admin (clave temporal, must_change_password)
```

> ⚠️ `DatabaseSeeder` además crea un usuario `test@example.com`. Para producción es mejor sembrar
> solo los roles (`php artisan db:seed --class=RoleSeeder`) y crear admins con `admin:create`.

### 23.8 Paso 7 — Scheduler

En el contenedor de Laravel **no hace falta cron**: supervisord corre `docker/schedule.sh`, que
ejecuta `php artisan schedule:run` cada 60 s (tareas: notificaciones a las 08:00 y expiración de
pagos cada 10 min). Si prefieres correr Laravel fuera del contenedor:

```bash
crontab -e
# * * * * * cd /var/www/app && php artisan schedule:run >> /dev/null 2>&1
```

### 23.9 Paso 8 — Persistencia y copias de seguridad

- **PDFs locales**: montar `storage/app/private` en volumen persistente (no borrar al redeploy).
  Con `FILESYSTEM_DISK=s3` los PDFs viven en el bucket (sin volumen).
- **MySQL**: backups periódicos (`mysqldump`) o snapshots del servicio administrado.
- **Redis**: en vuelo; si quieres tolerancia a reinicios, actívala en el recurso administrado.
- Un PDF "pagado" es un certificado oficial: respáldalo junto con la BD.

### 23.10 Paso 9 — Seguridad adicional en producción

- `APP_DEBUG=false`, `APP_KEY` única, `INTERNAL_API_KEY` idéntica en ambos lados y nunca en repos.
- Registrar el webhook de ePayco con la URL pública `https://api.tudominio.com/api/webhooks/epayco`
  en el panel de ePayco (confirmación de pago) y `.../subscribe/return` como URL de retorno.
- Restringir por IP/red `/api/internal/*` si es posible; la barrera real es `INTERNAL_API_KEY`.
- No montar `docker.sock` salvo en el Swarm correcto (autoscaler) y mantenerlo fuera de redes externas.
- `MAX_CONCURRENCY_*` conservadores para no saturar portales gubernamentales (p. ej.
  rnmc 2, contraloria 1, judicial_police 1, procuraduria 1 si hay duda).
- Monitorear: `docker service ls`, `docker service logs -f certicheck_worker`,
  `php artisan certificates:queue-status`, logs de Laravel en el contenedor, health `GET /up`.
- Email real (SMTP/SES/Resend) para verificación, reset, avisos de suscripción y pago confirmado.

---

## 24. Comandos de Desarrollo (Referencia Rápida)

```bash
# Proyecto (ver README de automation y COMANDOS.txt):
composer run dev            # artisan serve + queue:listen + vite (concurrently)

# Solo piezas:
php artisan serve
npm run dev                 # Vite (o npm run build para producción)

# Redis local
docker compose up -d redis            # contenedor certicheck-redis

# Stack completo local (usa el override de pruebas DRY_RUN=true)
docker compose up -d --scale worker=2

# Worker local (Python, requiere Redis local + Laravel en 127.0.0.1:8000)
pip install -r requirements-dev.txt
.\start_worker_safe.ps1               # Windows: verifica duplicados (NO existe en Linux)
python worker.py                       # alternativo (portable a Linux)

# Imágenes
docker build -t certificados-worker:latest automation/
docker build -t certificados-autoscaler:latest -f automation/Dockerfile.autoscaler automation/
docker run --rm certificados-worker python smoke_test.py

# Swarm de producción
export REDIS_HOST=... LARAVEL_BASE_URL=... INTERNAL_API_KEY=...
docker stack deploy -c docker-stack.prod.yml certicheck

# Artisan útiles
php artisan admin:create
php artisan certificates:queue-status
php artisan certificates:stats
php artisan payments:expire-pending
php artisan test --compact
```

---

## 25. Checklist de Producción

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` generada, `APP_URL` con HTTPS.
- [ ] Laravel desplegado vía Coolify con el **Dockerfile raíz** (php-fpm+nginx+supervisord).
- [ ] MySQL y Redis administrados por Coolify y accesibles por sus hostnames internos.
- [ ] Migraciones corridas (`RUN_MIGRATIONS=true` o manual) y roles sembrados; existe ≥ 1 admin.
- [ ] `INTERNAL_API_KEY` generada e **idéntica** en `.env` de Laravel y en el stack (`docker-stack.prod.yml`).
- [ ] `REDIS_HOST`/`REDIS_PORT` apuntando al Redis de Coolify en **Laravel y en el stack**.
- [ ] `LARAVEL_BASE_URL` = URL pública/interna de Laravel vía Coolify (NO `host.docker.internal`).
- [ ] Worker con `DRY_RUN` quedando en `false` (fijado en `docker-stack.prod.yml`).
- [ ] `EPAYCO_TEST_MODE=false` y claves de producción; webhook `return` configurados.
- [ ] Claves **CapSolver/2Captcha** configuradas (o proveedores omitidos si vacías).
- [ ] `MAX_CONCURRENCY_*` y `WORKER_POOL_SIZE` ajustados al VPS; Swarm con recursos acotados.
- [ ] Scheduler corriendo (loop de supervisord en el contenedor) — `schedule:run` cada minuto.
- [ ] Storage: `FILESYSTEM_DISK=local` con volumen persistente, **o** `s3` con bucket y credenciales.
- [ ] Backups programados (MySQL + PDFs).
- [ ] TLS activo (lo termina Coolify) y `X-Forwarded-Proto` entregado (`trustProxies` ya está).
- [ ] `npm run build` incluido en la imagen (stage `assets`) — el bundle existe en `public/build`.
- [ ] Test E2E manual: elegir plan → pagar (ePayco test→producción, incl. un pago 3DS) → crear una
      consulta → verificar que el worker descarga el PDF y que el ZIP/descarga funcionan.
- [ ] Rutas `/api/internal/*` no expuestas públicamente sin la clave.
- [ ] Autoescalador montando `docker.sock` solo en el Swarm correcto, sin redes externas.

---

*Documento generado a partir del código fuente del repositorio. Si algo cambia en el código,
actualiza este documento.*