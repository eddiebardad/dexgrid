# DexGrid module context

`ProposalStore::importBatch` preserves records with human provenance in
`dexprofiles_human_audit`; generated batches must not overwrite or prune those
records. The human audit stream is a protected input to import and
`pruneUnseenPending`, not a derived proposal cache.

`ProposalStore::importBatch` preserves records with human provenance in
`dexprofiles_human_audit`; generated batches must not overwrite or prune those
records. The human audit stream is a protected input to import and
`pruneUnseenPending`, not a derived proposal cache.

## Inputs

- Omeka S 4.x request, current administrative identity, and valid CSRF token.
- Omeka `property`/`vocabulary`, `resource_class`, `custom_vocab`, `resource`,
  and `value` data, with required RDF terms and uniquely labeled vocabularies.
- `Config['dexgrid']`, optional `DEXGRID_*` environment values, and the
  authorized Runner Unix-socket IPC contract.
- CSV input bounded by the server-side limits.

## Process

1. Restrict access to `global_admin` and `site_admin`; validate CSRF on POST.
2. Resolve every required property by `prefix:local_name` in a parameterized
   lookup, CustomVocabularies by unique label, and the class by `schema:Course`.
   Fail closed on missing or ambiguous mappings.
3. Read and filter courses through the Omeka/Doctrine connection using
   parameterized queries.
4. Parse/validate loader input, prepare changes, and display a dry-run before
   delegating apply or rollback through the Unix socket.
5. Sanitize CSV/XLSX output against spreadsheet formula interpretation.

## Outputs

- Paginated administrative course rows and quality counts.
- Validated proposals and dry-run results, with asynchronous Runner job status.
- CSV/XLSX exports and rollback history.
- No direct catalog writes by the module.

## Checks

- Run `php -l` on every module `.php` and `.phtml` file.
- Run `node --check` on `asset/js/dexgrid.js`.
- Verify RDF term and CustomVocab resolution against a read-only database
  connection; compare resolved IDs to the target installation's baseline.
- Verify missing/ambiguous mappings fail closed before course queries.
- Verify factory precedence (`Config`, environment, defaults), ACL decisions,
  CSRF handling, and that writes/simulation/rollback remain IPC-only.
- Review the distributable tree for production paths, host identifiers,
  credentials, and runtime artifacts before packaging.

## Current production UI and proposal contract

- Nine main filters: search, category, provider, credential, AI proposals, language, visibility, rows, and level. The desktop layout keeps one row at 1280 px and above; contextual AI bulk actions are hidden until rows are selected.
- Asset URLs use `filemtime`; legacy cart proposal references are reconciled from current pending server rows before apply.
- Proposal API routing uses Key Auth with `__ADMIN__=false`, `__KEYAUTH__=true`, and no `__API__`; JSON is returned for auth and validation results without browser login redirects.
- `ProposalBatch v1` is stored in `dexgrid_ai_proposals` pending human review. A dismissal remains effective while `base_hash` is unchanged. Private transitions are blocked for courses in public `schema:ItemList` routes unless explicitly overridden. `tombstone_closed` uses a private update plus Runner tombstone and is reversible; it does not delete the Omeka resource. Quick filters distinguish new private drafts from applied lifecycle retirements. The external `dexpaths` producer uses CINE-F 17 categories, Span-Level Guard, and cohort signals; routes are not published by inference.
