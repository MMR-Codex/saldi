# Runtime log files

When adding or fixing a disk log under Saldi's runtime directory, use the helpers in [includes/sharedFile.php](../../includes/sharedFile.php). This includes fixes for missing files, unwritable paths, and incorrect working directories. Build installation-relative log paths from `__DIR__` so web pages, REST endpoints, and CLI jobs resolve the same file.

- Use `sharedFileOpen($path, 'a')` when the caller writes to a stream at several points. Check for `false` before using the handle.
- Use `sharedFilePutContents($path, $text, true)` to append text in one call. Database diagnostics can use `db_log_append()` to append one or more lines.
- If logging is diagnostic and the operation may continue without it, handle an open failure at the call site. A memory stream can keep existing `fwrite()` and `fclose()` calls working where the log can be discarded. Keep an existing writability check when the caller must respect logs it cannot currently write, since the shared helper can repair permissions on eligible files.

See the [runtime permissions guide](../runtime-permissions.md) for shared groups, file modes, and migration.
