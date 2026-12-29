# Design, version 0.1 (2026-12-29)

**Why:** members want one address that can show a profile, a WordPress site or their own GitHub site, and to change it later without losing anything.

**Approaches considered**
- Redirect to `user.github.io`: simplest, but the address changes. Rejected by Jānis.
- **CNAME per member (chosen):** the address stays. Needs an ownership check, DNS access and safer login cookies.
- Copying GitHub sites to our server: would run members' code next to WordPress. Not wanted.

**Decisions**
- State is one table row per name; it outlives a deleted account until its DNS record is gone.
- No `sunrise.php`: core's own hooks cover hidden and missing sites.
- Site creation, age check and theme limits stay in AstraVita ID.
- Manual DNS by default, so the plugin cannot change DNS until an API key is set.

**Not in 0.1:** choosing repositories through a GitHub App, sending posts to GitHub, static export, a BuddyPress profile tab, separate login cookies.
