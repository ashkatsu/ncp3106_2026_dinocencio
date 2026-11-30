# Rebuilt `segbin_update.sql`: assumptions to reconcile with the original

The repository only had `segbin_db.sql` (the `users` table). The code refers to a `segbin_update.sql` that is **not in the repo** and was not found anywhere on this PC. `segbin_update.sql` in this folder was **rebuilt by reading the SQL in the PHP files**. It is not the original.

Only `users` comes from the original. Everything below is inferred.

## What the code proves (column names, used by queries)
| Table | Columns the code reads or writes | Evidence |
|---|---|---|
| `cards` | `rfid`, `label`, `role` | `auth.php` (join to `users`, role lookup) |
| `deposits` | `id`, `user_id`, `item`, `chosen`, `actual`, `status`, `points`, `created_at` | `bin_api.php` INSERT; `layout.php`, `public_stats.php` |
| `alerts` | `id`, `user_id`, `user_name`, `bin`, `status`, `created_at`, `emptied_at` | `user_action.php`, `admin_action.php` |
| `redeems` | `id`, `user_id`, `reward_id`, `reward`, `cost`, `status`, `created_at`, `decided_at` | `user_action.php`, `admin_action.php` |

Values seen: deposit `status` = `accepted` / `wrong` / `blocked`; alert `status` = `open` / `emptied`; redeem `status` = `pending` / `approved` / `declined`; bins = `bio` / `non` / `rec`.

## Assumptions (not provable from the code)
1. **Types and lengths**: `INT UNSIGNED` ids and points (matches `users`), `VARCHAR(10)` for `rfid`/`bin`/`chosen`/`actual`, `VARCHAR(190)` for `item`, `VARCHAR(20)` for statuses, `VARCHAR(30)` for `reward_id`, `VARCHAR(100)` for `reward`, `VARCHAR(60)` for `cards.label`.
2. **`created_at`** columns are `TIMESTAMP DEFAULT CURRENT_TIMESTAMP`. The code only ever relies on the default. `emptied_at` / `decided_at` are nullable `TIMESTAMP`.
3. **Primary keys**: `cards.rfid` is the key. Others use auto-increment `id`.
4. **Indexes** (`deposits.user_id/created_at`, `alerts(bin,status)`, `redeems.user_id`) are my additions for the queries seen. The original may have different indexes.
5. **No foreign keys.** The original may have them (for example `deposits.user_id → users.id`). Without them, deleting a user does not cascade.
6. **Engine and charset**: InnoDB, `utf8mb4_unicode_ci`, same as `segbin_db.sql`. `redeems` and `deposits` are used inside transactions, so InnoDB is required.
7. **No data seeded.** In particular the original 4 real RFID cards are unknown. See `HARDWARE_INTEGRATION.md`.
8. The original may have had extra columns the code never reads (for example `deposits.source`, notes). They would not be detectable here.

## How to reconcile with the original
- Compare against the original dump: `SHOW CREATE TABLE cards, deposits, alerts, redeems;` on the old XAMPP database (use `mariadb-dump --no-data`).
- If the original differs, prefer the original schema. Then re-run the app and check `admin.php`, `user.php`, `bin.php`.
- Tables here were created by `segbin_update.sql` (the Docker `db` service runs it on first start and it was applied manually once). It uses `CREATE TABLE IF NOT EXISTS`, so it won't overwrite a different original.
