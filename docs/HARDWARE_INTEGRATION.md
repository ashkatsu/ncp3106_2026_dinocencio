# Segbin: RFID simulator and hardware integration

> **Superseded in Phase 1 (security).** Sections 1-4 below describe the OLD behaviour and are kept for history.
> Current rules: accounts are created with administrator-issued **activation codes** (no public card list); the shared `BIN_KEY` and the
> hardware `tap`/`deposit` calls were **removed** (the ESP32 endpoints answer HTTP 503 until the Phase 3 session backend exists);
> the simulator is administrator-only, development-mode-only and limited to simulated accounts (`users.is_simulated`); card UIDs are
> 4-32 letters/digits stored as the reader prints them (not "exactly 10 digits"). See `docs/PHASE1_SECURITY.md` and `SETUP.md` section 7.

## 1. How RFID works today

| Piece | Where | What it does |
|---|---|---|
| `cards` table | database | The only card UIDs allowed to register: `rfid` (10 digits), `label`, `role` (`admin` / `student`). The card decides the role. |
| Register | `auth.php` action `register`, Register tab on `login.html` | The user picks a free card from `cards`, adds name, email and password. Creates a `users` row with that `rfid`. |
| Login | `auth.php` action `login` | Log in with the RFID number **or** email, plus password. The RFID is typed in. No reader is involved. |
| Tap / deposit | `bin_api.php` | What the ESP32 will call. Today only `bin.php` (the simulator) calls it. |

The existing `bin.php` already simulated the whole bin (tap, item, compartment, LED, buzzer). What was missing was card data, and a clear split between simulated and hardware traffic.

## 2. Development simulator (no hardware)

**Simulated cards** use a reserved range, `9000000001`-`9000000004` (prefix `DEV_RFID_PREFIX = 90000000` in `config.php`). They are **placeholders, not real UIDs**. `tools/card.php add` refuses real cards in this range.

| Card | Role |
|---|---|
| 9000000001 | admin |
| 9000000002, 9000000003, 9000000004 | student |

```
docker compose exec web php tools/card.php seed-dev     # create the simulated cards (already done)
docker compose exec web php tools/card.php list
```

Then use the site as normal. On the login page, open Register and pick a simulated card. Log in, and open **Bin simulator** (`bin.php`). The simulator lists only simulated cards, plus `9999999999` as an "unknown card" test. The Camera page (`camera.php`) is independent of RFID, so Roboflow can be tested alone.

### How simulated and hardware traffic are kept apart (no schema change)
- Requests carry `source`. `bin.php` sends `"simulator"` with `sim_key()`. The ESP32 sends no `source` (or `"hardware"`) with `BIN_KEY`.
- `sim_key()` is derived from `BIN_KEY` (HMAC). The real `BIN_KEY` is **no longer sent to the browser**.
- Simulator requests can only use simulated cards. Hardware requests are rejected for simulated cards. Both are enforced in `bin_api.php`.
- `APP_ENV=production` disables the simulator entirely (`docker-compose.yml` sets `development`).
- A deposit is simulated when its user's `rfid` starts with `90000000`:
  ```sql
  SELECT d.*, u.full_name FROM deposits d JOIN users u ON u.id = d.user_id
  WHERE u.rfid LIKE '90000000%';          -- simulated.   NOT LIKE = hardware
  ```
  The admin pages and `public_stats.php` do not filter on this yet. Simulated and real deposits would appear together in totals.

### Removing simulated data before go-live
```
docker compose exec web php tools/card.php remove-dev
```
Deletes only simulated cards, accounts registered with them, and those accounts' deposits, alerts and redeems.

## 3. Registering the four real cards later
1. Read each card's UID with the reader (10 digits; check the reader's output format against `^\d{10}$`, which `auth.php` requires).
2. ```
   docker compose exec web php tools/card.php add 1234567890 admin "Admin card"
   docker compose exec web php tools/card.php add 2345678901 student "Student card 1"
   ```
   (the numbers above are examples, not real UIDs)
3. Each owner registers on the login page as usual.
4. Run `remove-dev` when the simulator is no longer needed.

If the reader outputs hex or a different length, `auth.php` (`/^\d{10}$/`), `users.rfid VARCHAR(10)` and the login page need adjusting. Decide this when the reader arrives.

## 4. API for the ESP32 (`bin_api.php`)

All requests: `Content-Type: application/json`. Replies are always JSON. Base URL `http://<server>:8080/bin_api.php`. The shared secret `BIN_KEY` is in `config.php` (**change it from the default** and flash the same value to the ESP32).

### `GET bin_api.php?status=1` (no key)
Returns `{"ok":true,"full":{"bio":false,"non":true,"rec":false},"recent":[...]}`. Poll it to learn which bins are full.

### `POST` `{"key", "action":"tap", "rfid"}`
Reader read a card. Replies `{"ok":true,"name","points","message"}`, or `{"ok":false,"status":"unknown","message"}` for an unregistered, disabled or admin card.

### `POST` `{"key", "action":"deposit", "rfid", "chosen", "actual"}`
- `chosen`: compartment the user opened (`bio` / `non` / `rec`).
- `actual`: category the camera detected (`bio` / `non` / `rec`).

| Reply `status` | Meaning | ESP32 action |
|---|---|---|
| `accepted` | Correct bin; points added | LED on in `led` colour (hex) |
| `wrong` | Wrong bin; no points | no LED |
| `blocked` | The bin for that item is full | buzzer on (`buzzer: true`), do not deposit |
| `unknown` / `denied` | bad card, item or key | show `message` |

All replies include `ok`, `status`, `led`, `buzzer`, `message`. `accepted`, `wrong` and `blocked` also include `balance`.

### Intended flow
1. User taps card, so the ESP32 sends `tap`. If `ok`, it opens the session.
2. The user holds the item to the camera. **Detection happens on the PC** (Roboflow, via `camera.php` and `infer_api.php`). The ESP32 has no camera.
3. The detected label is mapped to `bio` / `non` / `rec`, then `deposit` is sent.
4. The ESP32 drives the LED, buzzer and servo from the reply.

## 5. Open questions for the hardware phase
- **Who sends `actual`?** The ESP32 has no camera. Either the PC-side camera page posts the category to the ESP32, or to `bin_api.php`. This is not designed yet. It also needs a mapping from Roboflow labels to bins (labels are not mapped yet).
- UID format of the chosen reader (see section 3).
- ESP32 → `bin_api.php` on plain HTTP and a shared key. Fine on a closed LAN; use a non-default `BIN_KEY` and do not expose port 8080.
- `deposits` has no `source` column. The UID-prefix rule above is the separation. Add a column only if the team wants one.
