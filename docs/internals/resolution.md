# Type resolution, autowiring & references

Resolution has two steps with a strict ordering: **`resolve()` figures out types and
builds the autowiring index; `complete()` then autowires arguments.** They are
separate because argument autowiring needs a finished index. `resolve()` runs lazily
and repeatedly up to the end of the Modify phase; `complete()` runs once, after it.

## The expression model

Every value evaluated when the container is built is a `Nette\DI\Expression` with
three operations, matching the steps: `resolveType()` (the class it produces, if
any), `complete()` and `generateCode()`; plus `transformValues()`, through which
`Helpers::expand()`, `filterArguments()` and service-name prefixing walk into it.

- **`complete()` returns a new, completed expression; the original is unchanged.**
  The caller must store the result (`ServiceDefinition::complete()` replaces its
  creator and setups with it).
- `Nette\DI\Definitions\Statement` is the **generic, unclassified** form read from
  configuration. Its `complete()` specialises it by entity into a node of
  `Nette\DI\Expressions`: `Instantiation`, `Call`, `PropertyAccess`, `PhpCode`,
  `SpecialFunction` (`not()` and casts). So `instanceof Instantiation` is meaningful
  only on a completed expression.
- Those five extend `Statement` for backward compatibility; `Reference`,
  `PartialCall` (first-class callable `foo(...)`, made directly by the NEON adapter),
  `ConstantFetch`, `Expansion` and `ServiceCollection` (`typed()`/`tagged()`) extend
  `Expression` directly, so **`instanceof Statement` does not cover every
  expression** — test for `Expression`.
- `@service()` (a fresh instance of a referenced service) completes to a `Call` of the
  container's own `createServiceXxx()` method.
- `Resolver::completeStatement()`, `resolveEntityType()`, `normalizeReference()` and
  `PhpGenerator::formatStatement()` are deprecated wrappers over these methods.

## `resolve()` — types and the index

`ContainerBuilder::resolve()` returns at once unless `needsResolve` is set. Otherwise
it sets `resolving = true`, runs `resolveType` on every definition (guarding circular
references via `SplObjectStorage`; a type that stays unknown throws `Type of service
is unknown`), then `Autowiring::rebuild()`, then clears the flags.

`resolveType` derives a service's type from its `type` or its creator's
`resolveType()` (a factory method's return type, the class, or a reference); an alias
(entity is a `Reference`) is automatically `autowired = false` (only when autowiring
was left at the default `true`). **It resolves only the type, not arguments** — the
arguments need the index that this pass is still building.

`Autowiring::rebuild()` maps **every type of each definition** (class + parents +
interfaces) to a service name across two levels — **highPriority** (preferred, normal)
and **lowPriority** (suppressed, e.g. when another service is marked preferred via
`autowired: Type`). `autowired: false` keeps the type out of the index entirely;
`autowired: [A, B]` narrows which types the service is visible for.

## `@service` → `Reference` → name is a three-step translation

The translation is spread across phases by how complex the string is:

| form | becomes an expression at | resolves to a concrete service at |
|---|---|---|
| entity of a `Statement` (`@foo` as factory) | parse (`Statement` ctor) | complete |
| an argument `@foo` / `@Type` | definition loading (`Helpers::filterArguments`) | complete (`Reference::complete`) |
| `@foo::CONST`, `@foo::prop` | complete (`Resolver::convertReferences`) | complete |
| a type reference `@Type` | as above | complete (`getByType`) |

- `filterArguments` only catches a **bare** `@name`/`@Type` (regex
  `#^@[\w\\]+$#D`) → `new Reference(...)`. It does **not** catch `@foo::bar`.
- `convertReferences` (inside `Resolver::resolveArguments`) is the smart pass:
  `@service` → `Reference`; each further `::member` goes through `Helpers::accessMember()`,
  the same convention the NEON chains use: `::CONST` (a capital first) → `ConstantFetch`,
  `::$prop` → a static `PropertyAccess` on the type, `::prop` → a `PropertyAccess`
  reading the property; `@@x` → the literal `@x`.
- A member written without parentheses that the class has only as a method fails with
  a hint to add `()` (`PropertyAccess::checkIsNotMethod`).
- A `Reference` may hold a **name** (`isName`), a **type** (`isType` — contains `\`,
  so a namespaceless `@Foo` is a *name* reference, not a type), or **self**
  (`isSelf`). `Reference::complete()` verifies a name reference (rewriting a reference
  to the service itself to `Reference::Self`), and **resolves a type reference to a
  name via `getByType()`** — but if that lookup can't run yet (mid-resolve →
  `NotAllowedDuringResolvingException`), it **leaves the reference typed** and
  resolves it later.

That last point is the bridge: **autowiring lookup is not performed during `resolve()`**
(the index may be incomplete), it is deferred to complete.

## `complete()` — argument autowiring

`ContainerBuilder::complete()` re-`resolve()`s (types current), then **detaches the
change-notifier from every definition** (the graph is frozen from here), then runs
`completeDefinition` on each. The heart is `complete()` of `Instantiation` and
`Call`: each reflects its target, **fills missing arguments by autowiring**, then
completes the arguments through `Resolver::resolveArguments()` (references converted,
nested expressions completed, `typed()`/`tagged()` expanded to an array of
references). `PartialCall` completes only its bound arguments, never autowires. Once the arguments are
complete, each one passed to a `#[SensitiveParameter]` (of any type, variadics
excepted) is formatted to PHP on the spot and wrapped in a `/*sensitive{*/…/*}*/`
literal, which Tracy masks. This must not move into the static
`autowireArguments()`: `Container::createInstance()` and `callMethod()` use it at
runtime, where a literal would replace the real value.

Argument autowiring respects positional and named arguments and variadics, and
resolves a missing object / `Type[]` argument through a getter — `getByType($type)` for a single service, or all
autowired services of the type for an array. **This is where type-based autowiring
actually happens** — in complete, with a finished index — which is why type
references were left unresolved during resolve. A special case: a service's own
setup may autowire *itself* (`currentServiceAllowed`), and `getByType` returns
`Reference::Self`; in the creator/constructor the same situation is forbidden and
throws `MissingServiceException`.

## Definition types

Each service kind is a `Definition` with the triad `resolveType` / `complete` /
`generateCode` (which returns the body of the factory method; `generateMethod()` is a
deprecated bridge that `PhpGenerator` still calls, so a subclass overriding it keeps
working):

- **`ServiceDefinition`** — a normal service. A pure alias (`Reference`, no args/setup)
  completes to `$this->getService('name')`; otherwise creator and setups are autowired;
  `generateCode` emits `return new Foo(...)` (or `$service = …; $service->setup();
  return $service;`), wrapping in `newLazyGhost(...)` when `lazy` and eligible (among
  other things, the completed creator must be an `Instantiation`).
- **`FactoryDefinition`** — a factory generated from an interface. Type is the
  interface; it **matches `create()`'s parameters to the constructor's by name**;
  `generateCode` emits an **anonymous class** implementing the interface.
- **`AccessorDefinition`** — an anonymous class whose `get()` returns an existing
  service.
- **`LocatorDefinition`** — a bundle of factories/accessors (fixed-name
  `getXxx()`/`createXxx()` methods or dynamic `get($name)`/`create($name)`).
- **`ImportedDefinition`** — resolve/complete are empty; `generateCode` emits a body
  that **always throws** ("must be added using addService()") — the instance is
  supplied at runtime via `Container::addService()`.
