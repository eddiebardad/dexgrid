# Copilot instructions for DexGrid

- Treat `AGENTS.md` and `CONTEXT.md` as required module-level guidance.
- Preserve the security invariants inline: `global_admin`/`site_admin` only,
  7,200-second CSRF, parameterized read queries, formula-safe exports, and
  unchanged CSV/filter/ID limits (32 MiB, 50,000 rows/IDs, 1 MiB filter body,
  550,000 ID-list characters, 25 rules, page sizes 50/100/250, and the
  3,217-course dry-run cart cap).
- Property IDs must be resolved from RDF terms in one parameterized lookup;
  resolve CustomVocabularies by unique labels and the resource class by
  `schema:Course`. Missing or ambiguous mappings fail closed before course
  access. Do not add numeric IDs to PHP or JavaScript.
- Use `Config['dexgrid']`, then `DEXGRID_*`, then neutral defaults for the
  socket, quality cache, and temporary directory. Never include production
  paths or secrets.
- Catalog reads use Doctrine/Omeka. Simulation, apply, and rollback remain
  Runner IPC operations; never write catalog rows directly.
- Keep all configuration and runtime artifacts outside this distributable
  module. Preserve Tabulator's bundled license.
- Preserve human-originated proposals in `dexprofiles_human_audit` during
  `ProposalStore::importBatch` and unseen-pending pruning. Incoming generated
  batches must not replace or reopen human records.
- Keep package-only documentation and tests out of `public_html/modules/DexGrid`;
  deploy only the established runtime package contents.
- Preserve human-originated proposals in `dexprofiles_human_audit` during
  `ProposalStore::importBatch` and unseen-pending pruning. Incoming generated
  batches must not replace or reopen human records.
- Keep package-only documentation and tests out of `public_html/modules/DexGrid`;
  deploy only the established runtime package contents.
