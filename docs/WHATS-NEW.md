# What's new in Nachal

Each update to the app, explained in plain words: what changed, why, and what it means for the people using it.
The newest is at the top. The technical details live in the [README](../README.md).

---

## 15 December 2026: the app opens faster on repeat visits

**What changed.** Phones and computers are now told they may keep the app's files for a whole year, instead of
asking the server "is this still the latest?" each time.

**Why.** Think of the church hymn book. Imagine that before every hymn someone had to drive to the printer in town
to fetch the sheet. On a day with bad traffic, every song would mean a long wait. Instead, each member keeps a hymn
book at home and only goes back to the printer when a **new edition** comes out.

| In church | In the app |
|---|---|
| The printer in town | The server, in a data centre far away |
| The traffic on the road | Your internet connection |
| The hymn book on your shelf | The copy of the app kept on your phone |
| A new edition | A new release of the app |

Until now, some browsers would still "phone the printer" just to ask whether their book was the latest. On a slow
connection even that quick question takes seconds. Now the cover says *"valid until a new edition comes out"*, so
they don't ask at all.

**Why it's safe.** Every new release gives the changed files new names. A phone can never mistake an old copy for a
new one: a new name means a new edition, and the phone collects it once.

**What it can't fix.** Things that must reach the server still need the internet: signing in, sending text messages
and uploading what was saved on the phone. That's like posting a letter: it has to travel. The app saves your work on
the phone first, so you never have to wait for the upload.

---

## 15 December 2026: Nachal is live

The app now runs at **https://nachal.rmgroupstrategies.com**, on the same hosting account as the church website. The
website in `public_html` was not touched.

**How an update reaches the live site**, in three steps:

1. The changes are saved on GitHub, which is like the church's master copy kept in a safe.
2. A **release** is made: the app is packaged, ready to run, on a separate shelf called `production`.
3. In cPanel, someone clicks **Update from Remote**, then **Deploy HEAD Commit**. The server collects the new
   package, puts up a short "being updated" notice, swaps in the new version, and takes the notice down.

Members' details, photos and attendance live in the server's own database and storage. An update never touches
them, in the same way that a new hymn book edition doesn't change who sits in the pews.
