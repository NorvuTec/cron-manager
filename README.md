Cron Manager
===========

[![License](https://img.shields.io/badge/license-MIT-blue.svg?style=flat-square)](LICENSE)

Installation
------------

Installing this bundle can be done through these simple steps:

1. Add the bundle to your project as a composer dependency:
```shell
composer require norvutec/cron-manager
```

2. Enable the bundle in your app:
```php
// config/bundles.php
return [
    // ...
    Norvutec\CronManagerBundle\NorvutecCronManagerBundle::class => ['all' => true],
];
```

3. Update your DB schema
```shell
bin/console make:migration
bin/console doctrine:migrations:migrate
```

4. Start using the bundle:
```shell
bin/console cron-manager:list
bin/console cron-manager:run
```

5. To run your cron jobs automatically, add the following line to your (or whomever's) crontab:
```
* * * * * /path/to/symfony/install/bin/console cron-manager:run 1>> /dev/null 2>&1
```

6. If you want to use the overview controller, create the file ``config/routes/norvutec_cronmanager.yaml`` with the following content:
```yaml
norvutec_cronmanager:
  resource: '@NorvutecCronManagerBundle/config/routes.yaml'
  prefix: '/cron-manager'
```
You now have access to the following routes:
* ``cronmanager_index`` : Overview of all jobs
* ``cronmanager_details`` : Details of a specific job

7. Optional: configure the job-lock TTL (default 300 seconds) and maximum persisted output/error size per stream (default 65536 bytes = 64 KiB):
```yaml
# config/packages/norvutec_cron_manager.yaml
norvutec_cron_manager:
    run_lock_ttl: 300
    max_output_bytes: 65536
```
* ``run_lock_ttl`` should exceed each job's process timeout (default 60s). On crash the lock expires after this TTL.
* ``max_output_bytes`` caps both ``output`` and ``error`` streams UTF-8-safely (during streaming and before saving to ``cronjob_history``) and appends a truncation notice when bytes are omitted. If persisting ``CronJobHistory`` still fails (e.g. DB connection drop), the repository sets ``status = FAILED`` and ``exitAt``, reconnects DBAL, writes a compact fallback ``UPDATE``, and resets a closed ``EntityManager``.

Due-window rules (``isOnDue()``)
--------------------------------

* A completed run (``SUCCESS`` **or** ``FAILED``) within the current due window (``runAt >= previous scheduled run date``) marks the window as done so failing jobs do not restart every minute in the same window.
* An unclosed ``RUNNING`` entry (``exitAt IS NULL``) also prevents restarts while it belongs to the current due window **or** while its age is below ``max(ceil(run_lock_ttl), job timeout)``. Once a ``RUNNING`` entry is both from an earlier window and older than that threshold, it is treated as stale (e.g. after ``SIGKILL``/OOM) so the job can recover automatically in a later window.
* Use ``bin/console cron-manager:run --force <tag>`` to override ``isOnDue()`` manually.

Defining cronjobs
-----------------

Annotate Symfony console commands with ``#[Cronjob]``:

```php
use Norvutec\CronManagerBundle\Attribute\Cronjob;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

#[AsCommand(name: 'app:example')]
#[Cronjob(
    tag: 'example_job',
    name: 'Example job',
    cronExpression: '*/5 * * * *',
    // commandArgs: ['--foo=bar'],
    // timeout: 120, // seconds; null/omitted = 60; 0 = no timeout
)]
class ExampleCommand extends Command
{
    // ...
}
```

``timeout`` is optional (seconds, ``int``, nullable). Omitted or ``null`` keeps the previous default of **60** seconds for the child process started by ``cron-manager:run``. ``0`` disables the process timeout (Symfony ``Process``). Jobs are registered from attributes at runtime — nothing is persisted for cron/args/timeout, so consumers need **no database migration** for this option.

Available commands
------------------

### list
```shell
bin/console cron-manager:list
```
Show a list of all jobs. Job names are show with ```[x]``` if they are enabled and ```[ ]``` otherwise.

### run
```shell
bin/console cron-manager:run [--force] [job]
```

Each invocation claims at most one job via a Symfony Lock ``cronmanager:job:<tag>``.
The lock is held until the run finishes (or the TTL expires after a crash), so parallel
``cron-manager:run`` processes can safely pick different due jobs.

Dependencies
------------------

CronManager targets Symfony ``^8.0`` and requires PHP ``>=8.4``.
It uses ``symfony/lock`` for execution locks.
If you want to use named locks, use cronmanager as keyword.
