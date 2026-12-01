# SegBin setup guide (Windows + Docker)

This guide gets the SegBin website, its database and the Roboflow AI detection running on a Windows laptop. It assumes you have **never used Docker before**. Follow the steps in order and copy the commands exactly.

> Commands are typed in **PowerShell** (press the Windows key, type `PowerShell`, press Enter).

## 0. What you are setting up

| Part | What it is | Where it runs |
|---|---|---|
| **web** | The SegBin website (PHP + Apache) | Docker, at http://localhost:8080 |
| **db** | The database (MariaDB) | Docker, internal only |
| **inference** | The Roboflow AI server that finds trash in camera pictures | Docker, port 9001 (optional, large download) |
| **Iriun Webcam** | Turns a phone into a webcam for the PC | Phone app + PC app |

The RFID reader and ESP32 are **not connected yet**. Cards are simulated, see section 7.

## 1. What you need

**Software (all free)**
- Windows 10/11, 64-bit, with virtualization enabled (it normally is).
- [Docker Desktop](https://www.docker.com/products/docker-desktop/): install it, then start it and wait until it says "Engine running". Choose the WSL 2 option if asked.
- [Git for Windows](https://git-scm.com/download/win).
- Google Chrome or Microsoft Edge.
- [Iriun Webcam](https://iriun.com/): the app on the **phone** and the app on the **PC**.
- A Roboflow account, plus the **API key** and the **workspace / workflow name** from the SegBin owner (see section 3). **Keep the key private.**

**Hardware**
- For the **GPU** inference server: a laptop/PC with an NVIDIA graphics card and an up-to-date NVIDIA driver.
- With no NVIDIA card, use the **CPU** server. It works, but detection is slower.
- 16 GB RAM recommended, and about **20 GB free disk space** (the Roboflow images are large).
- A phone with a camera, on the **same Wi-Fi** as the PC (for Iriun).

## 2. Get the code

First time (choose a folder, for example Documents):

```powershell
cd $HOME\Documents
git clone https://github.com/ashkatsu/ncp3106_2026_dinocencio.git
cd ncp3106_2026_dinocencio
git checkout WebApp
```

Later, to get the newest changes from the team:

```powershell
cd $HOME\Documents\ncp3106_2026_dinocencio
git pull origin WebApp
```

All following commands are run **inside this project folder**.

## 3. Private settings (`.env`)

The project needs a private settings file called `.env`. It is **never** uploaded to GitHub.

```powershell
Copy-Item .env.example .env
notepad .env
```

Fill in these lines (get the values from the person who owns the Roboflow project, and send secrets privately, never by public chat or email you don't trust):

| Setting | Meaning |
|---|---|
| `ROBOFLOW_API_KEY` | Your Roboflow API key. **Private.** |
| `ROBOFLOW_MODE` | `workflow` (default in this project) or `model` |
| `ROBOFLOW_WORKSPACE` | Workspace name (used in `workflow` mode) |
| `ROBOFLOW_WORKFLOW_ID` | Workflow id (used in `workflow` mode) |
| `ROBOFLOW_WORKFLOW_OUTPUT` | Output name that holds the predictions (default `predictions`) |
| `ROBOFLOW_MODEL_ID` | e.g. `project/3` (only in `model` mode) |

Leave everything else at its default. Save and close Notepad.

**Development PC only** (a PC that needs the bin simulator): also add the line `APP_ENV=development`. Without it the site runs
in **production** mode (the default), where the simulator, simulated cards and simulated devices are switched off. Never set
`development` on the PC that serves the real bin.
To use a retrained model or a different workflow later, **edit only `.env`**, no code changes.

## 4. Start the website and database

Make sure Docker Desktop is running, then:

```powershell
docker compose up -d --build
```

The first time this downloads about 1 GB and takes a few minutes. Then check:

```powershell
docker compose ps
```

You should see `web` and `scheduler` as **Up** and `db` as **Up (healthy)**. Open **http://localhost:8080** in Chrome.
`scheduler` runs the background jobs (expiry of overdue reward requests, and timeouts of bin sessions) every 15 seconds. It has
no web page and no open port; `docker compose logs scheduler` shows what it did.

### 4b. Dedicated database account (do this once per PC)
The website should not connect to the database as `root`. On a PC that already runs the stack:
```powershell
powershell -ExecutionPolicy Bypass -File tools\backup.ps1                  # 1. backup (outside the project)
docker compose exec -T web php tools/create_app_db_user.php                # 2. creates segbin_app, prints its password ONCE
notepad .env                                                               # 3. add the two lines below, save
#    DB_APP_USER=segbin_app
#    DB_APP_PASSWORD=<the printed password>
docker compose up -d                                                       # 4. recreates web + scheduler (data is kept)
docker compose exec web sh -c 'echo $DB_USER'                              # 5. must print segbin_app
docker compose exec web php tools/reconcile.php                            # 6. must end with RESULT: consistent
```
Then log in once in the browser. From now on **migrations need the administrative account**: use
`powershell -ExecutionPolicy Bypass -File tools\migrate.ps1` (section 7a), never put the root password into `.env`.
The `segbin_app` account can read and change rows of the SegBin database only; it cannot create, alter or drop tables or
triggers, read other databases or manage accounts. The MariaDB root password is not changed by any of this.
Undo: delete the two lines from `.env`, then `docker compose up -d`. A new password: `create_app_db_user.php --rotate`.
Lost the password? Run `--rotate` and replace the line in `.env`.

Stop it (your data is kept): `docker compose down`
Start it again later: `docker compose up -d`

### Database setup
It is **automatic**. On the very first start, Docker creates the database `segbin_db`, all tables (`segbin_db.sql`, `segbin_update.sql`) and the 4 simulated cards (`segbin_dev_cards.sql`). Nothing to do.
Do not use `docker compose down -v`: the `-v` **deletes the database**.

> The tables in `segbin_update.sql` were rebuilt from the code because the original file was missing. See `docs/DB_RECONSTRUCTION.md`.

## 5. Start the AI inference server (Roboflow)

Pick **one**. The first start downloads several GB. Wait for it to finish.

**With an NVIDIA GPU**
1. Update the NVIDIA driver. Docker Desktop (WSL 2) passes the GPU through automatically.
2. Test the GPU is visible to Docker:
   ```powershell
   docker run --rm --gpus all ubuntu nvidia-smi
   ```
   If it prints a table with your graphics card, continue. If it errors, use the CPU option.
3. Start it:
   ```powershell
   docker compose --profile inference-gpu up -d
   ```

**Without a GPU (CPU)**
```powershell
docker compose --profile inference-cpu up -d
```

Check it is running: open **http://localhost:9001** in the browser. Any response (even a JSON text page) means the server is up.
Only run **one** of the two. If you switch, first run `docker compose down`.

The first detection also downloads the AI model from Roboflow, so the computer needs internet and the first picture can take a minute.

**Roboflow running on a different PC?** Put its address in `.env`, for example `INFERENCE_URL=http://192.168.1.50:9001`, then `docker compose up -d`.

## 6. Set up the camera (Iriun Webcam)

1. Install **Iriun Webcam** on the phone and on the PC. Connect both to the **same Wi-Fi**.
2. Open Iriun on the PC first, then on the phone. The phone picture should appear in the PC app.
3. Close other apps that use the camera (Zoom, Teams, OBS).
4. In Chrome open **http://localhost:8080/camera.php** (log in as an administrator first, see section 7).
   The camera page only works from `localhost`, not from an IP address.
5. Press **Start camera**. Your browser asks for permission: choose **Allow**.
6. In the Camera list pick **Iriun Webcam** (it is chosen automatically when found).

## 7. First administrator, activation codes and (optional) simulated cards

**Accounts are created with an activation code**, not just a card number. Codes are issued by an administrator, belong to one card and one role, work once and expire after 7 days.

### 7a. Apply the database migrations (once per database, after every update)
```powershell
powershell -ExecutionPolicy Bypass -File tools\backup.ps1      # backup first (written outside the project)
powershell -ExecutionPolicy Bypass -File tools\migrate.ps1     # safe to repeat; uses the administrative account (section 4b)
powershell -ExecutionPolicy Bypass -File tools\migrate.ps1 --status
```
(Before section 4b is done, `docker compose exec web php tools/migrate.php` works as well.) While a migration runs, the site
shows a maintenance page; if one is interrupted, run the command again.

### 7b. Create the first administrator
```powershell
docker compose exec web php tools/provision_admin.php
```
It prints a one-time activation code (no password is ever typed or stored here). Open http://localhost:8080/login.html, choose **Create account**, enter the code, your name, email and a password of your own (8+ characters). Lost the admin password? `docker compose exec web php tools/reset_password.php --email=you@school.edu --yes`.

### 7c. Add cards and issue codes
Log in as admin, then **Cards and codes** (or `codes.php`): add a card (number exactly as the reader prints it, letters/digits, no spaces), then **Issue code** and give the code to its owner. The code is shown once. From the command line:
```powershell
docker compose exec web php tools/card.php add 04A1B2C3 student "Student card 1"
docker compose exec web php tools/card.php code 04A1B2C3
docker compose exec web php tools/card.php list
```

### 7d. Bin simulator (development PCs only)
The simulator and the simulated cards (`9000000001`-`9000000004`) exist only when `APP_ENV=development` is set in `.env` (then `docker compose up -d`). The default is **production**, where the simulator is switched off.
```powershell
docker compose exec web php tools/card.php seed-dev    # creates simulated cards and prints their one-time codes
```
Register those cards on the login page with the printed codes. Then create the simulated bin once (needs the device key, 7e):
```powershell
docker compose exec web php tools/device.php seed-sim    # simulated station SIM-01 + simulated ESP32 and camera kiosk
```
As admin, open **Bin simulator**. It plays the simulated ESP32 and camera kiosk step by step against the real disposal-session
backend (or "Run a complete successful disposal"). It works only for administrators, only in development mode, only with
simulated cards at simulated stations, so it can never change a real student's points. Optional sample rewards for simulated
accounts: `docker compose exec web php tools/seed_dev_rewards.php`. Simulated accounts are kept for development; in production
they cannot log in and are excluded from all totals (see `docs/PHASE2_POINTS.md`).

### 7e. The ESP32 / camera kiosk (Phase 3 device API)
Hardware talks only to `device_api.php`, with its **own credential per device** (signed requests). Once per installation:
```powershell
docker compose exec web php tools/device.php keygen     # copy the DEVICE_CRED_KEY=... line into .env (private, never in Git)
```
Then register stations and devices and issue credentials as described in `docs/HARDWARE_INTEGRATION.md` (section 2). The
admin page **Stations and devices** shows stations, compartments, devices (online/offline, firmware, faults), every disposal
session with its evidence, and sessions that **need review**. Credentials are only ever printed on the server console.
**No physical hardware has been connected or tested yet**, and real students cannot earn points from the bin until a physical
deposit verification sensor is implemented and tested (`docs/HARDWARE_INTEGRATION.md`, section 10).

## 8. Test the camera and AI detection

1. On the Camera page, the **Inference server** card should say **Ready**. If it says "Not configured" check `.env`; "Unavailable" means the server from section 5 is not running yet.
2. **Start camera** and show an item (trash) to the camera.
3. (Admin only.) Press **Detect once**. Boxes with a label and a confidence percentage appear on the picture, and the **Detections** list fills in.
4. "Nothing detected" is a normal, honest answer when the model sees nothing above the confidence threshold (default 40%). It is never faked.

Continuous (live) detection is not enabled yet; it comes after the model tests well.

## 9. Troubleshooting

| Problem | Try |
|---|---|
| `docker` not recognised / cannot connect to the daemon | Start Docker Desktop, wait for "Engine running", open a **new** PowerShell |
| Port 8080 already in use | In `.env` add `WEB_PORT=8090`, then `docker compose up -d`, open http://localhost:8090 |
| Website shows database error | `docker compose ps` (db must be healthy), then `docker compose logs db` |
| Changed `.env` but nothing happens | `docker compose up -d` (recreates containers). Some values are read on every page load |
| Camera: "access blocked" | Click the camera icon in the address bar, Allow, press Start camera. Use `localhost`, not an IP address |
| Camera: "not found" / no Iriun | Open Iriun on phone and PC (same Wi-Fi), press **Refresh** on the Camera page |
| Camera: "busy" | Close Zoom/Teams/OBS and other tabs using the camera |
| Inference: "Unavailable" | `docker compose ps` should list an `inference-gpu` or `inference-cpu` container. Start it (section 5). `docker compose logs inference-gpu` (or `-cpu`) |
| Inference: "rejected the API key" | Check `ROBOFLOW_API_KEY` in `.env` has no spaces or quotes problems |
| Inference: "workflow output not found" | Fix `ROBOFLOW_WORKFLOW_OUTPUT` in `.env` to the output name in your Roboflow workflow |
| GPU not used | Run the `nvidia-smi` test in section 5. Update the NVIDIA driver. Use the CPU profile as fallback |
| Start fresh (**deletes the database**) | `docker compose down -v` then `docker compose up -d --build`. Only if you really want to wipe everything |

Useful commands:
```powershell
docker compose ps                     # what is running
docker compose logs -f web            # live website log (Ctrl+C to stop watching)
docker compose logs db
docker compose exec web php tools/card.php list
docker compose restart web
docker compose down                   # stop everything, keep data
```

## 10. Remaining work (hardware phase)

- Firmware for the **ESP32** against `device_api.php` (contract, signing, flow and safety rules: `docs/HARDWARE_INTEGRATION.md`). A starter (Wi-Fi, signing, heartbeat; hardware disabled) is in `firmware/`, step by step: `docs/ESP32_SETUP.md`.
- Hardware decisions listed in `docs/HARDWARE_INTEGRATION.md` section 13 (deposit verification sensor, lid sensors, obstruction
  detection, servo mapping, RFID UID format, network/TLS).
- Ultrasonic fill levels (Phase 4) and the server-side camera inference that classifies the item for a session (Phase 5).
- Reconcile the rebuilt database file with the original (`docs/DB_RECONSTRUCTION.md`).
- Keep `APP_ENV=production` on the real bin. The old shared `BIN_KEY` no longer exists; each device has its own credential.

## Security reminders
- Never commit or share `.env`. Anyone with the Roboflow API key can use your Roboflow account; anyone with `DEVICE_CRED_KEY`
  can impersonate every bin.
- If the key is ever shown publicly, create a new key in Roboflow and delete the old one.
- The inference server has no login. The compose file publishes it on `127.0.0.1` only. If it runs on another PC, allow only the web PC's address through that PC's firewall and never expose port 9001 to the network.
- Keep database backups outside the project folder (default `..\segbin_backups`). Never commit them.
