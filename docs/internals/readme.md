# DI internals

How Nette DI compiles a container, for agents editing it. The compiler is the
richest emergent model in the framework: five phases (Setup, Register, Discover,
Modify, Compile) driven by extension handlers across `Compiler`/`ContainerBuilder`/`Resolver`,
where **what is safe to do depends entirely on which phase you are in**. Split by seam:

- **[compilation.md](compilation.md)** — the phases, handler ordering, and the rule
  for when `ContainerBuilder` introspection is safe.
- **[config-loading.md](config-loading.md)** — config loading/merging, the NEON
  adapter, `%param%` expansion, and static vs dynamic parameters.
- **[resolution.md](resolution.md)** — the expression model, type resolution, the
  autowiring index, the `@service`→`Reference`→name translation, and argument
  autowiring.
- **[code-generation.md](code-generation.md)** — code generation per definition
  type, the Compile phase, and what the generated `Container` does at runtime.

## Who owns what

All in `src/DI`:

| class | role |
|---|---|
| `Compiler` | phase orchestration, config collection, extension registry, hooks |
| `CompilerExtension`, `Phase`, `Attributes\Hook` | handlers and their registration |
| `ContainerBuilder` | the definition graph + the `needsResolve`/`resolving` guards |
| `Compiler\Resolver` | per-definition type & argument resolution (also reused at runtime) |
| `Compiler\Autowiring` | the type → service-name index |
| `Definitions/*` | the recipe kinds (Service/Factory/Accessor/Locator/Imported), generic `Statement` |
| `Expression`, `Expressions/*` | values evaluated at build time: resolve type, complete, generate code |
| `Compiler\PhpGenerator` | emits the container class from completed definitions |
| `Container` | runtime base class: instances, `wiring`/`tags` metadata |
| `ContainerLoader` + `Compiler\DependencyChecker` | disk cache & expiration |
| `Config/*` | file loading & adapters, NEON → `Statement` |

The engine classes moved into `Nette\DI\Compiler` (and `Reference` into
`Nette\DI\Expressions`); the old names are aliases in `src/compatibility.php`.

## Two worlds

The container is **not built per request.** It is compiled **once** into an
optimized PHP class (cached on disk); later requests just `include` it. Everything
below runs only at (re)compilation.

| | at compile time | at runtime |
|---|---|---|
| what exists | **definitions** (recipes) in `ContainerBuilder` | **instances** in `Container` |
| `%param%`, `@service` | text markers being translated | already baked into code |

## The compile timeline

```
Loader.load()        configs from files; NEON → Statement/array; '@' in quotes → @@
Compiler::compile()
├─ processExtensions()
│   SETUP      extensions initialised one by one in Setup order: config merged &
│              validated, registerHooks(), its Setup handlers; repeated for added ones
│              ParametersExtension first → %param% expanded across the whole config
│              ExtensionsExtension → extensions: section registered
│   REGISTER   handlers register definitions   [types not reliable]
│   ServicesExtension → services: → Definition objects   [graph complete in count]
├─ DISCOVER    conditional registration; type lookups resolve lazily
├─ MODIFY      builder.resolve() before and after each handler → types & index ready
├─ builder.complete()   → argument autowiring; @service::CONST/::prop; type refs → names
└─ generateCode()       expressions → PHP; createServiceXxx(); COMPILE handlers on the class

RUNTIME (each request): new Container($dynamicParams); initialize(); lazy getService()
```

## The five most common mistakes

- **"I'll look services up by type in Register (`loadConfiguration()`)."** No — the
  graph is incomplete (user `services:` loads after the phase) and `getByType()`
  triggers a premature resolve of a partial graph. Move it to Discover or Modify
  (`beforeCompile()`). `findByTag()` is fine.
- **"A `getenv()` parameter differs per environment."** Only if it is **dynamic**;
  otherwise it is baked at compile time.
- **"`@Type` is immediately a service name."** No — it is a *type* reference, resolved
  to a name by autowiring in **complete**.
- **"`initialization->addBody()` runs at compile time."** No — it is PHP emitted into
  `initialize()`, which runs on **every** request. Keep it small.
- **"I can call `getByType()` during `resolve()`."** No — it throws
  `NotAllowedDuringResolvingException`.
