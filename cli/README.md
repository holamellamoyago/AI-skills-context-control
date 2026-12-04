# Skill Sync CLI (`skillsync`)

Single-file Python 3 CLI (standard library only, no external dependencies) to synchronize approved Claude Code skills from GLPI 12 (`skillsync` plugin).

## Requirements

- Python 3.9+ (uses only Python standard library modules).
- A GLPI 12 user account with an `api_token` (configured in GLPI under **Preferences → Remote access keys / API token**).

## Installation

On Linux / macOS:

```bash
chmod +x cli/skillsync
# Optionally symlink into PATH:
ln -s "$(pwd)/cli/skillsync" ~/.local/bin/skillsync
```

On Windows:

```powershell
python cli/skillsync --help
```

## Commands

### `login`

Validates your GLPI API token against `GET /plugins/skillsync/api/my-skills` and stores the URL and token in `~/.claude/skills/synced/.skillsync-config.json` (with `0600` permissions on POSIX).

```bash
skillsync login --url http://localhost:10012 --token <API_TOKEN>
# Or interactively:
skillsync login
```

### `status`

Compares the remote manifest (`GET /plugins/skillsync/api/my-skills`) against locally synced skills:

```bash
skillsync status
```

Possible states:
- `SYNCED`: installed locally and matches the latest approved `version_id` and `content_hash`.
- `NEW`: assigned in GLPI, not yet installed locally.
- `UPDATE_AVAILABLE`: newer approved version or local file mismatch.
- `RETIRED`: installed previously by `skillsync`, no longer in the manifest (will be removed on `sync`).
- `UNMANAGED_EXISTS`: a directory with the same slug already exists in `~/.claude/skills/synced/` without being managed by `skillsync` (will not be overwritten).

### `sync --dry-run`

Lists planned installs, updates, and removals without writing or deleting any files and without reporting installs to GLPI:

```bash
skillsync sync --dry-run
```

### `sync`

Downloads assigned approved skills into `~/.claude/skills/synced/<slug>/`, verifies both per-file `sha256` and the global `content_hash`, reports installations via `POST /plugins/skillsync/api/installs`, removes only skills retired from the manifest, and updates `~/.claude/skills/synced/.skillsync-state.json`.

```bash
skillsync sync
```

## Security & Safety Guarantees

- **Strict directory boundary:** `skillsync` only writes inside `~/.claude/skills/synced/` (or the directory passed via `--dir` / `SKILLSYNC_DIR`). Local skills in `~/.claude/skills/<slug>/` are never touched.
- **No overwriting of unmanaged directories:** if a folder exists inside `synced/` that was not created by `skillsync`, it is skipped.
- **Double hash verification:** every downloaded file is checked against its `sha256`, and the full directory tree is verified against the approved `content_hash` before any file is placed in its final location.
- **Path traversal protection:** invalid slugs or file paths containing `..`, backslashes, or absolute prefixes are rejected.

## Environment Variables

- `SKILLSYNC_URL`: override configured GLPI base URL.
- `SKILLSYNC_TOKEN`: override configured API token.
- `SKILLSYNC_DIR`: override target synced skills directory (default: `~/.claude/skills/synced`).
