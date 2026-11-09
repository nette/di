# Compilation phases & introspection safety

`Compiler::compile()` runs four phases (`Nette\DI\Phase`), and the whole model hinges
on what each guarantees:

```php
$this->processExtensions();             // parameters, extensions:, Register phase, services:
$this->runPhase(Phase::Discover);
$this->runPhase(Phase::Modify);         // resolve before and after every handler
$this->builder->complete();             // argument autowiring, graph frozen
return $this->generateCode();           // generate the class, then the Compile phase
```

Register fills the graph unconditionally, Discover registers conditionally (what is
not there yet), Modify edits existing definitions with types resolved, Compile edits
the generated `ClassType`. What each guarantees is below.

## Handlers, not hand-ordered extensions

A phase is a list of handlers collected from all extensions: methods marked
`#[Nette\DI\Attributes\Hook(Phase::X, before: …, after: …)]` (private methods work), or
closures registered by `CompilerExtension::hook()` from an overridden
`registerHooks()`, which runs after the extension's config is set, so it can register
conditionally. Before a phase runs, its handlers are sorted by
`Helpers::sortByConstraints()`; without constraints they keep registration order
(extension order, then method order).

- `before`/`after` name **extension classes** (matched by `is_a` on the handler's
  owning extension), not extension names, and constrain against every handler of that
  extension in the phase. A class that does not exist is silently ignored (an optional
  extension may be absent), except a name resembling a present one, which warns.
- `after: '*'` means after every handler that does not itself say `after: '*'`
  (InjectExtension uses it). A cycle throws.
- A handler gets the `ContainerBuilder`, in Compile the `ClassType`; a `#[Hook]`
  method whose parameter type does not accept that throws when registered.
- A handler may schedule hooks into a **later** phase. Scheduling into the running or a
  finished phase throws (it would be silently dropped), and so does a Register hook
  ordered relative to `ServicesExtension`, which loads only after Register.

The legacy `loadConfiguration()` / `beforeCompile()` / `afterCompile()` still work:
`CompilerExtension::registerLegacyHandlers()` maps an overridden one onto Register /
Modify / Compile as an unconstrained handler. They are soft-deprecated in favour of
`#[Hook]`.

## What is not a phase

`processExtensions()` calls `loadConfiguration()` of three extensions directly:

1. **`ParametersExtension` + `ExtensionsExtension` first** (repeated while
   `extensions:` adds more). Parameters expand `%param%` across the *whole* config
   before any other extension gets its config; `extensions:` must register the rest
   before they are initialised (`setConfig()` + `registerHooks()`) and Register runs.
2. **`ServicesExtension` last**, after Register: the user `services:` section gets the
   last word and can override anything an extension registered. It is not a handler,
   which is why nothing in Register can be ordered after it.

Two errors are guarded: an extension added after the others were initialised (from
`registerHooks()` or a Register handler), and a config section with no matching
extension (with a "did you mean" suggestion).

## The built-in extensions, by phase

| extension | Register | Discover | Modify | Compile |
|---|---|---|---|---|
| `SearchExtension` | scans directories | adds classes not yet registered | | |
| `DIExtension` | excluded classes | | lazy proxies | container class, after `ParametersExtension` |
| `DecoratorExtension` | | | setup/tags, before `InjectExtension` | |
| `InjectExtension` | | | `after: '*'` | |
| `ParametersExtension` | | | | `getStaticParameters()` etc. |

Because Search adds its services in Discover, Decorator needs no ordering against it;
Inject runs last in Modify to see the setups added by everyone else.

## When `ContainerBuilder` introspection is safe

`ContainerBuilder` tracks `needsResolve` (set by adding or removing a definition, by
excluded classes and by a definition's notifier on a change of its type, autowiring or
creator; a setup or a tag does not set it) and `resolving` (`true` while `resolve()`
runs). The type-lookup methods (`getByType`, `getDefinitionByType`, `findByType`,
`findAutowired`) all route through a private guard:

- if `resolving` → **throw `NotAllowedDuringResolvingException`** (you are inside
  `resolve()`);
- else if `needsResolve` → **lazily run `resolve()`** first.

**`findByTag()` does not go through this guard** — tags don't depend on types, so
tag lookup works in **every** phase.

Two related traps: the guard is absolute — during `resolve()` even
`getByType($type, throw: false)` throws. And the queries differ: `getByType`/
`findAutowired` answer from the autowiring index (honouring `autowired: false` and
excluded classes), while `findByType` scans all definitions by declared type and
**ignores autowiring settings** — they can return different sets.

Phase by phase:

- **Register — type introspection is unreliable.** The graph is incomplete (other
  extensions and `services:` are not registered yet). A `getByType()` "works" but
  answers from a partial graph *and* forces a premature resolve. Rule: **only register
  definitions here; do not look up by type.** `findByTag()` is fine.
- **Discover — lookups are reliable, direct reads are not.** Every definition exists,
  and the guarded lookups resolve lazily, so "is there already a service of type X?"
  is answered correctly. But no resolve runs at the start of the phase, so
  `$def->getType()` read directly can still be `null` for a service whose type comes
  from its factory.
- **Modify — the right place to edit.** `ContainerBuilder::resolve()` runs before the
  phase and after every handler, so even a direct `getType()` is filled; the call is a
  no-op unless `needsResolve` is set. **Arguments are not yet autowired.** Edits and
  queries can interleave freely.
- **`complete()`** after Modify always resolves once more (a definition nested in a
  factory has no notifier), then detaches all notifiers — the graph is frozen from
  there on.
- **Compile** operates on the generated `ClassType`, not the builder.

| I want to… | phase |
|---|---|
| register a service | Register |
| register a service unless one of its type exists | Discover |
| look up by **tag** and edit definitions | any builder phase |
| look up by **type** and edit definitions | Modify |
| touch generated code | Compile |
| run code after container start | `$this->initialization` (see code-generation.md) |
