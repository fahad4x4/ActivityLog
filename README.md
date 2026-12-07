# Activity Log for GetSimpleCMS-CE

Admin-only, read-only audit trail of logins, logouts and site activity, with a
retention setting and manual cleanup buttons. No charts — tables and counts only.
Interface in English and Arabic (with RTL layout).

Tested against GetSimpleCMS-CE **3.3.23 (2026.08.15 Beta)**.

## Install

1. Copy `ActivityLog.php` and the `ActivityLog/` folder into `plugins/`.
2. Open **Plugins** in the admin and activate **Activity Log**.
   New plugin files are auto-discovered but start disabled.
3. A new **Activity Log** tab appears in the admin navigation.

No database changes. Log data lives in `data/other/logs/`.

## What is recorded

| Event | Core hook | Notes |
|---|---|---|
| Successful login | `successful-login-end` | Fires only after authentication. |
| Logout | `logout` | `$USR` is still available at this point. |
| Page saved | `changedata-aftersave` | Autosave requests are logged too (`meta.autosave=true`); in this core they save the real page. Create/update is detected. |
| Page deleted | `page-delete` | Target is the page id. |
| File uploaded | `file-uploaded` | Final stored filename plus the original name. |
| Backup requested | `archive-backup` | Fires before the archive is built; `zip.php` has no hook, so this is a **request**, not a completion. |
| Failed login | read from core | Parsed from `data/other/logs/failedlogins.log` at display time. |

### Failed-login coverage

The core writes `failedlogins.log` (via `GS_Logging_Class`) for *invalid user*
and *invalid password* attempts. Those rows are merged into the table and marked
as source **Core**; they are never copied into the plugin's file.

Coverage gaps in the core: attempts rejected before authentication (expired
nonce, empty username/password, 15-minute rate-limit block) are not written to
any log. The plugin cannot see them without patching the core.

Clearing the core failed-login log remains the job of the core's
**Support → View failed logins** page. The plugin's retention actions never
touch it.

## Data storage

- `data/other/logs/activitylog.jsonl` — one JSON object per line, appended with
  `LOCK_EX`, chmod `0640`.
- `data/other/logs/activitylog-config.json` — retention setting.
- `data/other/logs/activitylog-state.json` — last lazy-prune timestamp.
- `data/other/logs/activitylog.lock` — dedicated lock covering rotation, append,
  prune and clear.
- Rotation: one previous file (`activitylog.1.jsonl`) is kept; the active file
  rotates at 5 MB. Both files are read, pruned and cleared together, so the
  rotated file cannot outlive the retention period.
- The `logs/` directory ships with a deny-all `.htaccess`.

Record shape:

```json
{"t":1764684012,"ts":"2026-12-02T17:40:12+03:00","event":"page_save",
 "user":"admin","ip":"203.0.113.9","target":"about-us","result":"ok",
 "meta":{"title":"About","kind":"update"},"src":"plugin"}
```

## Retention and cleanup

The **Retention & Cleanup** tab exposes:

- retention period: 7 / 30 / 90 / 180 / 365 days, or forever (default 90);
  saving applies it immediately, and a lazy check also runs at most once a day;
- delete records older than N days;
- delete all plugin records.

Every action is POST-only, CSRF-protected (`al_manage` nonce) and confirmed in
the browser. Deletions rewrite the JSONL file under an exclusive lock.

**Reads.** A page view streams the log files once and keeps only the rows the
current page needs (at most 20,000 candidates, i.e. 400 pages of 50), so memory
stays flat as generations grow — a full 30 MB log renders in ~2 MB of PHP memory.

**Rotation.** The active log rotates at 5 MB, and rotated generations are kept
as `activitylog.1.jsonl` (newest) down to `activitylog.N.jsonl` (oldest).
`N` is 5 by default and can be changed with `max_generations` in
`activitylog-config.json` (1–20). When the limit is reached the oldest
generation is dropped, so a busy site keeps roughly `N × 5 MB` of history —
size wins over the retention period when both apply.

## Security notes

- The page is only reachable through `admin/load.php`, which enforces an
  authenticated admin session (`login_cookie_check()`). GetSimple has a single
  admin role.
- Management POSTs are handled before page output and require both a valid
  session cookie and a valid nonce.
- All rendered values are escaped with `htmlspecialchars(..., ENT_QUOTES)`.
- Passwords, nonces and page content are never logged.
- `REMOTE_ADDR` is used as-is; proxy headers are not trusted.

## Limitations

- No hook exists for failed logins, and `successful-login-start` fires on every
  submitted attempt (before validation), so it is deliberately not used.
- Backups are recorded when requested, not when the zip is complete.
- Settings and component changes are not logged in this version.
- No log shipping, no alerts, no charts.

## Uninstall

Deactivate the plugin, then delete `plugins/ActivityLog.php` and
`plugins/ActivityLog/`. Optionally remove
`data/other/logs/activitylog.jsonl` and `activitylog-config.json`.

## Verified by

- `php -l` on all PHP files.
- CLI tests for append/read/filter/pagination/merge/prune/rotation/config/clear,
  malformed lines, invalid UTF-8, result values and escaping.
- Duplicate/single/missing `Username` elements in the core failed-login log:
  the attempted name (last element) is used.
- Four concurrent processes appending 200 records across a 5 MB rotation: all
  200 new rows present, rotated file intact, no interleaved or corrupt lines.
- Render smoke tests for both tabs in Arabic (RTL) and English, including an
  XSS payload in a page title and array-valued query parameters.

Not yet verified: a full interactive run inside a live admin session (login,
save, upload, backup, logout) against a running web server.

## License

GNU General Public License v3.0 — see [LICENSE](LICENSE).
