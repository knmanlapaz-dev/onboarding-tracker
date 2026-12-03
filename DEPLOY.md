# Onboarding Tracker (PHP + JavaScript): put it online

The app is a PHP server plus a JavaScript web page. Your Google Sheet is the database:
every save goes to the **APPLICANTS** tab, is logged in **HISTORY**, and the person's rows in
RECRUITMENT, ONBOARDING, COMPLETE REQUIREMENTS, DIRECT EMPLOYEES 2026 and WITHDRAW are moved
or updated right away. No sign-in: anyone with the link can use it, so share the link only with your team.

You need three free accounts: **Google Cloud** (so the app can open your sheet), **GitHub**
(holds the code) and **Render** (runs it online). About 25 minutes in total.

---

## Step 1. Let the app open your sheet (Google Cloud, ~10 min)

1. Go to <https://console.cloud.google.com/> and sign in with the Google account that owns the sheet.
2. Top bar: project picker > **New project**. Name it `onboarding-tracker` > **Create**, then select it.
3. Open <https://console.cloud.google.com/apis/library/sheets.googleapis.com> > **Enable**.
4. Menu > **IAM & Admin > Service accounts** > **Create service account**.
   Name: `onboarding-app` > **Create and continue** > skip the role > **Done**.
5. Click the new service account > **Keys** tab > **Add key > Create new key > JSON > Create**.
   A `.json` file downloads. **This file is a password.** Don't email it or paste it in chats.
   (If Google says key creation is disabled by an organization policy, use a personal Gmail account for this step.)
6. Copy the service account's email (looks like `onboarding-app@onboarding-tracker-123.iam.gserviceaccount.com`).
7. Open your Google Sheet > **Share** > paste that email > **Editor** > untick "Notify" > **Share**.

## Step 2. Put the code on GitHub (~5 min)

1. Sign in at <https://github.com> (create a free account if needed).
2. **New repository** > name `onboarding-tracker` > **Private** > **Create repository**.
3. Click **uploading an existing file**, drag in everything inside the `onboarding-php` folder
   (`public`, `src`, `tests`, `Dockerfile`, `render.yaml`, `DEPLOY.md`, `README.md`, `.htaccess`, `.gitignore`, `.dockerignore`),
   then **Commit changes**. Do **not** upload the service account `.json` file.

## Step 3. Run it online (Render, ~10 min)

1. Go to <https://render.com> > **Get started** > sign up **with GitHub**, and allow access to the `onboarding-tracker` repository.
2. **New + > Blueprint** > pick `onboarding-tracker` > **Apply**. (It reads `render.yaml`: free plan, Docker.)
3. Render asks for **GOOGLE_SERVICE_ACCOUNT_JSON**: open the downloaded `.json` file in Notepad/TextEdit,
   copy **all** of it and paste it as the value. It is stored privately on Render.
4. Wait for the deploy to finish (3 to 5 minutes). Your link is shown at the top, like
   `https://onboarding-tracker-xxxx.onrender.com`.
5. In Render, open the service > **Environment** and copy the value of **SETUP_KEY** (Render made a random one).

## Step 4. First-time setup (~3 min)

1. **Make a backup**: in the sheet, File > Make a copy.
2. Open `https://<your-link>/setup.php` and paste the SETUP_KEY.
3. **Check connection**: you should see "Connected as onboarding-app@…" and ✓ next to each tab.
4. **Copy everyone into APPLICANTS**: click **Preview**, then **Copy now**.
   (If you already ran the Apps Script version's setup, APPLICANTS exists and this just adds anyone new.)
5. **Tidy up the tabs**: **Preview** shows how many rows each tab will gain or lose. If it looks right, **Tidy up now**.
   Keep the page open until it says DONE. If it stops, click it again; it continues safely.
6. Open `https://<your-link>/` and share that link with your team.

---

## Good to know

- **Free plan sleeps.** After 15 minutes with no visitors, the first person to open it waits up to a minute while it wakes up.
  Render's Starter plan (about $7/month) keeps it always on: service > Settings > Instance type.
- **Updating the code later**: change files on GitHub; Render redeploys by itself.
- **Typing directly in the tabs**: the web app treats APPLICANTS as the master list. If someone types in RECRUITMENT,
  ONBOARDING, etc., that change is not copied back to APPLICANTS, and the next save of that person in the app can
  overwrite it. Either edit only in the app (recommended), or keep the earlier Apps Script files (Code.gs, Sync.gs,
  WebApp.gs) in the sheet with "Turn on sync for edits typed in the tabs": both versions use the same tabs and columns.
- **Who changed what**: each person is asked for their name once per device; it is saved with every change in HISTORY.
  It is not a password.
- **Settings** (stages, dropdown choices, requirement list, which tab each stage goes to) are in `src/Config.php`.
- **Other hosting**: any PHP 8.1+ host with curl and openssl works (for example cPanel hosting). Upload the folder,
  point the domain at `public/` (or keep the included root `.htaccess`), and set the environment variables
  `GOOGLE_SERVICE_ACCOUNT_JSON` and `SETUP_KEY`. If the host can't set environment variables, save the key as
  `service-account.json` next to `src/` (the `.htaccess` blocks it from the web) and set SETUP_KEY in the host's PHP settings.

## Environment variables

| Name | What it is |
|---|---|
| `GOOGLE_SERVICE_ACCOUNT_JSON` | The whole service account key file (or the same, base64 encoded). Required for real data. |
| `SETUP_KEY` | Password for `/setup.php` only. |
| `SPREADSHEET_ID` | The sheet's ID (already set to your "2026 NEW HIRES FOR PAYROLL" sheet). |
| `SHEET_TIMEZONE` | Default `Asia/Manila`. |

Without `GOOGLE_SERVICE_ACCOUNT_JSON` the app runs in **demo mode** with sample people, so you can look around first.
