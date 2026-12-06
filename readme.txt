=== Zake Backup ===
Contributors: kingstep
Tags: backup, migration, clone, database backup, site backup
Requires at least: 5.8
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up your entire WordPress site (files + database) in one click.

== Description ==

Zake Backup creates a complete ZIP archive of your WordPress site:

* **Database**: SQL export of all tables, compatible with all hosts
* **Files**: WordPress core, themes, plugins, uploads — everything included
* **Smart chunking**: works even on shared hosting with strict execution time limits
* **Local download**: your data stays with you, no third-party cloud
* **Simple interface**: one button, a progress bar, that's it
* **Translation ready**: fully internationalized


**Zake Backup Pro** adds:
* Migration to a new domain or host with automatic URL replacement (including serialized data)
* One-click restore + standalone `restore.php` script (restore even without WordPress installed)
* Multisite support
* Smart exclusion of cache and log folders
* One-time payment, lifetime license — no subscription

[See the full Lite vs Pro comparison](https://www.zake.pro/demo-zake-backup-pro/) or [get Zake Backup Pro](https://www.zake.pro/boutique/)

== Installation ==

1. Upload the plugin via **Plugins > Add New** or install it from the WordPress.org directory
2. Activate it
3. Go to **Tools > Zake Backup** and click "Start backup"

== Frequently Asked Questions ==

= Where are backups stored? =
In `wp-content/uploads/zake-backups/`, protected by `.htaccess` against direct access. Download your archives and keep them in a safe place.

= The backup fails on my shared hosting? =
The plugin processes data in small chunks via AJAX to respect time limits. If you still encounter issues, contact support.


== Changelog ==

= 1.0.2 =
* Minor bug fixes and improvements.

= 1.0.1 =
* Added Italian translation (it_IT).

= 1.0.0 =
* Initial release: one-click files + database backup, chunked export, archive management
