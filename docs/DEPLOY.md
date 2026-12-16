# Putting Nachal live on Namecheap (Stellar, cPanel)

The app lives at **https://nachal.rmgroupstrategies.com**, a subdomain with its own folder. The website already in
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

**11. Try it.** Open https://nachal.rmgroupstrategies.com on your phone, sign in with that number and password, add a
member, and check they appear. Then add workers inside the app (Account → Workers).

**12. Birthday texts.** cPanel → **Cron Jobs** → Common Settings **Once Per Minute** → Command:

```
cd /home/<user>/nachalapp && /opt/alt/php83/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Birthday texts only go out once an administrator switches them on under Text messages, at 7:00 and 12:00 Ghana time.

**13. Nightly backup.** First save the database login where the backup can read it, in `~/.my.cnf`. In
**Terminal**, paste this line and press Enter. It asks for the database password from step 3 (also `DB_PASSWORD` in
`~/nachalapp/.env`): type it and press Enter. Nothing shows while you type, the password isn't kept in the
Terminal's history, and any symbols in it are fine:

```
IFS= read -rsp 'Database password: ' P; echo; (umask 077; printf '[client]\nuser=<user>_nachal\npassword="%s"\n' "$(printf '%s' "$P" | sed 's/[\\"]/\\&/g')" > ~/.my.cnf); unset P
```

Check it. The last line should be `-- Dump completed on …`. If it says "Access denied", the password was mistyped:
run the line above again.

```
/usr/bin/mariadb-dump --defaults-extra-file=$HOME/.my.cnf --single-transaction <user>_nachal | tail -1
```

This server runs MariaDB, so the tool is `mariadb-dump`. The old name, `mysqldump`, still works for now but prints
"Deprecated program name" and will be removed.

cPanel → **Cron Jobs** → Common Settings **Once Per Day** → Command:

```
mkdir -p ~/backups && /usr/bin/mariadb-dump --defaults-extra-file=$HOME/.my.cnf --single-transaction <user>_nachal > ~/backups/nachal-$(date +\%F).sql && gzip -f ~/backups/nachal-$(date +\%F).sql && tar -czf ~/backups/nachal-photos-$(date +\%F).tar.gz -C ~/nachalapp/storage/app private && find ~/backups -name 'nachal-*' -mtime +30 -delete
```

That keeps 30 days of the database and member photos in `~/backups`. Old copies are deleted only after that night's
copy has worked, so a failing backup never removes the good ones. Put an email address at the top of the Cron Jobs
page and cPanel emails you whenever a backup fails. Download the newest ones to another computer now and then: a
backup on the same server is lost with the server.

## Every update

1. On this computer, with everything committed: `.\scripts\release.ps1` (it builds the app and pushes `production`).
   If the update changes the database, download a copy first: cPanel → **Backup** → **Download a MySQL Database
   Backup** → `<user>_nachal`. No password is needed, and the copy ends up on your computer, away from the server.
2. cPanel → **Git Version Control** → **Manage** → **Pull or Deploy** → **Update from Remote**, *then*
   **Deploy HEAD Commit**. (Deploy without Update from Remote re-deploys the old version.)
3. Check: `cat ~/nachalapp/storage/app/deployed.txt` names the release you just made.

Phones pick up the new version by themselves the next time the app is opened online.

## Never on the live site

- `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`: they delete the church's data. Deploys only run
  `migrate --force`, which adds new tables and columns.
- `db:seed --class=DemoMembersSeeder`, or importing the database from this computer: both bring demo people and the
  test sign-in with a known password.

## When something goes wrong

- The site shows an error: `tail -50 ~/nachalapp/storage/logs/laravel.log`
- A deploy changed nothing: `tail -30 ~/.cpanel/logs/$(ls -t ~/.cpanel/logs/ | grep -i deploy | head -1)`
- The site says "being updated" and stays that way: `cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan up`
- After any change to `.env`: `cd ~/nachalapp && /opt/alt/php83/usr/bin/php artisan optimize`
