# Changelog

## 0.7.1 (2026-12-31)

- Buttons, cards and lists take their colours from the theme, so they can be read in the dark and the light look.
- Answers to `?avsn_profile=` are never cached.
- README: how `name.astravita.pro` is forwarded by a rule at Cloudflare.

## 0.7.0 (2026-12-31)

- An address exists only after somebody registers it. Opening a page no longer makes one; rows made that way are removed by the update.
- New registrations wait for the network admin, who opens the content with one button and approves, declines or later removes them. Smart-ID verified members need no approval.
- `/websites/` (`[astravita_websites]`): public list of approved websites, without children, administrators' profiles or emails.
- The admin page is called Member websites and shows who has each address.
- Titles need at least 3 letters.

## 0.6.0 (2026-12-31)

- The guide starts with the kind of page: website for me, group, project, party, NGO, business, house or place.
- The name field shows `.astravita.pro` and says at once whether the address is free.
- Pages open at once. Without Smart-ID a member can make 3.
- The Sites tab lists all pages, groups and websites a member runs, with their addresses, and makes new ones.
- A BuddyPress group can get a page and website.
- "Make a page" on Pages and "Create a group" lead to the guide instead of nowhere for members without Smart-ID.
- WordPress sites open only when the `*` record really leads to this WordPress; a rule at the DNS service that forwards to `?avsn_profile=name` is recognised for profiles and pages.

## 0.5.0 (2026-12-31)

- "Create your page" guide (`/create-page/`): for yourself, or for a group, project, business or place (AstraVita Pages). Opened from the menu's Create, the Sites tab and the page itself.
- An AstraVita Page can show its own GitHub site at `name.astravita.pro`.
- Members ask for a GitHub site; the network admin approves or declines it. A new page opens with the same approval. Until Smart-ID is set up, this approval counts instead of Smart-ID.
- Cloudflare needs only an API token: the zone ID is found with it. Saving adds and deletes a test record.
- Instructions for sending an own domain to the AstraVita address.
- Addresses that already work behind Cloudflare's proxy are recognised.
- English only. Texts stay ready for a translation plugin; the Latvian files are removed.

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
