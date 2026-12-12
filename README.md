# DexGrid

DexGrid is an administrative course-curation module for Omeka S 4.x. It provides
filtered course review, controlled bulk edits, CSV/XLSX reports, a CSV loader,
dry-run previews, asynchronous apply, and rollback.

## Requirements

- Omeka S 4.x and PHP 8.2 or newer.
- PHP extensions `curl`, `zip`, and `xmlwriter`.
- Omeka properties for the required RDF terms and three uniquely labeled
  CustomVocab vocabularies: `Cursodex — Categorías`,
  `Cursodex — Niveles Educativos`, and
  `Cursodex — Credenciales y Acceso`.
- A Runner exposing the authorized DexGrid Unix-socket IPC contract.

## Architecture

The module uses Doctrine/Omeka's database connection for read-only course
queries. It resolves property IDs from RDF terms (`prefix:local_name`), resolves
the course class from `schema:Course`, and identifies CustomVocabularies by
unique labels. Missing or ambiguous mappings fail closed before course queries.

Simulations, catalog writes, and rollback are delegated over the configured
Unix socket to the Runner. DexGrid does not write catalog rows directly.

## Configuration

Add paths to Omeka's `config/local.config.php`; use deployment-specific paths
outside the module:

```php
return [
    'dexgrid' => [
        'socket_path' => '/var/lib/cursodex-ops/spool/dexgrid/ipc',
        'quality_cache_path' => '/var/lib/cursodex-ops/spool/dexgrid/quality-cache.json',
        'temp_dir' => '/var/lib/cursodex-ops/runner/tmp/dexgrid',
    ],
];
```

The module reads `Config['dexgrid']` first, then `DEXGRID_SOCKET_PATH`,
`DEXGRID_QUALITY_CACHE_PATH`, and `DEXGRID_TEMP_DIR`, then neutral defaults.
Paths must be absolute. Never put production paths or credentials in this
repository.

## Security invariants

- Only `global_admin` and `site_admin` may access DexGrid.
- POST requests use a CSRF token with a 7,200-second lifetime.
- CSV input is limited to 32 MiB, 50,000 rows, and 50,000 IDs; filter POST
  bodies are limited to 1 MiB and ID-list input to 550,000 characters.
- Custom filters are limited to 25 rules, and server page sizes remain limited
  to 50, 100, or 250 rows.
- The browser dry-run cart remains limited to 3,217 courses; do not raise this
  cap without reviewing Runner limits and obtaining authorization.
- Keep server-side validation, parameterized SQL, export formula sanitization,
  and IPC authorization. Do not bypass dry-run before applying a change.
- CSV/XLSX exports and all bulk changes must preserve the existing validation
  and rollback behavior.

## ProposalBatch v1

Curatorial proposals are staged in the independent
`dexgrid_ai_proposals` table. Importing or dismissing a proposal does not write
to Omeka `resource`/`value` rows or Runner `state.sqlite`. The table is created
idempotently during module installation/upgrade and is also initialized safely
when the administrative view is opened.

The accepted JSON envelope is
`{"schema_version":"dexpaths.proposals.v1","batch_id":"…","proposals":[…]}`.
Imports are limited to 8 MiB, 3,217 course items and 12,868 proposals. Course
references must resolve to `schema:Course`; categories are read from the
canonical CustomVocab at runtime and levels are exactly `Principiante`,
`Intermedio` or `Avanzado`. A dismissed proposal is not reopened while its item,
field and `base_hash` (the current Omeka value at dismissal) are unchanged,
even if a later batch changes its rationale or proposed value. A changed base
hash permits a new pending proposal.

Administrators can upload a `.json` file from the DexGrid page (session and
CSRF protected), or send the batch over HTTPS to
`POST /admin/dexgrid-api/proposals` using an Omeka API key with administrator
role and item-level update permission. API credentials are handled by Omeka's
key-auth mechanism; never embed them in code, batch files or logs.

Proposal actions are added to the normal DexGrid cart. The server verifies the
base hash, current item state, canonical vocabulary, lifecycle preconditions
and proposal-to-cart mapping during both Dry-run and Apply. Private transitions
are blocked when the course belongs to a public `schema:ItemList`, unless an
explicit `allow_active_itemlist_break: true` override is supplied. The
`tombstone_closed` lifecycle action is an update to private visibility plus a
Runner tombstone record; it never deletes the Omeka resource, and rollback
restores visibility and removes that tombstone. Stale or
previously curated fields are excluded from bulk acceptance; only a
single-proposal confirmation may force them. Catalog writes and undo continue
through Runner's existing Apply and rollback endpoints. Successful proposals
retain the previous value and Runner batch ID so undo reverses the complete
native batch.

Proposal details render evidence and diffs through DOM `textContent` nodes.
The prior-curation indicator is inferred from retained DexGrid batch history;
direct edits made outside DexGrid are not recorded by the existing history
contract and therefore cannot be identified by this indicator.

## Human proposal preservation

`ProposalStore::importBatch` protects human-originated records in
`dexprofiles_human_audit`. A subsequent machine-generated proposal batch must
not replace, prune or reopen those human records. Keep the audit origin and the
proposal state separate from catalog writes; importing is staging only. This
preservation contract also applies to unseen-pending pruning and any
idempotency/deduplication changes.

## Third-party assets

Tabulator 6.3.1 is included under `asset/vendor/tabulator/`. Its MIT license and
copyright notice are retained in that directory.

## License

The DexGrid module is distributed under the MIT License; see `LICENSE`.

## Current Cursodex workflow

The production UI starts with nine compact primary filters and a single-line toolbar on wide screens; quick quality filters also distinguish private drafts from courses retired by an applied lifecycle proposal. Custom filters are collapsed until opened; the four AI bulk actions appear only when rows are selected. CSS and JavaScript URLs include the asset `filemtime` to avoid stale frontend bundles.

The `Propuestas IA` column starts at 410 px, is resizable, wraps content and normalizes row height when proposal details open. Before cart confirmation, `dexgrid.js` reloads the pending proposals for cart item IDs and reconciles proposal references. This supports carts restored from older localStorage formats without trusted references; the server still validates each proposal against the change payload.

The HTTPS integration endpoint is `POST /admin/dexgrid-api/proposals`. Its route sets `__KEYAUTH__=true`, `__ADMIN__=false`, and does not set `__API__`, so Omeka key auth runs without the `/admin` login redirect. `ProposalsController` returns JSON directly. The envelope is `schema_version: "dexpaths.proposals.v1"` (`ProposalBatch v1`); pending entries are staged in `dexgrid_ai_proposals` and do not write catalog rows.

`dexpaths` is an external proposal producer. Its integration contract uses the CINE-F 17-category rubric, Span-Level Guard, and cohort detection; all route sequencing and `schema:ItemList` publication remain subject to human review. Keep route URLs separate from `/item/{id}` and CleanUrl `/curso/{slug}`.

## Human proposal preservation

`ProposalStore::importBatch` protects human-originated records in
`dexprofiles_human_audit`. A subsequent machine-generated proposal batch must
not replace, prune or reopen those human records. Keep the audit origin and the
proposal state separate from catalog writes; importing is staging only. This
preservation contract also applies to unseen-pending pruning and any
idempotency/deduplication changes.
