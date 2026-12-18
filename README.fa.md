<div dir="rtl">

<p align="center">
  <a href="README.md">English</a> · <strong>فارسی</strong>
</p>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/banner-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="docs/assets/banner-light.svg">
    <img src="docs/assets/banner-light.svg" alt="Better Tinker — محیط تعاملی اجرای کد PHP و Laravel" width="100%">
  </picture>
</p>

<p align="center">کد PHP و Laravel را به صورت محلی یا داخل Docker اجرا کنید و نتیجه را هم‌زمان کنار کد ببینید.</p>

<p align="center">
  <a href="https://github.com/codingwithsaeed/better-tinker/actions/workflows/ci.yml"><img src="https://github.com/codingwithsaeed/better-tinker/actions/workflows/ci.yml/badge.svg" alt="CI status"></a>
  <img src="https://img.shields.io/badge/PHP-8.1%2B-6366f1" alt="PHP 8.1+">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-38bdf8" alt="MIT License"></a>
  <img src="https://img.shields.io/badge/Zero-Dependencies-10b981" alt="Zero Dependencies">
</p>

کد PHP یا Eloquent بنویسید، ساختار درختی خروجی را بررسی کنید، مقدار متغیرها را با کامنت جادویی (`//?`) در همان خط ببینید، کوئری‌های SQL را همراه با تشخیص `N+1` پروفایل کنید و تغییرات دیتابیس را در امنیت کامل داخل تراکنش Rollback خودکار تست کنید — بدون اینکه هیچ پکیجی داخل پروژه لاراولی شما نصب شود.

## ویژگی‌های کلیدی

- **بدون دستکاری پروژه (Zero Project Pollution)**: از طریق اجرای ایزوله با `STDIN` به هر پروژه Laravel یا PHP محلی (یا کانتینر Docker در حال اجرا) متصل می‌شود؛ هیچ پکیج Composer یا فایل موقتی به پروژه شما اضافه نمی‌شود.
- **موتور اجرای دوگانه (Local + Docker)**:
  - **درایور محلی (Local Driver)**: باینری‌های PHP روی سیستم (Homebrew، Herd و System PHP) را به صورت خودکار پیدا کرده و `vendor/autoload.php` و `bootstrap/app.php` را بوت می‌کند.
  - **درایور Docker**: مستقیماً داخل کانتینرهای در حال اجرا از طریق `docker exec -i` کد را اجرا می‌کند.
  - **آماده اجرا به صورت Sidecar**: همراه با فایل‌های `Dockerfile`، `docker-compose.yml` و `docker-compose.sidecar.yml` برای اجرا در کنار استک Docker لاراول شما.
- **معماری سریع و کش‌شده**: کش هوشمند برای کشف باینری PHP و کانتینرهای Docker، کش اینتروسپکشن بر اساس اثرانگشت فایل‌های پروژه با قفل تک‌پروازه (Single-flight)، ارائه `/api/symbols` و فایل‌های استاتیک با `ETag`/`304` و gzip، اندیس‌گذاری کش‌شده برای تکمیل کد Monaco و اجرای سرور PHP داخلی با چند ورکر موازی.
- **کامنت‌های جادویی در خط (`//?`)**: کافی است در انتهای هر خط `//?` بنویسید تا مقدار میانی عبارت یا تعداد دفعات اجرا در حلقه، بلافاصله در کنار همان خط نمایش داده شود.
- **ویرایشگر Monaco صددرصد آفلاین**: استفاده از Monaco Editor نسخه `v0.52.2` به صورت داخلی با گرامر اختصاصی PHP (از جمله رنگی‌سازی متغیرها داخل رشته‌های `"`), تم‌های Dark و Light با سبک Islands و بدون هیچ وابستگی به CDN.
- **IntelliSense هوشمند برای PHP و Laravel**:
  - تشخیص زنده نوع متغیرهای `$variable` (`Model`، `Builder`، `Collection`، `Carbon`، `Enum` و سرویس‌های `App\*`).
  - تکمیل خودکار برای `Model::`، `Enum::`، `Facade::` و متدهای زنجیره‌ای روی `$model->`.
  - تکمیل خودکار رشته‌ها داخل `where('...')` (ستون‌های جدول)، `with('...')` (روابط و روابط تودرتو)، `DB::table('...')` (جدول‌ها)، `config('...')` و `route('...')`.
  - افزودن خودکار `use` در بالای فایل برای کلاس‌ها و Enumهای پروژه.
- **کنترل کامل اجرا**: اجرای بخش انتخاب‌شده همراه با `use`های بالای فایل، اجرای زنده هنگام تایپ (**Live**) یا توقف فوری اجرای در حال انجام با دکمه **Stop** از طریق `POST /api/cancel`.
- **بررسی پیشرفته خروجی (Result Inspector)**: جستجو در کلیدها و مقادیر خروجی و dumpها، تغییر نمایش Collectionها و آرایه‌های لیستی به حالت **Table** (شامل روابط بارگذاری‌شده Eloquent)، کپی خروجی به صورت JSON و خروجی CSV از داده‌های جدولی.
- **نمایش اطلاعات روی هاور و بروزرسانی اسکیما**: با نگه‌داشتن موس روی مدل‌ها، Enumها و توابع PHP جزئیات آن‌ها را ببینید و پس از تغییر کد پروژه، از تب **Models** با دکمه **Refresh** ساختار را بروزرسانی کنید.
- **پروفایلر SQL و تشخیص N+1**: ثبت تمام کوئری‌های اجراشده همراه با جایگذاری پارامترها، زمان اجرا بر حسب میلی‌ثانیه و هشدار کوئری‌های تکراری؛ با فیلتر بر اساس متن SQL، حالت **Duplicate** یا **Slow >50ms**.
- **سندباکس امن تراکنش (`Rollback`)**: تمام اجراها داخل `DB::beginTransaction()` قرار می‌گیرند و در پایان به صورت خودکار Rollback می‌شوند تا تست نوشتن در دیتابیس بی‌خطر باشد.
- **امنیت Local-First**: روی `127.0.0.1` بدون دردسر و احراز هویت اجرا می‌شود، اما به محض بایند شدن روی آدرس غیرلوپ‌بک (`0.0.0.0` یا داخل Docker) احراز هویت توکنی (`BETTER_TINKER_TOKEN` یا `storage/auth_token`) + کوکی `SameSite=Strict` را اجباری می‌کند؛ همچنین تمام اندپوینت‌های تغییردهنده `/api/*` با `X-Better-Tinker` و اعتبارسنجی هم‌مبدأ، محدودیت مسیر فایل‌منیجر و ذخیره اتمیک JSON محافظت می‌شوند.
- **رابط کاربری Islands و چندتب**: پشتیبانی از تم تاریک و روشن، چیدمان افقی و عمودی واکنش‌گرا در دسکتاپ و پنجره‌های باریک، Command Palette بازطراحی‌شده (`Cmd + K`) با میانبرها و اسنیپت‌های آماده، منوهای کشویی سفارشی و مرورگر پوشه محلی (با پشتیبانی از `~` و شورتکات پوشه‌ها)، پنجره درباره برنامه (با کلیک روی لوگوی بالا سمت چپ)، کتابخانه اسنیپت‌ها با خروجی/ورودی JSON و تاریخچه اجرا. با دوبار کلیک روی تب نام آن را تغییر دهید، با کلیک وسط آن را ببندید یا با **Duplicate Active Tab** از آن کپی بگیرید.

## پیش‌نمایش

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/assets/screenshot-dark.png">
  <source media="(prefers-color-scheme: light)" srcset="docs/assets/screenshot-light.png">
  <img src="docs/assets/screenshot-light.png" alt="محیط کار Better Tinker شامل ویرایشگر کد و بررسی‌کننده خروجی" width="100%">
</picture>

<p align="center">
  <strong>Command Palette (<code>⌘ + K</code>)</strong>
</p>
<p align="center">
  <img src="docs/assets/screenshot-palette.png" alt="منوی دستورات Islands در Better Tinker" width="85%">
</p>

<p align="center">
  <strong>Execution Environment (محیط اجرا)</strong>
</p>
<p align="center">
  <img src="docs/assets/screenshot-env.png" alt="پنجره انتخاب محیط اجرا در Better Tinker" width="85%">
</p>

## شروع سریع (اجرای محلی با CLI)

فقط به **PHP 8.1+** نیاز دارید. نیازی به `npm` یا `composer install` نیست:

<div dir="ltr">

```bash
git clone https://github.com/codingwithsaeed/better-tinker.git better-tinker
cd better-tinker
./bin/better-tinker
```

</div>

سپس آدرس `127.0.0.1:4040` را در مرورگر باز کنید (در macOS و Linux لانچر به صورت خودکار مرورگر را باز می‌کند).

اجرا با هاست، پورت یا پروژه دلخواه:

<div dir="ltr">

```bash
./bin/better-tinker --host 127.0.0.1 --port 4040 --project /path/to/laravel-app
```

</div>

## تنظیمات و کشینگ

متغیرهای محیطی (همگی اختیاری):

- `BETTER_TINKER_HOST` / `BETTER_TINKER_PORT` (پیش‌فرض: `127.0.0.1` / `4040`): آدرس و پورت سرور محلی.
- `BETTER_TINKER_DEFAULT_PATH`: مسیر پروژه‌ای که در اولین اجرا باز می‌شود.
- `BETTER_TINKER_DOCKER_CONTAINER`: کانتینری که در اولین اجرا انتخاب می‌شود.
- `BETTER_TINKER_TIMEOUT` (پیش‌فرض: `30`): حداکثر زمان مجاز اجرای کد بر حسب ثانیه.
- `BETTER_TINKER_STORAGE_DIR` (پیش‌فرض: `storage/`): محل ذخیره وضعیت، کش‌ها و توکن دسترسی.
- `BETTER_TINKER_PROJECTS_ROOT` (پیش‌فرض: پوشه والد محل نصب در اجرای محلی): میانبر "Projects" در مرورگر پوشه‌ها.
- `BETTER_TINKER_BROWSE_ROOTS` (پیش‌فرض: مسیر پیش‌فرض، ریشه پروژه‌ها، `$HOME` و `/workspace`): مسیرهای مجاز برای مرورگر پوشه‌ها (با کاما جدا شوند).
- `BETTER_TINKER_TOKEN` (پیش‌فرض: تولید خودکار): توکن ثابت دسترسی برای اجراهای غیرلوپ‌بک.

کش‌های پرفورمنسی در مسیر `storage/cache/` ذخیره می‌شوند و در هر زمان می‌توان آن‌ها را پاک کرد:

- کشف باینری‌های PHP و لیست کانتینرهای Docker برای مدت کوتاهی کش می‌شوند؛ با افزودن `?refresh=1` یا دکمه‌های Refresh در رابط کاربری می‌توانید آن‌ها را تازه کنید.
- اینتروسپکشن هر پروژه بر اساس اثرانگشت مسیر و تاریخ تغییر فایل‌ها کش می‌شود و درخواست‌های هم‌زمان را در یک اجرا تجمیع می‌کند. پروژه‌های محلی پس از تغییر کد دوباره بررسی می‌شوند؛ برای کانتینرهای Docker کش پس از ۶۰ ثانیه منقضی می‌شود (یا از **Refresh Project Models & IntelliSense** استفاده کنید).
- `/api/symbols` و فایل‌های استاتیک با `ETag`/`304` سرویس داده می‌شوند و نسخه‌های فشرده gzip در `storage/http-cache/` نگهداری می‌شوند.

> **نکته امنیتی:** Better Tinker کد اجرا می‌کند و فایل‌های پروژه را می‌خواند. روی `127.0.0.1` (پیش‌فرض) بدون توکن کار می‌کند، اما به محض اجرا روی آدرس غیرلوپ‌بک (`--host 0.0.0.0` یا داخل Docker) توکن دسترسی اجباری می‌شود و درخواست‌های بدون توکن (حتی صفحه HTML و `GET /api/*`) خطای `401` می‌گیرند. توکن از `BETTER_TINKER_TOKEN` خوانده شده یا در اولین اجرا در `storage/auth_token` (با دسترسی `0600`) ساخته و در لاگ سرور چاپ می‌شود. یک بار آدرس `http://<host>:<port>/?token=<token>` را باز کنید تا نشست در کوکی `SameSite=Strict` ذخیره شود. در Docker می‌توانید توکن را با `docker compose logs better-tinker` ببینید. همچنین مرورگر پوشه‌ها محدود به `browse_roots` پیکربندی‌شده است.

## اجرا با Docker

### ۱. کانتینر مستقل

<div dir="ltr">

```bash
docker compose up -d --build
```

</div>

### ۲. Sidecar در کنار پروژه Laravel داکرایز‌شده

بلاک سرویس موجود در `docker-compose.sidecar.yml` را در `docker-compose.yml` پروژه خود قرار دهید (یا پوشه پروژه را روی `/workspace` مانت کنید) تا کدها مستقیم داخل شبکه و محیط PHP پروژه شما اجرا شوند.

> **توصیه امنیتی Docker:** ایمیج برای دسترسی به فایل‌های پروژه و در صورت نیاز سوکت داکر با کاربر `root` اجرا می‌شود. مانت کردن `/var/run/docker.sock` عملاً به معنای دسترسی کامل به هاست است، بنابراین این کار را فقط روی سیستم‌های مورد اعتماد انجام دهید. فایل‌های Compose پورت را فقط روی `127.0.0.1` بایند می‌کنند، مصرف CPU/RAM را محدود می‌سازند و احراز هویت توکنی را فعال می‌کنند.

## میانبرهای صفحه‌کلید

- **اجرای کد**: در macOS کلیدهای `⌘ + Enter` و در Windows / Linux کلیدهای `Ctrl + Enter`
- **اجرای کد انتخاب‌شده**: در macOS کلیدهای `⌘ + ⇧ + Enter` و در Windows / Linux کلیدهای `Ctrl + ⇧ + Enter`
- **باز کردن IntelliSense**: در macOS کلیدهای `⌘ + I` یا `⌥ + Space` یا `⌥ + Esc` و در Windows / Linux کلیدهای `Ctrl + Space`
- **Command Palette**: در macOS کلیدهای `⌘ + K` و در Windows / Linux کلیدهای `Ctrl + K`
- **کامنت / آن‌کامنت خط**: در macOS کلیدهای `⌘ + /` و در Windows / Linux کلیدهای `Ctrl + /`
- **تورفتگی (Indent / Outdent)**: کلیدهای `Tab` / `Shift + Tab`

## ساختار پروژه

<div dir="ltr">

```text
better-tinker/
├── bin/better-tinker          # CLI server launcher (multi-worker built-in PHP server)
├── config/config.php          # Studio configuration & env overrides
├── docs/assets/               # README banners, screenshots, and social preview
├── public/                    # Zero-build Islands Web UI & IntelliSense engine
│   ├── index.html             # App shell & modals (Palette, Environment, Snippet, About)
│   ├── favicon.svg            # Browser mark
│   └── assets/
│       ├── app.js             # Studio state, tabs, modals, and execution controller
│       ├── autocomplete.js    # Context-aware PHP & Laravel IntelliSense engine
│       ├── brand/             # Master mark and theme-specific wordmarks
│       ├── monaco-setup.js    # PHP language, Islands themes, and hover providers
│       ├── output.js          # Result trees, tabular exports, and SQL filters
│       ├── snippets.js        # Built-in recipes for Command Palette
│       ├── style.css          # Islands Dark/Light styling & responsive layout
│       └── vendor/monaco/     # Vendored offline Monaco Editor
├── .github/
│   ├── ISSUE_TEMPLATE/        # Bug reports and feature requests
│   ├── PULL_REQUEST_TEMPLATE.md
│   └── workflows/ci.yml       # Continuous integration checks
├── CONTRIBUTING.md            # Development and contribution guide
├── README.md                  # English documentation
├── README.fa.md               # Persian (فارسی) documentation
├── router.php                 # Built-in PHP server router, auth gate & ETag/gzip assets
├── src/
│   ├── Engine/                # AST/Token transformer, Introspector, Local & Docker runners
│   ├── Http/                  # JSON API controller
│   └── Support/               # Auth, Cache, EnvFinder, HTTP validators & Storage
├── tests/run.php              # Zero-dependency PHP, HTTP & JS syntax test suite
├── Dockerfile                 # Container image definition
├── docker-compose.yml         # Standalone Docker setup
└── docker-compose.sidecar.yml # Sidecar template for Laravel projects
```

</div>

## اجرای تست‌ها

مجموعه تست داخلی بدون هیچ وابستگی خارجی را اجرا کنید:

<div dir="ltr">

```bash
php tests/run.php
```

</div>

## مشارکت

برای راهنمای راه‌اندازی محلی، ساختار کد و بررسی‌های پیش از ارسال Pull Request فایل [CONTRIBUTING.md](CONTRIBUTING.md) را مطالعه کنید.

## سازنده

ساخته‌شده توسط **سعید احمدی (Saeed Ahmadi)** — [codingwithsaeed@](https://github.com/codingwithsaeed) · مخزن گیت‌هاب: [github.com/codingwithsaeed/better-tinker](https://github.com/codingwithsaeed/better-tinker)

## لایسنس

منتشرشده تحت [لایسنس MIT](LICENSE).

</div>
