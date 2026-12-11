---
name: laravelui5-jobs-and-units
description: >-
  Author a LaravelUi5 unit of work and an audited job — the transactional step every write runs in,
  and the queued trigger that carries a run's correlation key and actor across the queue. Use this
  whenever writing business logic that changes data outside an action's handler (a dunning step, an
  import row, a nightly job), scaffolded with `php artisan ui5:unit` and `php artisan ui5:job`. Covers
  `WorkUnitInterface` and the seal, the declaration (`AbstractWorkUnit`, `AbstractJob`), the runner,
  `AbstractAuditedJob`, `afterCommit()`, the rules A1–A3 and K1, operations, the Entry for a webhook
  or public form, and the catalogue opt-out. Triggers: "unit of work", "WorkUnit", "ui5:unit", "ui5:job", "queued job", "nightly job",
  "dispatch a job", "afterCommit", "transaction", "BusinessTransaction outside an action",
  "WorkUnitRunner", "who did this job act for", "webhook", "write from a public form",
  "AuditService", "Entry", "EntryFailedException", "is a unit of work open", "UnitOfWorkInterface",
  "OutsideUnitOfWorkException", "OutsideRunException".
license: MIT
metadata:
  author: laravelui5
---

@if (! class_exists(\LaravelUi5\Sdk\SdkServiceProvider::class))
# Units of work and audited jobs are an SDK capability

The runner, the seal outside an action and the job hull that carries a run across the queue are
`laravelui5/sdk`. On Core alone, an action's handler is the only transactional seam; write ordinary
Laravel jobs for the rest.
@else
# Units of work and audited jobs

## The grammar

| Role | What it is |
|:--|:--|
| **Trigger** | starts a run: who acts, one correlation key — an action, an audited command, an audited job |
| **Unit of work** | one business step: **one transaction, one seal, one actor**, one change-log head |
| **Operation** | logic without a transaction of its own, called by a unit (a price, a validator) |

A trigger composes units; a unit composes operations. An action's handler *is* a unit.

## Always scaffold

```bash
php artisan ui5:unit {App}/{Name}    # Units/{Name}Unit.php + {Name}UnitDeclaration.php
php artisan ui5:job {App}/{Name}     # Jobs/{Name}Job.php + {Name}JobDeclaration.php
```

Each prints what to add: the declaration in `{App}Module::ARTIFACTS`, the label under
the namespace and `<namespace>.description` (a unit's message key too) in the module's bundles, en and de, then
`ui5:sync`. The declaration's `TITLE` is a literal, the developer's English, and the label a reader of the change
log sees; the bundle translates it by convention. Without the key the literal stays.

## A unit of work

```php
final class DunInvoiceUnit implements WorkUnitInterface
{
    public function handle(BusinessTransaction $transaction, BusinessContextInterface $context, SdkContext $sdk): Outcome
    {
        $invoice = $context->parameter('invoice');
        $invoice->update(['dunning_level' => $invoice->dunning_level + 1]);   // through the model

        return $transaction->commit(MessageText::of('messages.dunning.raised', [$invoice->number]));
    }
}
```

- The runner opens the transaction; the unit **seals** it — `commit()` or `rollback(MessageText)` — and
  returns the seal. It never opens a transaction of its own. A deadlock gets one more attempt.
- Declared like any artifact (`AbstractWorkUnit`, one `units` segment, `UNIT` naming the class); the
  runner **refuses an undeclared unit**.
- Run it: `$runner->run($unit, new BusinessContext(parameters: [...], validated: [...]), $sdk)`.
- **Messages from code that does not hold the transaction** — a model's observer, a trait, a service:
  inject `UnitMessagesInterface` and call `info()` / `warning()` (SDK 3.3). They land beside the
  handler's own messages. Never pass the `BusinessTransaction` down into a model or a service, never
  `app(BusinessTransaction::class)`; a refusal is an exception, not a message.

## An audited job

```php
final class DunInvoicesJob extends AbstractAuditedJob
{
    public function handle(WorkUnitRunnerInterface $runner, SdkContext $sdk, DunInvoiceUnit $dun): void
    {
        foreach ($this->dueInvoices() as $invoice) {
            $runner->run($dun, new BusinessContext(parameters: ['invoice' => $invoice]), $sdk);
        }
    }
}
```

- Dispatched from an action, a command or a job, it **continues that operation**: its key, its initiator, the time
  of the dispatch. The change log reads as one story.
- **Never dispatch an audited job outside an operation** (SDK 5.0): it is refused when it runs. Scheduled work is an
  automation command (`AbstractAutomationCommand`) on the schedule, which dispatches its jobs.
- **Dispatch after the commit:** `DunInvoicesJob::dispatch()->afterCommit()` — never for a change that
  was rolled back. A job carries no `#[Act]`; its trigger's gate is the gate.
- Declared with `AbstractJob` (one `jobs` segment, `JOB`); an undeclared job is refused when it runs.

## Who acts and when, outside `handle()`

```php
// in a unit of work, or a service it calls with its SdkContext
$row->fill([...$sdk->who(), 'amount' => $amount]);   // set_by, on_behalf_of

// where no context is held — an observer, a model hook: the run in progress (since SDK 5.0)
$run = Operation::running();                          // null outside every operation
$row->fill([...$run->who(), 'amount' => $amount]);
```

- A row of your own records **who**: in a unit of work and every service it calls, `...$sdk->who()` from the
  `SdkContext` in the signature — pass it down, never look it up. Only code that holds no context (an observer, a
  model hook) reads `Operation::running()`: its `who()`, its `at`, its `correlationId`. Both give `set_by`,
  `on_behalf_of`. The delegation is the audit's; never add a `delegation_id` column for it. `acting()` (with
  `delegation_id`) is for the SDK's logs.
- A model hook that needs a service taking the `SdkContext` is in the wrong place: move the call into the unit of
  work that saves the model.
- **Never** `app(SdkContext::class)` or `$container->make(SdkContext::class)` outside `handle()`.
- **Never** `now()` for the operation's time — `$run->at` / `$sdk->at()`; a job keeps the time of its dispatch.
- **`Operation` is the one class of the run** (SDK 5.0; `Runs`, `RunContextFactory` and `Operations` are gone). The
  SDK's triggers begin it — `Operation::fromSdkContext($sdk, ChangeSource::…)` — and an audited job continues the
  one it was dispatched in.
@if (interface_exists(\LaravelUi5\Sdk\Audit\Contracts\AuditServiceInterface::class))
  An entry point of your own that is no action — a webhook, a public form — opens an **Entry** (below); never
  `Operation::fromSdkContext()` yourself.

## A request that is no action: the Entry

A webhook, a public form, a step before the person who acts is a partner (a lead) has no action to run in. It asks
`AuditServiceInterface` for a run — injected, never looked up — and writes through units of work:

```php
public function __invoke(Request $request, AuditServiceInterface $audit, RegisterLeadUnit $register): Response
{
    $audit->run('acme.webhooks.calendly', fn (SdkContext $sdk, WorkUnitRunnerInterface $runner) =>
        $runner->run($register, new BusinessContext(validated: $request->validated()), $sdk));

    return response()->noContent();
}
```

- The token (`acme.webhooks.calendly`) is a plain string: the head's namespace. Prefix it with your module's.
- The automation actor acts. A partner as third argument makes the run act **on behalf of** it: the partner is the
  actor, the automation actor the principal; no delegation, and no authority is checked — you answer for it.
- Write **only through the runner `$work` receives**. A unit that rolls back ends the run at once with
  `EntryFailedException` (its `refusal()` tells why); let it propagate — a failed run always ends with an exception.
- **Never open an Entry inside a run** (an action, a command, a job): it is refused with a `LogicException`.
- Not for scheduled work — that is an automation command; not for a person in the UI — that is an action.
@else
  Your own entry point begins one the same way and runs its work with `runWith()`.
@endif

@if (interface_exists(\LaravelUi5\Sdk\Execution\Contracts\UnitOfWorkInterface::class))
## A service that writes asks for the open unit of work

A service — code a unit of work calls — writes inside its caller's unit: it opens none and seals nothing. Each
method that writes begins with the precondition, before the first write. Inject `UnitOfWorkInterface`:

```php
final readonly class GrantService implements GrantServiceInterface
{
    public function __construct(private UnitOfWorkInterface $unitOfWork) {}

    public function grant(int $tokenId, string $bundle): int
    {
        $unit = $this->unitOfWork->require();   // OutsideUnitOfWorkException when none is open
        // … $unit->run->setBy, $unit->run->at …
    }
}
```

- `require()` for a method that writes; `current()` (null, never throws) only for code that may run either way.
- A method that only reads asks nothing.
- **Never** guard with `Operation::running()`: a command is inside its operation before the runner opens a unit, and
  a write in between lands outside the transaction and the change log.
- **Never** a base class or a parameter naming the caller for this; one line at the top of the method, the stack trace
  names it.
- The runner opens a unit only inside a run (`OutsideRunException` otherwise): call `$runner->run()` from a trigger —
  an action, an audited command or job, an Entry —, never from a seeder, a controller or Tinker on its own.

@endif
## A dispatch is queued when its `PendingDispatch` dies

`Job::dispatch()` queues nothing yet: it returns a `PendingDispatch`, which queues the job in its destructor. The job
takes Laravel's `Context` — and with it the operation — as it is **at that moment**. As a statement the object dies at
the end of the line. Returned out of a closure — **an arrow function returns its expression** — it dies after whatever
wrapped the closure has finished.

- `$operation->runWith(fn () => Job::dispatch())` is safe: `runWith()` lets a returned `PendingDispatch` go inside the
  run and returns `null` for it. Configure the job inside (`fn () => Job::dispatch()->onQueue('x')`), never on what
  `runWith()` returns.
- **Any other bracket that sets the `Context` keeps the trap** — `Context::scope()`, a `try`/`finally` that restores
  state, a helper that returns the closure's result. There `fn () => Job::dispatch()` queues the job after the run
  closed, without an operation — and an audited job without one is refused. Dispatch as a statement:

```php
Context::scope(function (): void {
    DunInvoicesJob::dispatch()->afterCommit();   // a statement: queued inside
}, …);
```

## The rules

- **A1** — no unit inside another. A step under other authority is a follow-up job.
- **A2** — what a unit dispatches runs after its commit (`afterCommit()`, `after_commit` on the queue).
- **A3** — one actor per unit, fixed when it opens.
- **K1** — HTTP calls, files and mail after the commit, never inside the transaction.
- Write through models only — `create`, `update`, `delete`, a pivot model for relations. Never
  `DB::table` on an audited table, never `saveQuietly()`.

## The catalogue opt-out

A unit that mirrors what **code** declares (a sync worker) implements `CatalogWorkUnitInterface`,
lists its `tables()`, and writes one head without positions. Only an automation command may run it,
and none of its tables carries `#[Audited]`. Anything people decide is never catalogue.
@endif
