# Agent Guidelines for Librarian Repository

## UNTESTABLE REGRESSION LIST — MANDATORY CONSULTATION

**`UNTESTABLE_REGRESSIONS.md`** catalogues every area of this codebase where automated tests
cannot catch regressions (external APIs, real audio/image files, browser UI, TTY interactions,
streaming, email delivery, etc.).

**Rules — enforce before every change:**

1. **Before implementing any change**, read `UNTESTABLE_REGRESSIONS.md` and check whether the
   change touches any listed area.
2. **If it does**, explicitly warn the user about the specific untestable risk(s) before
   proceeding, and think extra hard about the implications.
3. **If the change introduces a new untestable area** (new external API, new file-dependent
   feature, new JS interaction, etc.), add it to `UNTESTABLE_REGRESSIONS.md` in the same
   commit.
4. **Never mark a task complete** without stating which untestable regressions (if any) were
   in scope and how you mitigated or noted them.

---


## Platform-Native Development Philosophy

- **"Let the platform do what it does best"** - Leverage platform strengths rather than creating complex abstractions
- **Avoid over-engineering**: Question whether custom abstractions add value vs. using platform solutions
- **Prefer**: Essential logging + coordination over complex resource management layers

## Mobile Development Notes

- When you install to a device or emulator, go ahead and launch the app

## Efficiency Guidelines

- **Build Tools**: When running fire-and-forget tasks (builds, tests, installs), use quiet/minimal output flags
    - **Gradle**: Use `--quiet` and `--console=plain`

## Script Options

- **MUST** support `-n` and `--dry-run` for a no-change preview in every script.
- **MUST** support `-h` and `--help` for usage information in every script.
- **MUST** support `-v` and `--verbose` for more detail in every script. Repeated `-v` flags (such as `-vv`) and a numeric `--verbose` level (such as `--verbose=2`) must increase the verbosity level.

## Implementation Best Practices

### Before Coding (Project-Specific Additions)

- **MUST** Follow TDD: scaffold stub -> write failing test -> implement
- **MUST** Keep the Blueprint updated
- **MUST** Keep the changelog updated
- **MUST** Store prompts in a file called prompts.md

### While Coding

- **MUST** Follow Kotlin/PHP null safety conventions
- **SHOULD** Use data classes for simple data containers; prefer sealed classes for state modeling (Kotlin)
- **SHOULD NOT** Extract a new function unless it will be reused elsewhere, is the only way to unit-test otherwise untestable logic, or drastically improves readability of an opaque block
- **MUST** Use null safety features of Kotlin and PHP (`?string` for nullable, never omit nullability)
- **SHOULD** Keep controllers thin and simple in Laravel
- **SHOULD** Use Eloquent for database access from Laravel
- **MUST** Use as little code in Blade templates as possible — prefer controllers, services, or separate JS files
- **MUST** Use a database abstraction layer for database access from Laravel
- **MUST** Laravel projects use Laravel 11+ (no Console Kernel.php, use bootstrap/app.php for scheduling)
- **SHOULD** Split classes over 1000 lines into smaller, focused pieces
- **MUST** Update openapi.json after any API change

### Testing

- **MUST** For Kotlin: colocate unit tests in `*Test.kt` in test directory matching source package structure
- **MUST** Unit tests for a function should be grouped under `class FunctionNameTest`
- **SHOULD** Unit-test complex algorithms thoroughly
- **SHOULD** Unit-test edge cases
- **MUST** Use Laravel's testing features
- **MUST** Use PHPUnit for testing
- **MUST** Name test methods using camelCase
- **SHOULD** Test the entire structure in one assertion if possible

### Tooling Gates

- **MUST** Run syntax check (`php -l`) for Laravel on all changed files
- **MUST** `php artisan test` passes for all modules
- **MUST** Run `phpcbf` on all changed PHP files

---

This repository is a Laravel 11+ audiobook management application with MySQL database, PHP backend, and jQuery/Vite frontend.

## TOP PRIORITY SAFETY RULES

- **MANDATORY WARNING**: The local database is live and contains real data. NEVER damage the database. Do not run any command or code path that could wipe, broadly reset, truncate, drop, or otherwise destructively alter live data.
- **CRITICAL**: Assume the database is _production_ and contains live data. NEVER execute commands that clear or destructively delete data, such as `php artisan migrate:fresh`, `php artisan migrate:reset`, `DB::raw('DROP TABLE...')`, or `rm -rf` on any user-facing file system paths.
- **LIMITED EXCEPTION**: Badge-related tables may be reset or reseeded when needed, but only if the work is strictly limited to badge tables and does not risk the rest of the database.
- **MIGRATIONS**: All migrations MUST be non-destructive (`Schema::table` or `Schema::create`). If a migration involves a destructive operation (like dropping a column), it MUST be protected by a manual review flag or an explicit user confirmation, and preferably a safe, non-destructive alternative like soft deletes or renaming should be used.
- **RESTORE**: If data loss occurs, immediately pause all work and instruct the user on restoration. Do not proceed until data integrity is confirmed by the user.

## Data Confirmation Integrity — CRITICAL

- **Once the user has confirmed/accepted data (e.g. metadata reviewed and approved during
  import), no code path may silently modify it before it is persisted.** This applies to
  every field — directory path, genre, author, series, anything else shown for confirmation.
- **There is no permissible exception.** Not to make a directory path unique, not to reuse
  an existing database record's stored value, not to fall back to a pre-review computed
  default, not for any other convenience.
- **If confirmed data cannot be used as-is, stop and get a new confirmation.** Where no
  re-prompt loop exists in the current flow, fail loudly (throw/log and skip that item)
  instead of silently substituting something else — never guess.
- **Precedent**: `BookImportService::assertDirectoryPathConfirmed()` is the pattern to follow
  — a single hard check placed immediately before persistence that throws with full context
  if confirmed data is unexpectedly missing, rather than falling back to a stale or
  independently-derived value.
- When reviewing or writing code anywhere between a user-facing confirmation step and the
  database/file write that follows it, treat any "fallback to a previously computed value"
  or "reuse an existing record's value" pattern as a bug by default, even if it looks like a
  reasonable convenience.

## Essential Commands

### PHP/Laravel Commands

```bash
# Run all tests
composer test

# Run specific test suites
composer test:api
composer test:web
composer test:cli
composer test:import
composer test:core

# Run single test (exact method name)
php artisan test --filter "testMethodName"

# Run tests for specific file
php artisan test tests/Path/To/TestFile.php

# Run tests with pattern matching
php artisan test --filter "AudibleTest"
php artisan test --filter ".*narrator.*"

# Code formatting
vendor/bin/pint app/  # Laravel Pint (opinionated formatter)
phpcbf app/  # PHP CodeSniffer fixer
phpcs app/  # PHP CodeSniffer check

# Static analysis
vendor/bin/phpstan analyse app/ --level=5

# Syntax check (quick validation)
php -l path/to/file.php
```

### JavaScript/Node Commands

```bash
# Build production assets
npm run build

# Development mode with hot reload
npm run dev

# Run Jest tests
npm test

# Run Jest in watch mode
npm run test:watch

# Generate coverage
npm run test:coverage
```

## Code Style Guidelines

### PHP

#### File Structure

- All PHP files must start with `declare(strict_types=1);`
- Use PSR-4 autoloading: `App\` for `app/`, `Tests\` for `tests/`
- Namespace declarations must match directory structure
- Ensure all code is PSR-12 compliant from beginning
- Set line length limit of 120 characters
- **MUST verify with `php -l` after updates** - no syntax errors
- **MUST check for missing imports after updates**
- **MUST check for missing dependencies after updates**
- **MUST always run code formatter after changes** (vendor/bin/pint or phpcbf)

#### Naming Conventions

- **Classes**: PascalCase (e.g., `BookController`, `MySqlService`)
- **Methods**: camelCase (e.g., `getBook()`, `updateBook()`)
- **Variables**: camelCase (e.g., `$userId`, `$bookData`)
- **Database fields**: snake_case (e.g., `user_id`, `created_at`)
- **Eloquent relationships**: plural (e.g., `authors()`, `narrators()`)

#### Laravel-Specific Rules

- Use Eloquent for all database access (no raw SQL queries)
- Keep controllers thin - move business logic to Services
- Minimize Blade template code - prefer controllers/services/JS
- Use Laravel 11+ patterns (no `app/Console/Kernel.php`, use `bootstrap/app.php`)
- Prefer dependency injection over facades where possible
- **MUST update openapi.json after any API change** as it is the source of truth for the API
- **MUST NOT access database from controllers** - must use DocumentStoreServiceInterface
- User authentication returns the Eloquent `App\Models\User` model from all guards (`DocumentUserProvider`); the legacy `DocumentstoreUser` wrapper is no longer the authenticated user
- Use Laravel Pint with config from `.pint.json` in project root if present
- **MUST use database abstraction layer for database access**
- **MUST use as little code in Blade templates as possible** - prefer controllers/services/separate JS files

#### Type Safety

- Always use strict types in method signatures
- Use `declare(strict_types=1);` at file top
- Use PHPStan level 5 analysis (baseline allowed in `phpstan-baseline.neon`)
- **MUST NOT** introduce any new PHPStan issues with any change
- **MUST NOT** update the PHPStan baseline without the express request of the USER
- Use null safety: `?string` for nullable, never omit nullability

#### Testing

- Use PHPUnit (not Pest)
- Test method names: camelCase, e.g., `testGetBookReturnsData()`
- Use Laravel's testing features (`actingAs()`, `actingAsUser()`, factory(), etc.)
- Place tests in matching directory structure under `tests/`
- Group tests by suite: `tests/Unit`, `tests/Feature`, `tests/Api`, `tests/Web`, `tests/Cli`, `tests/Import`, `tests/Core`

#### Code Organization

- Classes > 1000 lines: split into smaller, focused pieces
- Use traits for reusable behavior (e.g., `HandlesLibraryJson`)
- Implement interfaces for services (e.g., `DocumentStoreServiceInterface`)
- Use service providers for dependency injection
- Always use braces on if statements (no single-line if without braces)
- String concatenation using `.` should have spaces on both sides
- Using `!` for not should not have a space after it
- Use parentheses for instantiating new classes: `new ClassName()`
- `@param` in docblocks should use one space before and after type

#### Database Conventions

- **MANDATORY WARNING**: The local database is live. Never damage it. Protect all non-badge data from destructive changes at all times.
- **FORBIDDEN COMMANDS**: Never execute `php artisan migrate:fresh`, `php artisan migrate:reset`, `DB::raw('DROP TABLE...')`, `TRUNCATE`, or `rm -rf` on user-facing paths
- **ONLY ALLOWED RESET SCOPE**: If a reset/reseed is truly needed, it may apply only to badge tables, never the full database or unrelated user data
- **MIGRATIONS**: All migrations MUST be non-destructive. Destructive operations require explicit user confirmation and prefer safe alternatives (soft deletes, renaming)
- **MUST** Use Eloquent for database access
- **MUST** Use snake_case for database fields
- **MUST** Use camelCase for model attributes accessed via toArray()
- **MUST** Use PascalCase for classes
- **MUST** Always backup database before modifications
- **MUST** Implement comprehensive database operation logging
- **MUST** Add confirmation prompts for destructive operations
- **RESTORE**: If data loss occurs, pause all work and instruct user on restoration before proceeding

### JavaScript

#### File Structure

- Use strict mode: `(function (window, $) { "use strict"; ... })(window, window.jQuery);`
- IIFE pattern to avoid polluting global scope
- Module namespace: `window.BookForm = window.BookForm || {}`

#### Naming Conventions

- **Functions**: camelCase (e.g., `addNarratorRow()`, `initializeTemplates()`)
- **Variables**: camelCase (e.g., `$container`, `narratorArray`)
- **Constants**: UPPER_SNAKE_CASE (e.g., `window.GOOGLE_BOOKS_MATCH_LIMIT`)
- **CSS classes**: kebab-case (e.g., `.narrator-row`, `.add-narrator-row`)

#### jQuery Patterns

- Use `$` prefix for jQuery objects (e.g., `$container`, `$modal`)
- Use `$(document).ready()` for initialization
- Use event delegation for dynamic elements: `$(document).on('click', '.btn', fn)`
- Prefer `.prop()` over `.attr()` for properties
- Check element existence before operations: `if ($element.length) { ... }`

#### JavaScript Error Handling

- Use `console.error()` with descriptive prefixes: `[module-name] message`
- Check for required dependencies: `if (!$) { console.error("requires jQuery"); return; }`
- Validate data types before operations: `typeof text !== "string"`

#### Laravel Error Handling

- Use Laravel's exception handling mechanisms
- Log errors with `Log::error()` including context
- Use try-catch for external API calls
- Never expose sensitive data in exceptions

## Testing Strategy

### Test Requirements

- **MUST** write tests for each change
- **MUST** ensure all functions have tests
- **MUST** ensure all tests pass
- **MUST** run syntax check on all code
- **MUST** run code formatter on all code

### Running Tests

Always run relevant tests after changes:

```bash
# Quick single test check
php artisan test --filter "specificTestName"

# Run all related tests
php artisan test tests/Path/To/Module/
```

### Test Quality

- **MUST** parameterize inputs - don't hardcode literals
- **SHOULD** test edge cases and boundaries
- **MUST** use strong assertions (assertEquals over assertGreaterThanOrEqual)
- **SHOULD** test entire structures in single assertion when practical
- **MUST** mock external dependencies (API calls, file system)
- **MUST** use descriptive test method names in camelCase
- **SHOULD** express invariants/axioms over single hard-coded cases
- **SHOULD NOT** add trivial tests that can't fail for real defects

## Safety Checks

### Git Operations

- **Before reverting ANY commit for ANY reason, MUST create a git tag and prompt for confirmation**
- Always verify revert targets with `git log --oneline` before executing
- Use descriptive tag messages: `git tag pre-revert-[YYYYMMDD]-[feature]`

### Pre-commit Hooks

- **Syntax Check**: All PHP (`php -l`) and JS (`node --check`) files are verified for syntax before commit
- **Formatting**: Laravel Pint runs on staged PHP files
- **Static Analysis**: PHPStan runs on the `app/` directory
- **Testing**: Relevant tests (Import, Web, Api, Cli) or a smoke test are executed automatically

### Test Failure Policy — CRITICAL

- **ALL commits are blocked by any test failure.** Pre-commit hooks enforce this; never attempt to bypass them.
- **Pre-existing test failures are a higher priority, not lower.** A failure that predates current work is evidence of a prior process violation — a broken commit was already merged. It must be fixed immediately, before any other work continues.
- **"It was already failing" is never an acceptable reason to leave a test broken.** Discovering a pre-existing failure means the fix is now your responsibility, regardless of what caused it.
- **Never describe a failure as "pre-existing" and move on.** That framing is itself a process failure. Stop, diagnose, and fix it.

### Verification & Reporting

- **MUST double-check all changes stated in message responses** to ensure they actually exist in the current state
- Use `git diff`, `git status`, or file reading to verify changes before reporting
- Never claim changes are complete unless explicitly confirmed they are in place
- If uncertain about state, run verification commands before responding
- **NEVER** consider a task complete when any syntax errors exist. Run `php -l` on modified files to verify

## Commit Guidelines (Project-Specific)

- **MUST** make small, focused commits: one logical change per commit (one feature, one fix, one refactor)
- **MUST NOT** commit unrelated changes together. If the working tree holds several unrelated changes, split them
  into separate commits — stage by file, or by hunk (`git add -p`, or a filtered patch with `git apply --cached`)
  when one file mixes changes. Commit docs (CHANGELOG, BLUEPRINT, prompts.md, UNTESTABLE_REGRESSIONS) with the
  change they describe, not in a catch-all commit.
- **MUST** review `git status` and `git diff --stat` before committing, and group the changes by purpose first.
  When asked to "commit" with many unrelated changes pending, split them into several commits rather than one.
- Leave stray scratch files (plan dumps, previews, `tmp/` output) out of commits
- **MUST** prompt the user to commit and push if more than 10 files have been locally modified at the end of a response

## Shortcuts

### . (dot)
When user types ".":
```
Continue with your plan.
```

### send
When user types "send":
```
Commit changes made in this chat in as many commits as needed to be small and testable units of work.
```
