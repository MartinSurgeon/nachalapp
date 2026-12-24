# Nachal

The member directory for Nachal Cathedral: a mobile-first web app for church workers that keeps working without internet.

**What changed lately, in plain words:** [docs/WHATS-NEW.md](docs/WHATS-NEW.md).

Each member has a photo, first and last name, gender, date of birth (or just the birthday: day and month, when the year isn't known), phone number, email, where they live (area, directions to the house and Ghana Post digital address), ministries and their **family in the church** (husband, wife, father, mother, son, daughter, brother, sister and more), each linked to that person's own page. A member's page has one-tap **Call, WhatsApp, Text and Email** buttons, and the search finds people by name, area or part of their phone number. The members list can be filtered by ministry, service, area, age and gender, several at once (`people-filter.js`; the choices are kept in the page's address), and grouped by name, area, family, ministry, birthday month, age group or gender. The home screen shows this month's birthdays and a **To do** list of what the signed-in person still has to do, with a count on the Home tab (`reminder-rules.js`).

**Attendance** is taken on the phone, with or without internet: pick the service, tap the people who came, and count visitors. The app then lists the people who haven't come lately, with buttons to call them.

**Text messages** go to everyone, a ministry, an area, the people not seen lately, or people you pick, from the church's SMSOnlineGH account (sender ID NACHAL CATH). Each person's first name can be put in the text. Birthday texts can go out by themselves each morning.

Only phone numbers an administrator has added can sign in. **Administrators** can do everything. **Workers** look people up, plus whatever an administrator switches on for each of them: adding and editing members, sending texts, managing ministries, titles and areas. They mark attendance at the services and churches an administrator assigns them to mark. Deleting members, ministries, titles, areas and attendance lists stays with administrators.

**Titles** such as Bishop (Bp.), Reverend (Rev.), Pastor (Ps.) and Minister Shepherd (MS) go before a member's name everywhere: lists, search, their page, and the greeting in texts ("Hello Rev. Kwame"). Each title keeps its own colour, picked when it is added (the colour the other titles use least) and stored with it. Titles are added, renamed and deleted from Ministries, then Titles. The four above are created by the migration, so a new install has them.

**Areas** such as Adenta or Kasoa are a list the church keeps (Settings, then Areas), so everyone in Adenta is filed under the same Adenta and a text to "an area" reaches them all. On a member's form, **Where they live** has three parts: the Area, picked from that list with a search, or typed in when it isn't there yet (anyone filling in the form, even offline: the phone sends the name and the server adds the area when the person is saved, or uses the one already there; a name close to an existing one, like "Adentan", gets "Did you mean Adenta?" first); **Directions to the house** ("Behind the Methodist school, blue gate"), typed freely; and their **Ghana Post digital address** (GA-123-4567), checked and written one way however it's typed, with a Copy button on their page for the GhanaPostGPS app. Two names that differ only in capitals or spaces count as one area. Names so close they may be one place ("Adenta" and "Adentan") are pointed out on the Areas page, with Merge (everyone moves into one, the other comes off the list) and They're different. Adding areas on the Areas page, renaming and merging them needs the "Manage ministries, titles and areas" switch; deleting one is for administrators, and its people stay with no area. An area merged while a phone was offline still works: the change lands in the area it went into. The places typed before areas existed became the first list when the migration ran (`app/Support/Areas.php`); each record's old `location` column still holds its area's name, for phones on an older version of the app.

**Who did what:** the bottom of a member's page says who added them and who last changed their details ("Added by Grace Boateng on 3 December 2026. Last changed by Kofi Mensah on 10 December 2026."), so you know whom to ask about a mistake. Renaming a title or an area, or linking a relative, doesn't count as changing someone's details. In Workers, each person's sheet says who added them. The name is left out when that worker has since been removed, and for workers added before this was recorded.

**Photos:** tapping a member's picture opens it full screen with Call and WhatsApp; people allowed to edit members can change or remove it there. A new photo, from here or the member form, first opens a framing screen: drag and pinch (or use the slider) until the face is in the circle. The app saves that square, so faces sit in the middle of every round picture.

The colours (purple `#7B1288`) and the arch-and-cross mark come from the Nachal Cathedral logo; the typeface is Sora. The app icons are made from the logo in `public/icons`. The page is a flat, softly tinted colour with a fine grain, like good paper (`resources/images/grain.svg`).

**Settings** (the last tab) is laid out like a phone app's settings: your name and number at the top, then one row for each thing with a short line saying how it's set. **Account** opens your role, what you can do, the services you mark and Change password; administrators can also edit their own name and sign-in number there (`PUT /api/profile`, a new number needs their password). **Church** lists only the settings you can open: Workers, Services and churches, Text messages, Ministries, Titles, Areas, and for administrators Date of birth and Backups. **This phone** has Sync and offline copy (connection, changes waiting, last sync, changes the server refused, Sync now), Appearance, and Install the app. Sign out is at the end. The old `/account` address leads to Settings.

**The top bar** on every page you open from a tab (Back or Cancel, the sync badge, and buttons such as Edit) stays pinned while the page scrolls under it (`components/TopBar.vue`); anything else pinned on a page, like the search on an attendance list, sits just below it.

**Light and dark:** Settings, then Appearance: Automatic (follows the phone), Light or Dark. The choice is kept on each phone. `nachal-mark-solid.png` and `nachal-logo-solid.png` are the logo with its cut-out cross filled white, so it stays white on the dark background; `nachal-logo-dark.png` has light lettering for dark mode. The original logo files are unchanged.

Built with Laravel 12 (PHP 8.2+), MySQL, Vue 3 and Tailwind CSS 4.

## Run it on this computer (XAMPP)

```bash
composer install
npm install
cp .env.example .env            # then set DB_DATABASE, DB_USERNAME, DB_PASSWORD
php artisan key:generate
php artisan migrate --seed      # creates the tables, 8 starter ministries and a local admin
php artisan db:seed --class=DemoMembersSeeder   # optional: 18 sample people and 2 months of attendance
npm run build
php artisan serve               # open http://127.0.0.1:8000
```

Sign in locally with phone number **020 000 0000** and password **password**. That account is only created when `APP_ENV=local`.

To start over with an empty directory: `php artisan migrate:fresh --seed`.

While changing the front end, run `npm run dev` alongside `php artisan serve`. The offline service worker switches itself off while the dev server runs, so your changes show up straight away. Run `npm run build` when you're done.

## Who can sign in

People sign in with their **phone number and password**, and only numbers an administrator has added can sign in.

**Adding a worker (in the app):** Settings, then Workers, then Add a worker. Enter their name and phone number and choose Worker or Administrator. The app shows a one-time 6-digit sign-in code; send it by text message from your phone, or read it out. The worker signs in with their number and that code, and must choose their own password before they see the directory. The code works once.

**Forgotten password:** an administrator opens the worker in Workers and taps Give a new sign-in code. The old password stops working and the worker is signed out everywhere.

**What each worker can do:** open the worker in Workers and flip the switches: Add and edit members, Send text messages, Manage ministries, titles and areas (add and rename them, and merge areas; deleting stays with administrators), Archive and bring back members, Keep attendance open longer (for the services they mark, after their end time; leaders have this switch too). Every worker can look people up and write follow-up notes. Which attendance lists a worker marks isn't a switch: it's the services and churches they are assigned to mark (the sheet shows them, with a link to Services and churches). A change reaches the worker's phone at its next sync (within a minute while the app is open), and the server checks every change it receives, so a switched-off permission stops working straight away.

**Ministry leaders** are a third kind of sign-in. When an administrator adds one (or makes a worker a leader), they choose the ministries that person leads. A leader sees **only the members of those ministries**: nobody else reaches their phone, not even as a family link or in an attendance list. They also see services and their own ministries' meetings, but not other ministries' meetings, and only the texts they sent themselves. Their own switches, for their members only: Take attendance at their ministry meetings (on for new leaders; at a service they mark their members only if assigned to mark it), Change their members' details, Add new people (someone they add must go into one of their ministries), Send texts to their members. Every leader can look up their members and write follow-up notes. When a leader edits someone, only the leader's own ministries change; the person stays in any others. When the people a leader may see change (someone joins or leaves their ministry, is archived, or the leader is given another ministry), their phone downloads everything again at its next sync and drops anyone they may no longer see. The server checks every request, so a leader can't open or change anyone outside their ministries even by typing an address.

Administrators can also make someone an administrator, a worker or a ministry leader, and remove someone's access. No one can remove or demote themselves, and the church always keeps at least one administrator. After 5 wrong tries, a number is locked out for 10 minutes, so codes can't be guessed.

The first administrator is created on the server:

```bash
php artisan nachal:user 0241234567 --name="Pastor James" --role=admin
```

It asks for the password. Run it again with the same number to change the name, role (`admin` or `worker`) or password.

Phone numbers can be typed any common way (`024 123 4567`, `+233 24 123 4567`, `00233…`, `+233 (0)24…`). They are all stored as `+233241234567`, so any of them signs in. Local numbers starting with 0 use the country code in `.env`:

```
NACHAL_PHONE_COUNTRY_CODE=233   # Ghana
```

Numbers from other countries work when typed with `+` or `00`. Members' own phone numbers are read and stored the same way (the app checks them on the phone too, so a wrong number is caught even offline).

## How offline works

- **The app itself** is saved on the phone by a service worker (`public/sw.js`) the first time it opens online. After that it opens with no connection.
- **Updates** reach a phone in two openings. The first, online, still shows the saved version and fetches the new page in the background, and the new page is saved only once every file it needs is saved too, so the next opening works with or without internet. If a phone ever can't load the app's files, the page says "Nachal is finishing an update" with a Try again button instead of staying blank (`resources/views/app.blade.php`).
- **Browsers keep the built files for a year.** Every file in `public/build/assets` has a fingerprint in its name that changes with its contents, so `vite.config.js` writes a `public/build/assets/.htaccess` telling browsers they never need to check them again. `public/build/manifest.json` sits outside that folder and is always fresh.
- **The directory** is copied into the phone's own database (IndexedDB, see `resources/js/db.js`). Search, birthdays and member pages read from that copy.
- **Changes made offline** (adding, editing or deleting a member, photos and family links included) are saved on the phone and queued. They upload by themselves when the connection returns. The badge at the top shows "Offline, 2 changes waiting" until then.
- **Sync** (`resources/js/sync.js`) uploads the queue, then downloads whatever changed on the server since the last sync. It runs when the app opens, when the connection returns, and every minute while the app is open. Members have ids made on the phone (UUIDs), so a retried upload never creates a duplicate.
- Ministries and workers can only be added, changed or removed online.
- Signing out removes the directory and photos from the phone.

Attendance works offline too, and several people can mark the same service on different phones at once (see below).

When two people edit the same member offline, the last one to upload wins. Family links are only sent when they were changed, so editing where someone lives on one phone can't undo a link added on another.

## Archiving and follow-up notes

**Archiving** takes someone off the lists without deleting anything: for people who stopped coming, moved away, joined another church or passed away. Archived people don't appear in the members list, attendance, Not seen lately, texts or birthday texts. They're under **Members, then Archived (at the bottom of the list)**, with the reason, who archived them and when, and they can be brought back at any time. Archiving needs the "Archive and bring back members" switch (administrators always can). The app never archives anyone by itself.

Ways to archive, so everyone finds one:

- **Phone:** swipe a row to the left. Halfway shows an Archive button; all the way asks straight away.
- **Phone:** press and hold a row for a menu: open, call, WhatsApp, write a note, archive.
- **Computer:** double-click a row to archive; right-click for the menu. A single click still opens the person.
- **Anywhere:** the Archive button at the bottom of a member's page (also how screen-reader and keyboard users reach it; the keyboard's menu key opens the menu too).

Every archive asks why (Stopped coming, Moved away, Joined another church, Passed away, Another reason) and for an optional note, then shows a toast with **Undo**. It works offline and uploads later; sending it twice is harmless. On the Archived page, swipe left (or double-click) to bring someone back. The reasons are in `config/nachal.php` (`archive_reasons`).

**Follow-up notes** record what happened when someone called or visited a member: a reason chosen with one tap (Sick, Travelled, Working on Sundays, Family matters, Bereaved, Moved away, No answer, Will come on Sunday; `note_reasons` in `config/nachal.php`), or typed ("Something else…"; reasons typed before are offered again), plus what happened and the date. Anyone who can see the member can write one, offline too. Only the writer can change a note; the writer or an administrator can remove it. **"Only administrators can see this"** keeps a note between the writer and the administrators: it never reaches anyone else's phone, and if a note is made confidential later, it's removed from the other phones. Notes show on the member's page under Follow-ups, together with when they were archived and brought back. On **Not seen lately**, each person shows their latest follow-up, and coming back to the app after tapping Call or WhatsApp asks "How did it go?" so the note gets written while it's fresh.

## Family links

A link is saved on both people: adding Isaac as Ama's husband also shows Ama as Isaac's wife. The word shown follows the relative's gender (a parent shows as Father or Mother). Deleting a member removes their links. The **Family** grouping on the members list puts everyone connected by links together, oldest first, named after the most common surname.

## Attendance

- **Services and churches** (administrators: Settings, Services and churches, or the card on Attendance). Each one is either open (everyone in the church is on its list, like a Midweek service) or lists **the people who come to it**. Nobody has to be sorted first, because people choose their service and switch: the app learns it. Someone marked at a service on one of their last 6 visits is on its list (`usualServices` in `service-people.js`, worked out on each phone from the lists it holds). Someone who moves to another service drops off the old list after a few visits; someone who stops coming stays on it, so they are still missed. People can also be put in by hand: one by one (on the service's page, or on the member form when adding or editing someone), or whole ministries (anyone who joins the ministry later is in it too). A person can be in several. A church can have **parts** (Saved Church with J, K and I church), one level deep: the church has no list or people of its own, and each part has its own list. Each service or church has **the people who mark it**, chosen from the workers and ministry leaders (they needn't be ushers; the code and database call them ushers: `ushers`, `service_usher`); those assigned to a church mark all its parts. Who is in a service travels with each member (`service_ids`), and the member form can set it too. Changes are online only, like ministries.
- **Who marks what.** A service's list: the people assigned to mark it (and its church). A ministry's meeting: that ministry's leaders who have their Take attendance switch. A one-off event (typed name): administrators. Administrators mark every list. Lists taken before services existed have no service, so only administrators can still change them. Everyone can look at every list they can see.
- **When it can be marked.** On a service's page, under When it's held, an administrator gives it days and times (Sundays, 7:00am to 9:30am). Its list can then be marked from an hour before it starts (`marking_opens_before` in `config/nachal.php`) until it ends, on its days only; one that ends before it starts runs past midnight (Fridays 9:00pm to 5:00am), and its list is Friday's until 5am. A part with no times of its own uses its church's. Without days and times, a service can be marked at any time, as before; ministry meetings and one-off events have no times. **Keeping it open longer**: administrators, and workers or leaders with the "Keep attendance open longer" switch, for the services they mark, can keep a list open for 1, 2 or 3 more hours or the rest of the day, before it closes (it runs late), after it closed (someone was missed, even days later) or before it opens; again as often as needed. The list remembers until when, who chose it and when (`gatherings.open_until`, `opened_by`, `opened_at`); the latest choice wins, so an older choice that uploads late can't undo a newer one, and it's at most a day ahead. Administrators can always mark, open or closed. Phones work it out offline (`service-times.js`) and the server checks again (`Service::windowOn`, `Gathering::isOpenAt`): each tap carries the time it was made, so marks made during a service count even when the phone uploads them hours later, and each upload says when it was sent, so a phone with a wrong clock is put right (`App\Support\PhoneClock`). Marks and visitors made after a list closed are left out, the reply says how many (`late`), and This phone lists them under changes the server refused. A list can't be started while its service is closed, unless whoever starts it keeps it open. Uploads from the app before this change say nothing about when, and aren't checked.
- **On now.** At the top of Home and Attendance (`components/OnNowCard.vue`), every service with days and times that this person may mark and that is open right now: "First service has started", or in the hour before it starts "First service starts at 7:00am"; when marking closes ("Closes in 10 minutes" in the last 15) or until when it was kept open; how many are marked; and a Mark attendance button that opens its list, starting it if nobody has (the list id is the same on every phone, so it doesn't matter who's first). A list kept open after its service ended stays in it until then. It's worked out on the phone every 30 seconds (`now.js`), so it works offline; nothing runs on the server and no empty lists are made, so a service nobody marked doesn't count as a missed Sunday. While it shows, the Take attendance button becomes the second choice.
- **Take attendance** asks for the date, then shows only the lists this person may mark, each with whether it's on now ("On now, until 9:30am"), when it opens ("Opens at 6:00am"), or when it closed ("Closed at 9:30am"). One that hasn't opened or has closed can't be started, except by an administrator or someone who keeps it open; a list already started can still be opened to see who came. A service's list shows its own people first, then anyone marked here who isn't on it yet ("Also here"), then everyone else in the church ("Everyone else"), so the first Sunday works with an empty list. The list being marked is left out when working out who usually comes, so someone marked from "Everyone else" joins the list from next time rather than jumping up mid-service. "Not marked" counts only the list's own people. For a ministry's meeting, that ministry's members are listed first.
- Tap a person to mark them present; tap again to undo. **Visitors** are people who aren't in the directory: count them with the + and − buttons.
- **Several people can share one list.** A service's list id is made from the service and date (other lists: name and date), so two phones that start it offline fill in the same list. Each phone sends only the marks it made, and each mark records who made it and when it was tapped, not when it uploaded ("Marked by Esi at 9:14am"); someone marked twice keeps the first mark. Undoing a tap made on this phone removes only your own mark, so someone whose phone hasn't caught up can't remove another person's. Unticking a mark the phone shows as someone else's (and never ticked there) removes it. Each phone keeps its own visitor count under a random id (`nachal.device` in localStorage); the list's count is the sum, so counts at two doors add up and a retried upload changes nothing. Phones still on an older version send their whole count, and their part is set so the total matches.
- A service's page shows its list in two halves, **From attendance** and **Put in by hand** (`ServicePeople.vue`), with each person's last 6 visits as stones: filled when they were here. Both halves can be searched and filtered, and people or whole ministries are added from the second.
- **Not seen lately** lists people who have missed 3 or more of their own service days in a row (and haven't been to anything, ministry meetings included, for 3 weeks). Their own: the lists of services they're on (put in by hand, learned from attendance, or open to everyone), and lists with no service (one-off events, and lists from before services). Someone on no list of their own yet (never put in a service, never marked at one) is expected at every service, so nobody slips through for not being sorted. Two lists on one day count once. It counts recorded services, so a Sunday nobody took attendance for doesn't count against anyone. People never marked at all are included once they've missed 3 services since being added to the directory. Each row says how many services they missed and when they last came, with Call and WhatsApp; WhatsApp opens with a welcome-back message, and Text them all opens a text with the same message. A reminder card on Home and Attendance shows how many people have stopped coming.
- A member's page shows when they last came (tap it to open that list), on how many of the last 4 weeks' days of their own services they came (to any church list that day), and which services and churches they're on, saying which were learned from attendance. The member form shows the learned ones next to the choice ("From attendance, they come to Second service"), so whoever edits them can tick it or leave it.
- Phones keep about the last 13 months of attendance. Older lists stay on the server.

## Text messages

Texts are sent through [SMSOnlineGH](https://smsonlinegh.com) (their API version 5), from the church's own account.

**Setting it up:**

1. In the SMSOnlineGH portal, switch on sending by API and copy the API key.
2. Make sure the sender ID **NACHAL CATH** is approved on the account. Texts from a sender ID that isn't approved are refused.
3. In the server's `.env`:

   ```
   SMSONLINEGH_API_KEY=your-key-here
   NACHAL_SMS_SENDER="NACHAL CATH"
   NACHAL_SMS_DRIVER=smsonlinegh
   ```

   Keep the key in `.env` only: never in the code or in git.

On this computer `.env` has `NACHAL_SMS_DRIVER=log`: **test mode**. Texts are written to `storage/logs/laravel.log` instead of being sent, and the app says so on screen, so you can try everything without spending credit.

**Sending:** Settings, then Text messages, then Write a message (or Text them all from Not seen lately, or Send a text message on the home screen). Choose who gets it: everyone, a ministry, an area, the people not seen lately, or people you pick. Tap **First name** to put `{name}` in the text; each person gets their own first name there. The app shows what one person will receive, how many texts it takes, and roughly how much credit it uses, then asks before sending. Afterwards it lists who was reached and why anyone wasn't (no credit, a number the network refused).

- Sending needs a connection. A message written offline is kept on the phone until it can be sent.
- Pressing Send twice, or sending again after the connection dropped, never texts anyone twice: each message has an id made on the phone, and the server recognises it.
- People without a phone number are left out, and a phone shared by two members gets the text once.
- **Text length:** a text holds 160 plain characters (153 each when split). Letters like ɛ and ɔ, or emoji, anywhere in the message or in a name, make every text hold 70 instead (67 when split), so the same message costs more. Curly quotes and long dashes from phone keyboards are changed to plain ones so they don't do this. Messages are limited to 6 texts per person.

**Date of birth:** the member form asks for the day and month from two lists, and the year in a box that can be left empty. An administrator can choose (Settings, Date of birth) to ask for the day and month only; years already saved stay, and still show on the form. Phones send and receive a birthday without a year as `--12-25` (the ISO 8601 way); the server keeps the day and month in `members.birthday` ("12-25") for everyone and the full date in `date_of_birth` only when the year is known. Ages and the age groups use only full dates; birthdays on Home, the birthday-month grouping and the birthday texts use the day and month.

**Birthday texts:** an administrator switches them on under Text messages, and can change the wording. Everyone with a birthday that day and a phone number gets one at 7:00 in the morning (server time; the app's clock is UTC, which is Ghana time). A second run at 12:00 reaches anyone the first one missed, for example if the connection or credit ran out; nobody gets two birthday texts in a year. People born on 29 February are texted on the 28th in other years. This needs the server's scheduler running (see Going live). You can also run it by hand: `php artisan nachal:birthday-texts`.

## Changing the form choices

Genders, the kinds of family link (with their words for men and women, and what each one is from the other side), the worker permissions and their descriptions, and the text message settings (the longest message, the birthday times and the starting birthday wording) live in `config/nachal.php`. So do the attendance settings (the services themselves are set up in the app): `missing_after_weeks` (how many services in a row someone must miss to count as not seen lately, 3 by default), `missed_text` (the welcome-back message; `{name}` becomes their first name), `attendance_days_on_phone` (how far back phones keep attendance) and `marking_opens_before` (how many minutes before a service's start time marking opens, 60 by default). Phones pick up changes on their next sync.

## Going live

The live site is <https://nachal.rmgroupstrategies.com> on Namecheap (cPanel), next to the existing website in `public_html`, which it never touches. **[docs/DEPLOY.md](docs/DEPLOY.md)** has the one-time setup step by step and how to release an update (`.\scripts\release.ps1`, then Update from Remote and Deploy HEAD Commit in cPanel). `.cpanel.yml` is what cPanel runs on each deploy.

In short:

- **Use HTTPS.** Phones only allow offline mode on secure sites, so on plain `http://` the app works but can't go offline. (Testing on a phone over Wi-Fi at `http://192.168.x.x:8000` is not secure either, so you'll see the same.)
- The app is served from the root of its own subdomain, with the web root pointing at `public/`. The built front end goes up on the `production` branch only; `main` never carries it.
- The live `.env` has `APP_ENV=production`, `APP_DEBUG=false`, the live database, and the SMSOnlineGH key. It exists only on the server.
- A timer runs Laravel's scheduler every 5 minutes, for birthday texts and the nightly backup.
- Never run the demo seeder or `migrate:fresh` on the live site.

Member photos are stored privately in `storage/app/private/members` and are only served to signed-in users. The nightly backup copies them along with the database.

## Backups

Every night at 2:00 the scheduler runs `php artisan nachal:backup` (`app/Support/Backups.php`):

- **The database** is copied whole into `storage/app/backups/nachal-database-<date and time>.sql.gz` by MariaDB's or MySQL's own copier (`mariadb-dump`, else `mysqldump`). Each copy is kept for 30 days.
- **The member photos** are copied into `nachal-photos-<date and time>.tar.gz` whenever they've changed. The newest 4 of those are kept.

A copy only counts once it's complete (a database copy ends with "-- Dump completed"), and old copies are deleted only after a new one has worked, so a failing backup never removes the good ones. The database password goes in a file only the app's account can read, deleted straight after, never on the command line. What happened last is kept in `status.json` in the same folder; administrators' phones are told on every sync. Settings shows the last backup (Backups), and Home warns administrators when the last one failed or none has run for a day and a half. That's measured on the server's clock at the last sync, so a phone that has been offline for a while doesn't raise a false alarm. Settings are under `backup` in `config/nachal.php`, and `NACHAL_BACKUP_PATH` moves the folder. How to put a copy back is in [docs/DEPLOY.md](docs/DEPLOY.md).

## Tests

```bash
php artisan test
```

Covers sign-in by phone number (in every common format), adding workers with one-time codes, choosing and changing passwords, lockouts, family links on both sides, sync (including deletions), retry-safe uploads, photo resizing, worker permissions, validation, attendance (two phones marking one service, visitors at two doors adding up, a mistaken tap and undo leaving another person's mark, who marked whom, retried uploads, future dates, who can mark and delete a list), services and churches (parts, who marks each one, people one by one and through ministries, the member form, removed workers and services), worker permissions (switching them on and off, what each one allows, phones hearing about changes), titles (the starting four, giving and removing them, colours, who may change them, texts greeting people with their title), archiving (its own permission, reasons, retries, no texts for archived people), follow-up notes (who reads confidential ones, notes made confidential later vanishing from other phones, only the writer editing), ministry leaders (seeing only their members, ministries, family links, meetings and texts; downloading everything again when their members change; adding people only into their ministries; edits leaving other ministries alone), areas (typed places becoming one tidy list, no duplicates, merging and deleting, offline phones following a merge, changes from an older version of the app, any worker adding a new area with a person, digital addresses), who added and last changed each member and worker, the nightly backup (complete copies only, the password never on the command line, failures noted and old copies kept, photos copied only when they change, only administrators told), and text messages (the exact request SMSOnlineGH receives, first names, Unicode for Twi letters, counting text length, a send never going out twice, account and connection errors, birthday texts once a year and on 28 February, birthdays without a year: saving, refusing days that don't exist, texting, and who chooses whether the year is asked). SMSOnlineGH itself is never called by the tests.

## Where things are

| | |
| --- | --- |
| `app/Http/Controllers/Api/` | sign-in, passwords, workers, leaders and their permissions, sync, members (and archiving), notes, ministries, services and churches, attendance, text messages |
| `app/Support/Sms/` | sending through SMSOnlineGH (`SmsOnlineGh.php`), test mode (`LogGateway.php`), text length (`SmsText.php`) |
| `app/Console/Commands/SendBirthdayTexts.php` | the birthday texts, run by the scheduler in `routes/console.php` |
| `app/Support/Backups.php`, `app/Console/Commands/MakeBackup.php` | the nightly backup, run by the scheduler in `routes/console.php` |
| `app/Support/Relatives.php` | keeps family links in step on both people |
| `app/Support/MemberPhoto.php` | resizes photos and strips their location data |
| `app/Support/PhoneNumber.php` | reads phone numbers typed any way, for sign-in and members |
| `app/Support/Areas.php`, `DigitalAddress.php` | comparing area names, following merges, turning typed places into areas; Ghana Post addresses written one way |
| `app/Support/GatheringId.php` | makes an attendance list's id from its name and date (the same as `resources/js/attendance.js`) |
| `routes/api.php` | the JSON endpoints (under `/api`) |
| `resources/js/pages/` | the screens |
| `resources/js/sync.js` | offline queue and sync |
| `resources/js/attendance.js`, `attendance-report.js` | taking attendance offline, and who hasn't been seen lately |
| `resources/js/services.js`, `service-people.js`, `device.js` | services and churches: who is on each list, who may mark it, the admin's changes; this phone's id for its visitor count |
| `resources/js/sms.js`, `messages.js` | text length on the phone (the same rules as `SmsText.php`), and the text message requests |
| `resources/js/relatives.js`, `grouping.js` | family words, and the ways to group the list |
| `resources/css/app.css` | colours (light and dark), type, the background and the pebble shapes |
| `resources/js/theme.js` | the Automatic / Light / Dark setting |
| `resources/js/titles.js`, `title-store.js` | titles: changes, and the short form and colour shown before names |
| `resources/js/areas.js`, `area-store.js`, `components/AreaPicker.vue`, `pages/Areas.vue` | areas: changes, look-alike names, the picker on the member form, and the Areas page |
| `resources/js/backup.js`, `components/BackupNotice.vue` | what administrators are told about the nightly backup, in Settings and on Home |
| `resources/js/components/ScrollRow.vue` | rows of chips that slide sideways with a finger, the mouse wheel, a drag or the arrows |
| `resources/js/components/PhotoViewer.vue`, `PhotoFramer.vue` | the full-screen photo, and framing the face in a new photo |
| `resources/js/components/SwipeRow.vue` | swipe, press and hold, double-click and right-click on a list row |
| `resources/js/components/ArchiveSheet.vue`, `pages/Archived.vue`, `members.js` | archiving and bringing back, offline |
| `resources/js/notes.js`, `components/NoteSheet.vue`, `FollowUps.vue` | follow-up notes |
| `app/Models/User.php` | roles and permissions, and which members a ministry leader may see (`visibleMemberSet`, `scopeKey`) |
| `resources/images/` | the logo, as used inside the app |
| `public/sw.js` | service worker: keeps the app and photos for offline use, and saves an update's files before switching to it |

Note: `laravel/pint` was removed from the dev dependencies because its current version needs PHP 8.3 and XAMPP ships 8.2.
