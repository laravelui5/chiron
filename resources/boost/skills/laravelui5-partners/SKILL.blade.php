---
name: laravelui5-partners
description: >-
  Work with the LaravelUi5 partner model — the one identity the SDK authorizes. Use this when
  connecting your User model, when asking "who is the actor", when modelling companies, people,
  departments, contacts or supplier relationships, or when the word "role" has become ambiguous.
  Covers the users.partner_id bridge and HasPartnerInterface, the four different things called
  "role" and how to tell them apart, PartnerType, org partners vs tenant, the installation's three
  rows (platform owner, operator, tenant) and the automation actor, and the #[PartnerRole] /
  #[RelationshipType] catalogs, and — since SDK 4.2 — the Partners API: changing partner master data
  through its ports and taking part in every change as a vetoer. Triggers: "partner", "who is the current user", "users.partner_id",
  "HasPartner", "customer", "supplier", "employed_by", "acts_for", "contact person", "operator",
  "tenant", "automation actor", "system_level", "org partner", "which role do I mean", "sdk_partners",
  "change a partner", "end an employment", "assign a role", "vetoer", "PartnerChangeRefusedException", "objection",
  "given()".
license: MIT
metadata:
  author: laravelui5
---

@if (! class_exists(\LaravelUi5\Sdk\SdkServiceProvider::class))
# There are no partners in Core

`laravelui5/core` is **stateless about the organisation**: it knows artifacts, routes, manifests and
the execution pipeline, and nothing about users, tenants, partners or roles. That is a deliberate
refusal — a kernel that assumes an identity model cannot be used by an application that has a
different one.

So in a Core-only host, identity is **entirely yours**: your `users` table, your policies, your
gates. Core's `Ui5ContextInterface` carries only the resolved `artifact()` and the request
`locale()`.

The partner model — one table for organisations, people and departments, with time-bound roles,
memberships and delegations — is `laravelui5/sdk`
(**laravelui5.com/sdk/partners/**).
@else
# The partner model

## One identity, and a login is not it

**Everything the SDK authorizes is a partner**: an organisation, a person or a department
(`PartnerType::Organization` / `Person` / `Department`). Customers' companies, their employees, your
own organisation and the platform owner all live in **one table, `sdk_partners`**.

**A login is not a partner.** Your `users` table stays yours and points at a partner. A login object
is optional, and a partner has at most one. Three consequences worth internalising:

- **Partners who never sign in are first-class** — a supplier, a department, a customer's company all
  have memberships and roles of their own.
- **The sign-in mechanism is yours.** The SDK owns no `users` table and no sign-in.
- **Ending access does not erase the person.** Removing access deletes a login object; the partner
  and its history stay.

## The bridge

```php
$table->unsignedInteger('partner_id')->nullable()->after('id');
$table->foreign('partner_id')->references('id')->on('sdk_partners')->nullOnDelete();
```

```php
class User extends Authenticatable implements HasPartnerInterface
{
    use HasPartner;
}
```

`HasPartnerInterface` asks for exactly one method — `partner(): ?Partner` — and the trait answers it
with a `belongsTo` on `partner_id`. **That method is the whole contract.** If your mapping is
different (by email, through another column, from an external directory), implement it yourself.

## Four different things are called "role"

Mixing these up costs an afternoon. Ask which question you are answering:

| Concept | Answers | Lives in | Grants access? |
|:---|:---|:---|:---|
| **System level** | where does this partner stand in the installation | `sdk_partners.system_level` | **no** |
| **Role** | what may this partner **do** | `sdk_role_assignments` | **yes** — with abilities and groups |
| **Membership** | whom does this partner **stand for** | `sdk_partner_relationships`: `employed_by` (employment, always at the organisation) or `acts_for` (by commission); the department a person works in is `member_of` | no, but it **scopes data** |
| **Partner role** | what **function** does this partner have in the business | `sdk_partner_role_assignments` | no |

And the fourth splits again, by the catalog row's `PartnerRoleScope`:

- **`Structural`** — the business **classification** axis: `customer`, `supplier`. Drives the master
  filter, deduped by code, **current-window only** so expired classifications drop off.
- **`Functional`** — the partner **functions**: `primary_contact`, `bill_to`. This is the Contacts
  card — a person in a function for an organisation.

**Neither is security.** Security is `sdk_role_assignments`, the Authorization tab. A `customer`
classification grants nothing.

## The actor, the org, and the tenant are three things

```php
$context->actor();                    // the partner this request acts as
$context->principal();                // who is really signed in (differs under impersonation)
$context->primaryOrgPartner($at);     // the org the actor stands for (primary employed_by or acts_for), at that moment
$context->orgPartners($at);           // all of them
$context->tenant();                   // the company this installation runs for — the account boundary
```

**Org partners are actor-related** — the business the signed-in person acts on behalf of. **The
tenant is site-related** — the account boundary. They are not the same question and they never
collide.

Both org accessors take an explicit `Carbon $at`, because memberships are time-bound, and both are
**fail-closed**: no active primary `employed_by` or `acts_for` at that moment returns an empty result,
never "everything". Use `acts_for` for someone who works for an organisation without being employed by
it — a freelancer, an agency's administrator; HR views (colleagues, contacts) read `employed_by` only.

## The installation: who owns, who runs, for whom

Every database answers three questions with one row each, found **by key, never by a configured id**:

| Row | Level | Written by |
|:---|:---|:---|
| **Platform owner** — Pragmatiqu IT GmbH (`PlatformOwner::KEY`), with its department *Support@Pragmatiqu* | `PlatformOwner` | `ui5:intake`, kept by `ui5:sync` |
| **Operator** — whoever runs the installation; its `ext_ref` is `App\Installation::OPERATOR_KEY` | `OperatorAdmin` | `ui5:intake` |
| **Tenant** — the company it runs for; the organisation the operator's `operator_for` points to | `TenantAdmin` (in-house: the operator's own row) | `ui5:tenant` |

A new database is built by `ui5:intake` → `ui5:sync` → `ui5:tenant`. `ui5:tenant` also seats the **first
chair** — one person on `OperatorAdmin`, acting for the operator, with a login; everyone else is seated in
the Partners app. `App\Installation` (generated by `ui5:intake`, committed) holds the operator key and the
installation's values as constants; inject `InstallationInterface`, never resolve `App\Installation`.

## The automation actor — who wrote, when nobody did

When a write happens that no person made — `ui5:sync`, an automation command and the jobs it dispatches — the
**automation actor** is recorded as its author: the partner whose e-mail the SDK setting `automation_actor`
names, by default `support@pragmatiqu.io` (the support department). The operator may name another partner
of any type in the Settings app. A missing partner stops the run.

**It records who wrote. It is not an account that signs in, and it grants nothing.**

## The two catalogs

Partner roles and relationship types are **Customizing** — declared in code as repeatable
attributes, reconciled into their tables by `ui5:sync`:

```php
#[PartnerRole(code: 'customer', scope: PartnerRoleScope::Structural, name: 'Customer', icon: '…')]
#[RelationshipType(code: 'employed_by', name: '…', directionalName: '…', reverseName: '…', scope: …)]
```

The SDK ships `employed_by`, `acts_for`, `owns`, `shareholder_of`, `member_of`, `successor_of`,
`affiliate_of` and the three rungs of a tenant's ladder (`LadderRung`: `operator_for`, `consultant_for`,
`it_contact_for` — one holder per rung at a time; the Partners app refuses a second).

**A person is `employed_by` its organisation directly, never by a department** — the department is `member_of`. An
employment at a department is refused (since SDK 4.2 an objection of the Partners API, before an exception of the
model): it would make the department the person's organisation, and everything scoped to it would see the department
instead of the company.

**What held is ended, never deleted** (since SDK 3.5). Relationships, classifications and contacts are dated rows; removing one that
has held sets its `valid_until`, only a row that never held is deleted. An edit changes only what describes an edge
(the function title); a different primary flag ends the edge and begins a new one; a different **type** is refused
(`RelationshipTypeByEndException`) — end it and create one of the other type. The same edge twice at the same time is
refused; one after the other is fine. Relationships are audited.

They are the **vocabulary**, not the assignments. See the `laravelui5-settings` skill,
`references/customizing.md` — and never write to those tables at runtime, because the next sync
deletes undeclared rows.

## Changing partner master data — the Partners API

*Since SDK 4.2.* Partner master data changes **through five ports only** — `@api` Laravel services in
`LaravelUi5\Sdk\Partners\Contracts`, injected like any service:

| Port | Changes |
|---|---|
| `PartnersInterface` | a partner (`create`, `update`, `archive`, `restore`) and its profiles |
| `RelationshipsInterface` | an edge: `begin`, `end`, `describe`, `setPrimary` |
| `PartnerRolesInterface` | a partner role: `assign`/`end` at a home, `linkContact`/`unlinkContact` |
| `AddressesInterface` | an address, by its id |
| `AuthorizationsInterface` | roles, scoped roles, groups, abilities |

The models' write surface is internal; their `#[ReadSurface]` is what you read. **Time is a day you pass:** a begin
holds from `$from`; an end takes `$at`, the first day it no longer holds (a row that never held is deleted). A port
writes in a run — an action, an audited job, an audited command. In an action's handler:

```php
try {
    $this->relationships->end($partner, $org, RelationshipTypeCode::EmployedBy, $at);
} catch (PartnerChangeRefusedException $refused) {
    return $refused->rollback($transaction);   // every objection as an error, a 422
}
```

## Taking part in every change — a vetoer

When your module derives from a partner — a cost centre from an employment, open items from a customer —, it does
not listen for model events. It registers a **vetoer** (`PartnerChangeVetoerInterface`) by container tag:

```php
$this->app->tag([HomeCostCentreVetoer::class], PartnerChangeVetoerInterface::class);
```

- **`review(PartnerChange $change): list<Objection>`** — why this change must not happen. Reads, never writes. Every
  vetoer is asked and **all** objections are collected; one or more and nothing is written.
- **`apply(PartnerChange $change): void`** — the change went through: act on it, in the same unit of work. An
  exception here rolls the whole unit back.
- **An objection** is a reason in **your module's bundle** — `Objection::of('…', from: YourApp::NAMESPACE, params:
  […])` — and, where you have one, an `AbstractIntent` into the app where the reason is fixed (`action:`). The client
  shows it as the message's active title in the message popover and jumps on a press (Core 8.4+) — give an action only
  where the fix lies elsewhere than the page the person is on.
- `PartnerChange` names the `port` and the `verb`, the `partner`, the `type` (the code), `related`/`on`,
  `from`/`until`, `before`/`after` and the `run` (automation or a person).

The SDK's own rules are vetoers too — the shape, the ladder, the platform owner's rows — and object the same way.

**In tests**, write partner master data with `given()` from `laravelui5/sdk-testing` (dev): `given()->partner([...])`,
`relate()`, `classify()`, `role()`, `scopedRole()`, `group()`, `abilityOf()`, `address()` — through the same ports,
so a test meets the vetoers production meets.

A test that calls a port or a unit of work **itself** names the trigger it stands for: at its signature
`it('…', inAction(function () { … }))` (also `inCommand`, `inAutomationCommand`, `inJob`, `inRun($run, …)`), or for
one step `runAsAction(fn () => …)` (also `runAsCommand`, `runAsAutomationCommand`, `runAsJob`, `runAs($run, …)` —
since SDK 4.6). Never `Operation::ofRun()` or a `RunContext` of your own where a helper says it.

## Do not

- **Do not read the actor from `Auth::user()`.** Use `$context->actor()`.
- **Do not confuse `actor()` with `principal()`.** Under impersonation they differ, and using the
  wrong one is a silent privilege bug.
- **Do not confuse an org partner with the tenant.**
- **Do not configure a partner id for an installation role.** The platform owner, the operator and the
  tenant are found by key and relationship; the automation actor by the setting's e-mail.
- **Do not treat a `customer` or `supplier` classification as a permission.**
- **Do not call `orgPartners()` without the time** — employment windows are why it takes one.
- **Do not employ a person by a department.** `employed_by` the organisation, `member_of` the department.
- **Do not delete a relationship or a classification that has held.** End it; the history is what the Foundation and
  the audit read.
- **Do not write the partner models** (`Partner`, `PartnerRelationship`, `PartnerRoleAssignment`, `PartnerAddress`,
  `RoleAssignment`, `GroupAssignment`, `AbilityAssignment`) — since SDK 4.2 they carry no guard; the rules live in the
  ports' vetoers. Change through the ports; take part through a vetoer, never a model event.
- **Do not model a login as a partner**, or delete a partner to remove access. Delete the login
  object.
@endif
