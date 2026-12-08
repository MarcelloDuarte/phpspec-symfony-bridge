# phpspec Symfony bridge

Write the specs of a Symfony + Doctrine application with phpspec 9 and get a fast, isolated suite by default.
You don't write any support code for it.

The extension gives you:

- **A unit/integration split the code enforces.** Unit specs never boot a kernel or touch a database.
- **The kernel in process.** `visit()`, `get()`, `post()` and the rest of phpspec's browser DSL run through Symfony's
  `KernelBrowser`, with no HTTP server.
- **A database you describe instead of manage.** One database per parallel worker, loaded from a schema dump.
  A seed runs once and each example rolls back to it. Nobody writes resets, transactions or cache clears.
- **Symfony DI in your specs.** Real services, service replacements that survive kernel reboots, and spec helper classes
  that are autowired like any other service.

Every default comes from measuring a real suite: about 2,600 examples with a 100% branch-coverage gate, on a 2-vCPU CI
runner. That suite went from 123 s to 69 s with nothing but the defaults below. [Why the defaults](#why-the-defaults)
gives the numbers.

> **Status: in development.** Everything below is implemented, and a 2,700-example Symfony suite runs on it. The
> bridge needs phpspec 9.1, which isn't released yet; see [What this needs from phpspec](#what-this-needs-from-phpspec).

---

## Installation

```bash
composer require --dev phpspec/symfony-bridge
```

```yaml
# phpspec.yml
extensions:
  symfony:
    kernel: App\Kernel
```

That's the whole phpspec setup. Every other option has a default; see [Configuration](#configuration).

The application needs four lines of test configuration. `dama/doctrine-test-bundle` is installed with the bridge, which
uses its static connection for rollback isolation; you don't register its PHPUnit extension.

```php
// config/bundles.php
DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class => ['test' => true],
```

```yaml
# config/packages/doctrine.yaml
when@test:
  doctrine:
    dbal:
      dbname_suffix: '_test%env(default::TEST_TOKEN)%'   # one database per --parallel worker
    orm:
      auto_generate_proxy_classes: !php/const Doctrine\ORM\Proxy\ProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS
```

`framework.test: true` must be on in the test environment, as Symfony's recipe sets it.

Requirements: PHP 8.3+, phpspec 9, Symfony 7.4+, Doctrine ORM 3 with DBAL 4, and MySQL 8.

---

## Unit and integration specs

**Unit is the default.** A unit spec builds the class with `new` and doubles its collaborators:

```php
// spec/Booking/BookingPolicy.spec.php
describe(BookingPolicy::class, function () {
    it('refuses more seats than one attendee may book', function (Limits $limits) {
        allow($limits->seatsPerAttendee())->toReturn(4);

        expect(fn () => (new BookingPolicy($limits))->accept(seats: 5))->toThrow(TooManySeats::class);
    });
});
```

**A spec is integration only when what it proves needs the real thing:**

- an endpoint, through the browser DSL;
- a query (repositories);
- how rows land: constraints, Doctrine mappings, cascades, transactions, the result cache;
- container wiring.

Integration files end in `Integration.spec.php`. When a class needs both kinds, split it into `<Name>.spec.php` and
`<Name>Integration.spec.php`.

```php
// spec/Booking/BookingEndpointIntegration.spec.php
describe('POST /events/{id}/bookings', function () {
    it('books the seats', function () {
        expect(post('/events/7/bookings', ['json' => ['seats' => 2]]))->toHaveStatus(201);
    });
});
```

**Doubling rules for integration specs.** Double your own classes: repositories, HTTP clients, managers, the bus, the
logger. Double the entity manager only for `persist()` and `flush()`, never for its query APIs. Build entities for
real.

### The unit guard

A unit spec that boots the kernel fails:

```
BookingPolicy > refuses more seats than one attendee may book
  The kernel was booted from a unit spec. Move this example to a *Integration.spec.php file.
```

To prove the unit suite needs neither a kernel nor a database, run it with `SPEC_UNIT=1`. The extension then skips
loading the database and warming the cache:

```bash
SPEC_UNIT=1 DATABASE_URL=mysql://nowhere vendor/bin/phpspec run --exclude='*Integration.spec.php'
```

### What stays end to end

Endpoint specs tend to grow one HTTP example per business rule. Keep these end to end:

- the success path and any route aliases;
- request parsing and the response format;
- auth refusals;
- what gets persisted, and idempotency against stored rows;
- one example per distinct error code the endpoint returns.

Move every other variant of a rule down to a unit example of the class that holds the rule. With a coverage gate on,
nothing is lost. On the reference suite this cut integration examples from 1,423 to 1,054 and the run time by 27%.

---

## Talking to the application

### The browser DSL

phpspec's browser DSL runs in process against the test kernel:

```php
$response = post('/events/7/bookings', [
    'json'       => ['seats' => 2],
    'headers'    => ['Authorization' => "Bearer $token"],
    'query'      => ['source' => 'partner'],        // the URL's query string, whatever the method
    'parameters' => ['locale' => 'en'],             // form fields
    'files'      => ['badge' => $upload],
    'server'     => ['REMOTE_ADDR' => '10.0.0.1'],   // raw $_SERVER keys
]);

expect($response)->toHaveStatus(201);
expect($response->json['seatsLeft'])->toBe(98);
```

Like `KernelBrowser`, the kernel reboots between requests. To keep one kernel across requests, set
`reboot_between_requests: false`, or call `app()->disableReboot()` for one example. Services you replace
(see [`#[Replace]`](#replacing-a-service)) answer every request, including requests after a reboot.

### The application helper

For the times you need the kernel directly:

```php
use function PhpSpec\Symfony\app;

app()->kernel();
app()->container();          // the test container: private services included
app()->get(EventRepository::class);
app()->em();
app()->connection();
app()->client();             // the current KernelBrowser, on the kernel already running
app()->newClient();          // a fresh one on a fresh kernel
app()->shutdown();
app()->replace(ConfirmationSender::class, $double);   // see #[Replace]
```

In most specs you won't need it, because [injection](#dependency-injection) does the same job with less code.

---

## Dependency injection

phpspec turns every type-hinted closure parameter into a double. The extension keeps that behaviour and adds three
attributes. They apply to the closures of `it()`, `this()` and the hooks.

| Parameter | What you get |
|---|---|
| `Mailer $mailer` | A double, as in plain phpspec |
| `#[Service] EventRepository $events` | The real service from the test container |
| `#[Service('app.confirmation_sender')] $sender` | The real service, by id |
| `#[Replace] ConfirmationSender $sender` | A double that also replaces the service in the container |
| `#[Autowire] SignedRequests $requests` | A spec helper class, autowired |

### Real services

```php
it('stores the booking', function (#[Service] BookingRepository $bookings) {
    post('/events/7/bookings', ['json' => ['reference' => 'ref-1', 'seats' => 2]]);

    expect($bookings->findOneBy(['reference' => 'ref-1']))->not()->toBeNull();
});
```

Services are resolved for each example. The kernel reboots between requests, so what you're handed is a proxy that
always reaches the service of the kernel running when you use it. An in-memory transport, for example, shows what the
latest request sent, not what the first kernel saw. This needs PHP 8.4's lazy objects; on PHP 8.3 you get the
service of the kernel that was running when the example started.

If the container has no such service, the example fails and names the id and the nearest match. Symfony inlines or
removes a private service that only one service uses, or that nothing uses, so the test container doesn't have it.
For those, ask for the service that uses it, or make it public in the test environment. Using `#[Service]` in
a unit spec is also an error, and its message names the integration-suffix rule.

### Replacing a service

```php
it('keeps the booking when the confirmation cannot be sent', function (#[Replace] ConfirmationSender $sender) {
    allow($sender->confirm(cetera()))->toThrow(new MailerUnavailable());

    expect(post('/events/7/bookings', ['json' => ['seats' => 2]]))->toHaveStatus(201);
});
```

The double replaces `ConfirmationSender` in the container. The replacement is applied again on every kernel boot during the
example, so kernel reboots between requests don't undo it. It is removed when the example ends.

### Autowired spec helpers

Spec support code doesn't need to be a static class that reaches into a global kernel. Write an ordinary class with
constructor dependencies under `spec/`:

```php
// spec/Partners/Support/SignedRequests.php
namespace Spec\Partners\Support;

final class SignedRequests
{
    public function __construct(
        private KernelBrowser $browser,
        private Connection $connection,
        #[Autowire('%env(PARTNER_SECRET)%')] private string $secret,
    ) {}

    public function post(string $path, array $body): Response
    {
        // sign with $this->secret, send through $this->browser
    }
}
```

and ask for it:

```php
it('accepts a partner booking', function (#[Autowire] SignedRequests $requests) {
    expect($requests->post('/partners/bookings', $body))->toHaveStatus(201);
});
```

- **Constructor arguments** come from the test container, or from the extension's own services (the browser and the
  database helper). Symfony's own `#[Autowire]` attribute works on its arguments.
- **Helpers are never registered** in your application's container.
- **One instance per example.** The services it's given follow kernel reboots, as `#[Service]` values do.
- **Never the subject.** `#[Autowire]` is for helpers. An integration spec reaches the code it specifies through an
  endpoint or `#[Service]`. A unit spec builds it with `new`.

---

## The database

You declare what the database should hold. The extension handles workers, schema loading, transactions, cleanup and
caches.

### Seed once, roll back each example

```php
describe('POST /events/{id}/bookings', function () {
    seed(function (#[Autowire] Fixtures $fixtures) {   // runs once, before the examples
        $fixtures->venue(id: 1, name: 'Main hall');
        $fixtures->event(id: 7, venue: 1, seats: 100);
    });

    beforeEach(fn () => MailerStubs::accepting());     // not database state: stays per example

    it('books the seats', function () { /* ... */ });
    it('answers a reference it has seen with the same booking', function () { /* ... */ });
});
```

- **`seed()` runs once** for the `describe` or `context`. Each example then runs inside a transaction that is rolled
  back, so every example starts from the seed. Nothing is committed: once the `describe` or `context` is over, its seed
  is rolled back too.
- **Without `seed()`**, an integration example starts from an empty database and is rolled back the same way.
- **Nested contexts can seed again.** Each nesting level is a savepoint: an inner seed builds on the outer one and rolls
  back to it.

  ```php
  describe('Waiting list', function () {
      seed(fn (#[Autowire] Fixtures $f) => $f->event(id: 7, seats: 0));

      context('with someone already waiting', function () {
          seed(fn (#[Autowire] Fixtures $f) => $f->waiting(event: 7, attendee: 'ana'));
          // examples here see the event and the waiting attendee
      });

      // examples here see only the event
  });
  ```

- **Application transactions still work.** The test connection uses savepoints, so code that opens its own
  transaction runs unchanged.

**Only database state belongs in `seed()`.** HTTP stubs, cache contents, service replacements and environment variables
belong in `beforeEach`, or they leak from one example into the next. Don't rely on what an earlier example left behind,
either. Run new files once with `--order=random` to catch that.

### After each example

The extension does all of this without being asked:

1. rolls back the example's transaction;
2. clears Doctrine's result cache, which a rollback can't reach, and the cache pools listed in
   `reset_after_example`;
3. shuts the kernel down, so the identity map holds no entity from a rolled-back row;
4. removes every service replacement.

### When a transaction won't do: `isolation('reset')`

Some code can't run inside one rolled-back transaction:

- it reads through a second connection or process (locks, its own `DriverManager` connection, `proc_open`);
- it commits on purpose, and the spec asserts on the commit;
- it runs DDL.

For those, opt the `describe` or `context` out:

```php
describe('Seat lock', function () {
    isolation('reset');
    beforeEach(fn (#[Autowire] Fixtures $f) => $f->event(id: 7, seats: 1));   // re-seed per example
    // ...
});
```

Before each example, `reset` deletes rows from the tables that hold any, with one query to find them and one
multi-statement `DELETE`.

### Ids are read, not assumed

**The extension never resets auto-increment counters.** Resetting a counter is DDL, and on the reference suite those
resets were 40% of worker time. A rollback doesn't restore counters either. So:

- **rows you insert** get explicit ids;
- **rows the application creates** have their ids read, never assumed.

```php
use function PhpSpec\Symfony\{id, latest, earliest, insert};

insert(Event::class, ['id' => 7, 'name' => 'PHP Day', 'seatsLeft' => 100]);

post('/events/7/bookings', ['json' => ['seats' => 2, 'reference' => 'ref-1']]);

$booking = latest(Booking::class);                       // the row the application just created
$eventId = id(Event::class, ['name' => 'PHP Day']);
```

When this rule was introduced on the reference suite, it exposed three test helpers that had been passing by accident.

`insert()` is the extension's whole fixture story. If you want more, Foundry and Alice work as they are.

### One database per worker

Under `--parallel=N`, worker *k* gets its own database, `<name>_test<k>`, from the `dbname_suffix` above. Before its
first integration example, each worker loads its database from `tests/schema.sql`, a squashed dump of every migration,
unless the database already holds the dump's migrations. Loading the dump takes milliseconds, and nothing is migrated.
The worker also deletes whatever rows an earlier, interrupted run left behind.

```bash
vendor/bin/phpspec symfony:schema      # regenerate tests/schema.sql after adding a migration
```

The dump stores a hash of your migrations directory. If the migrations change and the dump doesn't, the run stops and
names the command above:

```
tests/schema.sql is out of date with migrations/: run 'vendor/bin/phpspec symfony:schema'.
```

`symfony:schema` needs only PHP: it migrates the test database and reads the schema back, so `mysqldump` isn't
required. A dump written another way works too. Without the hash, the run compares the migration versions the dump
records with the files in `migrations/`, and names any that are missing on either side.

If you don't want a dump, set `schema.source` to `migrations` or `orm` (`doctrine:schema:create`). Both are slower.

---

## Parallel runs

```bash
vendor/bin/phpspec run --parallel=4
```

The extension makes `--parallel` safe for Symfony with no extra setup:

- **Cache warm-up, once.** Before the workers start, the parent process warms `var/cache/test` and generates every
  Doctrine proxy, with coverage off. Workers never regenerate a proxy (`auto_generate_proxy_classes: FILE_NOT_EXISTS`).
  Without this step, workers race to build the same cold cache. A kernel without debug never checks whether its
  container is fresh, so the warm-up does it once per run: it clears the test cache when `config/`, `src/`, `.env*`
  or `composer.lock` changed since the last warm-up.
- **Environment files.** `.env` and `.env.test` are loaded after the process environment. phpspec starts workers with
  `proc_open()`, which drops variables whose value is empty; loading the files restores them. Dotenv never overrides a
  variable the process already has.
- **Redis.** Each worker's `TEST_TOKEN` is available for a per-worker Redis database index:
  `redis://localhost/%env(TEST_TOKEN)%`.

## Coverage

The extension adds nothing here: use phpspec's own coverage, branches included.

```bash
vendor/bin/phpspec run --parallel=4 --coverage-branches --coverage-min=100 --coverage-min-branches=100
```

Coverage is most of the cost of a CI run (about 80% on the reference suite), which is why everything above keeps
worker time down.

---

## Configuration

Every option, with its default:

```yaml
extensions:
  symfony:
    kernel: App\Kernel              # default: KERNEL_CLASS, else App\Kernel
    environment: test
    debug: false                    # a debug kernel re-checks the container on every boot
    env_files: [.env, .env.test]
    browser: true                   # KernelBrowser behind visit()/get()/post()
    reboot_between_requests: true
    cache_warmup: true
    resolve_services: by_attribute  # by_attribute | by_type (every service-typed parameter is real)
    database:
      connection: default
      schema:
        source: dump                # dump | migrations | orm
        file: tests/schema.sql
        migrations: migrations      # hashed, to tell a stale dump
      isolation: rollback           # rollback | reset
      reset_after_example: []       # cache pool ids; Doctrine's result cache is always cleared
    unit_guard:
      integration_suffix: Integration.spec.php
      env: SPEC_UNIT
```

An unknown setting, or a value outside its choices, stops the run and names the settings it knows.

---

## CI

A MySQL service on tmpfs. The job migrates nothing: each worker loads its database from the dump.

```yaml
# docker-compose.test.yml
mysql:
  image: mysql:8.4
  tmpfs: /var/lib/mysql
  command: --innodb-flush-log-at-trx-commit=0 --sync-binlog=0 --disable-log-bin
  healthcheck:
    test: mysqladmin ping -h127.0.0.1 -p$$MYSQL_ROOT_PASSWORD --silent
```

## Measuring a change: the bench

Single CI runs of the same commit vary by up to 1.6×, so don't judge a speed change by them. The bench reproduces the
CI runner locally:

```bash
COMPOSE_FILE=docker-compose.test.yml vendor/bin/phpspec-symfony-bench --cpus=0,1 --runs=5 -- \
    php -d turbocov.branches=1 vendor/bin/phpspec run --parallel=4 --coverage-min=100 --coverage-min-branches=100
```

```
run 1: 9.4s
...
median of 5: 9.4s
```

- **CI's own stack:** the compose files in `COMPOSE_FILE`, under a project of their own (`phpspec-bench`), so a
  development stack is never touched. Every service, PHP, the database and the cache, is pinned to the same CPUs.
  Pinning PHP alone gives optimistic numbers.
- **No bind mount.** The code is copied into the PHP service, because shared folders make every file read slower. The
  bench refuses a service whose working directory is mounted from the host, since the copy would write over your files.
- **Cold, every run:** `var/cache/test` is removed before each run, and the median is printed last. The command
  defaults to `vendor/bin/phpspec run --parallel=4`; a failing run stops the bench and shows its output.

A change counts as faster only when its median beats the noise, about ±7%.

---

## Why the defaults

Bench medians on the reference suite, with branch coverage on:

| Step | Median |
|---|---|
| All specs integration, auto-increment counters reset per table | 123 s |
| Delete only the tables that hold rows | 115 s |
| Keep end to end only what needs it | 84 s |
| Seed once, roll back each example | 69 s |

- **`DELETE`, not `TRUNCATE`:** on small tables, `TRUNCATE` took ~290 ms against ~2 ms for `DELETE`, and it is DDL,
  which ends the transaction.
- **No counter resets:** `ALTER TABLE … AUTO_INCREMENT` takes 1.5–2.4 ms per table against 0.05 ms for a `DELETE`.
- **No gain measured** from `--innodb-doublewrite=OFF`, `--performance-schema=OFF`, Redis without snapshots, or
  dama/doctrine-test-bundle's static metadata and query caches.

On the same suite, moving from hand-written support code to the bridge's defaults kept the speed and deleted about 250
lines of support code: the kernel helper, the browser, the cache warm-up, the worker databases and the seed helper. The bench medians, with branch coverage, over five runs each on two CPUs: 9.8 s by hand, 9.4 s with the
bridge, inside the noise.

---

## What this needs from phpspec

These additions to phpspec 9 are documented in phpspec's `docs/extensions.md`, `docs/browser.md` and `docs/cli.md`:

| phpspec addition | What the bridge uses it for |
|---|---|
| `Extension`: an extension with its own key under `extensions:` | the `symfony:` settings, and registering every part below |
| `ParameterResolver` | `#[Service]`, `#[Replace]` and `#[Autowire]` |
| `ExampleHooks`: code around every example, in the worker | rollback, cache resets, kernel shutdown and clearing replacements after each example |
| Workers keep empty environment variables | `.env.test` values set to the empty string |
| `get()` / `visit()` take request options | a GET with headers |

The bridge also uses `ListenerExtension::beforeSuite()`, which phpspec already runs in the parent process before any
worker starts. That's where the cache warm-up happens.

## Developing the bridge

The host needs only Docker. `docker-compose.yml` builds a PHP image and starts MySQL on tmpfs. It mounts the parent
folder, so the phpspec checkout next to this one is the phpspec the bridge is built against.

```bash
docker compose run --rm php composer install
docker compose run --rm php php vendor/bin/phpspec run        # the bridge's own specs

bin/app composer install                                      # the sample app in tests/app, the acceptance suite
bin/app php vendor/bin/phpspec run --parallel=4
bin/app php vendor/bin/phpspec run --config=phpspec.orm.yml   # the same, schema from the Doctrine mapping
bin/app php vendor/bin/phpspec run --config=phpspec.migrations.yml
```

## Not in scope

- A fixture framework. You get `insert()`; Foundry and Alice work alongside it.
- Databases other than MySQL, at first.
- PHPUnit. This extension only targets phpspec.
