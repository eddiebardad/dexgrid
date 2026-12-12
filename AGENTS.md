# DexGrid contribution rules

- Keep all module behavior and its security boundaries in this repository's
  source; do not introduce a production-only fork or server-specific path.
- Resolve Omeka properties by unique RDF terms, CustomVocabularies by unique
  labels, and the item class by `schema:Course`. Fail closed on missing or
  ambiguous mappings before reading or writing courses; never hard-code their
  numeric database IDs in PHP or JavaScript.
- Keep `socket_path`, `quality_cache_path`, and `temp_dir` configurable through
  `Config['dexgrid']`, then their `DEXGRID_*` environment fallbacks, then
  neutral defaults. Never add server-specific absolute paths or production
  paths.
- Preserve access for `global_admin` and `site_admin` only, CSRF validation
  (7,200 seconds), parameterized queries, CSV formula sanitization, and the
  existing limits: 32 MiB CSV, 50,000 rows/IDs, 1 MiB filter bodies, and
  550,000 characters of ID-list input. Keep custom filters at 25 rules and
  server page sizes at 50, 100, or 250; preserve the 3,217-course dry-run cart
  cap unless Runner limits are reviewed and the change is authorized.
- Read course data through the Omeka/Doctrine connection. Route simulations,
  writes, and rollback through the authorized Runner Unix-socket IPC; do not
  write catalog tables directly or bypass the dry-run/apply flow.
- Do not add credentials, production configuration, operational state,
  private catalog exports, or VPS identifiers to the package.
- Keep the bundled Tabulator license and copyright notice with its vendored
  assets.
- Preserve human proposal records identified by `dexprofiles_human_audit` in
  `ProposalStore::importBatch`; incoming machine batches must not overwrite,
  prune or reopen human-originated records.
- Keep pending proposals in staging only. Import, dismissal and preview do not
  write catalog data; apply remains a reviewed Runner IPC job.
- Do not copy `AGENTS.md`, `CONTEXT.md`, `README.md`, `.github`, `tests`,
  `.git`, `composer.json` or `LICENSE` into the runtime module package.
- Preserve human proposal records identified by `dexprofiles_human_audit` in
  `ProposalStore::importBatch`; incoming machine batches must not overwrite,
  prune or reopen human-originated records.
- Keep pending proposals in staging only. Import, dismissal and preview do not
  write catalog data; apply remains a reviewed Runner IPC job.
- Do not copy `AGENTS.md`, `CONTEXT.md`, `README.md`, `.github`, `tests`,
  `.git`, `composer.json` or `LICENSE` into the runtime module package.
