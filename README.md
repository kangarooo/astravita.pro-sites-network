# AstraVita Sites Network

WordPress Multisite plugin for astravita.pro. Every member chooses what `username.astravita.pro` shows:

| Choice | Visitors see |
|---|---|
| **Profile** | Their AstraVita profile. No WordPress site exists until they ask for one. |
| **WordPress site** | Their own site on the network, with one of the allowed themes. |
| **GitHub site** | Their GitHub Pages site at the same address (CNAME, not a redirect). |

Groups, projects, businesses and places have an AstraVita Page (plugin AstraVita Pages); its owner makes the same choice for the page's name, between the page and a GitHub site.

Nothing is made automatically: a member first has an account or a page, then registers its website. The network admin looks at the content and approves it, and it appears in the public list at `/websites/` (`[astravita_websites]`).

Switching away from WordPress hides the site and never deletes it.

## Needs

- WordPress Multisite with **subdomains**, PHP 8.2+
- [AstraVita ID](https://github.com/kangarooo/astravita-id): it creates the WordPress sites, only for Smart-ID verified 16+ members. Until Smart-ID is set up there, the network admin's approval counts for new pages and GitHub sites
- [AstraVita Pages](https://github.com/kangarooo/astravita.pro-pages), optional: pages for groups, projects, businesses and places
- [AstraVita menu](https://github.com/kangarooo/astravita-meta-menu) 0.3 or newer: GitHub pages must show it, so without it nobody can connect
- For profiles and AstraVita Pages at `name.astravita.pro`: a proxied `*` record and a Cloudflare redirect rule (302) that sends `*.astravita.pro` to `https://astravita.pro/?avsn_profile=name`. Leave out every proxied subdomain with its own content. Records the plugin makes are "DNS only", so the rule does not touch them.
- For members' WordPress sites: instead of that rule, a `*` DNS record and a wildcard certificate that point to the WordPress server. **Never point `*` to GitHub.**

## Setup

1. Network-activate the plugin.
2. **Network Admin → Sites → Member websites (under the AstraVita button when AstraVita Hub is on)**: choose how DNS records are made.
   - *By hand* (default): the page lists each record to add or delete. Press **Check now** afterwards.
   - *Cloudflare*: an API token for this zone only, with Zone → DNS → Edit and Zone → Zone → Read. The zone ID is found with it. Saving adds and deletes a test record.
   - *Hostinger*: an API token from hPanel.
3. Better, keep the token in `wp-config.php`:
   ```php
   define( 'AVSN_CF_TOKEN', '...' );        // or
   define( 'AVSN_HOSTINGER_TOKEN', '...' );
   ```
4. Choose who can connect GitHub: nobody, after your approval (default), or at once for verified members and approved pages. Requests wait at the top of the page; the menu shows how many.
5. Every BuddyPress profile has a **Sites** tab with that member's sites; members make their choice on their own. They also find it under **Profile → My Site** in the dashboard, in the AstraVita bar, or on any main-site page with `[astravita_my_site]`.
6. The guide for new pages is `/create-page/` (`[astravita_create_page]`), made by the plugin.

## Before opening GitHub sites to everyone

- **Login cookies.** A subdomain network shares its login cookies with every subdomain, so browsers also send them to members' GitHub pages. `define( 'COOKIE_DOMAIN', '' );` limits them to the site where the person logged in, but then members must log in again on their WordPress subdomain. AstraVita ID needs a sign-in step for that first. Until then approve only people you trust: a page can change after it was approved.
- **Do not verify the main domain in your own GitHub account.** It also covers direct subdomains, which should stop members from using theirs.

## How GitHub is connected

1. The member publishes the page from the `main` branch, sets `username.astravita.pro` as the custom domain in their repository (Settings → Pages) and pastes the repository link into My Site. The browser address, a clone link, `user/repo` and the `github.io` address all work.
2. The plugin opens `their-user.github.io/repo/`. GitHub forwards it to the custom domain, and only the repo's owner can set that, so the forward proves the page is theirs.
3. The plugin looks for the AstraVita menu code in the `main` branch of the public repo: `index.html`, or for Jekyll `_layouts/default.html` and `_includes/head.html`.
4. Only then is the CNAME added. The WordPress site stays visible until the record exists.
5. Every connected page is checked about every 6 hours. After two failed checks an hour apart the record is removed, so nobody else can claim the name. If GitHub can't be reached, or most pages fail at once, nothing changes and the network admin gets an email.

The plugin only adds a record when the name has none, and only deletes a CNAME that still points to the expected GitHub address. Every day at midday (time zone of the main site) the plugin looks whether the live start page still has the menu code. Missing: the member gets an email. Still missing the next day: the name is disconnected and shows the profile. If the page can't be read, nothing changes.

Deleting an account, marking it as spam or withdrawing its verification also removes its record. A deleted account's row is deleted once its record is gone.

Only one change per name runs at a time, and each member gets ten GitHub tries in 10 minutes.

## For the network admin

- In "by hand" mode you get one email per record to add or delete, and the menu shows how many wait.
- **Disconnect GitHub** takes a name off GitHub and tells the member. Add the name to the reserved names to stop them reconnecting.
- The page warns you if the hourly checks stop. They use WP-Cron on the main site; on a quiet site call `wp-cron.php` from a real cron job.

## Languages

English only. All texts go through WordPress' translation functions, and `languages/astravita-sites-network.pot` lists them, so a translation plugin can translate them. Don't add translations here.

## For other plugins

```php
add_filter( 'avsn_may_choose', fn( $ok, $user_id ) => $ok, 10, 2 );
add_filter( 'avsn_reserved_names', fn( $names ) => $names );
add_filter( 'avsn_menu_url', fn( $url ) => $url ); // Script that must be on a GitHub page.
add_filter( 'avsn_profile_url', fn( $url, $user ) => $url, 10, 2 );
```

## Tests

On a local subdomain multisite at `avtest.test` with AstraVita ID active (GitHub and the DNS services are faked):

```bash
wp eval-file wp-content/plugins/astravita.pro-sites-network/tests/test-switch.php
```

GitHub runs the same tests on every push (`.github/workflows/tests.yml`).
