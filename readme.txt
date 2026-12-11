=== Exero Backup & Restore PRO ===
Contributors: exeroarg
Tags: backup, restore, migration, clone, move site
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up your whole site in one click and restore it on the same site or a new one. Nothing else needed. 100% free, with no ads.

== Description ==

Exero Backup & Restore PRO does two things and does them well: one button that downloads a full copy of your site to your computer, and a simple screen that puts it back, on the same site or on a new one.

**Back up**

* **One click**: press "Download backup" and the browser downloads a single `.exero` file, with a real progress bar.
* **Everything that matters**: the whole database (pages, posts, products, orders, users and settings) and the `wp-content` folder (media library, themes, plugins and must-use plugins).
* **Compressed database**: the database travels compressed, so the file is much smaller.
* **Nothing stays on the server**: the file is generated while it is being downloaded. No backup folder fills up your hosting space.

**Restore**

* **From your computer**: choose the `.exero` file and it uploads in small pieces, so upload limits do not get in the way, whatever the size.
* **Or by FTP**: copy the file into the `exero-backups` folder inside uploads (usually `wp-content/uploads/exero-backups/`) and it appears in the list. Ideal for very large sites.
* **Check first**: before anything changes, the plugin shows which site the backup comes from, its date and what it holds, and asks you to type a confirmation word.
* **Safe until the last second**: files are unpacked into a temporary folder and every file is verified; the database is loaded into temporary tables. The live site is only switched at the very end, in one go. If anything fails or you cancel, the site stays exactly as it was.
* **An exact copy**: the site ends up exactly as the backup. Plugins, themes, media and other files that are on the site but not in the backup are removed (caches, logs and backups made by other plugins are left alone).
* **Moves between domains**: the old addresses and folders are replaced with the new ones automatically, including inside serialized data, and the table prefix is adapted. Sites with relocated plugins, uploads or content folders are handled too.
* **Continues after interruptions**: if the tab closes or the connection drops, come back and continue or cancel.
* **Cleans up after itself**: the uploaded backup and every temporary file are deleted when the restore ends.

A short guide inside the plugin explains each step, so anyone can use it.

It is called "PRO" because of what it does, not because of what it costs: every feature is free, forever. There is no paid version, no upsell, no dashboard notices and no ads.

= What is left out of the backup on purpose =

* Caches, backups made by other plugins, and log files.
* Server-specific drop-ins (`advanced-cache.php`, `object-cache.php`, `db.php`), which can stop a site from loading on a different server. Their plugins recreate them.
* The WordPress core files and `wp-config.php`: install WordPress at the destination, then this plugin, and restore.

= Good to know =

* Backups are not encrypted. Keep them in a safe place.
* Multisite networks are not supported yet.
* Only administrators can back up and restore.
* Needs 64-bit PHP with the zlib extension (standard on almost every host).
* Restoring replaces plugins and themes, so it is not available on sites that disable file changes (`DISALLOW_FILE_MODS`).
* Only the database tables that come in the backup are replaced; other tables in the same database are left alone.
* Developers can leave more folders out of the backup with the `exero_bkr_excluded_paths` filter.

= Privacy =

This plugin does not connect to any external service and does not collect any data. Backups go only from your server to the browser of the administrator who requested them, and back.

Made by [Exero Estudios](https://exero.ar).

== Installation ==

1. Install the plugin from Plugins → Add New, or upload the ZIP file from Plugins → Add New → Upload Plugin.
2. Activate it.
3. Open "Exero Backup" in the left-hand menu.

== Frequently Asked Questions ==

= How do I move my site to a new domain or hosting? =

Make a backup on the old site. On the new one, install WordPress and this plugin, go to "Restore", upload the file and confirm. The addresses are updated automatically. Then log in with the username and password of the old site.

= Is a copy saved on my server when I back up? =

No. The file is generated while it is downloaded and goes straight to your browser.

= And when I restore? =

The backup has to be on the server while it is restored, in the `exero-backups` folder inside uploads. That folder is protected against direct access and listing, every file gets a long random ending so its address cannot be guessed, and the backup is deleted automatically when the restore finishes. Uploads that never finished are deleted after one day.

= What happens if the restore stops halfway? =

Nothing on the site changes until the very end. Come back to the plugin page: you can continue the restore or cancel it, and the site stays as it was.

= What happens to the files that are on the site but not in the backup? =

They are removed, so the site ends up exactly as the backup: a plugin installed after the backup was made, for example, is gone after restoring it. Until the very end they are only set aside, so cancelling puts them back. What a backup leaves out on purpose is never removed: caches, logs, backups made by other plugins and server-specific drop-ins. Developers can keep more paths with the `exero_bkr_kept_paths` filter.

= The upload fails or is very slow. What can I do? =

Copy the `.exero` file by FTP or with the file manager of your hosting into the folder shown in the plugin's guide (usually `wp-content/uploads/exero-backups/`), then press "Refresh list" in the plugin.

== Changelog ==

= 1.3.1 =
* A small line at the top of the plugin's own screen invites you to rate it on WordPress.org. It only appears on that screen (never on the dashboard or other admin pages), it does not store anything and it makes no external requests.
* The file that keeps track of a restore in progress now has a random name, like the backups, so it cannot be guessed on servers that ignore .htaccess (such as Nginx). The backups folder also gets an empty index.html.
* The message at the end of a restore uses the singular when there is only one file or row.
* Tested with WordPress 7.2.

= 1.3.0 =
* Restoring now leaves the site exactly as the backup: files that are on the site but not in the backup are removed (and put back if the restore is cancelled). Caches, logs and backups made by other plugins are left alone.
* The temporary files of a restore are deleted in the background when there are many, so the last step never takes long.
* Backups made with 1.2.x can be restored with this version.

= 1.2.3 =
* The upload progress showed a doubled percent sign.

= 1.2.2 =
* Code adjusted after running the official Plugin Check tool. Nothing changes in the way it works.

= 1.2.1 =
* The name of the downloaded file keeps the address of the site as it is (example.com.ar-date-time.exero).
* Backups copied by FTP whose name has several dots are found correctly.

= 1.2.0 =
* Backups waiting to be restored are kept in the plugin's folder inside uploads.
* Sites with relocated plugins, uploads or content folders are backed up and restored correctly.
* The database is restored through the WordPress database layer, keeping the character set of every column.
* Only the tables that come in the backup are replaced.
* Options whose name merely starts like the table prefix keep their name when the prefix changes.
* A restore step interrupted by the server is detected and repeated safely.

= 1.1.0 =
* Restore from the browser (upload in pieces) or from a file copied by FTP.
* Own backup format (.exero) with a compressed database and a check of every file.
* Automatic change of addresses, folders and table prefix when moving to another site.
* Built-in quick guide.

= 1.0.0 =
* First version (download only).
