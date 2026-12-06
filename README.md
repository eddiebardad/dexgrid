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

## Third-party assets

Tabulator 6.3.1 is included under `asset/vendor/tabulator/`. Its MIT license and
copyright notice are retained in that directory.

## License

The DexGrid module is distributed under the MIT License; see `LICENSE`.
