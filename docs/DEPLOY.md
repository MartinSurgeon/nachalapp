# Putting Nachal live on Namecheap (Stellar, cPanel)

The app lives at **<https://nachal.rmgroupstrategies.com>**, a subdomain with its own folder. The website already in
`public_html` is not touched by any of this.

```
This computer                GitHub                          Namecheap
─────────────                ──────                          ─────────
main branch        ──►       production branch       ──►     ~/repositories/nachalapp   cPanel's copy, never edited
scripts/release.ps1          (code + built app)                  │ .cpanel.yml copies it on "Deploy HEAD Commit"
builds and pushes                                                ▼
                                                             ~/nachalapp                the running app (.env, photos)
                                                             ~/nachalapp/public   ◄──   nachal.rmgroupstrategies.com
                                                             ~/public_html              the existing website, untouched
```

Below, **`<user>`** is your cPanel username (shown top right in cPanel). Replace it wherever it appears.

## One-time setup

**1. PHP version.** cPanel → **Select PHP Version** → choose **8.3** → **Set as current**. Under **Extensions**, tick
`bcmath`, `ctype`, `curl`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`, `zip`.
(`gd` resizes member photos; `curl` sends the text messages.)

> If the existing website needs a different PHP version, set it per domain instead: cPanel → **MultiPHP Manager** →
> tick only `nachal.rmgroupstrategies.com` → PHP 8.3. Do this after step 4, once the subdomain exists.

**2. PHP and Composer.** cPanel → **Terminal**:

```
ls /opt/alt/php83/usr/bin/php
mkdir -p ~/bin && curl -sS -o ~/bin/composer.phar https://getcomposer.org/download/latest-stable/composer.phar
/opt/alt/php83/usr/bin/php ~/bin/composer.phar --version
```

The first line prints the path back, the last prints `Composer version 2…`. If the first says "No such file", run
`ls /opt/alt/` and say which `php8x` folders it lists: every PHP path in `.cpanel.yml` must match.

**3. Database.** cPanel → **MySQL Database Wizard**:

1. Database name `nachal`. cPanel makes it `<user>_nachal`.
2. User `nachal`, with a strong password from **Password Generator**. Keep the password somewhere safe.
3. Tick **ALL PRIVILEGES** → **Make Changes**.

**4. Subdomain.** cPanel → **Domains** → **Create A New Domain**:

- Domain: `nachal.rmgroupstrategies.com`
- Untick **Share document root**. Document root: **`nachalapp/public`** (cPanel shows `/home/<user>/` before it).
- **Submit**.

**5. HTTPS.** cPanel → **SSL/TLS Status** → tick `nachal.rmgroupstrategies.com` (and `www.` if listed) → **Run AutoSSL**.
Wait for the green padlock. HTTPS is required: phones only let the app work offline on a secure site.

**6. Copy the code from GitHub.** cPanel → **Git Version Control** → **Create**:

- Clone a Repository: **on**
- Clone URL: `https://github.com/MartinSurgeon/nachalapp.git`
- Repository Path: `/home/<user>/repositories/nachalapp`
- Repository Name: `nachalapp` → **Create**

Then **Manage** → **Basic Information** → **Checked-Out Branch**: `production` → **Update**.

**7. First deploy.** **Manage** → **Pull or Deploy** → **Deploy HEAD Commit**. It takes a few minutes the first time.
When "Last Deployment" shows a time, the files are in `/home/<user>/nachalapp`. The site doesn't work yet.

**8. The live settings.** cPanel → **Terminal**:

```
cd ~/nachalapp
cp .env.example .env
```

cPanel → **File Manager** → `nachalapp` → **Settings** (top right) → tick **Show Hidden Files** → right-click `.env` →
**Edit**. Change these lines and leave the rest as they are:

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://nachal.rmgroupstrategies.com

DB_HOST=localhost
DB_DATABASE=<user>_nachal
DB_USERNAME=<user>_nachal
DB_PASSWORD=the password from step 3

QUEUE_CONNECTION=sync
SESSION_SECURE_COOKIE=true
LOG_LEVEL=warning

SMSONLINEGH_API_KEY=your key from the SMSOnlineGH portal
NACHAL_SMS_DRIVER=smsonlinegh
```

`SESSION_SECURE_COOKIE` isn't in the file yet: add it. `APP_DEBUG=false` matters: with it
on, an error page shows passwords to whoever sees it. Leave `SMSONLINEGH_API_KEY` empty if you don't have it yet;
texts then say "not set up yet" until it's added. **Save Changes**, then in the **Terminal**:

```
/opt/alt/php83/usr/bin/php artisan key:generate --force
```

It says *"Application key set successfully."*

**9. Second deploy.** **Git Version Control** → **Manage** → **Pull or Deploy** → **Deploy HEAD Commit**. This one
creates the database tables. Check it in the **Terminal**:

```
cat ~/nachalapp/storage/app/deployed.txt
```

**10. Starter ministries and the first administrator.** **Terminal**:

```
cd ~/nachalapp
/opt/alt/php83/usr/bin/php artisan db:seed --force
/opt/alt/php83/usr/bin/php artisan nachal:user 0241234567 --name="Your name" --role=admin
```

Use your own phone number. It asks for a password as you type (nothing shows on screen); use at least 8 characters.
The seeder only adds the eight starter ministries on a live site; it never adds demo people or a test sign-in.

**11. Try it.** Open <https://nachal.rmgroupstrategies.com> on your phone, sign in with that number and password, add a
member, and check they appear. Then add workers inside the app (Settings → Workers).

**12. The timer, for birthday texts and backups.** cPanel → **Cron Jobs** → Common Settings **Once Per Five Minutes**
(Namecheap has no Once Per Minute; every 5 minutes is enough, because the app's jobs all start on the hour) →
Command:

```
cd /home/<user>/nachalapp && /opt/alt/php83/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

It runs the nightly backup at 2:00 (step 13), and the birthday texts at 7:00 and 12:00 Ghana time once an
administrator switches them on under Text messages.

**13. Nightly backup.** There's nothing to set up: the app makes its own backup every night at 2:00, on the timer
from step 12. It copies the whole database every night and keeps each copy for 30 days, and copies the member photos
whenever they've changed (the newest 4 of those are kept). The copies are in `~/nachalapp/storage/app/backups`.
Administrators see when the last one was made in Settings (Backups), and Home warns them if one fails or a night is
missed.

Make the first copy now, to check it works. **Terminal**:

```
cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan nachal:backup
```

It should say `Saved a copy of the database (…)`. Run the same line before anything risky, for an extra copy.

Download the newest copies to another computer now and then: cPanel → **File Manager** → `nachalapp/storage/app/backups`
→ right-click the newest `nachal-database-….sql.gz` → **Download**. A backup on the same server is lost with the
server.

## Every update

1. On this computer, with everything committed: `.\scripts\release.ps1` (it builds the app and pushes `production`).
   If the update changes the database, download a copy first: cPanel → **Backup** → **Download a MySQL Database
   Backup** → `<user>_nachal`. No password is needed, and the copy ends up on your computer, away from the server.
   (Or run `php artisan nachal:backup` in Terminal, for a copy on the server.)
2. cPanel → **Git Version Control** → **Manage** → **Pull or Deploy** → **Update from Remote**, *then*
   **Deploy HEAD Commit**. (Deploy without Update from Remote re-deploys the old version.)
3. Check: `cat ~/nachalapp/storage/app/deployed.txt` names the release you just made.

Phones pick up the new version by themselves. The first time the app is opened with internet, it saves the new
version in the background; from the next opening it runs it, with or without internet.

## Never on the live site

- `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`: they delete the church's data. Deploys only run
  `migrate --force`, which adds new tables and columns.
- `db:seed --class=DemoMembersSeeder`, or importing the database from this computer: both bring demo people and the
  test sign-in with a known password.

## Putting a backup back

Only after losing data: putting a copy back replaces everything in the database with what it held that night.

1. Put the site on hold: `cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan down`
2. The database: cPanel → **phpMyAdmin** → click `<user>_nachal` on the left → **Import** → choose the
   `nachal-database-….sql.gz` file (download it from `storage/app/backups` first) → **Import**.
3. The photos, if they were lost too:
   `cd ~/nachalapp/storage/app && tar -xzf backups/nachal-photos-YYYY-MM-DD-HHMMSS.tar.gz` (the newest one).
4. Open the site again: `cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan up`
5. Everyone signs out and back in, so each phone downloads the directory as it is now. Anyone with changes waiting
   to upload should connect and let them upload first.

## When something goes wrong

- The site shows an error: `tail -50 ~/nachalapp/storage/logs/laravel.log`
- A deploy changed nothing: `tail -30 ~/.cpanel/logs/$(ls -t ~/.cpanel/logs/ | grep -i deploy | head -1)`
- The site says "being updated" and stays that way: `cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan up`
- After any change to `.env`: `cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan optimize`
