# JMSJobQueueBundle

Wirelane's fork of `schmittjoh/JMSJobQueueBundle` for PHP 8.2 and Symfony 6, published as the composer package `wirelane/job-queue-bundle`. It provides the `jms_jobs` table, the worker (`jms-job-queue:run`), the scheduler (`jms-job-queue:schedule`) and the clean-up (`jms-job-queue:clean-up`). `ocpp-server` is the only service that uses it; its worker setup is in `ocpp-server` `etc/supervisord/`, the clean-up cronjob and its options are in `infrastructure-cdk` `src/stacks/ocpp-server-stack.ts`.

## Tests and static analysis

The only GitHub workflow is the SonarQube scan. It runs no tests, so run them locally before pushing. The `Dockerfile` contains the PHP extensions the suite needs:

```bash
composer install
vendor/bin/phpunit                          # takes 2 to 3 minutes, the worker tests wait for real processes
vendor/bin/phpunit --filter CleanUpCommandTest
vendor/bin/phpstan analyse --memory-limit=1G
```

- `SignalTest` is skipped in that image because it has no `pcntl` extension.
- phpstan reports existing `doctrine.columnType` errors in the entities. Compare the result with `master`.
- The functional tests boot `Tests/Functional/AppKernel.php` with a config from `Tests/Functional/config/` and use SQLite. They cannot show MySQL locking. Check changes to queries or transactions against a `mysql:8.0` container with a second connection that inserts jobs.

## Clean-up blocks new jobs on MySQL

`jms_jobs.originalJob_id` is a foreign key to `jms_jobs.id`. Under `REPEATABLE READ`, deleting a job makes the foreign key check lock the end of the `originalJob_id` index, which is where new jobs are inserted. Every `INSERT INTO jms_jobs` then waits until the deleting transaction commits, even if it deletes a single job.

- `CleanUpCommand` therefore flushes after `--batch-size` deleted jobs (default 50). Keep transactions that delete jobs short.
- Retry jobs are deleted by cascade and count towards the batch. A job is always deleted together with its retries, so a batch can exceed the limit by the retries of its last job.
- Do not call `$em->clear()` between batches: `findExpiredJobs()` loads 100 jobs at a time, and clearing detaches the ones not processed yet.
