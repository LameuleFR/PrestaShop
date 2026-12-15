# Module Domain

## Purpose

Handles lifecycle operations for PrestaShop modules: install, uninstall, upgrade, reset, enable/disable, and upload. Does not manage module configuration (each module owns its own config) or tab registration (handled by event subscribers in the Adapter layer).

## Layers

| Layer | Path |
|-------|------|
| Core CQRS | `src/Core/Domain/Module/` — Commands, Queries, QueryResults, ValueObjects, Exceptions |
| Adapter | `src/Adapter/Module/` — handler implementations, `AdminModuleDataProvider`, `ModuleDataProvider`, `ModuleDataUpdater`, `Configuration/`, `Tab/`, `Repository/` |
| Back-office UI | `src/PrestaShopBundle/Controller/Admin/Improve/ModuleController.php` |
| Legacy classes | `classes/module/*.php` — `Module` (base class of every module), `CarrierModule`, `ModuleGrid`, `ModuleGraph` and their engines — do not add logic here |

## Non-obvious patterns

- The primary identity for most commands is `ModuleTechnicalName` (a string value object), not an integer `ModuleId`. `ModuleId` exists but is secondary.
- Tab registration/unregistration on module install/uninstall is handled by event subscribers in `src/Adapter/Module/Tab/` (`ModuleTabManagementSubscriber`), not in command handlers.
- `src/Adapter/Module/Module.php` is a domain wrapper around the legacy `Module` ObjectModel; it is not an ObjectModel itself.
- The legacy `Module` class is `classes/module/Module.php`, not `classes/Module.php`; adapters reference it via the `Module as LegacyModule` alias.
- The compatibility check (`src/Core/Module/CompatibilityCheck/`, `src/Adapter/Module/CompatibilityCheck/`) never runs in the calling process: fatal errors and loaded classes cannot be undone. `ModuleCompatibilityChecker` starts `bin/module-check` and reads the outcome file it writes, even on a fatal error; the process also writes it before each module, so a killed process still tells which module it was checking. When nothing names the module at fault, each one is checked alone, then the shop without any (at most N + 2 processes).
- Building the admin container deletes the `index.php` files of `src/Entity` in every enabled module (`PrestaShopExtension::preprendApiConfig()`), and the check enables the checked ones: checked and enabled modules having some are loaded from a copy, through a modules directory of links where the copy replaces the module and a Composer autoloader redirected to it, so `modules/` never changes.
- In that process, the kernel, the legacy container builder and `ContainerParametersExtension` each create their own Adapter `ModuleRepository`: the checked modules reach all of them through the static `ModuleCheckContext::current()`, which the repository adds to the enabled and installed modules. Outside a check it is null.
- A module checked from a zip (`--from-zip`) is extracted under `var/module-check/` and replaces its live version the same way. The autoloader is redirected because the root `composer.json` maps the classes of some modules to their live files. `ModuleZipProvider` reads `--from-zip` for both `prestashop:module` and `prestashop:module:check`.
- Naming: `ModuleCompatibility*` is the experimental API (checker, report), `ModuleCheck*` the `@internal` plumbing.

## Canonical examples

- `src/Core/Domain/Module/Command/InstallModuleCommand.php` + `src/Adapter/Module/CommandHandler/InstallModuleHandler.php`

## Related

- [CQRS Component](../../Component/CQRS/CONTEXT.md)
- `tests/Integration/Behaviour/Features/Scenario/Module/` — Behat behavior scenarios
