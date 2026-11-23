# Changelog

Notable changes to Laravel Vox are documented here. See the [README](README.md) for installation, configuration, and command examples.

## 1.4.0 — 2026-11-21

- Stop relying on the application's PHP limits. Dashboard pages, write operations and every `vox:` command now raise the memory limit to at least `vox.memory_limit` (previously only writes did) and the execution time to at least the new `vox.time_limit` (`VOX_TIME_LIMIT`, 300 seconds by default; `0` is unlimited, `null` keeps PHP's limit).
- Fix the Publish page running out of memory on large projects: it loaded every approved translation with all its values to count them. It now reads plain rows in chunks. The Checkpoints page no longer loads the full contents of 25 checkpoints at once.
- Fix adding a language timing out on large projects. It scanned the source code and re-synchronized every language in one request; it now records only the new language's values and falls back to a full sync only when the files hold keys the database does not know. The **Use default language wording** option no longer runs a sync either when the database is up to date.
- Sync's **Translate with AI now** no longer translates inside the add-language request. The language is added first, then the page translates it in short requests with progress and **Stop**, saving drafts for review. Approve and publish them to make them live. `vox:add-locale --translate` is unchanged.
- When a request is ended by PHP's time or memory limit while changing translations, language files are put back as they were. Previously the database rolled back but the files stayed, which could leave a half-added language that could neither be used nor added again. Staging folders left in `storage/vox` by such a request are removed on the next write.
- Fix AI batches that mix target languages putting a translation under the neighbouring language, for example German text saved as Arabic, when the model answered with a JSON list or zero-based IDs. Replies are now matched strictly to the requested items, and a reply that cannot be matched is refused.
- Make wrong-language AI output less likely: prompts name the language ("Greek (el)") instead of the bare code, batches hold one target language wherever a language has several items, IDs of mixed batches carry the locale code, and a translation written in the wrong script for its language is requested again.
- Keep the Manage selection while moving between pages, and add **Select all N matching** and **Clear**. Approval and **AI translate missing** work on selections of any size; deleting keys stays page by page.
- `vox:publish` reports how many values and files it wrote and what it left out: drafts awaiting approval, values still flagged as missing and orphan keys. It says so when there was nothing to publish.
- Speed up every sync: the values of a key are read in one query instead of one per language, and checkpoints hold their before-images in less memory.

## 1.3.2 — 2026-11-05

- With custom wording retention off, the Manage **Custom wording** badge, status filter and key-editor block are hidden, since they could only show stale markers.

## 1.3.1 — 2026-11-05

- Fix adding a language writing base language wording into its files without the missing-translation flag when fallback rules for that locale code were left in the database (for example after reverting `lang/` or restoring a database or checkpoint out of step with the files). Adding a language now clears its stale fallback rules first; the audit entry records how many were cleared.

## 1.3.0 — 2026-11-05

- Rename "published overrides" to **custom wording** and "application wording" to **default wording** throughout the dashboard: the Manage badge and status filter read **Custom wording**, the key editor shows "Custom wording · live" next to "Default wording · from the files", and **Remove published override** is now **Use default wording**. Locales that follow the base language read "Follows base language" instead of "Using default". Payload keys, the `published-overrides` filter value, routes and `data-test` attributes are unchanged.
- Publishing marks a value as custom wording only when its text differs from the default wording in the files; publishing text equal to the default clears the marker. A deploy whose release ships the custom text as its new default clears the marker too. Existing redundant markers clear on the next `vox:deploy` (retention on) or the next sync (retention off).
- When a release changes the default wording underneath custom wording, `vox:deploy` keeps the custom wording live and adds the new default to Sync review as a change from local files, so it can be accepted or kept.
- Add `VOX_RETAIN_CUSTOM_WORDING` (`vox.publishing.retain_custom_wording`). By default custom wording is retained everywhere except the `local` environment; set it to `false` to have Vox never mark custom wording and treat language files as the source of truth on sync, or `true` to always retain it.
- **Use default wording** refuses keys without default wording and defaults that are still missing-translation placeholders, and the key editor hides the button for them ("No default wording. This key is managed in Vox.").
- Sync review selection tokens no longer include the custom wording marker, so clearing markers during a deploy does not invalidate an open review.
- The publish error for a locale that follows the base language now reads "Base language wording missing for [key]".

## 1.2.2 — 2026-10-21

- Fix empty-array placeholders in the base locale, such as Laravel's `'attributes' => []` in `validation.php`, being written into other locales as flagged missing translations (`'🚩attributes'`). They are now copied as `[]` and no longer treated as obsolete. Fix existing flagged values by hand.

## 1.2.1 — 2026-10-21

- Batch AI translation: values are sent to OpenAI or Claude up to 25 at a time instead of one request per value, which makes **AI translate missing**, **AI translate a locale**, per-key translation into several locales, `vox:translate` and `vox:add-locale --translate` much faster. A value whose batched reply is missing or breaks a placeholder is retried on its own. Custom drivers keep working one value at a time; implement `BatchTranslationDriver` to batch them.
- `vox:translate -v` lists each key with its source and translation instead of the raw prompt.

## 1.2.0 — 2026-10-21

- Separate the locales the dashboard manages from the locales the application serves. `VoxLocaleResolver::managedLocales()` includes languages added through Vox and stored in its database; `publishedLocales()` reads only configuration and files, so runtime endpoints and route registration no longer need the Vox database. This fixes booting a fresh checkout before `vox:setup`, which failed because the SQLite file did not exist yet.
- Breaking: `resolveLocales()`, `resolveLocalesWithBase()`, `resolveFileLocales()` and `resolveRuntimeLocales()` are renamed to `managedLocales()`, `managedLocalesWithBase()`, `sourceLocales()` and `publishedLocales()`.
- Discover `auto` locales from both language directories and `lang/{locale}.json` files instead of only the first kind found. Vendor translations do not add locales.
- Add `callback` locale mode, with locales registered through `LaravelVox::resolveLocalesUsing()`. `laravellocalization.supportedLocales` is no longer read implicitly; register it as a callback instead.
- In `configured` and `callback` modes, Sync warns about languages added through Vox that the application does not declare, and about declared languages without language files, which can now be added from Sync.
- Add **AI translate a locale** in Manage: translate every missing value of one locale as drafts for review, in batches with progress and a Stop button.
- Add `--locale` to `vox:translate` to translate only the given locales.
- Add `vox:add-locale {locale} {--translate} {--follow-default}` and `vox:remove-locale {locale} {--force}` commands, matching Sync's Application languages actions.
- Fix the dashboard requesting chunk preloads from `/vox/assets/` instead of `/vendor/vox/assets/`, which logged a 404 for each preloaded chunk on every page.
- Label the Manage header action **AI translate a locale** so it is distinct from the selection's **AI translate missing** action.
- Fix **AI translate missing** and **AI translate a locale** in Manage failing after PHP's 30-second execution limit. Each request now stops starting AI calls after about 20 seconds and hands the rest back to the page, which repeats the request until the work is done; the execution timer is also restarted before each AI call so one slow provider response cannot end the request.
- Show progress while AI translating a selection ("Translating N of M…" with a progress bar) and while the first batch of a locale translation is running.

## 1.0.19 — 2026-10-12

- Ensured compatibility with Inertia v2 consumers
- Fixed vendor translations parsing
- Retain "The given data was invalid." by default because Laravel and Laravel MCP request it through translator objects that static discovery does not detect.

## 1.0.18 — 2026-10-10

- Treat an empty string as deliberate wording instead of a missing translation. Only absent and marker-prefixed values are missing: blank values leave the Missing filter, are published once approved, and are no longer filled by `vox:translate` or by AI translation of selected rows. In the key editor, AI translation still fills fields that are empty.
- Stop creating empty values for locales left unfilled when saving a key or creating a dynamic translation, so they stay missing.
- Use one availability check for every AI feature. With the `null` driver or an OpenAI driver without a key, the dashboard, its endpoints and `vox:translate` all report that AI translation is not configured; `vox:translate` no longer copies the base wording into other locales.
- Disable the key editor's AI actions when the base wording is flagged or only repeats a placeholder-style key.
- List GPT-6 and later OpenAI text models in Settings instead of only the GPT-5 family, recommend `gpt-6-luna` and make it the default model, and request the lowest reasoning effort each model accepts so translations do not pay for reasoning tokens.
- Add a Claude translation driver (`VOX_TRANSLATE_DRIVER=claude` with `ANTHROPIC_API_KEY`), including model discovery in Settings and AI wording choice in Sync. It defaults to `claude-haiku-5-5`.
- Keep completed work when an AI provider fails part-way through a job, such as when credits run out: `vox:translate` saves progress and exits with the provider's message, AI translation of selected rows saves the finished drafts, and adding a language with AI flags the values it could not translate. Provider errors now show the provider's own message instead of a truncated HTTP response.
- Reorganise internal classes into `Ai`, `Translation\Files`, `Translation\Locales`, `Translation\Publishing`, `Translation\Remote`, `Translation\Scanning` and `Translation\Sync` namespaces. `Http\Middleware` classes, the consumer JavaScript path, commands, routes and configuration keys are unchanged.

## 1.0.17 — 2026-10-10

- Offer to install the `laravel-vue-i18n` npm package during interactive `vox:setup` for Vue applications that lack it, choosing npm, pnpm, Yarn, or Bun from the lockfile. Unattended runs (`--force` or `--no-interaction`) only print the command.
- Stop the Vite plugin with the install command when `laravel-vue-i18n` is missing, instead of failing with a module resolution error.

## 1.0.16 — 2026-10-03

- Fit translation spinner messages to the terminal width, accounting for the spinner symbol and Unicode display width, to prevent wrapped messages from leaving blank lines during translation.

## 1.0.15 — 2026-09-23

- Reduce sync memory use by filtering seen translation and value IDs before loading models, preserving unchanged source occurrences, and batching occurrence inserts.
- Read and compare checkpoint tables in chunks, releasing unchanged snapshot rows during comparison while preserving the checkpoint format and restoration behavior.
- Skip unused remote candidate reads during deployment and restrict override publishing reads when fallback rules permit.
- Add a configurable `VOX_MEMORY_LIMIT` minimum of `256M` for mutation operations, preserving higher or unlimited PHP limits. Set it to `null` to keep PHP's existing limit; report a configuration error if the server prevents an increase.

## 1.0.14 — 2026-09-22

- Add language removal in Sync with a simple confirmation and no typed confirmation phrase.
- Remove dashboard-added language files, runtime catalogues, translation values, fallback rules, and sync review data together, while preserving other languages and shared keys.
- Protect default, fallback, and application-configured languages; roll back failed removals and support restoration through automatic checkpoints.

## 1.0.13 — 2026-09-22

- Place language and group fallback controls after the Groups selection on the Manage page.

## 1.0.12 — 2026-09-22

- Add publishable fallback rules for entire languages, groups, and individual translation keys, with controls on the Manage and Publish pages.
- Add incremental translation checkpoints with configurable retention, defaulting to the latest 50 checkpoints.
- Make translation archive imports atomic so a failed import leaves existing translations intact.
- Show published overrides alongside drafts and clarify translation wording states during management and sync review.

## 1.0.11 — 2026-09-15

- Query review states, counts, and pages without hydrating the entire translation snapshot; preserve stale-decision checks and limit individual reviews to selected candidates.
- Skip rebuilding sync review data on unrelated partial Inertia requests, including deferred application counters.
- Explain automatic frontend translation discovery in the feature overview, including group-based selection, JSON inclusion, and configuration for dynamic keys.

## 1.0.10 — 2026-09-15

- Batch remote snapshot imports, including existing comparisons and local translations, to bound memory use during first and repeated pulls. Preserve atomic imports, baseline updates, and detection of disappeared values.

## 1.0.9 — 2026-09-15

- Skip unchanged remote comparison writes and revision bumps, preserving open reviews across identical pulls. Pull audits now include checked and changed counts; baseline and availability changes still update comparison records.

## 1.0.8 — 2026-09-15

- Build remote review pages in batches to reduce memory usage for large snapshots while preserving filters, totals, and bulk-selection tokens.

## 1.0.7 — 2026-09-15

- Speed up remote snapshot validation with direct format checks, preserving field, size, namespace, and duplicate checks without constructing a Laravel validator for every value.
- Document the application Composer hook for refreshing manager assets after updates, including migration and deployment requirements.

## 1.0.6 — 2026-09-15

- Allow remote snapshots to preserve translation keys longer than 255 characters instead of rejecting the export with HTTP 422.

## 1.0.5 — 2026-09-15

- Reduce remote translation snapshot memory usage by loading translations in batches and validating entries individually.
- Rename “Pull drafts” to “Pull including drafts” and clarify that unpublished wording is included.

## 1.0.4 — 2026-09-15

- Clarify remote-server deployment steps, persistent storage requirements, command responsibilities, frontend build ordering, and retries.

## 1.0.3 — 2026-09-15

- Batch synchronization and publishing queries to avoid oversized SQLite parameter lists and reduce model memory usage. File updates remain accumulated across batches before writing.

## 1.0.2 — 2026-09-15

- Allow `vox:compile` to build frontend translations before the Vox database exists, using application locale configuration and language files.

## 1.0.1 — 2026-09-15

- Enable frontend runtime translation delivery by default in PHP and the Vite plugin. Set `VOX_FRONTEND_RUNTIME_ENABLED=false` to retain bundled delivery.
- Existing published configuration is not overwritten: align its runtime setting with Vite, then restart Vite or rebuild when changing delivery modes.

## 1.0.0 — 2026-09-15

Initial public release for Laravel 12 and 13.

### Translation discovery and storage

- Scan PHP, Blade, JavaScript, TypeScript, and Vue for translation usage, including supported dynamic expressions and plural helpers.
- Bind dynamic key patterns to enums, explicit lists, provider classes, or callbacks; protect key families through retention rules.
- Support PHP and JSON translations, flat or nested PHP arrays, nested group folders, and vendor namespaces across parsing, synchronization, and publication.
- Keep application translations file-based, with a separate SQLite database by default for drafts, approvals, and reconciliation. Existing Laravel database connections are also supported.

### Management and review

- Provide a responsive, gate-protected Inertia/Vue manager with light/dark themes, search, group pills, status-aware counts, and separate Missing and Empty filters.
- Edit and approve values per locale, translate missing wording with AI, or explicitly retranslate existing wording. Protect Laravel placeholders and skip unusable source values.
- Add languages and concrete dynamic keys, automatically supplying the selected pattern's fixed prefix.
- Pull published or draft wording from remote environments and review differences alongside current values and the configured default-locale reference.
- Edit either comparison, confirm the final selection, or ask AI to suggest a choice. Support page-level bulk AI choices and confirmation, plus acceptance or retention of all matching values.
- Preserve resolved decisions across unchanged syncs and reject stale review submissions.
- Offer translation ZIP import/export, structured audit history, and translation-only or full-data resets that preserve published files.

### Publication and deployment

- Publish approved locale values independently while preserving unapproved drafts; support restoring application wording without discarding a draft.
- Schedule deletion of any key, cancel before publication, and remove translation files left empty.
- Use consistent flat/nested formatting, preserve existing file permissions, roll back failed file operations, and reject invalid JSON encoding without overwriting files.
- Reconcile fresh deployment defaults with published overrides and unpublished drafts through `vox:deploy`.
- Emit `TranslationsPublished` after successful publication for application-owned frontend build hooks.
- Keep Vox migration history separate from application migrations through `vox:setup`.

### Frontend and developer tools

- Deliver translations as bundled assets or generated runtime catalogues, with file-backed HTTP endpoints and cache revalidation.
- Provide asynchronous Vue initialization, locale discovery and fallback, reactive switching, pluralization, and optional locale persistence.
- Automatically discover frontend groups and hot-reload translation changes through Vite, including PHP-served runtime translations, while preserving mounted component state.
- Expose Composer and npm frontend entry points, TypeScript declarations, and Artisan commands for setup, parsing, translation, synchronization, review, publication, compilation, and maintenance.
- Include PHP compatibility checks, JavaScript consumer tests, and a browser-tested demo application. Exclude development tooling and the demo application from Composer archives.

### Notes for early development installations

- Run `php artisan vox:setup --force` after upgrading to apply Vox migrations and refresh manager assets. `vox:install` remains a compatibility alias.
- The former Ignore feature is replaced by pending deletion. Previously ignored keys migrate to pending deletion; review them before publishing.
- Laravel 11 is no longer supported. Inertia Laravel requires `^2.0.20` or `^3.0` and is installed automatically through Composer.
