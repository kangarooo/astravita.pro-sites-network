# Changelog

## 0.4.0 (2026-12-31)

- One Sites tab on every profile replaces BuddyPress' tab and also shows GitHub sites. Unverified members read why they can't choose yet.
- The network admin can add addresses that already work to a member. They are listed and reserved; DNS is not changed.
- Testers: chosen usernames can connect GitHub without Smart-ID.
- No WordPress sites are made while the `*` DNS record is missing; the admin page says so.

## 0.3.0 (2026-12-30)

- A GitHub page can only be connected when it has the AstraVita menu code. My Site shows the line to copy.
- Every day at midday the plugin looks whether the code is still there: one day missing is an email, two days disconnects.

## 0.2.0 (2026-12-29)

**Fixed**
- Two changes at the same time could leave a DNS record nobody tracks. Each name is now locked while it changes.
- In "by hand" mode a failed DNS lookup counted as "record removed".
- The row of a deleted account was kept forever.

**Safer**
- GitHub sites start open only to network admins, because login cookies are still shared with all subdomains.
- If most GitHub pages fail their check at once, nobody is disconnected and the admin gets an email.
- Pages are checked about every 6 hours instead of once a day.
- Members who are no longer verified are disconnected.
- Ten GitHub tries per member in 10 minutes.
- Addresses of reserved usernames such as `admin` no longer lead to a profile.

**New**
- One field for the repository link instead of separate username and repository fields.
- My Site tab on the BuddyPress profile.
- Latvian translation.
- Admin: email and counter for waiting DNS changes, Disconnect button, warning when the hourly checks stop.
- Clearer messages, link to the GitHub Pages settings, Copy button, and better support for screen readers.
- Automatic tests on GitHub.

## 0.1.0 (2026-12-29)

First version: profile, WordPress or GitHub Pages per member subdomain.
