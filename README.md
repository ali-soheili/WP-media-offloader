# WP Media Offloader

A WordPress plugin that moves your media library to your own storage server and serves it from a separate media domain.

## Overview

WP Media Offloader uploads every new image, together with all the sizes WordPress generates from it, to a storage server you control. It connects over FTP, FTPS or SFTP. The files are then served from a separate domain such as `https://media.example.com/library`, and the local copies can be deleted to free space on the web host.

It uses no third-party cloud service. The storage server only has to store files and serve them over HTTP; it doesn't need to process anything.

## Features

- Uploads each new image and all of its sizes right after you upload it in WordPress
- FTP, FTPS (FTP over TLS) and SFTP
- The remote folder can be relative to the login folder (e.g. `public_html/library`), and a **Browse…** button lets you pick it. Nothing is written in the login folder itself.
- The media URL can include a subfolder (`https://media.example.com/library`)
- Folder routing: year/month (WordPress default), year, year/month/day, no subfolders, or a custom pattern, with an optional fixed prefix folder
- Duplicate file names: add a number like WordPress does, add a random code, or overwrite
- Non-Latin (e.g. Persian) file names converted to Latin names
- Choose which image sizes WordPress creates, and turn off the extra `-scaled` copy
- Delete local copies after upload (all files, sizes only, or none). Files are fetched back automatically when you edit an image or regenerate sizes.
- Rewrites image URLs everywhere: featured images, galleries, `srcset`, the Media Library, and optionally links inside post content
- Failed uploads are retried automatically
- Migration tools for an existing library (settings page buttons and WP-CLI)
- Connection test that checks both the upload and the public URL
- Installs an `.htaccess` in the media folder (no folder listing, no scripts, 1-year browser cache)
- **Media server** status column in the Media Library
- Translation-ready, with a Persian (fa_IR) translation included
- One-click updates from GitHub right inside the WordPress dashboard

## Technologies Used

- PHP
- WordPress Plugin API
- JavaScript (jQuery)
- PHP FTP extension / SSH2 (SFTP)

## Installation

1. Upload the `WP-media-offloader` folder to `wp-content/plugins/`, or install the zip under **Plugins → Add New → Upload Plugin**.
2. Activate **WP Media Offloader**.
3. Go to **Settings → Media Offloader**.

## Storage server setup (one time)

1. **DNS:** point `media.example.com` at the storage server.
2. In the server panel (DirectAdmin, cPanel, …), add `media.example.com` as a domain or subdomain and enable SSL. Note which folder it serves, e.g. `public_html` of that domain.
3. **Recommended:** create a separate FTP account limited to that folder, so these credentials can't reach other files.

## Configuration

### 1. Connection

| Setting | Description |
| --- | --- |
| Protocol | FTP, FTPS (recommended) or SFTP. The page shows which ones this server's PHP supports. |
| Host / Port | Storage server address, e.g. `ftp.example.com`. |
| Username / Password | FTP or SFTP login. The password can live in `wp-config.php` instead: `define('WPMO_PASSWORD', '...');` |
| Remote folder | The folder the media domain serves. **Without a leading `/`** it is inside the folder you land in after login, e.g. `public_html/library`. Use **Browse…** to pick it. Use `/` only if the account is locked to the media folder. |
| Advanced | Passive mode, ignore the passive IP (fixes NAT problems), timeout. |

Click **Test connection**. You don't need to save first. The test logs in, shows the login folder, uploads a small file into the remote folder, opens it through the media URL and deletes it again.

### 2. Domains

| Setting | Description |
| --- | --- |
| Media URL | Public address of the remote folder, e.g. `https://media.example.com/library`. |
| Main site address(es) | One per line, e.g. `https://example.com` and `https://www.example.com`. Links with these addresses are switched to the media URL. |

The **remote folder** and the **media URL** must point to the same place. For example, remote folder `public_html/library` goes with media URL `https://media.example.com/library`.

### 3–5. Folders, behaviour, image sizes

Folder structure, duplicate names, file names, upload timing, local copies, link rewriting and image sizes. Each option is explained on the settings page.

Every setting can be fixed in `wp-config.php` with a `WPMO_` constant, e.g. `WPMO_HOST`, `WPMO_REMOTE_ROOT`, `WPMO_MEDIA_URL`.

## Moving an existing library

Use the **Existing media** tab or WP-CLI.

**Fastest:** copy `wp-content/uploads/` into the remote folder yourself, keeping the same structure. Then:

```bash
wp wpmo mark --verify      # checks each file on the media URL, then marks it as offloaded
wp wpmo delete-local       # frees the space on the web host
```

After that, turn on **Also rewrite image links typed inside post content**.

**Or let the plugin upload everything:**

```bash
wp wpmo test
wp wpmo offload --limit=50 --keep-local   # trial run
wp wpmo offload
wp wpmo status
wp wpmo retry
```

## Updates from GitHub

The plugin updates itself from this GitHub repository, just like plugins from wordpress.org. New versions appear under **Dashboard → Updates** and **Plugins**, with an **Update now** link and support for WordPress auto-updates.

### Publishing a new version

1. Make your changes.
2. Increase the `Version:` number in the header of `wp-media-offloader.php` (e.g. `1.1.0` → `1.2.0`). **WordPress only offers an update when this number goes up.**
3. Commit and push to `main`.

Sites check GitHub roughly every 12 hours. To check immediately, use **Settings → Media Offloader → Updates → Check for updates now**, the **Check for updates** link under the plugin on the Plugins screen, or **Dashboard → Updates → Check again**.

### Settings (Settings → Media Offloader → Updates)

| Setting | Description |
| --- | --- |
| Update checks | Turn off on sites without internet access. If left on, a failed check is retried at most every 6 hours. |
| Repository | `owner/repository` to update from. Default: `ali-soheili/wp-media-offloader`. |
| Update source | **Branch** (default): update when the version on the branch is higher. **Releases**: update only when you publish a GitHub Release; the tag (`v1.2.0` or `1.2.0`) is the version, and an attached `.zip` is used if present. |
| Branch | Branch to follow in Branch mode. Default: `main`. |
| Access token | Only for private repositories. Create a fine-grained token with read-only **Contents** access to this repo. |

Requires WordPress 5.8 or newer (uses the `Update URI` plugin header). The plugin folder name on the site is kept as-is during updates.

## Important

- **Keep the plugin active once local files are deleted.** WordPress builds image links when the page loads, and this plugin points them to the media domain. Deactivating it sends the links back to the web host, where the files no longer exist.
- Deleting an attachment in WordPress also deletes its files on the media server.
- Uninstalling removes the settings but keeps each attachment's offload status, so reinstalling restores everything.

## Project Structure

```text
WP-media-offloader/
├── wp-media-offloader.php   # Main WordPress plugin file
├── uninstall.php            # Cleanup on uninstall
├── assets/
│   ├── admin.js             # Settings page: test, folder browser, migration jobs
│   └── admin.css            # Settings page styling (RTL-safe)
├── includes/
│   ├── class-wpmo-settings.php        # Settings, defaults, wp-config overrides
│   ├── class-wpmo-transport.php       # FTP / FTPS / SFTP
│   ├── class-wpmo-offloader.php       # Upload, routing, names, URL rewriting
│   ├── class-wpmo-bulk.php            # Retry queue and migration batches
│   ├── class-wpmo-admin.php           # Settings page (Settings, Existing media, Updates)
│   ├── class-wpmo-cli.php             # WP-CLI commands (wp wpmo …)
│   └── class-wpmo-github-updater.php  # Updates from GitHub
├── languages/               # Translations (fa_IR)
├── LICENSE                  # Proprietary License
└── README.md
```
