# What's new in Nachal

Each update to the app, explained in plain words: what changed, why, and what it means for the people using it.
The newest is at the top. The technical details live in the [README](../README.md).

---

## 16 December 2026: titles, a big photo view, and framing faces

### Titles before names

**What changed.** Members can now have a title: **Bishop (Bp.)**, **Reverend (Rev.)**, **Pastor (Ps.)** or
**Minister Shepherd (MS)**. The short form goes in front of their name everywhere: in the members list, on their
page, in search, and in the greeting of a text message ("Hello Rev. Kwame, …").

Each title has its own colour: Bishop purple, Reverend gold, Pastor blue, Minister Shepherd rose. Like the coloured
stoles on the altar, you can tell at a glance who is who without reading.

**How to use it.** Edit a member and tap their title, above the first name. To add a new title (say Deacon, short
form Dcn.), go to **Ministries**, then **Titles** at the bottom. The app picks a colour the other titles aren't using
yet, and that title keeps it.

**Good to know.**

- Searching "reverend" finds everyone with that title.
- Lists still sort by name: Rev. Kwame comes under K, not R.
- Deleting a title doesn't delete anyone. It just disappears from in front of their names.

### Who may change ministries and titles

**What changed.** There's a new switch for workers: **Manage ministries and titles**. Turn it on under
**Account, then Workers**.

**Why.** Before, only administrators could add or rename a ministry. Now you can hand that job to the church
secretary without making them an administrator.

**The rule.** A worker with the switch on can **add** and **rename** ministries and titles, but can't **delete**
them. Deleting stays with administrators, because it affects everyone in that ministry. It's like a sacristan who may
add new hymn boards but not throw old ones away.

### Tap a photo to see it big

**What changed.** On a member's page, tap their picture. It opens full screen on a dark background, like the
phone's gallery, with **Call** and **WhatsApp** buttons underneath.

People allowed to edit members also see **Change photo** and **Remove photo** there. So fixing a bad photo takes
two taps, without opening the whole edit form. The phone's **back button** closes the big view.

### Framing the face

**What changed.** After you take or choose a photo, a framing screen opens. Drag the photo with one finger, and
pinch with two (or use the slider) to zoom, until the face sits inside the circle. Then tap **Use photo**.

**Why.** Think of a photographer at a church event who says "step a little to the left" before taking the picture.
Until now, the app kept the whole photo and cut out the middle, so a face near the edge could end up cut off in the
small round pictures. Now you decide what goes in the circle, and every round picture in the app shows the face in
the middle.

**A small extra.** Just after a photo is saved, the picture no longer blinks empty for a moment while it uploads. The
phone keeps showing its own copy until the uploaded one has arrived.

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
